<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use InvalidArgumentException;

/**
 * Universal, incremental Automated Knowledge Graph Enrichment Engine.
 *
 * Extracts entities, attributes, and relationships from connector data,
 * documents, and system activities; performs semantic mapping, entity
 * resolution, duplicate detection, confidence scoring, and validation;
 * and applies incremental updates without rebuilding the Knowledge Graph.
 */
final class GraphEnrichmentEngine
{
    /** @var array<int, EnrichmentExtractor> */
    private readonly array $extractors;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $graphNodes = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $graphEdges = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $quarantined = [];

    /**
     * @param  array<int, EnrichmentExtractor>|null  $extractors
     */
    public function __construct(
        ?array $extractors = null,
        private readonly SemanticMapper $mapper = new SemanticMapper(),
        private readonly EntityResolver $resolver = new EntityResolver(),
        private readonly ConfidenceScorer $scorer = new ConfidenceScorer(),
        private readonly EnrichmentValidator $validator = new EnrichmentValidator(),
        private readonly ?QuarantineRepository $quarantineRepository = null,
    ) {
        $this->extractors = $extractors ?? [
            new ConnectorDataExtractor(),
            new DocumentExtractor(),
            new SystemActivityExtractor(),
        ];
    }

    /**
     * Run incremental enrichment for a given source type, payload, tenant, and domain context (K-12, G2G, EB).
     *
     * @param  array<string, mixed>  $payload
     */
    public function enrich(
        string $sourceType,
        array $payload,
        string $tenant,
        string $domainContext = 'K-12',
    ): EnrichmentResult {
        $extractor = $this->resolveExtractor($sourceType);
        $bundle = $extractor->extract($payload, $tenant, $domainContext);

        $this->graphNodes[$tenant] ??= [];
        $this->graphEdges[$tenant] ??= [];

        $created = 0;
        $updated = 0;
        $merged = 0;
        $relationshipsAdded = 0;
        $rejected = [];
        $quarantined = [];
        $provenance = [];
        $deltaNodes = [];
        $deltaEdges = [];
        $idMap = [];

        foreach ($bundle->entities as $rawEntity) {
            $mappedLabel = $this->mapper->mapLabel($rawEntity->label, $domainContext);
            $mappedAttrs = $this->mapper->normalizeAttributes($rawEntity->attributes, $domainContext);

            $mappedEntity = $rawEntity->withMapped($mappedLabel, $mappedAttrs, 0.0);
            $resolution = $this->resolver->resolve($mappedEntity, $this->graphNodes[$tenant]);

            if ($resolution['status'] === 'ambiguous_match') {
                $record = [
                    'tenant_id' => $tenant,
                    'domain_context' => $domainContext,
                    'entity' => [
                        'label' => $mappedLabel,
                        'external_id' => $rawEntity->externalId,
                        'name' => $rawEntity->name,
                        'attributes' => $mappedAttrs,
                    ],
                    'candidates' => $resolution['candidates'] ?? [],
                    'provenance' => $rawEntity->provenance->toArray(),
                    'status' => 'quarantined',
                    'created_at' => gmdate('c'),
                ];
                $quarantined[] = $record;
                $this->quarantined[$tenant][] = $record;
                if ($this->quarantineRepository !== null) {
                    $this->quarantineRepository->recordAmbiguous($record);
                }
                continue;
            }

            $confidence = $this->scorer->scoreEntity($mappedEntity, $resolution['similarity']);
            $scoredEntity = $mappedEntity->withMapped($mappedLabel, $mappedAttrs, $confidence);

            $validation = $this->validator->validateEntity($scoredEntity);
            if (! $validation['valid']) {
                $rejected[] = [
                    'kind' => 'entity',
                    'id' => $scoredEntity->externalId,
                    'label' => $scoredEntity->label,
                    'reason' => $validation['reason'],
                ];
                continue;
            }

            $targetKey = $resolution['target_key'];
            $idMap["{$rawEntity->label}:{$rawEntity->externalId}"] = $targetKey;
            $idMap["{$mappedLabel}:{$rawEntity->externalId}"] = $targetKey;
            $provenance[] = $scoredEntity->provenance;

            if ($resolution['status'] === 'new_entity') {
                $node = [
                    'key' => $targetKey,
                    'label' => $scoredEntity->label,
                    'id' => $scoredEntity->externalId,
                    'name' => $scoredEntity->name,
                    'attributes' => $scoredEntity->attributes,
                    'confidence' => $scoredEntity->confidence,
                    'provenance' => [$scoredEntity->provenance->toArray()],
                ];
                $this->graphNodes[$tenant][$targetKey] = $node;
                $deltaNodes[$targetKey] = $node;
                $created++;
            } else {
                $existing = $this->graphNodes[$tenant][$targetKey];
                $existing['attributes'] = array_merge($existing['attributes'] ?? [], $scoredEntity->attributes);
                $existing['confidence'] = max((float) ($existing['confidence'] ?? 0.0), $scoredEntity->confidence);
                $existing['provenance'][] = $scoredEntity->provenance->toArray();
                $this->graphNodes[$tenant][$targetKey] = $existing;
                $deltaNodes[$targetKey] = $existing;

                if ($resolution['status'] === 'merged_duplicate') {
                    $merged++;
                } else {
                    $updated++;
                }
            }
        }

        foreach ($bundle->relationships as $rawRel) {
            $mappedType = $this->mapper->mapRelationship($rawRel->type);
            $fromLabel = $this->mapper->mapLabel($rawRel->fromLabel, $domainContext);
            $toLabel = $this->mapper->mapLabel($rawRel->toLabel, $domainContext);
            $confidence = $this->scorer->scoreRelationship($rawRel);

            $mappedRel = $rawRel->withMapped($mappedType, $fromLabel, $toLabel, $confidence);
            $validation = $this->validator->validateRelationship($mappedRel);
            if (! $validation['valid']) {
                $rejected[] = [
                    'kind' => 'relationship',
                    'type' => $mappedRel->type,
                    'from' => $mappedRel->fromExternalId,
                    'to' => $mappedRel->toExternalId,
                    'reason' => $validation['reason'],
                ];
                continue;
            }

            $fromKey = $idMap["{$fromLabel}:{$mappedRel->fromExternalId}"] ?? "{$fromLabel}:{$mappedRel->fromExternalId}";
            $toKey = $idMap["{$toLabel}:{$mappedRel->toExternalId}"] ?? "{$toLabel}:{$mappedRel->toExternalId}";
            $edgeKey = "{$fromKey}-[:{$mappedType}]->{$toKey}";

            $edge = [
                'key' => $edgeKey,
                'type' => $mappedType,
                'from' => $fromKey,
                'to' => $toKey,
                'attributes' => $mappedRel->attributes,
                'confidence' => $mappedRel->confidence,
                'provenance' => [$mappedRel->provenance->toArray()],
            ];

            if (isset($this->graphEdges[$tenant][$edgeKey])) {
                $edge['provenance'] = array_merge(
                    $this->graphEdges[$tenant][$edgeKey]['provenance'] ?? [],
                    $edge['provenance'],
                );
            } else {
                $relationshipsAdded++;
            }

            $this->graphEdges[$tenant][$edgeKey] = $edge;
            $deltaEdges[$edgeKey] = $edge;
            $provenance[] = $mappedRel->provenance;
        }

        return new EnrichmentResult(
            tenant: $tenant,
            domainContext: $domainContext,
            entitiesCreated: $created,
            entitiesUpdated: $updated,
            duplicatesMerged: $merged,
            relationshipsAdded: $relationshipsAdded,
            rejectedCount: count($rejected),
            rejected: $rejected,
            provenance: $provenance,
            delta: [
                'nodes' => array_values($deltaNodes),
                'edges' => array_values($deltaEdges),
            ],
            quarantinedCount: count($quarantined),
            quarantined: $quarantined,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function quarantined(string $tenant): array
    {
        return $this->quarantined[$tenant] ?? [];
    }

    /**
     * @return array{nodes: array<string, array<string, mixed>>, edges: array<string, array<string, mixed>>}
     */
    public function snapshot(string $tenant): array
    {
        return [
            'nodes' => $this->graphNodes[$tenant] ?? [],
            'edges' => $this->graphEdges[$tenant] ?? [],
        ];
    }

    private function resolveExtractor(string $sourceType): EnrichmentExtractor
    {
        foreach ($this->extractors as $extractor) {
            if ($extractor->supports($sourceType)) {
                return $extractor;
            }
        }

        throw new InvalidArgumentException("No enrichment extractor registered for source type: {$sourceType}");
    }
}
