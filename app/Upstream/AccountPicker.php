<?php

namespace App\Upstream;

use App\Models\Profile;

// A profile can be tracked by several accounts. Pick the account whose login the refresh goes through:
// one that is not rate limited, or if all are, the one that will be free soonest.
class AccountPicker
{
    // seconds left per account, remembered so each account is asked about once per run
    private array $waits = [];

    // returns an account id; the profile must have its accounts loaded
    public function pick(Profile $profile): int
    {
        return $profile->accounts
            ->sortBy(fn ($account) => [$this->wait($account->id), $account->id])
            ->first()
            ->id;
    }

    private function wait(int $accountId): int
    {
        return $this->waits[$accountId] ??= RateLimitState::secondsLeft($accountId);
    }
}
