<?php

namespace App\Services\Mcp\GitHub;

use RuntimeException;

/**
 * GitHub (or the path to it) failed. The message is written for a caller and never contains the token, the
 * request headers or GitHub's raw response body.
 */
class GitHubException extends RuntimeException
{
    public function __construct(string $message, public readonly int $upstreamStatus = 0, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
