<?php

namespace App\Http\Controllers\Intelligence;

use App\Domain\Intelligence\Gateway\EngineScope;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Gateway\ResultData;
use App\Domain\Intelligence\Gateway\StaffOnly;
use App\Domain\Intelligence\Read\ReadInputRules;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * POST /v1/graph/query
 *
 * A bounded, read-only walk from one named record, through GraphQueryService: the same service the ontology screens
 * and the evidence collector use. The caller names an entity, an id, optional hops and relations; raw graph-query text
 * is never accepted, and the depth and the per-hop limit are the engine's own caps.
 *
 * Every hop re-applies the tenant filter from the scope the gateway authorised, so a walk reaches no more than a read
 * of the same records would. Which store (SQL or Neo4j) answered is the engine's business and is not returned.
 */
final class GraphQueryController extends Controller
{
    public function __construct(
        private readonly GraphQueryService $graph,
        private readonly ReadInputRules $rules,
    ) {
    }

    public function query(Request $request): JsonResponse
    {
        $envelope = $request->attributes->get('intelligence.envelope');
        $tenant = $request->attributes->get('intelligence.tenant');

        if (! $envelope instanceof Envelope || ! is_int($tenant)) {
            throw GatewayException::internal();
        }

        $scope = EngineScope::from($request, $tenant);
        // The records a walk reaches are people and their results.
        StaffOnly::assert($envelope, $scope, 'Graph queries');

        if ($envelope->options['async']) {
            throw GatewayException::validationFailed(['options.async' => ['Asynchronous graph queries are not available. This call answers immediately.']]);
        }

        $spec = $this->rules->graph($envelope->input);

        $startedAt = microtime(true);
        try {
            $walk = $this->graph->traverse($spec, $scope);
        } catch (Throwable $exception) {
            report($exception);

            throw GatewayException::engineUnavailable();
        }

        $node = static fn (array $n): array => [
            'entity' => (string) $n['entity'],
            'id' => $n['id'] === null ? null : (string) $n['id'],
            'label' => (string) $n['label'],
            'attributes' => (object) $n['attributes'],
            'via' => $n['via'],
            'depth' => (int) $n['depth'],
        ];

        $nodes = array_map($node, $walk['nodes']);
        $edges = array_map(static fn (array $e): array => [
            'from' => (string) $e['from'],
            'to' => (string) $e['to'],
            'relation' => (string) $e['relation'],
        ], $walk['edges']);

        $sources = [];
        if ($envelope->options['include_sources']) {
            foreach ($nodes as $n) {
                $sources[] = ['type' => 'graph_node', 'ref' => $n['entity'] . ':' . $n['id'], 'label' => $n['label']];
            }
        }

        $found = $walk['start'] !== null;

        return GatewayResponder::success(
            $found ? 'Graph loaded.' : 'No matching record in scope.',
            ResultData::make([
                'found' => $found,
                'start' => $found ? $node($walk['start']) : null,
                'nodes' => $nodes,
                'edges' => $edges,
                'truncated' => (bool) $walk['truncated'],
            ], $sources, $startedAt),
            $envelope->traceId
        );
    }
}
