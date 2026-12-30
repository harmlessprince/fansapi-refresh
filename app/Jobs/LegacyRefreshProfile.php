<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Profile;
use App\Upstream\UpstreamClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// The broken handler, kept only to reproduce the bug. Do not use it.
class LegacyRefreshProfile implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $profileId, public int $accountId) {}

    public function handle(UpstreamClient $client): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $account = Account::findOrFail($this->accountId);

        $body = $client->fetch($profile, $account)->json() ?? [];

        $profile->update([
            'likes' => $body['likes'] ?? 0,                      // bug: ignores profile.likes, defaults to 0
            'revision' => $body['revision'] ?? $profile->revision,
            'last_success_at' => now(),                          // bug: every response counts as success
            'last_error' => null,
        ]);
    }
}
