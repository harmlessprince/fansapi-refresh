<?php

namespace App\Upstream;

use App\Upstream\Exceptions\InvalidResponse;
use Illuminate\Support\Carbon;
use Throwable;

// the only class that reads the raw JSON: it returns a valid result or throws InvalidResponse
final class ResponseParser
{
    // column on profiles => key in onlyfans.com's answer (joinDate is handled apart, it needs reading as a date)
    private const DETAIL_FIELDS = [
        'onlyfans_id' => 'id',
        'display_name' => 'name',
        'is_verified' => 'isVerified',
        'joined_at' => 'joinDate',
        'location' => 'location',
        'website' => 'website',
        'avatar_url' => 'avatar',
        'header_url' => 'header',
        'posts_count' => 'postsCount',
        'photos_count' => 'photosCount',
        'videos_count' => 'videosCount',
        'media_count' => 'mediasCount',
    ];

    // $body is what $response->json() gives: null when the body is empty or not JSON.
    // $clockRevision is only for onlyfans.com's own format, which has no revision (see parseOnlyFans).
    // $expectedUsername and $expectedId are who we asked for: that format says who it is about, so the
    // answer is checked against them (the fixture formats carry no name, so there is nothing to check).
    public function parse(mixed $body, ?int $clockRevision = null, ?string $expectedUsername = null, ?int $expectedId = null): ProfileResponse
    {
        if (! is_array($body)) {
            throw new InvalidResponse('body not JSON');
        }

        if (array_key_exists('favoritedCount', $body)) {
            return $this->parseOnlyFans($body, $clockRevision, $expectedUsername, $expectedId);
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
    private function parseOnlyFans(array $body, ?int $clockRevision, ?string $expectedUsername, ?int $expectedId): ProfileResponse
    {
        $this->checkItIsTheRightCreator($body, $expectedUsername, $expectedId);

        $likes = $body['favoritedCount'];
        if (! is_int($likes) || $likes < 0) {
            throw new InvalidResponse('likes not a non-negative integer');
        }
        if ($clockRevision === null) {
            throw new InvalidResponse('revision missing');
        }

        return new ProfileResponse($likes, $clockRevision, $this->details($body));
    }

    // A redirect, a mixed-up response or a reused name must not be saved onto our row. The username has to
    // be there and match (case does not matter); once we have stored the id, it has to match too.
    private function checkItIsTheRightCreator(array $body, ?string $expectedUsername, ?int $expectedId): void
    {
        if ($expectedUsername !== null
            && (! is_string($body['username'] ?? null) || strcasecmp($body['username'], $expectedUsername) !== 0)) {
            throw new InvalidResponse('wrong profile');
        }

        if ($expectedId !== null && ($body['id'] ?? null) !== $expectedId) {
            throw new InvalidResponse('wrong profile');
        }
    }

    // Only fields the answer has. A field that is missing is left out, so saving never replaces a stored
    // value with nothing; a field sent as null is a real answer (an empty website) and is kept as null.
    private function details(array $body): array
    {
        $details = [];

        foreach (self::DETAIL_FIELDS as $column => $key) {
            if (array_key_exists($key, $body)) {
                $details[$column] = $body[$key];
            }
        }

        // joinDate is a text; if it can't be read, leave the stored date alone
        unset($details['joined_at']);
        $joined = $this->date($body['joinDate'] ?? null);
        if ($joined !== null) {
            $details['joined_at'] = $joined;
        }

        return $details;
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
