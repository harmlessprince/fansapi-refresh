<?php

namespace App\Upstream;

use Illuminate\Support\Facades\Redis;

// Remembers that an account is rate limited, so its jobs can step aside without calling upstream.
final class RateLimitState
{
    // pause the whole account for a random 20 to 40 seconds (random so retries do not arrive together)
    // returns how many seconds the account is paused for
    public static function markLimited(int $accountId): int
    {
        $seconds = random_int(20, 40);

        Redis::set("account:{$accountId}:limited", 1, 'EX', $seconds);

        return $seconds;
    }

    // 0 when the account is not limited
    public static function secondsLeft(int $accountId): int
    {
        return max(0, (int) Redis::ttl("account:{$accountId}:limited"));
    }

    public static function clear(int $accountId): void
    {
        Redis::del("account:{$accountId}:limited");
    }
}
