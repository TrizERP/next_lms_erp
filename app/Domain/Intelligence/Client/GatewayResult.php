<?php

namespace App\Domain\Intelligence\Client;

/**
 * What a successful call hands back: the contract's `data`, the gateway's message and the trace id.
 *
 * `replayed` is only ever true for a workflow start whose Idempotency-Key matched a job already begun.
 */
final class GatewayResult
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly array $data,
        public readonly string $message,
        public readonly string $traceId,
        public readonly bool $replayed = false,
    ) {
    }

    /** The job's status, for the job endpoints; null for any other result. */
    public function jobStatus(): ?string
    {
        $status = $this->data['status'] ?? null;

        return is_string($status) ? $status : null;
    }
}
