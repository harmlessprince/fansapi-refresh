<?php

namespace App\Upstream\Exceptions;

use RuntimeException;

// upstream says the profile does not exist (404 or 410): retrying will not help
class ProfileNotFound extends RuntimeException
{
    public function __construct(string $username)
    {
        parent::__construct("profile {$username} not found upstream");
    }
}
