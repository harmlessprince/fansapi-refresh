<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefreshReportTest extends TestCase
{
    use RefreshDatabase;

    private function attempt(Account $account, Profile $profile, string $outcome, string $startedAt = 'now', int $attempt = 1): RefreshAttempt
    {
        return RefreshAttempt::create([
            'profile_id' => $profile->id,
            'account_id' => $account->id,
            'job_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'attempt' => $attempt,
            'outcome' => $outcome,
            'started_at' => $startedAt === 'now' ? now() : now()->subMinutes((int) $startedAt),
        ]);
    }

    public function test_it_reports_successes_and_attempts_per_success_for_each_account(): void
    {
        $a = Account::factory()->create(['name' => 'report-a']);
        $b = Account::factory()->create(['name' => 'report-b']);
        $profile = Profile::factory()->create();
        foreach (['rate_limited', 'rate_limited', 'saved'] as $outcome) {
            $this->attempt($a, $profile, $outcome);
        }
        $this->attempt($b, Profile::factory()->create(), 'saved');

        $this->artisan('refresh:report --since="1 hour ago"')
            ->expectsTable(['account', 'successful refreshes', 'attempts', 'attempts per success'], [
                ['report-a', 1, 3, '3.00'],
                ['report-b', 1, 1, '1.00'],
            ])
            ->assertSuccessful();
    }

    public function test_attempts_per_success_is_n_a_when_nothing_succeeded(): void
    {
        $a = Account::factory()->create(['name' => 'report-a']);
        $this->attempt($a, Profile::factory()->create(), 'rate_limited');

        $this->artisan('refresh:report --since="1 hour ago"')
            ->expectsTable(['account', 'successful refreshes', 'attempts', 'attempts per success'], [
                ['report-a', 0, 1, 'n/a'],
            ])
            ->assertSuccessful();
    }

    public function test_attempts_before_the_since_time_are_left_out(): void
    {
        $a = Account::factory()->create(['name' => 'report-a']);
        $profile = Profile::factory()->create();
        $this->attempt($a, $profile, 'saved', '120');
        $this->attempt($a, $profile, 'saved', '5');

        $this->artisan('refresh:report --since="1 hour ago"')
            ->expectsTable(['account', 'successful refreshes', 'attempts', 'attempts per success'], [
                ['report-a', 1, 1, '1.00'],
            ]);
    }

    public function test_it_counts_wiped_profiles_in_the_stored_data_check(): void
    {
        Profile::factory()->create(['likes' => 0, 'revision' => 12]);      // wiped
        Profile::factory()->create(['likes' => null, 'revision' => null]); // never had a value: fine
        Profile::factory()->create(['likes' => 500, 'revision' => 3]);

        $this->artisan('refresh:report')
            ->expectsTable(['check', 'count', 'expected'], [
                ['profiles with likes = 0 and a revision (wiped?)', 1, '0, unless upstream really said 0'],
                ['profiles whose last attempt failed (last_error set)', 0, 'low, and falling after a recovery'],
                ['profiles in total', 3, ''],
            ]);
    }

    public function test_it_shows_how_long_the_oldest_due_profile_has_waited(): void
    {
        $this->travelTo('2026-12-30 12:00:00');   // frozen, so the age is exactly 10 minutes
        Profile::factory()->create(['next_refresh_at' => now()->subMinutes(10)]);
        Profile::factory()->create(['next_refresh_at' => now()->subMinutes(2)]);
        Profile::factory()->create(['next_refresh_at' => now()->addHour()]);   // not due

        $this->artisan('refresh:report')->expectsOutputToContain('600 s');
    }

    public function test_one_profile_can_be_followed_from_failure_to_recovery(): void
    {
        $account = Account::factory()->create(['name' => 'report-a']);
        $profile = Profile::factory()->create(['username' => 'follow-me']);
        $this->attempt($account, $profile, 'rate_limited', '3', 1);
        $this->attempt($account, $profile, 'saved', '1', 2);

        $this->artisan("refresh:report --profile={$profile->id}")
            ->expectsOutputToContain('follow-me')
            ->expectsOutputToContain('rate_limited')
            ->expectsOutputToContain('saved')
            ->assertSuccessful();
    }

    public function test_an_unknown_profile_is_reported(): void
    {
        $this->artisan('refresh:report --profile=999999')->expectsOutputToContain('No profile')->assertFailed();
    }
}
