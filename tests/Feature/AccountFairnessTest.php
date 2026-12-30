<?php

namespace Tests\Feature;

use App\Jobs\Middleware\AccountThrottle;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Upstream\AccountPicker;
use App\Upstream\RateLimitState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

// These tests use Redis (the database set in .env.testing).
class AccountFairnessTest extends TestCase
{
    use RefreshDatabase;

    private array $accounts = [];

    protected function tearDown(): void
    {
        foreach ($this->accounts as $account) {
            RateLimitState::clear($account->id);
            Redis::del("account:{$account->id}");
        }

        parent::tearDown();
    }

    private function account(): Account
    {
        return $this->accounts[] = Account::factory()->create();
    }

    private function jobFor(Account $account, ?Profile $profile = null): RefreshProfile
    {
        $profile ??= Profile::factory()->create();

        return (new RefreshProfile($profile->id, $account->id))->withFakeQueueInteractions();
    }

    // runs the job's middleware the way a worker does; returns true if the job itself ran
    private function runThroughMiddleware(RefreshProfile $job, ?AccountThrottle $throttle = null): bool
    {
        $ran = false;

        (new Pipeline(app()))->send($job)
            ->through([$throttle ?? new AccountThrottle($job->accountId)])
            ->then(function () use (&$ran) {
                $ran = true;
            });

        return $ran;
    }

    public function test_a_429_pauses_the_account_for_20_to_40_seconds(): void
    {
        $account = $this->account();

        RateLimitState::markLimited($account->id);

        $this->assertGreaterThanOrEqual(19, RateLimitState::secondsLeft($account->id));
        $this->assertLessThanOrEqual(40, RateLimitState::secondsLeft($account->id));
    }

    public function test_an_account_that_was_never_limited_has_no_wait(): void
    {
        $this->assertSame(0, RateLimitState::secondsLeft($this->account()->id));
    }

    public function test_the_refresh_job_marks_its_account_limited_on_a_429(): void
    {
        $account = $this->account();
        $job = $this->jobFor($account);
        Http::fake(['*' => Http::response('', 429)]);

        app()->call([$job, 'handle']);

        $this->assertGreaterThan(0, RateLimitState::secondsLeft($account->id));
    }

    public function test_a_limited_accounts_job_is_put_back_without_calling_upstream(): void
    {
        $account = $this->account();
        $job = $this->jobFor($account);
        RateLimitState::markLimited($account->id);
        Http::fake();

        $ran = $this->runThroughMiddleware($job);

        $this->assertFalse($ran);
        Http::assertNothingSent();
        $job->assertReleased();
        $this->assertGreaterThanOrEqual(RateLimitState::secondsLeft($account->id) - 1, $job->job->releaseDelay);
        $this->assertSame(0, RefreshAttempt::count());   // it never started an attempt
    }

    public function test_another_account_is_not_held_back_by_a_limited_one(): void
    {
        $limited = $this->account();
        $other = $this->account();
        RateLimitState::markLimited($limited->id);
        $job = $this->jobFor($other);

        $ran = $this->runThroughMiddleware($job);

        $this->assertTrue($ran);
        $job->assertNotReleased();
    }

    public function test_the_job_runs_again_once_the_pause_is_over(): void
    {
        $account = $this->account();
        RateLimitState::markLimited($account->id);
        RateLimitState::clear($account->id);   // the pause has ended

        $this->assertTrue($this->runThroughMiddleware($this->jobFor($account)));
    }

    public function test_an_account_is_capped_at_five_calls_per_window(): void
    {
        $account = $this->account();
        $profile = Profile::factory()->create();
        $jobs = array_map(fn () => $this->jobFor($account, $profile), range(1, 7));

        // the real cap is 5 per second; a 60 second window here keeps the test from depending on how fast Redis answers
        $results = array_map(
            fn ($job) => $this->runThroughMiddleware($job, new AccountThrottle($account->id, 5, 60)),
            $jobs,
        );

        $this->assertSame([true, true, true, true, true, false, false], $results);
        foreach (array_slice($jobs, 5) as $job) {
            $job->assertReleased();
            $this->assertGreaterThanOrEqual(1, $job->job->releaseDelay);
            $this->assertLessThanOrEqual(3, $job->job->releaseDelay);
        }
    }

    public function test_the_default_cap_is_five_calls_per_second(): void
    {
        $throttle = new \ReflectionClass(AccountThrottle::class);
        $constructor = $throttle->getConstructor()->getParameters();

        $this->assertSame(5, $constructor[1]->getDefaultValue());
        $this->assertSame(1, $constructor[2]->getDefaultValue());
    }

    public function test_the_picker_prefers_an_account_that_is_not_limited(): void
    {
        $limited = $this->account();
        $free = $this->account();
        $profile = Profile::factory()->create();
        $profile->accounts()->attach([$limited->id, $free->id]);
        RateLimitState::markLimited($limited->id);

        $picked = (new AccountPicker)->pick($profile->load('accounts'));

        $this->assertSame($free->id, $picked);
    }

    public function test_the_picker_takes_the_account_that_is_free_soonest_when_all_are_limited(): void
    {
        $longer = $this->account();
        $shorter = $this->account();
        $profile = Profile::factory()->create();
        $profile->accounts()->attach([$longer->id, $shorter->id]);
        Redis::set("account:{$longer->id}:limited", 1, 'EX', 40);
        Redis::set("account:{$shorter->id}:limited", 1, 'EX', 15);

        $picked = (new AccountPicker)->pick($profile->load('accounts'));

        $this->assertSame($shorter->id, $picked);
    }

    public function test_the_picker_takes_the_lowest_id_when_nothing_is_limited(): void
    {
        $first = $this->account();
        $second = $this->account();
        $profile = Profile::factory()->create();
        $profile->accounts()->attach([$second->id, $first->id]);

        $this->assertSame($first->id, (new AccountPicker)->pick($profile->load('accounts')));
    }
}
