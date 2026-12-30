<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Monolog\Handler\NullHandler;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // tests must not write to the real refresh log; the logging tests point it at a file of their own
        config(['logging.channels.refresh' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);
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
