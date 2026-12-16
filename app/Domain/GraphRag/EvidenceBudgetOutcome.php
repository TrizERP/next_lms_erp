<?php

namespace App\Domain\GraphRag;

/**
 * The result of applying EvidenceBudgetEnforcer::apply() once. `items` keeps
 * the original relative order of the surviving subset — selection uses
 * score, but the array handed back is never reordered.
 */
final class EvidenceBudgetOutcome
{
    /**
     * @param  array<int, RagEvidenceItem>  $items
     * @param  array<int, string>  $truncationReasons
     * @param  array<int, string>  $droppedEvidenceIds
     */
    public function __construct(
        public readonly array $items,
        public readonly bool $truncated,
        public readonly array $truncationReasons,
        public readonly array $droppedEvidenceIds,
        public readonly int $originalItemCount,
        public readonly int $estimatedTokens,
    ) {
    }
}
