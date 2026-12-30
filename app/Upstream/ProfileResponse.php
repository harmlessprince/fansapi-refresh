<?php

namespace App\Upstream;

// a response that passed every check
final class ProfileResponse
{
    public function __construct(
        public readonly int $likes,
        public readonly int $revision,
        // the rest of the public profile (name, counts, ...); empty for the fixture formats
        public readonly array $details = [],
    ) {}
}
