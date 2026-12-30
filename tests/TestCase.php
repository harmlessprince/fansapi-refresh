<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Monolog\Handler\NullHandler;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // tests must not write to the real refresh log; the logging tests point it at a file of their own
        config(['logging.channels.refresh' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);

        // Every test gets its own Redis key prefix. The test database is rebuilt for each run, so account ids start
        // again at 1, and a pause that one run left in Redis would otherwise be seen by the next run's account 1.
        config(['database.redis.options.prefix' => 'test:'.Str::random(10).':']);
        Redis::purge();
    }

    // reads one of the upstream answers in tests/Fixtures/upstream
    protected function fixture(string $name): array
    {
        return json_decode(
            file_get_contents(base_path("tests/Fixtures/upstream/{$name}.json")),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
