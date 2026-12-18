<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * A directed relationship extracted between two entities.
 */
final readonly class ExtractedRelationship
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public string $type,
        public string $fromLabel,
        public string $fromExternalId,
        public string $toLabel,
        public string $toExternalId,
        public array $attributes,
        public ProvenanceRecord $provenance,
        public float $confidence = 0.0,
    ) {}

    public function withMapped(
        string $type,
        string $fromLabel,
        string $toLabel,
        float $confidence,
    ): self {
        return new self(
            type: $type,
            fromLabel: $fromLabel,
            fromExternalId: $this->fromExternalId,
            toLabel: $toLabel,
            toExternalId: $this->toExternalId,
            attributes: $this->attributes,
            provenance: $this->provenance,
            confidence: $confidence,
        );
    }
}
