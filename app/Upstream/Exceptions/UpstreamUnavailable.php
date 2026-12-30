<?php

namespace App\Upstream\Exceptions;

use RuntimeException;

// upstream kept failing (500s or timeouts) until we ran out of retries
class UpstreamUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('upstream unavailable after retries');
    }
}
