<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Neo4j Knowledge Graph integration for the AI Orchestration Agent.
 *
 * Responsibilities:
 *   1. Sync Central Agent Registry nodes (:AiAgent, :ProductDomain, :OntologyEntity, :AiCapability)
 *      and dependency/handoff edges (:CAN_HANDOFF_TO, :DEPENDS_ON, :OPERATES_ON, :HAS_CAPABILITY).
 *   2. Query Neo4j for intelligent multi-hop agent selection and dependency discovery.
 *   3. Project real-time Orchestration Runs & Agent Handoffs (:OrchestrationRun, :OrchestrationTask,
 *      :HANDED_OFF_TO) scoped strictly by `sub_institute_id`.
 *
 * Graceful degradation: if Neo4j is unreachable or credentials are unset, returns
 * `knowledge_graph_used: false` and lets callers fall back seamlessly to SQL/Registry.
 */
final class OrchestrationGraphService
{
    public function __construct(private readonly ?Neo4jService $neo4j = null)
    {
    }

    public function isAvailable(): bool
    {
        if ($this->neo4j === null) {
            return false;
        }

        try {
            return $this->neo4j->testConnection() === 'Neo4j Connected Successfully';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Sync every AgentDescriptor from CentralAgentRegistry into Neo4j.
     *
     * @param  array<int, AgentDescriptor>  $descriptors
     * @return array{synced:bool, agents:int, edges:int, error:string|null}
     */
    public function syncRegistry(array $descriptors): array
    {
        if ($this->neo4j === null) {
            return ['synced' => false, 'agents' => 0, 'edges' => 0, 'error' => 'Neo4j service unavailable.'];
        }

        $agentCount = 0;
        $edgeCount = 0;

        try {
            foreach ($descriptors as $d) {
                $this->neo4j->run(
                    'MERGE (a:AiAgent {agent_key: $key})
                     SET a.name = $name,
                         a.product = $product,
                         a.domain = $domain,
                         a.module = $module,
                         a.source = $source,
                         a.agent_type = $agent_type,
                         a.purpose = $purpose,
                         a.max_verb = $max_verb,
                         a.available = $available,
                         a.updated_at = datetime()
                     MERGE (pd:ProductDomain {key: $product})
                     MERGE (a)-[:BELONGS_TO_DOMAIN]->(pd)',
                    [
                        'key' => $d->key,
                        'name' => $d->name,
                        'product' => $d->product,
                        'domain' => $d->domain,
                        'module' => $d->module,
                        'source' => $d->source,
                        'agent_type' => $d->agentType,
                        'purpose' => $d->purpose,
                        'max_verb' => $d->maxVerb,
                        'available' => $d->available,
                    ]
                );
                $agentCount++;

                foreach ($d->capabilities as $cap) {
                    $this->neo4j->run(
                        'MATCH (a:AiAgent {agent_key: $key})
                         MERGE (c:AiCapability {key: $cap})
                         MERGE (a)-[:HAS_CAPABILITY]->(c)',
                        ['key' => $d->key, 'cap' => $cap]
                    );
                    $edgeCount++;
                }

                foreach ($d->entities as $entity) {
                    $this->neo4j->run(
                        'MATCH (a:AiAgent {agent_key: $key})
                         MERGE (e:OntologyEntity {key: $entity})
                         MERGE (a)-[:OPERATES_ON]->(e)',
                        ['key' => $d->key, 'entity' => $entity]
                    );
                    $edgeCount++;
                }

                foreach ($d->dependencies as $depKey) {
                    $this->neo4j->run(
                        'MATCH (a:AiAgent {agent_key: $key})
                         MERGE (dep:AiAgent {agent_key: $dep_key})
                         MERGE (a)-[:DEPENDS_ON]->(dep)
                         MERGE (dep)-[:CAN_HANDOFF_TO]->(a)',
                        ['key' => $d->key, 'dep_key' => $depKey]
                    );
                    $edgeCount += 2;
                }
            }

            // Link agents sharing entities so multi-agent handoff paths are discoverable in Neo4j.
            $this->neo4j->run(
                'MATCH (a:AiAgent)-[:OPERATES_ON]->(e:OntologyEntity)<-[:OPERATES_ON]-(b:AiAgent)
                 WHERE a.agent_key <> b.agent_key AND a.agent_key <> $master AND b.agent_key <> $master
                 MERGE (a)-[:SHARES_ENTITY {entity: e.key}]->(b)',
                ['master' => CentralAgentRegistry::MASTER_AGENT_KEY]
            );

            return ['synced' => true, 'agents' => $agentCount, 'edges' => $edgeCount, 'error' => null];
        } catch (Throwable $e) {
            Log::warning('OrchestrationGraphService::syncRegistry failed: ' . $e->getMessage());

            return ['synced' => false, 'agents' => $agentCount, 'edges' => $edgeCount, 'error' => $e->getMessage()];
        }
    }

    /**
     * Query Neo4j for candidate agents matching entities, capabilities, or product domain,
     * plus upstream dependencies.
     *
     * @param  array<int, string>  $entities
     * @param  array<int, string>  $capabilities
     * @return array{knowledge_graph_used:bool, candidates:array<int, array<string, mixed>>, error:string|null}
     */
    public function discoverCandidates(?string $product, array $entities, array $capabilities, int $limit = 15): array
    {
        if ($this->neo4j === null) {
            return ['knowledge_graph_used' => false, 'candidates' => [], 'error' => null];
        }

        try {
            $cypher = 'MATCH (a:AiAgent)
                       WHERE a.available = true AND a.agent_key <> $master
                         AND ($product IS NULL OR a.product = $product OR a.product = "shared")
                       OPTIONAL MATCH (a)-[:OPERATES_ON]->(e:OntologyEntity)
                       WHERE e.key IN $entities
                       OPTIONAL MATCH (a)-[:HAS_CAPABILITY]->(c:AiCapability)
                       WHERE c.key IN $capabilities
                       OPTIONAL MATCH (a)-[:DEPENDS_ON]->(dep:AiAgent)
                       WITH a,
                            collect(DISTINCT e.key) AS matched_entities,
                            collect(DISTINCT c.key) AS matched_capabilities,
                            collect(DISTINCT dep.agent_key) AS dependencies
                       WITH a, matched_entities, matched_capabilities, dependencies,
                            (size(matched_entities) * 3 + size(matched_capabilities) * 4) AS graph_score
                       WHERE graph_score > 0 OR ($entities = [] AND $capabilities = [])
                       RETURN a.agent_key AS agent_key,
                              a.product AS product,
                              a.domain AS domain,
                              matched_entities,
                              matched_capabilities,
                              dependencies,
                              graph_score
                       ORDER BY graph_score DESC, a.agent_key ASC
                       LIMIT $limit';

            $rows = $this->neo4j->run($cypher, [
                'master' => CentralAgentRegistry::MASTER_AGENT_KEY,
                'product' => ($product !== null && $product !== '' && $product !== 'all') ? $product : null,
                'entities' => array_values($entities),
                'capabilities' => array_values($capabilities),
                'limit' => $limit,
            ]);

            $candidates = [];
            foreach ($rows as $row) {
                $candidates[] = [
                    'agent_key' => (string) $row->get('agent_key'),
                    'product' => (string) $row->get('product'),
                    'domain' => (string) $row->get('domain'),
                    'matched_entities' => $this->toArray($row->get('matched_entities')),
                    'matched_capabilities' => $this->toArray($row->get('matched_capabilities')),
                    'dependencies' => $this->toArray($row->get('dependencies')),
                    'graph_score' => (int) $row->get('graph_score'),
                ];
            }

            return ['knowledge_graph_used' => true, 'candidates' => $candidates, 'error' => null];
        } catch (Throwable $e) {
            return ['knowledge_graph_used' => false, 'candidates' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * Project an orchestration run, its DAG tasks, and handoff edges into Neo4j (tenant-pinned).
     *
     * @param  array<string, mixed>  $runState
     */
    public function recordRunGraph(array $runState, McpRequestContext $scope): bool
    {
        if ($this->neo4j === null) {
            return false;
        }

        try {
            $runRef = (string) ($runState['run_reference'] ?? '');
            if ($runRef === '') {
                return false;
            }

            $this->neo4j->run(
                'MERGE (r:OrchestrationRun {run_reference: $ref, sub_institute_id: $inst})
                 SET r.status = $status,
                     r.product = $product,
                     r.request = $request,
                     r.duration_ms = $duration_ms,
                     r.updated_at = datetime()',
                [
                    'ref' => $runRef,
                    'inst' => $scope->selectedInstituteId,
                    'status' => (string) ($runState['status'] ?? 'running'),
                    'product' => (string) ($runState['product'] ?? 'shared'),
                    'request' => mb_substr((string) ($runState['request'] ?? ''), 0, 500),
                    'duration_ms' => (int) ($runState['duration_ms'] ?? 0),
                ]
            );

            foreach ((array) ($runState['tasks'] ?? []) as $task) {
                $taskId = (string) ($task['task_id'] ?? '');
                $agentKey = (string) ($task['agent_key'] ?? '');
                if ($taskId === '') {
                    continue;
                }

                $this->neo4j->run(
                    'MATCH (r:OrchestrationRun {run_reference: $ref, sub_institute_id: $inst})
                     MERGE (t:OrchestrationTask {run_reference: $ref, task_id: $tid, sub_institute_id: $inst})
                     SET t.agent_key = $agent_key,
                         t.execution_mode = $mode,
                         t.wave = $wave,
                         t.status = $status,
                         t.duration_ms = $duration_ms
                     MERGE (r)-[:HAS_TASK]->(t)
                     WITH t
                     OPTIONAL MATCH (a:AiAgent {agent_key: $agent_key})
                     FOREACH (_ IN CASE WHEN a IS NOT NULL THEN [1] ELSE [] END |
                         MERGE (t)-[:EXECUTED_AGENT]->(a)
                     )',
                    [
                        'ref' => $runRef,
                        'inst' => $scope->selectedInstituteId,
                        'tid' => $taskId,
                        'agent_key' => $agentKey,
                        'mode' => (string) ($task['execution_mode'] ?? 'sequential'),
                        'wave' => (int) ($task['wave'] ?? 0),
                        'status' => (string) ($task['status'] ?? 'pending'),
                        'duration_ms' => (int) ($task['duration_ms'] ?? 0),
                    ]
                );

                foreach ((array) ($task['depends_on'] ?? []) as $depId) {
                    $this->neo4j->run(
                        'MATCH (t:OrchestrationTask {run_reference: $ref, task_id: $tid, sub_institute_id: $inst})
                         MATCH (d:OrchestrationTask {run_reference: $ref, task_id: $dep_id, sub_institute_id: $inst})
                         MERGE (t)-[:DEPENDS_ON]->(d)',
                        [
                            'ref' => $runRef,
                            'tid' => $taskId,
                            'dep_id' => (string) $depId,
                            'inst' => $scope->selectedInstituteId,
                        ]
                    );
                }
            }

            foreach ((array) ($runState['handoffs'] ?? []) as $handoff) {
                $this->neo4j->run(
                    'MATCH (fromT:OrchestrationTask {run_reference: $ref, task_id: $from_tid, sub_institute_id: $inst})
                     MATCH (toT:OrchestrationTask {run_reference: $ref, task_id: $to_tid, sub_institute_id: $inst})
                     MERGE (fromT)-[h:HANDED_OFF_TO {handoff_id: $hid}]->(toT)
                     SET h.from_agent = $from_agent,
                         h.to_agent = $to_agent,
                         h.at = $at',
                    [
                        'ref' => $runRef,
                        'inst' => $scope->selectedInstituteId,
                        'from_tid' => (string) ($handoff['from_task_id'] ?? ''),
                        'to_tid' => (string) ($handoff['to_task_id'] ?? ''),
                        'hid' => (string) ($handoff['handoff_id'] ?? ''),
                        'from_agent' => (string) ($handoff['from_agent'] ?? ''),
                        'to_agent' => (string) ($handoff['to_agent'] ?? ''),
                        'at' => (string) ($handoff['at'] ?? now()->toIso8601String()),
                    ]
                );
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('OrchestrationGraphService::recordRunGraph failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Read back the Neo4j orchestration subgraph for a run (tenant-pinned).
     *
     * @return array{knowledge_graph_used:bool, nodes:array<int,array<string,mixed>>, edges:array<int,array<string,mixed>>}
     */
    public function readRunGraph(string $runReference, int $subInstituteId): array
    {
        if ($this->neo4j === null) {
            return ['knowledge_graph_used' => false, 'nodes' => [], 'edges' => []];
        }

        try {
            $rows = $this->neo4j->run(
                'MATCH (r:OrchestrationRun {run_reference: $ref, sub_institute_id: $inst})-[:HAS_TASK]->(t:OrchestrationTask)
                 OPTIONAL MATCH (t)-[dep:DEPENDS_ON]->(d:OrchestrationTask {run_reference: $ref, sub_institute_id: $inst})
                 OPTIONAL MATCH (t)-[ho:HANDED_OFF_TO]->(toT:OrchestrationTask {run_reference: $ref, sub_institute_id: $inst})
                 RETURN t.task_id AS task_id, t.agent_key AS agent_key, t.status AS status, t.wave AS wave,
                        collect(DISTINCT d.task_id) AS depends_on,
                        collect(DISTINCT toT.task_id) AS handed_off_to',
                ['ref' => $runReference, 'inst' => $subInstituteId]
            );

            $nodes = [];
            $edges = [];

            foreach ($rows as $row) {
                $tid = (string) $row->get('task_id');
                $nodes[] = [
                    'task_id' => $tid,
                    'agent_key' => (string) $row->get('agent_key'),
                    'status' => (string) $row->get('status'),
                    'wave' => (int) $row->get('wave'),
                ];
                foreach ($this->toArray($row->get('depends_on')) as $depId) {
                    $edges[] = ['from' => $tid, 'to' => $depId, 'type' => 'DEPENDS_ON'];
                }
                foreach ($this->toArray($row->get('handed_off_to')) as $toTid) {
                    $edges[] = ['from' => $tid, 'to' => $toTid, 'type' => 'HANDED_OFF_TO'];
                }
            }

            return ['knowledge_graph_used' => true, 'nodes' => $nodes, 'edges' => $edges];
        } catch (Throwable) {
            return ['knowledge_graph_used' => false, 'nodes' => [], 'edges' => []];
        }
    }

    /**
     * @return array<int, string>
     */
    private function toArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }

        if ($value instanceof \Traversable) {
            $out = [];
            foreach ($value as $item) {
                $out[] = (string) $item;
            }

            return $out;
        }

        return [];
    }
}
