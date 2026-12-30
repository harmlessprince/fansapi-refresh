<?php

namespace Tests\Feature;

use App\Jobs\LegacyRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// These tests say what the right result is. They fail against the legacy job (see refresh() below).
class ReproductionTest extends TestCase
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

    // The job under test is the fixed one. To watch the bug happen, run the same tests against the broken job:
    //   REPRODUCE_WITH=legacy php artisan test --filter=Reproduction     (8 of the 9 fail)
    private function refresh(): void
    {
        $job = env('REPRODUCE_WITH') === 'legacy' ? LegacyRefreshProfile::class : RefreshProfile::class;

        $job::dispatchSync($this->profile->id, $this->account->id);
    }

    public function test_old_format_still_works(): void
    {
        Http::fake(['*' => Http::response($this->fixture('old_format'), 200)]);

        $this->refresh();

        $this->assertSame(120000, $this->profile->fresh()->likes);
    }

    public function test_reads_likes_from_the_new_format(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new_format'), 200)]);

        $this->refresh();

        $this->assertSame(121000, $this->profile->fresh()->likes);   // legacy gives 0
    }

    public function test_keeps_the_last_valid_likes_when_upstream_returns_500(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->refresh();

        $this->assertSame(120000, $this->profile->fresh()->likes);                     // legacy gives 0
    }

    public function test_a_500_does_not_count_as_a_successful_refresh(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->refresh();

        $this->assertSame('2026-12-29 10:00:00', $this->profile->fresh()->last_success_at->toDateTimeString());   // legacy moves it to now
    }

    public function test_a_500_is_recorded_as_the_last_error(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->refresh();

        $this->assertNotNull($this->profile->fresh()->last_error);                     // legacy leaves it empty
    }

    public function test_keeps_the_last_valid_likes_when_upstream_returns_429(): void
    {
        Http::fake(['*' => Http::response('', 429)]);

        $this->refresh();

        $this->assertSame(120000, $this->profile->fresh()->likes);                     // legacy gives 0
    }

    public function test_a_429_does_not_count_as_a_successful_refresh(): void
    {
        Http::fake(['*' => Http::response('', 429)]);

        $this->refresh();

        $this->assertSame('2026-12-29 10:00:00', $this->profile->fresh()->last_success_at->toDateTimeString());   // legacy moves it to now
    }

    public function test_missing_likes_is_invalid_and_changes_nothing(): void
    {
        Http::fake(['*' => Http::response($this->fixture('missing_likes'), 200)]);

        $this->refresh();

        $this->assertSame(120000, $this->profile->fresh()->likes);                     // legacy gives 0
    }

    public function test_an_older_revision_arriving_last_does_not_overwrite_newer_data(): void
    {
        $this->profile->update(['likes' => 121000, 'revision' => 11]);
        Http::fake(['*' => Http::response($this->fixture('old_format'), 200)]);        // likes 120000, revision 10

        $this->refresh();

        $profile = $this->profile->fresh();
        $this->assertSame(121000, $profile->likes);                                    // legacy goes back to 120000
        $this->assertSame(11, $profile->revision);                                     // legacy goes back to 10
    }
}
