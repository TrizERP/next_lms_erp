<?php

/*
|--------------------------------------------------------------------------
| AI graph provenance registry — 2026-12-01
|--------------------------------------------------------------------------
|
| Declares which classes are "graph-backed" for the purpose of
| App\Domain\Governance\GroundedClaims's optional strict-Neo4j-only check.
| An Agent that builds an explanation with `usedKnowledgeGraph: true` is
| claiming the explanation rests on real Neo4j data — this registry is what
| GroundedClaims checks that claim against, via each cited ai_evidence row's
| `source_service` column.
|
| This is deliberately a registry, not inline logic: a future module whose
| graph-reasoning class follows the existing *GraphReasoningEngine /
| *GraphRecommendationEngine / *GraphRecommendationRepository naming
| convention needs no governance-layer code change at all — it matches
| `graph_backed_suffixes` automatically. Only a class that calls a
| graph-backed dependency internally while stamping ai_evidence with its OWN
| class name (see `graph_backed_detectors`) needs a registry entry.
|
| `enforce` gates whether a failed check becomes a hard violation (fails
| governance, blocks the recommendation) or a warning (logged, does not
| block). Ship with this false, confirm via `neo4j:recommendation-audit`
| that no currently-passing explanation would newly fail, then flip to true.
|
*/

return [

    // Exact classes known, by direct code read, to run real Neo4j Cypher.
    'graph_backed_services' => [
        \App\Services\Neo4jService::class,
        \App\Services\PAL\Coherence\CoherenceMapRepository::class,
        \App\Domain\KnowledgeGraph\Fees\FeesGraphReasoningEngine::class,
        \App\Domain\KnowledgeGraph\Fees\FeesGraphRecommendationEngine::class,
        \App\Domain\KnowledgeGraph\Fees\FeesGraphRecommendationRepository::class,
        \App\Domain\KnowledgeGraph\ExamAssessment\ExamAssessmentGraphReasoningEngine::class,
        \App\Domain\KnowledgeGraph\CurriculumPlanning\CurriculumPlanningGraphReasoningEngine::class,
    ],

    // Class-name suffixes that, by this feature's own naming convention,
    // denote a real-Cypher reasoning/recommendation class. A future module's
    // graph_reasoning class matching one of these is automatically
    // recognised without a registry edit.
    'graph_backed_suffixes' => [
        'GraphReasoningEngine',
        'GraphRecommendationEngine',
        'GraphRecommendationRepository',
    ],

    // Detector/collector classes that call a graph-backed dependency
    // internally, but whose evidence is stamped with their OWN class name
    // (EvidenceItem::fromComputation() stamps `source_service: self::class`,
    // not the dependency it called) — confirmed today: this detector calls
    // CoherenceMapRepository::rootBlockers() (real Neo4j) but its own
    // ai_evidence rows carry CompoundingRootBlockerDetector as source_service.
    'graph_backed_detectors' => [
        \App\Domain\PAL\CoherenceRisk\CompoundingRootBlockerDetector::class,
    ],

    // false: failures from the strict-Neo4j-only check land in warnings only.
    // true: they land in violations and block the recommendation.
    'enforce' => false,

];
