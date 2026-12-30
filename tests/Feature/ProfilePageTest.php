<?php

namespace Tests\Feature;

use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfilePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_home_page_goes_to_the_profile_list(): void
    {
        $this->get('/')->assertRedirect('/profiles');
    }

    public function test_the_list_shows_what_is_stored(): void
    {
        Profile::factory()->create(['username' => 'madison420ivy', 'display_name' => 'Madison Ivy', 'likes' => 618999, 'revision' => 7]);
        Profile::factory()->create(['username' => 'never-fetched', 'likes' => null, 'revision' => null, 'last_error' => 'upstream 400']);

        $this->get('/profiles')
            ->assertOk()
            ->assertSee('madison420ivy')
            ->assertSee('Madison Ivy')
            ->assertSee('618,999')
            ->assertSee('never-fetched')
            ->assertSee('upstream 400');
    }

    public function test_an_empty_list_says_what_to_do(): void
    {
        $this->get('/profiles')->assertOk()->assertSee('Nothing stored yet');
    }

    public function test_the_list_escapes_what_it_shows(): void
    {
        Profile::factory()->create(['username' => 'x', 'last_error' => '<script>alert(1)</script>']);

        $this->get('/profiles')->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_one_profile_comes_back_as_json_with_its_fields_and_its_history(): void
    {
        Profile::factory()->create([
            'username' => 'madison420ivy',
            'display_name' => 'Madison Ivy',
            'onlyfans_id' => 5140520,
            'is_verified' => true,
            'joined_at' => '2018-11-11 00:00:00',
            'likes' => 618999,
            'revision' => 1798633860045,
            'posts_count' => 186,
            'last_success_at' => '2026-12-30 12:31:00',
            'last_error' => null,
        ]);

        $this->getJson('/profiles/madison420ivy')
            ->assertOk()
            ->assertJsonPath('username', 'madison420ivy')
            ->assertJsonPath('name', 'Madison Ivy')
            ->assertJsonPath('onlyfans_id', 5140520)
            ->assertJsonPath('verified', true)
            ->assertJsonPath('joined', '2018-11-11')
            ->assertJsonPath('likes', 618999)
            ->assertJsonPath('revision', 1798633860045)
            ->assertJsonPath('posts', 186)
            ->assertJsonPath('last_error', null)
            ->assertJsonStructure(['last_attempt_at', 'last_success_at', 'next_refresh_at']);
    }

    public function test_an_unknown_profile_is_a_404(): void
    {
        $this->getJson('/profiles/nobody')->assertNotFound();
    }

    public function test_the_list_can_be_searched_by_username_or_name(): void
    {
        Profile::factory()->create(['username' => 'madison420ivy', 'display_name' => 'Madison Ivy']);
        Profile::factory()->create(['username' => 'someone-else', 'display_name' => 'Casey Jones']);

        $this->get('/profiles?q=madison')->assertOk()->assertSee('madison420ivy')->assertDontSee('someone-else');
        $this->get('/profiles?q=Casey')->assertOk()->assertSee('someone-else')->assertDontSee('madison420ivy');
    }

    public function test_a_search_with_no_match_says_so(): void
    {
        Profile::factory()->create(['username' => 'madison420ivy']);

        $this->get('/profiles?q=zzzz')->assertOk()->assertSee('No profile matches that search');
    }

    public function test_an_empty_search_shows_everything(): void
    {
        Profile::factory()->create(['username' => 'madison420ivy']);

        $this->get('/profiles?q=')->assertOk()->assertSee('madison420ivy');
    }

    public function test_what_was_searched_for_is_escaped(): void
    {
        $this->get('/profiles?q=<script>alert(1)</script>')->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    }
}
