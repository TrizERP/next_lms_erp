<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Extracts entities, attributes, and relationships from structured connector
 * payloads (e.g., SIS, HRIS, ERP, LMS) across K-12, G2G, and EB.
 */
final class ConnectorDataExtractor implements EnrichmentExtractor
{
    public function supports(string $sourceType): bool
    {
        return $sourceType === 'connector';
    }

    public function extract(array $payload, string $tenant, string $domainContext = 'K-12'): ExtractionBundle
    {
        $sourceId = (string) ($payload['source_id'] ?? $payload['connector_id'] ?? 'connector-unknown');
        $sourceName = (string) ($payload['source_name'] ?? $payload['connector'] ?? 'Connector');
        $extractedAt = (string) ($payload['extracted_at'] ?? gmdate('c'));

        $entities = [];
        $relationships = [];

        foreach ($payload['records'] ?? [] as $index => $record) {
            if (! is_array($record)) {
                continue;
            }

            $label = (string) ($record['type'] ?? $record['label'] ?? 'KnowledgeAsset');
            $externalId = (string) ($record['id'] ?? $record['external_id'] ?? "conn-{$sourceId}-{$index}");
            $name = (string) ($record['name'] ?? $record['title'] ?? $externalId);
            $attributes = is_array($record['attributes'] ?? null) ? $record['attributes'] : [];

            $provenance = new ProvenanceRecord(
                sourceType: 'connector',
                sourceId: $sourceId,
                sourceName: $sourceName,
                tenant: $tenant,
                domainContext: $domainContext,
                extractedAt: $extractedAt,
                extractorClass: self::class,
                evidenceSnippet: $record['evidence'] ?? "Connector record {$externalId}",
                rawReference: ['record_index' => $index, 'id' => $externalId],
            );

            $entities[] = new ExtractedEntity(
                label: $label,
                externalId: $externalId,
                name: $name,
                attributes: $attributes,
                domainContext: $domainContext,
                provenance: $provenance,
            );

            foreach ($record['relationships'] ?? [] as $rel) {
                if (! is_array($rel) || empty($rel['type']) || empty($rel['target_id'])) {
                    continue;
                }

                $relationships[] = new ExtractedRelationship(
                    type: (string) $rel['type'],
                    fromLabel: $label,
                    fromExternalId: $externalId,
                    toLabel: (string) ($rel['target_type'] ?? $rel['target_label'] ?? 'Organization'),
                    toExternalId: (string) $rel['target_id'],
                    attributes: is_array($rel['attributes'] ?? null) ? $rel['attributes'] : [],
                    provenance: $provenance,
                );
            }
        }

        return new ExtractionBundle(
            sourceType: 'connector',
            domainContext: $domainContext,
            entities: $entities,
            relationships: $relationships,
        );
    }
}
