<?php

namespace App\Domain\AI\DevPilot\Sandbox;

use App\Domain\AI\Orchestration\NonRetryableFailure;
use InvalidArgumentException;

/**
 * A request the pilot refuses to continue with (a sandbox rule, a missing approval, bad input). Never retried: asking again
 * does not make it allowed. Its message is safe to show; it never carries a secret.
 */
class SandboxViolation extends InvalidArgumentException implements NonRetryableFailure
{
}
