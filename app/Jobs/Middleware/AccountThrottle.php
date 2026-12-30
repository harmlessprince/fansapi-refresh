<?php

namespace App\Jobs\Middleware;

use App\Upstream\RateLimitState;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

// Keeps one account from using all the workers.
class AccountThrottle
{
    // the defaults are the real rule: 5 upstream calls per second for one account
    public function __construct(private int $accountId, private int $allow = 5, private int $everySeconds = 1) {}

    public function handle(object $job, Closure $next): void
    {
        // 1. The account got a 429 recently: put the job back without calling upstream, so the worker
        //    is free for another account.
        if ($wait = RateLimitState::secondsLeft($this->accountId)) {
            $delay = $wait + random_int(0, 5);
            Log::channel('refresh')->info('refresh.stepped_aside', [
                'account_id' => $this->accountId,
                'profile_id' => $job->profileId ?? null,
                'job_uuid' => $job->job?->uuid(),
                'account_paused_for_s' => $wait,
                'released_for_s' => $delay,
            ]);
            $job->release($delay);
            return;
        }

        // 2. Steady cap on upstream calls for this account. block(0) matters: by default
        //    Laravel waits up to 3 seconds for a free slot, which would hold the worker we want to free.
        Redis::throttle("account:{$this->accountId}")
            ->allow($this->allow)->every($this->everySeconds)->block(0)
            ->then(fn () => $next($job), fn () => $job->release(random_int(1, 3)));
    }
}
