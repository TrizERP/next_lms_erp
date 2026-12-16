<?php

namespace App\Domain\GraphRag;

/**
 * Two genuinely different pieces of evidence about the same subject and
 * dimension — see `EvidenceOrchestrator::detectConflicts()` for the
 * conservative rule that produces these. `values` is raw, keyed by
 * evidenceId, never merged or averaged.
 */
final class RagEvidenceConflict
{
    /** @param array<string, mixed> $values */
    public function __construct(
        public readonly string $conflictId,
        public readonly string $subjectKey,
        /** @var array<int, string> */
        public readonly array $conflictingEvidenceIds,
        public readonly string $conflictDimension,
        public readonly array $values,
        public readonly string $detectedBy,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'conflict_id' => $this->conflictId,
            'subject_key' => $this->subjectKey,
            'conflicting_evidence_ids' => $this->conflictingEvidenceIds,
            'conflict_dimension' => $this->conflictDimension,
            'values' => $this->values,
            'detected_by' => $this->detectedBy,
        ];
    }
}
