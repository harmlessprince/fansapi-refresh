<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

// stands in for the real upstream when we run the workload locally
class FakeUpstreamController extends Controller
{
    public function show(Request $request, string $username)
    {
        $account = $request->header('X-Account');

        // lets the workload count how many upstream calls each account made
        Cache::increment("fake-upstream:calls:{$account}");

        // an account can be told to get 429s until a given time
        $limitedUntil = Cache::get("fake-upstream:limited-until:{$account}");

        if ($limitedUntil && now()->timestamp < $limitedUntil) {
            // a limited upstream can be slow to answer, which ties up the worker that asked
            usleep(((int) Cache::get("fake-upstream:limited-delay-ms:{$account}", 0)) * 1000);

            return response('', 429);   // no Retry-After header, on purpose
        }

        $fixture = Cache::get('fake-upstream:fixture', 'new_format');

        return response(
            file_get_contents(base_path("tests/Fixtures/upstream/{$fixture}.json")),
            200,
            ['Content-Type' => 'application/json'],
        );
    }
}
