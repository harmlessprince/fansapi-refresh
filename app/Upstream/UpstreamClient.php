<?php

namespace App\Upstream;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

// the only place that knows the upstream URL
class UpstreamClient
{
    public function __construct(private HeaderProvider $liveHeaders) {}

    public function fetch(Profile $profile, Account $account): Response
    {
        if (config('services.upstream.driver') === 'live') {
            return $this->fetchLive($profile);
        }

        return Http::baseUrl(config('services.upstream.url'))
            ->acceptJson()
            ->withHeaders(['X-Account' => $account->name])   // the account whose login this fetch goes through
            ->connectTimeout(3)
            ->timeout(10)
            ->get("/profiles/{$profile->username}");
    }

    // the real profile on onlyfans.com; the headers it needs come from the HeaderProvider
    private function fetchLive(Profile $profile): Response
    {
        return Http::baseUrl(config('services.upstream.live_url'))
            ->acceptJson()
            ->withHeaders($this->liveHeaders->headers($profile))
            ->connectTimeout(3)
            ->timeout(10)
            ->get("/users/{$profile->username}");
    }
}
