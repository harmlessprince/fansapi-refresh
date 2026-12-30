<?php

namespace App\Upstream;

use App\Models\Profile;

// The headers copied from a browser and stored in UPSTREAM_LIVE_HEADERS (see the live:headers command).
// They go stale within minutes, so a 400 or 403 from the live call usually means they need refreshing.
class EnvHeaderProvider implements HeaderProvider
{
    public function headers(Profile $profile): array
    {
        return config('services.upstream.live_headers');
    }
}
