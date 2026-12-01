<?php

namespace App\Domain\AI\Governor;

use RuntimeException;

/**
 * Every provider the chain could use is paused (circuit open, or at its concurrency limit), so no request was made at all.
 *
 * The message states what happened and for how long, in words the job layer reads as a TEMPORARY condition (see
 * App\Services\Queue\FailureClassifier): "temporarily paused ... try again in about N seconds".
 */
class ProviderUnavailableException extends RuntimeException
{
    /**
     * @param array<int, array{provider:string, kind:string, retry_in:int, reason:string}> $skips
     */
    public function __construct(public readonly array $skips, ?\Throwable $previous = null)
    {
        $soonest = $skips === [] ? 30 : max(1, min(array_column($skips, 'retry_in')));
        $parts = array_map(fn (array $s) => ucfirst($s['provider']) . ': ' . $s['reason'], $skips);

        // The error that came out of a provider that DID answer in this call (if any) stays reachable as getPrevious(): it is not lost.
        parent::__construct(
            'The AI providers are temporarily paused after repeated failures (' . implode('; ', $parts) . '). Try again in about ' . $soonest . ' seconds.',
            0,
            $previous
        );
    }

    public function retryAfterSeconds(): int
    {
        return $this->skips === [] ? 30 : max(1, min(array_column($this->skips, 'retry_in')));
    }
}
