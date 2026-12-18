<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Extracts entities, attributes, and relationships from unstructured or
 * semi-structured documents (policies, reports, memos, curricula, SOPs).
 */
final class DocumentExtractor implements EnrichmentExtractor
{
    public function supports(string $sourceType): bool
    {
        return $sourceType === 'document';
    }

    public function extract(array $payload, string $tenant, string $domainContext = 'K-12'): ExtractionBundle
    {
        $docId = (string) ($payload['document_id'] ?? $payload['id'] ?? 'doc-unknown');
        $title = (string) ($payload['title'] ?? $docId);
        $extractedAt = (string) ($payload['extracted_at'] ?? gmdate('c'));
        $content = (string) ($payload['content'] ?? '');
        $docType = (string) ($payload['document_type'] ?? 'KnowledgeAsset');

        $docProvenance = new ProvenanceRecord(
            sourceType: 'document',
            sourceId: $docId,
            sourceName: $title,
            tenant: $tenant,
            domainContext: $domainContext,
            extractedAt: $extractedAt,
            extractorClass: self::class,
            evidenceSnippet: mb_substr($content, 0, 200) ?: $title,
            rawReference: ['document_id' => $docId],
        );

        $entities = [];
        $relationships = [];

        $entities[] = new ExtractedEntity(
            label: $docType,
            externalId: $docId,
            name: $title,
            attributes: array_filter([
                'summary' => $payload['summary'] ?? null,
                'tags' => $payload['tags'] ?? [],
                'author' => $payload['author'] ?? null,
            ], static fn ($v) => $v !== null && $v !== []),
            domainContext: $domainContext,
            provenance: $docProvenance,
        );

        foreach ($payload['mentions'] ?? [] as $mention) {
            if (! is_array($mention) || empty($mention['id'])) {
                continue;
            }

            $mentionLabel = (string) ($mention['type'] ?? $mention['label'] ?? 'Capability');
            $mentionId = (string) $mention['id'];
            $mentionName = (string) ($mention['name'] ?? $mentionId);

            $mentionProvenance = new ProvenanceRecord(
                sourceType: 'document',
                sourceId: $docId,
                sourceName: $title,
                tenant: $tenant,
                domainContext: $domainContext,
                extractedAt: $extractedAt,
                extractorClass: self::class,
                evidenceSnippet: (string) ($mention['snippet'] ?? "Mentioned in {$title}"),
                rawReference: ['document_id' => $docId, 'mention_id' => $mentionId],
            );

            $entities[] = new ExtractedEntity(
                label: $mentionLabel,
                externalId: $mentionId,
                name: $mentionName,
                attributes: is_array($mention['attributes'] ?? null) ? $mention['attributes'] : [],
                domainContext: $domainContext,
                provenance: $mentionProvenance,
            );

            if (! empty($mention['relationship'])) {
                $relationships[] = new ExtractedRelationship(
                    type: (string) $mention['relationship'],
                    fromLabel: $docType,
                    fromExternalId: $docId,
                    toLabel: $mentionLabel,
                    toExternalId: $mentionId,
                    attributes: ['source_document' => $docId],
                    provenance: $mentionProvenance,
                );
            }
        }

        return new ExtractionBundle(
            sourceType: 'document',
            domainContext: $domainContext,
            entities: $entities,
            relationships: $relationships,
        );
    }
}
