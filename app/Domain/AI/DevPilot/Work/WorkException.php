<?php

namespace App\Domain\AI\DevPilot\Work;

use RuntimeException;

/**
 * A refusal from the work services that a controller can turn straight into a response: the message is written for the
 * person using the screen (no internals), and `status` is the HTTP code it maps to.
 */
final class WorkException extends RuntimeException
{
    private function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self($message, 422);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, 403);
    }

    public static function notFound(string $what): self
    {
        return new self("{$what} was not found.", 404);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 409);
    }
}
