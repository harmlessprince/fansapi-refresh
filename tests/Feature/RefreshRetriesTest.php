<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Upstream\Exceptions\ProfileNotFound;
use App\Upstream\Exceptions\UpstreamUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RefreshRetriesTest extends TestCase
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

    // a job wired to a fake queue job, so we can see whether it was released or failed
    private function makeJob(int $attempts = 1): RefreshProfile
    {
        $job = (new RefreshProfile($this->profile->id, $this->account->id))->withFakeQueueInteractions();
        $job->job->attempts = $attempts;

        return $job;
    }

    private function runJob(RefreshProfile $job): void
    {
        app()->call([$job, 'handle']);
    }

    private function outcomes(): array
    {
        return RefreshAttempt::orderBy('id')->pluck('outcome')->all();
    }

    public function test_a_429_is_released_with_a_random_delay_and_changes_no_data(): void
    {
        Http::fake(['*' => Http::response('', 429)]);
        $job = $this->makeJob();

        $this->runJob($job);

        $job->assertReleased();
        $this->assertGreaterThanOrEqual(2, $job->job->releaseDelay);   // attempt 1: between 2 and 5 seconds
        $this->assertLessThanOrEqual(5, $job->job->releaseDelay);
        $profile = $this->profile->fresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame('rate limited', $profile->last_error);
        $this->assertSame('2026-12-29 10:00:00', $profile->last_success_at->toDateTimeString());
        $this->assertSame(['rate_limited'], $this->outcomes());
    }

    public function test_the_429_delay_grows_with_each_attempt_up_to_a_cap(): void
    {
        Http::fake(['*' => Http::response('', 429)]);

        // attempt => the delay is random between half of this and all of it
        foreach ([1 => 5, 2 => 10, 4 => 40, 7 => 300, 30 => 300] as $attempts => $base) {
            $job = $this->makeJob($attempts);
            $this->runJob($job);

            $this->assertGreaterThanOrEqual((int) ($base / 2), $job->job->releaseDelay, "attempt {$attempts}");
            $this->assertLessThanOrEqual($base, $job->job->releaseDelay, "attempt {$attempts}");
        }
    }

    public function test_rate_limit_retries_are_limited_by_time_not_by_count(): void
    {
        $until = $this->makeJob()->retryUntil();

        $this->assertTrue($until->isAfter(now()->addMinutes(14)));
        $this->assertTrue($until->isBefore(now()->addMinutes(16)));
    }

    public function test_a_500_is_released_for_another_try(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $job = $this->makeJob();

        $this->runJob($job);

        $job->assertReleased();
        $job->assertNotFailed();
        $this->assertSame(['server_error'], $this->outcomes());
        $this->assertSame('upstream 500', $this->profile->fresh()->last_error);
    }

    public function test_a_timeout_is_released_for_another_try(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));
        $job = $this->makeJob();

        $this->runJob($job);

        $job->assertReleased();
        $this->assertSame(['timeout'], $this->outcomes());
        $this->assertSame('timeout', $this->profile->fresh()->last_error);
        $this->assertSame(120000, $this->profile->fresh()->likes);
    }

    public function test_after_three_server_errors_the_job_gives_up_and_the_profile_rests(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $job = $this->makeJob();

        foreach ([1, 2] as $attempt) {
            $job->job->attempts = $attempt;
            $this->runJob($job);
        }
        $job->assertReleased();
        $job->assertNotFailed();

        $job->job->attempts = 3;
        $this->runJob($job);

        $job->assertFailedWith(UpstreamUnavailable::class);
        $this->assertSame(['server_error', 'server_error', 'server_error'], $this->outcomes());
        $this->assertSame(1, RefreshAttempt::distinct()->count('job_uuid'));   // the same job all three times
        $this->assertTrue($this->profile->fresh()->next_refresh_at->isFuture());   // not picked again next minute
        $this->assertSame(120000, $this->profile->fresh()->likes);
    }

    public function test_server_errors_and_timeouts_share_the_same_limit_of_three(): void
    {
        $job = $this->makeJob();

        Http::fake(['*' => Http::response('', 500)]);
        $this->runJob($job);
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $this->runJob($job);
        $this->runJob($job);

        $job->assertFailedWith(UpstreamUnavailable::class);
        $this->assertSame(['server_error', 'timeout', 'timeout'], $this->outcomes());
    }

    #[DataProvider('permanentStatuses')]
    public function test_not_found_fails_at_once_without_a_retry(int $status): void
    {
        Http::fake(['*' => Http::response(['error' => 'not found'], $status)]);
        $job = $this->makeJob();

        $this->runJob($job);

        $job->assertFailedWith(ProfileNotFound::class);
        $job->assertNotReleased();
        $this->assertSame(['not_found'], $this->outcomes());
        $profile = $this->profile->fresh();
        $this->assertSame('not found', $profile->last_error);
        $this->assertSame(120000, $profile->likes);
        $this->assertTrue($profile->next_refresh_at->isFuture());
    }

    public static function permanentStatuses(): array
    {
        return ['404' => [404], '410' => [410]];
    }

    public function test_an_invalid_answer_is_not_retried(): void
    {
        Http::fake(['*' => Http::response($this->fixture('missing_likes'), 200)]);
        $job = $this->makeJob();

        $this->runJob($job);

        $job->assertNotReleased();
        $job->assertNotFailed();
        $this->assertSame(['invalid'], $this->outcomes());
        $this->assertTrue($this->profile->fresh()->next_refresh_at->isFuture());
    }

    public function test_the_job_recovers_after_a_429_and_a_500(): void
    {
        Http::fake([
            '*' => Http::sequence()
                ->push('', 429)
                ->push('', 500)
                ->push($this->fixture('new_format'), 200),
        ]);
        $job = $this->makeJob();

        foreach ([1, 2, 3] as $attempt) {
            $job->job->attempts = $attempt;
            $this->runJob($job);
        }

        $this->assertSame(['rate_limited', 'server_error', 'saved'], $this->outcomes());
        $this->assertSame([1, 2, 3], RefreshAttempt::orderBy('id')->pluck('attempt')->all());
        $profile = $this->profile->fresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertNull($profile->last_error);
    }

    public function test_a_second_worker_cannot_run_the_same_profile_at_the_same_time(): void
    {
        $second = $this->makeJob();
        $secondRan = false;

        Http::fake(function () use ($second, &$secondRan) {
            // the first worker is waiting for upstream; a second worker picks up the same profile
            $this->throughMiddleware($second, function () use (&$secondRan) {
                $secondRan = true;
            });

            return Http::response($this->fixture('new_format'), 200);
        });

        $this->throughMiddleware($this->makeJob(), fn ($job) => $this->runJob($job));

        $this->assertFalse($secondRan);
        $second->assertReleased(10);                    // it comes back 10 seconds later
        $this->assertSame(1, RefreshAttempt::count());  // only the first worker made an attempt
        $this->assertSame(121000, $this->profile->fresh()->likes);
    }

    public function test_the_lock_is_free_again_once_the_first_worker_is_done(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new_format'), 200)]);

        $this->throughMiddleware($this->makeJob(), fn ($job) => $this->runJob($job));
        $again = $this->makeJob();
        $ran = false;
        $this->throughMiddleware($again, function () use (&$ran) {
            $ran = true;
        });

        $this->assertTrue($ran);
        $again->assertNotReleased();
    }

    public function test_the_timeouts_fit_together(): void
    {
        $jobTimeout = (new RefreshProfile(1, 1))->timeout;
        $workerTimeout = config('horizon.defaults.supervisor-1.timeout');
        $retryAfter = config('queue.connections.redis.retry_after');

        $this->assertSame([30, 60, 90], [$jobTimeout, $workerTimeout, $retryAfter]);
        $this->assertLessThan($workerTimeout, $jobTimeout);
        $this->assertLessThan($retryAfter, $workerTimeout);
    }

    // runs the job's middleware the way a worker does
    private function throughMiddleware(RefreshProfile $job, callable $then): void
    {
        (new Pipeline(app()))->send($job)->through($job->middleware())->then($then);
    }
}
