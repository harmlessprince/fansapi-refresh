<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Profiles\ProfileWriter;
use App\Upstream\ProfileResponse;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SchedulingTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create();
    }

    // a profile that an account tracks
    private function profileFor(Account $account, array $attributes = []): Profile
    {
        $profile = Profile::factory()->create($attributes);
        $account->profiles()->attach($profile);

        return $profile;
    }

    public static function intervals(): array
    {
        return [
            'more than 100,000 likes' => [100_001, 24],
            'exactly 100,000 likes' => [100_000, 72],
            'just under 100,000' => [99_999, 72],
            'no likes' => [0, 72],
        ];
    }

    #[DataProvider('intervals')]
    public function test_the_refresh_interval_depends_on_the_likes(int $likes, int $hours): void
    {
        $this->travelTo('2026-12-30 12:00:00');
        $profile = Profile::factory()->create(['likes' => null, 'revision' => null]);

        (new ProfileWriter)->saveValid($profile, new ProfileResponse($likes, 1));

        $this->assertSame(
            now()->addHours($hours)->toDateTimeString(),
            $profile->fresh()->next_refresh_at->toDateTimeString(),
        );
    }

    public function test_a_due_profile_is_queued_on_the_refresh_queue_with_its_account(): void
    {
        Queue::fake();
        $profile = $this->profileFor($this->account, ['next_refresh_at' => now()->subMinute()]);

        $this->artisan('profiles:schedule-refreshes')->assertSuccessful();

        Queue::assertPushedOn('refresh', RefreshProfile::class, fn (RefreshProfile $job) => $job->profileId === $profile->id
            && $job->accountId === $this->account->id);
    }

    public function test_a_profile_that_was_never_refreshed_is_due(): void
    {
        Queue::fake();
        $this->profileFor($this->account, ['next_refresh_at' => null]);

        $this->artisan('profiles:schedule-refreshes');

        Queue::assertPushed(RefreshProfile::class, 1);
    }

    public function test_a_profile_that_is_not_due_yet_is_not_queued(): void
    {
        Queue::fake();
        $this->profileFor($this->account, ['next_refresh_at' => now()->addHour()]);

        $this->artisan('profiles:schedule-refreshes');

        Queue::assertNothingPushed();
    }

    public function test_a_profile_is_not_queued_twice_while_one_is_pending(): void
    {
        Queue::fake();
        $profile = $this->profileFor($this->account, ['next_refresh_at' => now()->subMinute()]);

        $this->artisan('profiles:schedule-refreshes');
        Profile::whereKey($profile->id)->update(['next_refresh_at' => now()->subMinute()]);   // due again, but its job is still pending
        $this->artisan('profiles:schedule-refreshes');

        Queue::assertPushed(RefreshProfile::class, 1);
    }

    public function test_queued_profiles_are_leased_so_the_next_run_does_not_pick_them_again(): void
    {
        Queue::fake();
        $profile = $this->profileFor($this->account, ['next_refresh_at' => now()->subMinute()]);

        $this->artisan('profiles:schedule-refreshes');

        $this->assertTrue($profile->fresh()->next_refresh_at->isAfter(now()->addMinutes(19)));
        $this->assertTrue($profile->fresh()->next_refresh_at->isBefore(now()->addMinutes(21)));
    }

    public function test_profiles_behind_the_first_batch_get_their_turn_on_the_next_run(): void
    {
        Queue::fake();
        $first = $this->profileFor($this->account, ['next_refresh_at' => now()->subHours(3)]);
        $second = $this->profileFor($this->account, ['next_refresh_at' => now()->subHours(2)]);
        $third = $this->profileFor($this->account, ['next_refresh_at' => now()->subHour()]);

        $this->artisan('profiles:schedule-refreshes --limit=2');   // takes the two oldest
        Queue::assertPushed(RefreshProfile::class, 2);
        Queue::assertNotPushed(RefreshProfile::class, fn ($job) => $job->profileId === $third->id);

        $this->artisan('profiles:schedule-refreshes --limit=2');   // their jobs are still pending

        Queue::assertPushed(RefreshProfile::class, 3);
        Queue::assertPushed(RefreshProfile::class, fn ($job) => $job->profileId === $third->id);
    }

    public function test_a_busy_account_cannot_keep_another_account_out_of_the_queue(): void
    {
        Queue::fake();
        $busy = $this->account;
        $other = Account::factory()->create();
        foreach ([3, 2] as $hoursLate) {
            $this->profileFor($busy, ['next_refresh_at' => now()->subHours($hoursLate)]);
        }
        $waiting = $this->profileFor($other, ['next_refresh_at' => now()->subHour()]);

        $this->artisan('profiles:schedule-refreshes --limit=2');
        $this->artisan('profiles:schedule-refreshes --limit=2');

        Queue::assertPushed(RefreshProfile::class, fn ($job) => $job->profileId === $waiting->id && $job->accountId === $other->id);
    }

    public function test_a_profile_tracked_by_two_accounts_is_queued_once(): void
    {
        Queue::fake();
        $other = Account::factory()->create();
        $profile = $this->profileFor($this->account, ['next_refresh_at' => now()->subMinute()]);
        $other->profiles()->attach($profile);

        $this->artisan('profiles:schedule-refreshes');

        Queue::assertPushed(RefreshProfile::class, 1);
    }

    public function test_a_profile_no_account_tracks_is_skipped(): void
    {
        Queue::fake();
        Profile::factory()->create(['next_refresh_at' => now()->subMinute()]);

        $this->artisan('profiles:schedule-refreshes');

        Queue::assertNothingPushed();
    }

    public function test_the_command_runs_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command, 'profiles:schedule-refreshes'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
