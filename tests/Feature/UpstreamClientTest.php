<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use App\Upstream\UpstreamClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UpstreamClientTest extends TestCase
{
    private function fetch(): \Illuminate\Http\Client\Response
    {
        $profile = Profile::factory()->make(['username' => 'madison420ivy']);
        $account = Account::factory()->make(['name' => 'account-a']);

        return app(UpstreamClient::class)->fetch($profile, $account);
    }

    public static function fixtureFiles(): array
    {
        return [
            'old format' => ['old_format'],
            'new format' => ['new_format'],
            'zero likes' => ['zero_likes'],
            'missing likes' => ['missing_likes'],
            'negative likes' => ['negative_likes'],
            'text likes' => ['text_likes'],
            'missing revision' => ['missing_revision'],
            'older revision' => ['older_revision'],
        ];
    }

    #[DataProvider('fixtureFiles')]
    public function test_each_fixture_file_comes_back_with_status_200_and_its_body(string $name): void
    {
        Http::fake(['upstream.test/*' => Http::response($this->fixture($name), 200)]);

        $response = $this->fetch();

        $this->assertSame(200, $response->status());
        $this->assertSame($this->fixture($name), $response->json());
    }

    public function test_429_comes_back_empty_without_retry_after(): void
    {
        Http::fake(['upstream.test/*' => Http::response('', 429)]);

        $response = $this->fetch();

        $this->assertSame(429, $response->status());
        $this->assertSame('', $response->body());
        $this->assertFalse($response->hasHeader('Retry-After'));
    }

    public function test_500_comes_back_empty(): void
    {
        Http::fake(['upstream.test/*' => Http::response('', 500)]);

        $response = $this->fetch();

        $this->assertSame(500, $response->status());
        $this->assertSame('', $response->body());
    }

    public function test_404_comes_back_with_a_not_found_body(): void
    {
        Http::fake(['upstream.test/*' => Http::response(['error' => 'not found'], 404)]);

        $response = $this->fetch();

        $this->assertSame(404, $response->status());
        $this->assertSame(['error' => 'not found'], $response->json());
    }

    public function test_client_asks_the_right_url_for_the_right_account(): void
    {
        Http::fake(['upstream.test/*' => Http::response($this->fixture('new_format'), 200)]);

        $this->fetch();

        Http::assertSent(fn (Request $request) => $request->url() === 'http://upstream.test/profiles/madison420ivy'
            && $request->header('X-Account') === ['account-a']);
    }

    public function test_fake_upstream_returns_the_new_format_by_default(): void
    {
        $response = $this->withHeader('X-Account', 'account-a')->get('/fake-upstream/profiles/madison420ivy');

        $response->assertOk();
        $this->assertSame($this->fixture('new_format'), $response->json());
    }

    public function test_fake_upstream_can_be_switched_to_another_fixture(): void
    {
        Cache::put('fake-upstream:fixture', 'old_format');

        $response = $this->withHeader('X-Account', 'account-a')->get('/fake-upstream/profiles/madison420ivy');

        $this->assertSame($this->fixture('old_format'), $response->json());
    }

    public function test_fake_upstream_returns_429_only_for_the_limited_account(): void
    {
        Cache::put('fake-upstream:limited-until:account-a', now()->addSeconds(30)->timestamp);

        $limited = $this->withHeader('X-Account', 'account-a')->get('/fake-upstream/profiles/a-001');
        $other = $this->withHeader('X-Account', 'account-b')->get('/fake-upstream/profiles/b-001');

        $limited->assertStatus(429);
        $this->assertFalse($limited->headers->has('Retry-After'));
        $other->assertOk();
    }

    public function test_the_live_driver_calls_onlyfans_with_the_configured_headers_only(): void
    {
        config([
            'services.upstream.driver' => 'live',
            'services.upstream.live_headers' => ['sign' => 'a-test-value', 'x-bc' => 'another-test-value'],
        ]);
        Http::fake(['onlyfans.com/*' => Http::response($this->fixture('onlyfans_profile'), 200)]);

        $response = $this->fetch();

        $this->assertSame(618926, $response->json('favoritedCount'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://onlyfans.com/api2/v2/users/madison420ivy'
            && $request->header('sign') === ['a-test-value']
            && $request->header('x-bc') === ['another-test-value']
            && ! $request->hasHeader('X-Account'));   // our own account name is not sent to a third party
    }
}
