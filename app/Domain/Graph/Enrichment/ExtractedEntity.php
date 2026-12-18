<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * An entity extracted from a connector, document, or system activity
 * prior to or after semantic mapping and entity resolution.
 */
final readonly class ExtractedEntity
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public string $label,
        public string $externalId,
        public string $name,
        public array $attributes,
        public string $domainContext,
        public ProvenanceRecord $provenance,
        public float $confidence = 0.0,
    ) {}

    public function withMapped(
        string $label,
        array $attributes,
        float $confidence,
    ): self {
        return new self(
            label: $label,
            externalId: $this->externalId,
            name: $this->name,
            attributes: $attributes,
            domainContext: $this->domainContext,
            provenance: $this->provenance,
            confidence: $confidence,
        );
    }
}
