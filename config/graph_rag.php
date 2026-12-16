<?php

/**
 * Shared Evidence Contract (App\Domain\GraphRag) — retrieval/token/wall-clock
 * budgets and the lightweight role-category evidence gate.
 *
 * Budgets are "trim and still answer," never "reject outright": when a limit
 * is exceeded, EvidenceBudgetEnforcer trims the evidence set and flags the
 * truncation on the response and audit log, rather than failing the request.
 *
 * `access.min_role_category` maps a RagEvidenceItem::sourceType (or its
 * provenance_metadata.original_type) to the minimum roleCategory
 * (learner|staff|educator|admin) allowed to see it. Empty by default — see
 * EvidenceAccessGate's own docblock for why no rule is shipped live today.
 */
return [

    'budgets' => [
        'max_evidence_items' => env('GRAPH_RAG_MAX_EVIDENCE_ITEMS', 20),

        'max_evidence_tokens' => env('GRAPH_RAG_MAX_EVIDENCE_TOKENS', 4000),

        'max_retrieval_wall_clock_ms' => env('GRAPH_RAG_MAX_RETRIEVAL_MS', 4000),

        'max_round_trip_wall_clock_ms' => env('GRAPH_RAG_MAX_ROUND_TRIP_MS', 15000),

        // The smaller item cap applied once a wall-clock budget above is
        // already exceeded — degrade to a fast, partial answer rather than a
        // slow, complete one.
        'degraded_evidence_items' => env('GRAPH_RAG_DEGRADED_EVIDENCE_ITEMS', 8),
    ],

    'access' => [
        'min_role_category' => [
            // No live rule today — see EvidenceAccessGate's own docblock.
        ],
    ],

];
