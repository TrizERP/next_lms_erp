<?php

namespace App\Domain\Intelligence\Auth;

use RuntimeException;

/**
 * A service token that cannot be trusted. `reason` is for logs and tests; the caller is only ever told
 * "unauthenticated", so a probe learns nothing about which check failed.
 */
final class InvalidServiceToken extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
