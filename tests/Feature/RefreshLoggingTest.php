<?php

namespace Tests\Feature;

use App\Jobs\Middleware\AccountThrottle;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Upstream\RateLimitState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Http;
use Monolog\Formatter\JsonFormatter;
use Tests\TestCase;

class RefreshLoggingTest extends TestCase
{
    use RefreshDatabase;

    private string $logFile;

    private Account $account;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        // point the refresh channel at a file of our own, in the same JSON format as the real one
        $this->logFile = storage_path('framework/testing/refresh-test.log');
        @unlink($this->logFile);
        config(['logging.channels.refresh' => [
            'driver' => 'single',
            'path' => $this->logFile,
            'level' => 'debug',
            'formatter' => JsonFormatter::class,
        ]]);

        $this->account = Account::factory()->create();
        $this->profile = Profile::factory()->create(['likes' => 120000, 'revision' => 10]);
    }

    protected function tearDown(): void
    {
        RateLimitState::clear($this->account->id);
        @unlink($this->logFile);

        parent::tearDown();
    }

    // every line of the log file, decoded
    private function lines(): array
    {
        if (! is_file($this->logFile)) {
            return [];
        }

        return array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_filter(explode("\n", file_get_contents($this->logFile))));
    }

    private function attemptLines(): array
    {
        return array_values(array_filter($this->lines(), fn ($line) => $line['message'] === 'refresh.attempt'));
    }

    private function job(): RefreshProfile
    {
        return (new RefreshProfile($this->profile->id, $this->account->id))->withFakeQueueInteractions();
    }

    public function test_an_attempt_writes_one_line_that_follows_account_profile_job_and_attempt(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new_format'), 200)]);

        app()->call([$this->job(), 'handle']);

        $lines = $this->attemptLines();
        $this->assertCount(1, $lines);
        $context = $lines[0]['context'];
        $this->assertSame($this->account->id, $context['account_id']);
        $this->assertSame($this->profile->id, $context['profile_id']);
        $this->assertSame($this->profile->username, $context['username']);
        $this->assertNotEmpty($context['job_uuid']);
        $this->assertSame(1, $context['attempt']);
        $this->assertSame('saved', $context['outcome']);
        $this->assertSame(200, $context['http_status']);
        $this->assertSame(11, $context['revision_seen']);
        $this->assertIsInt($context['duration_ms']);
    }

    public function test_one_profile_can_be_followed_from_rate_limited_to_saved_in_the_log_alone(): void
    {
        Http::fake(['*' => Http::sequence()->push('', 429)->push('', 500)->push($this->fixture('new_format'), 200)]);
        $job = $this->job();

        foreach ([1, 2, 3] as $attempt) {
            $job->job->attempts = $attempt;
            app()->call([$job, 'handle']);
        }

        $mine = array_values(array_filter($this->attemptLines(), fn ($line) => $line['context']['profile_id'] === $this->profile->id));
        $this->assertSame(['rate_limited', 'server_error', 'saved'], array_column(array_column($mine, 'context'), 'outcome'));
        $this->assertSame([1, 2, 3], array_column(array_column($mine, 'context'), 'attempt'));
        $this->assertCount(1, array_unique(array_column(array_column($mine, 'context'), 'job_uuid')));   // the same job throughout
    }

    public function test_a_429_logs_that_the_account_was_paused(): void
    {
        Http::fake(['*' => Http::response('', 429)]);

        app()->call([$this->job(), 'handle']);

        $paused = array_values(array_filter($this->lines(), fn ($line) => $line['message'] === 'refresh.account_paused'));
        $this->assertCount(1, $paused);
        $this->assertSame($this->account->id, $paused[0]['context']['account_id']);
        $this->assertGreaterThanOrEqual(20, $paused[0]['context']['paused_for_s']);
        $this->assertLessThanOrEqual(40, $paused[0]['context']['paused_for_s']);
    }

    public function test_a_job_that_steps_aside_for_a_paused_account_is_logged_without_an_attempt(): void
    {
        RateLimitState::markLimited($this->account->id);
        $job = $this->job();

        (new Pipeline(app()))->send($job)->through([new AccountThrottle($this->account->id)])->then(fn () => null);

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame('refresh.stepped_aside', $lines[0]['message']);
        $this->assertSame($this->profile->id, $lines[0]['context']['profile_id']);
        $this->assertSame([], $this->attemptLines());
    }

    public function test_the_log_never_holds_headers_cookies_or_the_upstream_body(): void
    {
        config([
            'services.upstream.driver' => 'live',
            'services.upstream.live_headers' => ['sign' => 'SECRET-SIGN-VALUE', 'cookie' => 'sess=SECRET-COOKIE-VALUE'],
        ]);
        Http::fake(['onlyfans.com/*' => Http::response($this->fixture('onlyfans_profile'), 200)]);

        app()->call([$this->job(), 'handle']);

        $log = file_get_contents($this->logFile);
        $this->assertStringNotContainsString('SECRET-SIGN-VALUE', $log);
        $this->assertStringNotContainsString('SECRET-COOKIE-VALUE', $log);
        $this->assertStringNotContainsString('Madison Ivy', $log);      // a field of the upstream body
        $this->assertStringNotContainsString('avatar', $log);
    }

    public function test_a_failure_is_logged_with_its_reason(): void
    {
        Http::fake(['*' => Http::response($this->fixture('missing_likes'), 200)]);

        app()->call([$this->job(), 'handle']);

        $context = $this->attemptLines()[0]['context'];
        $this->assertSame('invalid', $context['outcome']);
        $this->assertSame('likes missing', $context['error']);
    }
}
