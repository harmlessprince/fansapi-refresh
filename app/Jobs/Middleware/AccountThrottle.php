<?php

namespace App\Jobs\Middleware;

use App\Upstream\RateLimitState;
use Closure;
use Illuminate\Support\Facades\Redis;

// Keeps one account from using all the workers.
class AccountThrottle
{
    public function __construct(private int $accountId) {}

    public function handle(object $job, Closure $next): void
    {
        // 1. The account got a 429 recently: put the job back without calling upstream, so the worker
        //    is free for another account.
        if ($wait = RateLimitState::secondsLeft($this->accountId)) {
            $job->release($wait + random_int(0, 5));
            return;
        }

        // 2. Steady cap: at most 5 upstream calls per second for this account. block(0) matters: by default
        //    Laravel waits up to 3 seconds for a free slot, which would hold the worker we want to free.
        Redis::throttle("account:{$this->accountId}")
            ->allow(5)->every(1)->block(0)
            ->then(fn () => $next($job), fn () => $job->release(random_int(1, 3)));
    }
}
