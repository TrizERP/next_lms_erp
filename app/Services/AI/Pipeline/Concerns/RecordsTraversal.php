<?php

namespace App\Services\AI\Pipeline\Concerns;

use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\KnowledgeGraph\TraversalSpec;
use App\Services\Mcp\McpRequestContext;

/**
 * Lets a pipeline agent walk the platform's centralised Knowledge Graph through
 * {@see GraphQueryService} and have the walk appear in the execution trace the UI shows.
 *
 * The service re-applies the caller's tenant filter on every hop, so a traversal started from one
 * record can never reach another institute. Nothing is invented: an empty result is returned as
 * empty and the agent reports the relationship as missing.
 */
trait RecordsTraversal
{
    /**
     * @param  array<int, string>  $path  ordered target entity keys, e.g. ['subject']
     * @return array{ok: bool, nodes: int, edges: int, sources: array<string,int>, truncated: bool, error: ?string, relations: array<int,string>}
     */
    protected function traversalEvidence(string $label, string $startEntity, int|string $startId, array $path, McpRequestContext $ctx, int $limitPerHop = 25): array
    {
        $summary = ['nodes' => 0, 'edges' => 0, 'sources' => [], 'truncated' => false, 'relations' => []];

        $call = $this->graph(
            $label,
            'GraphQueryService::traverse(' . $startEntity . ' → ' . implode(' → ', $path) . ')',
            function () use ($startEntity, $startId, $path, $ctx, $limitPerHop, &$summary) {
                $result = app(GraphQueryService::class)->traverse(
                    new TraversalSpec($startEntity, $startId, $path, [], max(1, count($path)), $limitPerHop),
                    $ctx
                );
                $summary['nodes'] = count($result['nodes'] ?? []);
                $summary['edges'] = count($result['edges'] ?? []);
                $summary['sources'] = $result['sources'] ?? [];
                $summary['truncated'] = (bool) ($result['truncated'] ?? false);
                $summary['relations'] = array_values(array_unique(array_map(static fn ($e) => (string) ($e['relation'] ?? ''), $result['edges'] ?? [])));

                return $result['edges'] ?? [];
            },
            fn ($rows) => count($rows)
        );

        return $summary + ['ok' => $call['ok'], 'error' => $call['error']];
    }
}
