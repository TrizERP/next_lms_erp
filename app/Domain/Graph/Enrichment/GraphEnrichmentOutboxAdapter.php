<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Persists incremental EnrichmentResult deltas into the existing GraphOutbox
 * (hpbrain_kg_graph_outbox) inside a database transaction.
 *
 * Uses GraphOutbox::node() and GraphOutbox::relationship() so all writes
 * remain tenant-scoped, idempotent, and GraphVocabulary-validated without
 * bypassing GraphDrain or Neo4j synchronization.
 */
final class GraphEnrichmentOutboxAdapter
{
    public function __construct(
        private readonly GraphOutbox $outbox,
    ) {}

    /**
     * Persist only the changed nodes and edges from EnrichmentResult::delta.
     *
     * @return array{nodes_enqueued: int, relationships_enqueued: int, tenant: string}
     */
    public function persist(EnrichmentResult $result): array
    {
        $nodes = $result->delta['nodes'] ?? [];
        $edges = $result->delta['edges'] ?? [];

        if ($nodes === [] && $edges === []) {
            return [
                'nodes_enqueued' => 0,
                'relationships_enqueued' => 0,
                'tenant' => $result->tenant,
            ];
        }

        return DB::transaction(function () use ($result, $nodes, $edges): array {
            $nodesEnqueued = 0;
            $relationshipsEnqueued = 0;

            foreach ($nodes as $node) {
                $label = (string) ($node['label'] ?? '');
                $id = (string) ($node['id'] ?? '');
                if ($label === '' || $id === '') {
                    continue;
                }

                $this->outbox->node($result->tenant, $label, $id, [
                    'name' => $node['name'] ?? $id,
                    'attributes' => $node['attributes'] ?? [],
                    'confidence' => $node['confidence'] ?? 0.0,
                    'provenance' => $node['provenance'] ?? [],
                    'domain_context' => $result->domainContext,
                ]);
                $nodesEnqueued++;
            }

            foreach ($edges as $edge) {
                $type = (string) ($edge['type'] ?? '');
                [$fromLabel, $fromId] = $this->splitKey((string) ($edge['from'] ?? ''));
                [$toLabel, $toId] = $this->splitKey((string) ($edge['to'] ?? ''));

                if ($type === '' || $fromLabel === '' || $fromId === '' || $toLabel === '' || $toId === '') {
                    continue;
                }

                $this->outbox->relationship(
                    $result->tenant,
                    $type,
                    $fromLabel,
                    $fromId,
                    $toLabel,
                    $toId,
                    [
                        'attributes' => $edge['attributes'] ?? [],
                        'confidence' => $edge['confidence'] ?? 0.0,
                        'provenance' => $edge['provenance'] ?? [],
                        'domain_context' => $result->domainContext,
                    ],
                );
                $relationshipsEnqueued++;
            }

            return [
                'nodes_enqueued' => $nodesEnqueued,
                'relationships_enqueued' => $relationshipsEnqueued,
                'tenant' => $result->tenant,
            ];
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitKey(string $key): array
    {
        $parts = explode(':', $key, 2);
        if (count($parts) !== 2) {
            throw new InvalidArgumentException("Invalid graph node key: {$key}");
        }

        return [$parts[0], $parts[1]];
    }
}
