<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Computes evidence-based confidence scores [0.0, 1.0] for extracted entities
 * and relationships based on source reliability, completeness, and resolution match.
 */
final class ConfidenceScorer
{
    /** @var array<string, float> */
    private const SOURCE_WEIGHTS = [
        'connector' => 0.85,
        'system_activity' => 0.80,
        'document' => 0.65,
    ];

    public function scoreEntity(ExtractedEntity $entity, float $resolutionSimilarity = 0.0): float
    {
        $base = self::SOURCE_WEIGHTS[$entity->provenance->sourceType] ?? 0.50;
        $completenessBonus = min(0.10, count($entity->attributes) * 0.02);
        $evidenceBonus = $entity->provenance->evidenceSnippet !== null ? 0.03 : 0.0;
        $matchBonus = $resolutionSimilarity > 0.0 ? 0.02 : 0.0;

        return round(min(1.0, $base + $completenessBonus + $evidenceBonus + $matchBonus), 4);
    }

    public function scoreRelationship(ExtractedRelationship $relationship): float
    {
        $base = self::SOURCE_WEIGHTS[$relationship->provenance->sourceType] ?? 0.50;
        $evidenceBonus = $relationship->provenance->evidenceSnippet !== null ? 0.05 : 0.0;

        return round(min(1.0, $base + $evidenceBonus), 4);
    }
}
