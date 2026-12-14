<?php

namespace App\Domain\Intelligence\Read;

/** A validated POST /v1/signals request. */
final class SignalsQuery
{
    public function __construct(
        public readonly ?string $signalKey,
        public readonly ?string $minSeverity,
        public readonly ?string $subjectEntity,
        public readonly ?int $subjectId,
        public readonly int $limit,
    ) {
    }
}
