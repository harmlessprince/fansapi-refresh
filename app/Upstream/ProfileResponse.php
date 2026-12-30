<?php

namespace App\Upstream;

// a response that passed every check
final class ProfileResponse
{
    public function __construct(
        public readonly int $likes,
        public readonly int $revision,
    ) {}
}
