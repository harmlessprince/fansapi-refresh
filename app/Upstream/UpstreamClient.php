<?php

namespace App\Upstream;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

// the only place that knows the upstream URL
class UpstreamClient
{
    public function fetch(Profile $profile, Account $account): Response
    {
        return Http::baseUrl(config('services.upstream.url'))
            ->acceptJson()
            ->withHeaders(['X-Account' => $account->name])   // the account whose login this fetch goes through
            ->connectTimeout(3)
            ->timeout(10)
            ->get("/profiles/{$profile->username}");
    }
}
