<?php

namespace App\Upstream\Exceptions;

use RuntimeException;

// the upstream answered, but what it said can't be trusted; the message says why
class InvalidResponse extends RuntimeException {}
