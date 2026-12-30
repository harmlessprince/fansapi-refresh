<?php

namespace Tests\Feature;

use App\Upstream\QueueStats;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

// Uses a queue name of its own in the test Redis database, and removes it afterwards.
class QueueStatsTest extends TestCase
{
    private const QUEUE = 'stats-test';

    protected function tearDown(): void
    {
        Redis::del('queues:'.self::QUEUE, 'queues:'.self::QUEUE.':delayed', 'queues:'.self::QUEUE.':reserved');

        parent::tearDown();
    }

    private function payload(float $secondsAgo): string
    {
        return json_encode(['uuid' => 'x', 'pushedAt' => microtime(true) - $secondsAgo]);
    }

    public function test_an_empty_queue_has_no_size_and_no_age(): void
    {
        $stats = new QueueStats(self::QUEUE);

        $this->assertSame(0, $stats->size());
        $this->assertSame([0.0, 0.0], $stats->oldestJobAges());
    }

    public function test_it_counts_ready_delayed_and_reserved_jobs(): void
    {
        Redis::rpush('queues:'.self::QUEUE, $this->payload(5), $this->payload(1));
        Redis::zadd('queues:'.self::QUEUE.':delayed', time() + 60, $this->payload(30));
        Redis::zadd('queues:'.self::QUEUE.':reserved', time() + 60, $this->payload(2));

        $this->assertSame(4, (new QueueStats(self::QUEUE))->size());
    }

    public function test_it_reports_the_age_of_the_oldest_ready_job_and_of_the_oldest_including_delayed(): void
    {
        Redis::rpush('queues:'.self::QUEUE, $this->payload(5), $this->payload(1));
        Redis::zadd('queues:'.self::QUEUE.':delayed', time() + 60, $this->payload(30));

        [$ready, $any] = (new QueueStats(self::QUEUE))->oldestJobAges();

        $this->assertEqualsWithDelta(5, $ready, 1.5);
        $this->assertEqualsWithDelta(30, $any, 1.5);
    }
}
