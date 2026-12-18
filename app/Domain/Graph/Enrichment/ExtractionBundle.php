<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * A batch of entities and relationships extracted from a single source payload.
 */
final readonly class ExtractionBundle
{
    /**
     * @param  array<int, ExtractedEntity>  $entities
     * @param  array<int, ExtractedRelationship>  $relationships
     */
    public function __construct(
        public string $sourceType,
        public string $domainContext,
        public array $entities = [],
        public array $relationships = [],
    ) {}
}
