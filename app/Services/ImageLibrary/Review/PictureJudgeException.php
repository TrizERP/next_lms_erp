<?php

namespace App\Services\ImageLibrary\Review;

use RuntimeException;
use Throwable;

/**
 * The picture check could not give a verdict.
 *
 * `outage` separates the two things a caller does differently. An outage (no provider configured, quota spent, the provider
 * down) will fail the next picture too, so a run stops. A reply that cannot be read fails only this picture: it is left
 * unchecked, for a person, and the run goes on. A picture is never rejected because the check failed.
 */
final class PictureJudgeException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $outage, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
