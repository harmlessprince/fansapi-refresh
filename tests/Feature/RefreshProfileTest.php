<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RefreshProfileTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = Account::factory()->create();
        $this->profile = Profile::factory()->create([
            'likes' => 120000,
            'revision' => 10,
            'last_success_at' => '2026-12-29 10:00:00',
        ]);
    }

    private function refreshWith(string $fixture): void
    {
        Http::fake(['*' => Http::response($this->fixture($fixture), 200)]);

        RefreshProfile::dispatchSync($this->profile->id, $this->account->id);
    }

    private function lastOutcome(): ?string
    {
        return RefreshAttempt::latest('id')->first()?->outcome;
    }

    public function test_new_format_is_saved_with_the_success_time(): void
    {
        $this->refreshWith('new_format');

        $profile = $this->profile->fresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertNotSame('2026-12-29 10:00:00', $profile->last_success_at->toDateTimeString());
        $this->assertSame('saved', $this->lastOutcome());
    }

    public function test_a_failed_request_keeps_the_data_and_records_the_error(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        RefreshProfile::dispatchSync($this->profile->id, $this->account->id);

        $profile = $this->profile->fresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertSame('upstream 500', $profile->last_error);
        $this->assertSame('2026-12-29 10:00:00', $profile->last_success_at->toDateTimeString());
        $this->assertNotNull($profile->last_attempt_at);
        $this->assertSame('server_error', $this->lastOutcome());
    }

    public function test_an_invalid_answer_is_handled_like_a_failure(): void
    {
        $this->refreshWith('missing_likes');

        $profile = $this->profile->fresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertSame('likes missing', $profile->last_error);
        $this->assertSame('2026-12-29 10:00:00', $profile->last_success_at->toDateTimeString());
        $this->assertSame('invalid', $this->lastOutcome());
    }

    public function test_an_older_revision_arriving_last_changes_nothing(): void
    {
        $this->refreshWith('new_format');   // revision 11
        $this->refreshWith('old_format');   // revision 10, arrives late

        $profile = $this->profile->fresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertSame('stale_ignored', $this->lastOutcome());
    }

    public function test_replaying_a_job_after_its_write_changes_nothing(): void
    {
        $this->refreshWith('new_format');
        $saved = $this->profile->fresh();

        $this->refreshWith('new_format');   // the same answer again, as if the worker never acknowledged

        $replayed = $this->profile->fresh();
        $this->assertSame(121000, $replayed->likes);
        $this->assertSame(11, $replayed->revision);
        $this->assertEquals($saved->last_success_at, $replayed->last_success_at);
        $this->assertSame('stale_ignored', $this->lastOutcome());
        $this->assertSame(2, RefreshAttempt::count());
    }

    public function test_an_unchanged_answer_still_moves_the_next_refresh_forward(): void
    {
        $this->refreshWith('new_format');
        $this->profile->update(['next_refresh_at' => now()->subMinute()]);   // due again

        $this->refreshWith('new_format');   // same revision, nothing new

        $this->assertTrue($this->profile->fresh()->next_refresh_at->isFuture());
    }

    public function test_creating_the_same_profile_twice_gives_one_row(): void
    {
        $first = Profile::firstOrCreate(['username' => 'new-creator']);
        $second = Profile::firstOrCreate(['username' => 'new-creator']);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Profile::where('username', 'new-creator')->count());
    }

    public function test_every_attempt_records_the_account_the_job_and_the_status(): void
    {
        $this->refreshWith('new_format');

        $attempt = RefreshAttempt::firstOrFail();
        $this->assertSame($this->account->id, $attempt->account_id);
        $this->assertSame($this->profile->id, $attempt->profile_id);
        $this->assertSame(200, $attempt->http_status);
        $this->assertSame(11, $attempt->revision_seen);
        $this->assertSame(1, $attempt->attempt);
        $this->assertNotNull($attempt->job_uuid);
        $this->assertNotNull($attempt->finished_at);
    }
}
