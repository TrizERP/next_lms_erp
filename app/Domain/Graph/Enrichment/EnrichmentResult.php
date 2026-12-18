<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Immutable summary of an incremental Knowledge Graph enrichment run.
 */
final readonly class EnrichmentResult
{
    /**
     * @param  array<int, array<string, mixed>>  $rejected
     * @param  array<int, ProvenanceRecord>  $provenance
     * @param  array<string, mixed>  $delta
     */
    public function __construct(
        public string $tenant,
        public string $domainContext,
        public int $entitiesCreated,
        public int $entitiesUpdated,
        public int $duplicatesMerged,
        public int $relationshipsAdded,
        public int $rejectedCount,
        public array $rejected = [],
        public array $provenance = [],
        public array $delta = [],
        public int $quarantinedCount = 0,
        public array $quarantined = [],
    ) {}
}
