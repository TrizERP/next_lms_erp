<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Contract for all knowledge graph enrichment extractors.
 */
interface EnrichmentExtractor
{
    public function supports(string $sourceType): bool;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function extract(array $payload, string $tenant, string $domainContext = 'K-12'): ExtractionBundle;
}
