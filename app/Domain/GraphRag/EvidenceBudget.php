<?php

namespace App\Domain\GraphRag;

/**
 * Retrieval/token/wall-clock budgets for one evidence build. Values come
 * from config('graph_rag.budgets'), never hardcoded here, so an operator can
 * tune them per deployment without a code change.
 */
final class EvidenceBudget
{
    public function __construct(
        public readonly int $maxItems,
        public readonly int $maxTokens,
        public readonly int $maxRetrievalWallClockMs,
        public readonly int $maxRoundTripWallClockMs,
        public readonly int $degradedItems,
    ) {
    }

    public static function fromConfig(): self
    {
        $config = (array) config('graph_rag.budgets', []);

        return new self(
            maxItems: (int) ($config['max_evidence_items'] ?? 20),
            maxTokens: (int) ($config['max_evidence_tokens'] ?? 4000),
            maxRetrievalWallClockMs: (int) ($config['max_retrieval_wall_clock_ms'] ?? 4000),
            maxRoundTripWallClockMs: (int) ($config['max_round_trip_wall_clock_ms'] ?? 15000),
            degradedItems: (int) ($config['degraded_evidence_items'] ?? 8),
        );
    }
}
