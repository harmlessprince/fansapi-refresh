<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RepairProfileCommandTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        // a damaged row: wrong likes, a revision higher than anything the upstream will say
        $this->profile = Profile::factory()->create([
            'username' => 'ivy',
            'likes' => 0,
            'revision' => 9_999,
            'display_name' => 'Broken',
        ]);
        $account = Account::factory()->create();
        $account->profiles()->attach($this->profile->id);
    }

    public function test_a_normal_refresh_cannot_fix_a_row_with_a_higher_revision(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new_format'), 200)]);   // likes 121000, revision 11

        $this->artisan('profiles:fetch ivy --account=nobody')->run();

        $this->assertSame(0, $this->profile->fresh()->likes);   // ignored as stale: the problem the repair command solves
    }

    public function test_repair_overwrites_a_row_even_when_its_revision_is_higher(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new_format'), 200)]);

        $this->artisan('profiles:repair ivy')->assertSuccessful();

        $profile = $this->profile->fresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);   // the revision goes down too, so later answers are compared with the repaired one
        $this->assertNull($profile->last_error);
        $this->assertSame('repaired', $profile->attempts()->latest('id')->first()->outcome);
    }

    public function test_repair_still_checks_that_the_answer_is_valid(): void
    {
        Http::fake(['*' => Http::response($this->fixture('missing_likes'), 200)]);

        $this->artisan('profiles:repair ivy')->assertFailed();

        $profile = $this->profile->fresh();
        $this->assertSame(0, $profile->likes);   // nothing was overwritten
        $this->assertSame(9_999, $profile->revision);
    }

    public function test_repair_still_checks_that_the_answer_is_the_right_creator(): void
    {
        config(['services.upstream.driver' => 'live']);
        $body = $this->fixture('onlyfans_profile');   // madison420ivy, and this profile is "ivy"
        Http::fake(['onlyfans.com/*' => Http::response($body, 200)]);

        $this->artisan('profiles:repair ivy')->assertFailed();

        $this->assertSame(0, $this->profile->fresh()->likes);
    }

    public function test_repair_after_a_live_answer_replaces_the_stored_fields(): void
    {
        config(['services.upstream.driver' => 'live']);
        $this->profile->update(['username' => 'madison420ivy']);
        Http::fake(['onlyfans.com/*' => Http::response($this->fixture('onlyfans_profile'), 200)]);

        $this->artisan('profiles:repair madison420ivy')->assertSuccessful();

        $profile = $this->profile->fresh();
        $this->assertSame(618926, $profile->likes);
        $this->assertSame('Madison Ivy', $profile->display_name);
        $this->assertSame(5140520, $profile->onlyfans_id);
    }

    public function test_repair_of_an_unknown_profile_says_so(): void
    {
        $this->artisan('profiles:repair nobody')->expectsOutputToContain('No profile')->assertFailed();
    }
}
