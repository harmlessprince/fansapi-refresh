<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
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
