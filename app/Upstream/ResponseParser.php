<?php

namespace App\Upstream;

use App\Upstream\Exceptions\InvalidResponse;
use Illuminate\Support\Carbon;
use Throwable;

// the only class that reads the raw JSON: it returns a valid result or throws InvalidResponse
final class ResponseParser
{
    // $body is what $response->json() gives: null when the body is empty or not JSON.
    // $clockRevision is only for onlyfans.com's own format, which has no revision (see parseOnlyFans).
    public function parse(mixed $body, ?int $clockRevision = null): ProfileResponse
    {
        if (! is_array($body)) {
            throw new InvalidResponse('body not JSON');
        }

        if (array_key_exists('favoritedCount', $body)) {
            return $this->parseOnlyFans($body, $clockRevision);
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

    // The real onlyfans.com profile: likes is favoritedCount (618.9K on the page) and there is no
    // revision, so the time the request started stands in for it: a later request always gets a
    // higher number, which is enough to ignore an older response that arrives late.
    private function parseOnlyFans(array $body, ?int $clockRevision): ProfileResponse
    {
        $likes = $body['favoritedCount'];
        if (! is_int($likes) || $likes < 0) {
            throw new InvalidResponse('likes not a non-negative integer');
        }
        if ($clockRevision === null) {
            throw new InvalidResponse('revision missing');
        }

        return new ProfileResponse($likes, $clockRevision, [
            'onlyfans_id' => $body['id'] ?? null,
            'display_name' => $body['name'] ?? null,
            'is_verified' => $body['isVerified'] ?? null,
            'joined_at' => $this->date($body['joinDate'] ?? null),
            'location' => $body['location'] ?? null,
            'website' => $body['website'] ?? null,
            'avatar_url' => $body['avatar'] ?? null,
            'header_url' => $body['header'] ?? null,
            'posts_count' => $body['postsCount'] ?? null,
            'photos_count' => $body['photosCount'] ?? null,
            'videos_count' => $body['videosCount'] ?? null,
            'media_count' => $body['mediasCount'] ?? null,
        ]);
    }

    private function date(mixed $value): ?Carbon
    {
        try {
            return is_string($value) ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
