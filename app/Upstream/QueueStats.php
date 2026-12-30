<?php

namespace App\Upstream;

use Illuminate\Support\Facades\Redis;

// What is in the refresh queue right now, read straight from Redis.
class QueueStats
{
    public function __construct(private string $queue = 'refresh') {}

    // jobs waiting, delayed or being worked on
    public function size(): int
    {
        return (int) Redis::llen("queues:{$this->queue}")
            + (int) Redis::zcard("queues:{$this->queue}:delayed")
            + (int) Redis::zcard("queues:{$this->queue}:reserved");
    }

    // Age in seconds of the oldest job that could run now, and of the oldest including delayed ones.
    // Age is counted from the first push: a job that was put back after a 429 keeps its original time.
    public function oldestJobAges(): array
    {
        $now = microtime(true);
        $age = fn (array $payloads) => collect($payloads)
            ->map(fn ($raw) => $now - (float) (json_decode($raw, true)['pushedAt'] ?? $now))
            ->max() ?? 0.0;

        $ready = $age(Redis::lrange("queues:{$this->queue}", 0, -1));
        $delayed = $age(Redis::zrange("queues:{$this->queue}:delayed", 0, -1));

        return [$ready, max($ready, $delayed)];
    }
}
