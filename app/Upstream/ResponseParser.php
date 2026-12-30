<?php

namespace App\Upstream;

use App\Upstream\Exceptions\InvalidResponse;

// the only class that reads the raw JSON: it returns a valid result or throws InvalidResponse
final class ResponseParser
{
    // $body is what $response->json() gives: null when the body is empty or not JSON
    public function parse(mixed $body): ProfileResponse
    {
        if (! is_array($body)) {
            throw new InvalidResponse('body not JSON');
        }

        // likes can sit at the top level (old format) or inside profile (new format)
        $top = array_key_exists('likes', $body) ? $body['likes'] : null;
        $nested = is_array($body['profile'] ?? null) && array_key_exists('likes', $body['profile'])
            ? $body['profile']['likes'] : null;

        if ($top === null && $nested === null) {
            throw new InvalidResponse('likes missing');
        }
        if ($top !== null && $nested !== null && $top !== $nested) {
            throw new InvalidResponse('conflicting likes');
        }

        $likes = $nested ?? $top;
        // is_int on purpose: "120000" as text is rejected, and so are 12.5 and true
        if (! is_int($likes) || $likes < 0) {
            throw new InvalidResponse('likes not a non-negative integer');
        }

        $revision = $body['revision'] ?? null;
        if (! is_int($revision)) {
            throw new InvalidResponse('revision missing');
        }

        return new ProfileResponse($likes, $revision);
    }
}
