<?php

namespace Tests\Feature;

use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FetchProfileCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_fetches_and_shows_the_stored_profile(): void
    {
        config(['services.upstream.live_headers' => ['sign' => 'a-test-value']]);
        Http::fake(['onlyfans.com/*' => Http::response($this->fixture('onlyfans_profile'), 200)]);

        $this->artisan('profiles:fetch madison420ivy --live')
            ->expectsOutputToContain('Madison Ivy')
            ->expectsOutputToContain('618926')
            ->assertSuccessful();

        $this->assertSame(618926, Profile::where('username', 'madison420ivy')->value('likes'));
    }

    public function test_stale_headers_are_explained_instead_of_looking_like_a_bug(): void
    {
        config(['services.upstream.live_headers' => ['sign' => 'an-old-value']]);
        Http::fake(['onlyfans.com/*' => Http::response(['error' => ['code' => 0]], 400)]);

        $this->artisan('profiles:fetch madison420ivy --live')
            ->expectsOutputToContain('probably gone stale')
            ->assertFailed();
    }

    public function test_missing_headers_are_called_out(): void
    {
        config(['services.upstream.live_headers' => []]);
        Http::fake(['onlyfans.com/*' => Http::response(['error' => ['code' => 0]], 400)]);

        $this->artisan('profiles:fetch madison420ivy --live')
            ->expectsOutputToContain('UPSTREAM_LIVE_HEADERS is empty')
            ->assertFailed();
    }
}
