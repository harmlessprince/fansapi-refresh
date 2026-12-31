<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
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

    // the live source: onlyfans.com's own format, revision taken from the clock

    private function refreshLive(?array $body = null): void
    {
        config(['services.upstream.driver' => 'live']);
        $this->profile->update(['username' => 'madison420ivy']);   // the name in the fixture
        app()->forgetInstance(Factory::class);                      // a second fake() would not replace the first
        Http::clearResolvedInstances();
        Http::fake(['onlyfans.com/*' => Http::response($body ?? $this->fixture('onlyfans_profile'), 200)]);

        RefreshProfile::dispatchSync($this->profile->id, $this->account->id);
    }

    public function test_a_live_profile_is_saved_with_its_public_fields(): void
    {
        $before = (int) floor(microtime(true) * 1000);

        $this->refreshLive();

        $profile = $this->profile->fresh();
        $this->assertSame(618926, $profile->likes);
        $this->assertGreaterThanOrEqual($before, $profile->revision);   // the time the request started
        $this->assertSame('Madison Ivy', $profile->display_name);
        $this->assertSame(5140520, $profile->onlyfans_id);
        $this->assertTrue($profile->is_verified);
        $this->assertSame('2018-11-11', $profile->joined_at->toDateString());
        $this->assertSame(186, $profile->posts_count);
        $this->assertSame(933, $profile->media_count);
        $this->assertSame('saved', $this->lastOutcome());
    }

    public function test_a_live_answer_for_another_creator_is_not_saved(): void
    {
        $body = $this->fixture('onlyfans_profile');
        $body['username'] = 'someone_else';

        $this->refreshLive($body);

        $profile = $this->profile->fresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertNull($profile->display_name);
        $this->assertNull($profile->onlyfans_id);
        $this->assertSame('invalid', $this->lastOutcome());
        $this->assertSame('wrong profile', $profile->last_error);
    }

    public function test_a_live_answer_with_another_id_than_the_stored_one_is_not_saved(): void
    {
        $this->profile->update(['onlyfans_id' => 111]);

        $this->refreshLive();   // the fixture's id is 5140520

        $profile = $this->profile->fresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(111, $profile->onlyfans_id);
        $this->assertSame('invalid', $this->lastOutcome());
    }

    public function test_the_id_is_stored_on_the_first_live_fetch_and_checked_after(): void
    {
        $this->refreshLive();
        $this->assertSame(5140520, $this->profile->fresh()->onlyfans_id);

        $other = $this->fixture('onlyfans_profile');
        $other['id'] = 42;                              // same username, another account behind it
        $this->refreshLive($other);

        $this->assertSame(5140520, $this->profile->fresh()->onlyfans_id);
        $this->assertSame('invalid', $this->lastOutcome());
    }

    public function test_a_live_answer_with_missing_fields_keeps_what_is_stored(): void
    {
        $this->refreshLive();   // a full answer first
        $full = $this->profile->fresh();

        $partial = $this->fixture('onlyfans_profile');
        unset($partial['name'], $partial['location'], $partial['website'], $partial['avatar'], $partial['postsCount'], $partial['joinDate'], $partial['isVerified']);
        $partial['favoritedCount'] = 700000;
        usleep(5_000);
        $this->refreshLive($partial);

        $profile = $this->profile->fresh();
        $this->assertSame(700000, $profile->likes);                       // what it did send is saved
        $this->assertSame('Madison Ivy', $profile->display_name);          // what it left out is kept
        $this->assertSame($full->location, $profile->location);
        $this->assertSame($full->website, $profile->website);
        $this->assertSame($full->avatar_url, $profile->avatar_url);
        $this->assertSame(186, $profile->posts_count);
        $this->assertTrue($profile->is_verified);
        $this->assertSame('2018-11-11', $profile->joined_at->toDateString());
    }

    public function test_a_live_profile_above_100000_likes_is_refreshed_every_24_hours(): void
    {
        $this->travelTo('2026-12-30 12:00:00');

        $this->refreshLive();

        $this->assertSame('2026-12-31 12:00:00', $this->profile->fresh()->next_refresh_at->toDateTimeString());
    }

    public function test_a_second_live_fetch_is_newer_than_the_first(): void
    {
        $this->refreshLive();
        $first = $this->profile->fresh()->revision;
        usleep(5_000);

        $this->refreshLive();

        $this->assertGreaterThan($first, $this->profile->fresh()->revision);
        $this->assertSame(['saved', 'saved'], RefreshAttempt::orderBy('id')->pluck('outcome')->all());
    }

    public function test_a_live_answer_older_than_the_stored_one_changes_no_field(): void
    {
        $this->profile->update(['revision' => PHP_INT_MAX >> 8, 'display_name' => 'Kept', 'posts_count' => 1]);

        $this->refreshLive();

        $profile = $this->profile->fresh();
        $this->assertSame('Kept', $profile->display_name);
        $this->assertSame(1, $profile->posts_count);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame('stale_ignored', $this->lastOutcome());
    }

    public function test_a_fixture_answer_does_not_wipe_the_stored_profile_fields(): void
    {
        $this->profile->update(['display_name' => 'Kept', 'posts_count' => 186]);

        $this->refreshWith('new_format');

        $profile = $this->profile->fresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame('Kept', $profile->display_name);
        $this->assertSame(186, $profile->posts_count);
    }

    public function test_a_live_400_is_recorded_and_changes_nothing(): void
    {
        config(['services.upstream.driver' => 'live']);
        Http::fake(['onlyfans.com/*' => Http::response(['error' => ['code' => 0, 'message' => 'Something went wrong.']], 400)]);

        RefreshProfile::dispatchSync($this->profile->id, $this->account->id);

        $profile = $this->profile->fresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame('upstream 400', $profile->last_error);
        $this->assertSame('invalid', $this->lastOutcome());
    }
}
