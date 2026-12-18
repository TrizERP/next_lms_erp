<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Extracts intelligence-loop entities (Signals, Evidence, Cases, Decisions,
 * Outcomes, ImportJobs) and their causal relationships from system activities.
 */
final class SystemActivityExtractor implements EnrichmentExtractor
{
    public function supports(string $sourceType): bool
    {
        return $sourceType === 'system_activity';
    }

    public function extract(array $payload, string $tenant, string $domainContext = 'K-12'): ExtractionBundle
    {
        $activityId = (string) ($payload['activity_id'] ?? $payload['event_id'] ?? 'act-unknown');
        $eventName = (string) ($payload['event'] ?? 'system_event');
        $extractedAt = (string) ($payload['occurred_at'] ?? gmdate('c'));

        $entities = [];
        $relationships = [];

        foreach ($payload['events'] ?? [$payload] as $idx => $event) {
            if (! is_array($event) || empty($event['entity_id'])) {
                continue;
            }

            $label = (string) ($event['entity_type'] ?? 'Signal');
            $entityId = (string) $event['entity_id'];
            $name = (string) ($event['entity_name'] ?? $event['summary'] ?? $entityId);

            $provenance = new ProvenanceRecord(
                sourceType: 'system_activity',
                sourceId: $activityId,
                sourceName: $eventName,
                tenant: $tenant,
                domainContext: $domainContext,
                extractedAt: $extractedAt,
                extractorClass: self::class,
                evidenceSnippet: (string) ($event['summary'] ?? "System activity {$eventName}"),
                rawReference: ['activity_id' => $activityId, 'index' => $idx],
            );

            $entities[] = new ExtractedEntity(
                label: $label,
                externalId: $entityId,
                name: $name,
                attributes: is_array($event['attributes'] ?? null) ? $event['attributes'] : [],
                domainContext: $domainContext,
                provenance: $provenance,
            );

            if (! empty($event['target_id']) && ! empty($event['relationship'])) {
                $relationships[] = new ExtractedRelationship(
                    type: (string) $event['relationship'],
                    fromLabel: $label,
                    fromExternalId: $entityId,
                    toLabel: (string) ($event['target_type'] ?? 'Case'),
                    toExternalId: (string) $event['target_id'],
                    attributes: ['event' => $eventName],
                    provenance: $provenance,
                );
            }
        }

        return new ExtractionBundle(
            sourceType: 'system_activity',
            domainContext: $domainContext,
            entities: $entities,
            relationships: $relationships,
        );
    }
}
