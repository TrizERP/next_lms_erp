<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Coordinates pipeline-triggered Knowledge Graph enrichment across K-12, G2G,
 * and EB workflows, deduplicating unchanged payloads before invoking
 * GraphEnrichmentEngine and GraphEnrichmentOutboxAdapter.
 */
final class GraphEnrichmentPipelineService
{
    /** @var array<string, string> */
    private array $lastPayloadHashes = [];

    public function __construct(
        private readonly GraphEnrichmentEngine $engine,
        private readonly GraphEnrichmentOutboxAdapter $outboxAdapter,
    ) {}

    /**
     * Enrich and persist to GraphOutbox if the payload has relevant data and
     * has not already been processed identically for this tenant/source.
     *
     * @param  array<string, mixed>  $payload
     * @return array{enrichment: EnrichmentResult, outbox: array{nodes_enqueued: int, relationships_enqueued: int, tenant: string}}|null
     */
    public function process(
        string $sourceType,
        array $payload,
        string $tenant,
        string $domainContext = 'K-12',
        ?string $dedupKey = null,
    ): ?array {
        if ($payload === []) {
            return null;
        }

        if ($dedupKey !== null) {
            $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            $cacheKey = "{$tenant}:{$sourceType}:{$dedupKey}";
            if (($this->lastPayloadHashes[$cacheKey] ?? null) === $hash) {
                return null;
            }
            $this->lastPayloadHashes[$cacheKey] = $hash;
        }

        $result = $this->engine->enrich($sourceType, $payload, $tenant, $domainContext);
        $outbox = $this->outboxAdapter->persist($result);

        return [
            'enrichment' => $result,
            'outbox' => $outbox,
        ];
    }
}
