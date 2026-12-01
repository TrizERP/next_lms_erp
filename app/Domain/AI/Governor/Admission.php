<?php

namespace App\Domain\AI\Governor;

/**
 * Permission to make ONE request to a provider: the concurrency slot it holds and, when the circuit was half-open, the test-request
 * ticket. It must be given back (success, failure or neutral) exactly once; a crash is covered by the lease expiring.
 */
final class Admission
{
    public function __construct(
        public readonly string $provider,
        public readonly string $circuit,
        public readonly ?string $lease,
        public readonly ?string $probe,
        /** True when the governor is switched off or cannot run on this cache: nothing is tracked. */
        public readonly bool $passthrough = false,
    ) {
    }
}
