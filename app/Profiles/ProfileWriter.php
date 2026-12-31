<?php

namespace App\Profiles;

use App\Models\Profile;
use App\Upstream\ProfileResponse;

// the only place that changes likes, revision and the success time
final class ProfileWriter
{
    // true if the answer was saved, false if it was stale or a repeat
    public function saveValid(Profile $profile, ProfileResponse $response): bool
    {
        $now = now();

        // one conditional UPDATE: it only matches when the incoming revision is newer
        $updated = Profile::query()
            ->whereKey($profile->id)
            ->where(fn ($q) => $q->whereNull('revision')->orWhere('revision', '<', $response->revision))
            ->update([
                'likes' => $response->likes,
                'revision' => $response->revision,
                'last_success_at' => $now,
                'last_attempt_at' => $now,
                'last_error' => null,
                'next_refresh_at' => $this->nextRefreshAt($response->likes),
                ...$response->details,   // name, counts, ...: written in the same statement, so a stale answer changes none of it
            ]);

        if ($updated === 0) {
            // stale or repeated answer: keep the stored data, but note that we tried, and move the
            // next refresh forward so an unchanged profile is not picked up again every minute
            $storedLikes = Profile::whereKey($profile->id)->value('likes') ?? 0;

            Profile::whereKey($profile->id)->update([
                'last_attempt_at' => $now,
                'next_refresh_at' => $this->nextRefreshAt($storedLikes),
            ]);
        }

        return $updated === 1;
    }

    // For a row that holds wrong data. saveValid ignores an answer whose revision is not higher than the stored
    // one, so a damaged row with a high revision would never be fixed. This writes the answer whatever the
    // stored revision is, and the revision goes with it, so later answers are compared with the repaired row.
    // Only the repair command calls it, after the answer passed the same checks as any other.
    public function repair(Profile $profile, ProfileResponse $response): void
    {
        $now = now();

        Profile::query()->whereKey($profile->id)->update([
            'likes' => $response->likes,
            'revision' => $response->revision,
            'last_success_at' => $now,
            'last_attempt_at' => $now,
            'last_error' => null,
            'next_refresh_at' => $this->nextRefreshAt($response->likes),
            ...$response->details,
        ]);
    }

    // never touches likes, revision or last_success_at
    public function saveFailure(Profile $profile, string $error, ?int $coolDownMinutes = null): void
    {
        $changes = [
            'last_attempt_at' => now(),
            'last_error' => mb_substr($error, 0, 255),
        ];

        // for failures that won't fix themselves: wait before the scheduler picks the profile again
        if ($coolDownMinutes !== null) {
            $changes['next_refresh_at'] = now()->addMinutes($coolDownMinutes);
        }

        Profile::whereKey($profile->id)->update($changes);
    }

    // more than 100,000 likes every 24 hours, everyone else (including exactly 100,000) every 72
    private function nextRefreshAt(int $likes)
    {
        return now()->addHours($likes > 100_000 ? 24 : 72);
    }
}
