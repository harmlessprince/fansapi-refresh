<?php

namespace App\Upstream;

use App\Models\Profile;

// Where the request headers for the live call come from. The live endpoint needs time-bound signed
// headers, so this is the one place to change if a source other than .env is ever added.
interface HeaderProvider
{
    public function headers(Profile $profile): array;
}
