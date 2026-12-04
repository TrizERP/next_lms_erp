<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Durable + real-time state store for Master AI Orchestration runs.
 *
 * Uses existing `workflow_runs`, `workflow_steps`, `ai_audit_logs`, and `Cache`
 * with zero unnecessary migrations, strictly pinned to `$scope->selectedInstituteId`.
 */
final class OrchestrationRunStore
{
    private const CACHE_TTL_SECONDS = 7200;

    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly AiAuditLogger $audit,
    ) {
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function openRun(
        string $requestText,
        McpRequestContext $scope,
        array $plan,
        string $product = 'shared'
    ): array {
        $this->registry->ensureOrchestratorRegistered();

        $runRef = 'ORCH-' . strtoupper(Str::random(8)) . '-' . time();
        $now = now()->toIso8601String();

        $tasks = [];
        foreach ((array) ($plan['tasks'] ?? []) as $idx => $task) {
            $tasks[$task['task_id']] = [
                'task_id' => $task['task_id'],
                'sequence' => $idx + 1,
                'agent_key' => $task['agent_key'],
                'agent_name' => $task['agent_name'] ?? $task['agent_key'],
                'product' => $task['product'] ?? 'k12',
                'module' => $task['module'] ?? '',
                'execution_mode' => $task['execution_mode'] ?? 'sequential',
                'depends_on' => $task['depends_on'] ?? [],
                'condition' => $task['condition'] ?? [],
                'wave' => null,
                'status' => 'pending',
                'summary' => null,
                'result' => [],
                'agent_run_id' => null,
                'counters' => [],
                'error' => null,
                'attempts' => 0,
                'started_at' => null,
                'finished_at' => null,
                'duration_ms' => null,
            ];
        }

        $workflowRunId = $this->insertWorkflowRun($runRef, $requestText, $scope, $plan, $product);
        $stepIds = $this->insertWorkflowSteps($workflowRunId, $tasks);

        foreach ($stepIds as $tid => $sid) {
            if (isset($tasks[$tid])) {
                $tasks[$tid]['workflow_step_id'] = $sid;
            }
        }

        $state = [
            'run_reference' => $runRef,
            'workflow_run_id' => $workflowRunId,
            'sub_institute_id' => $scope->selectedInstituteId,
            'initiated_by' => $scope->userId,
            'actor_role' => $scope->role,
            'product' => $product,
            'request' => $requestText,
            'mode' => $plan['mode'] ?? 'auto_decomposed',
            'knowledge_graph_used' => (bool) ($plan['knowledge_graph_used'] ?? false),
            'neo4j_projected' => false,
            'selection_rationale' => $plan['selection_rationale'] ?? [],
            'rejected_candidates' => $plan['rejected_candidates'] ?? [],
            'status' => 'running',
            'current_wave' => 0,
            'tasks' => $tasks,
            'waves' => [],
            'handoffs' => [],
            'logs' => [
                [
                    'at' => $now,
                    'level' => 'info',
                    'event' => 'orchestration.run.started',
                    'message' => sprintf('Orchestration run %s started with %d task(s).', $runRef, count($tasks)),
                ],
            ],
            'errors' => [],
            'summary' => null,
            'aggregated_results' => [],
            'started_at' => $now,
            'finished_at' => null,
            'duration_ms' => null,
        ];

        $this->cacheState($state);
        $this->indexRun($scope->selectedInstituteId, $runRef);

        $this->audit->record('orchestration.run.started', $scope, [
            'actor_type' => 'agent',
            'actor_label' => 'Master AI Orchestration Agent',
            'related_type' => 'workflow_runs',
            'related_id' => $workflowRunId,
            'knowledge_graph_used' => $state['knowledge_graph_used'],
            'message' => sprintf('Orchestration %s started (%d tasks).', $runRef, count($tasks)),
            'payload' => [
                'run_reference' => $runRef,
                'product' => $product,
                'request' => $requestText,
                'tasks' => array_keys($tasks),
            ],
        ]);

        return $state;
    }

    public function updateTask(array &$state, string $taskId, array $patch, McpRequestContext $scope): void
    {
        if (! isset($state['tasks'][$taskId])) {
            return;
        }

        $state['tasks'][$taskId] = array_merge($state['tasks'][$taskId], $patch);
        $task = $state['tasks'][$taskId];

        if (! empty($task['workflow_step_id']) && Schema::hasTable('workflow_steps')) {
            try {
                DB::table('workflow_steps')
                    ->where('id', (int) $task['workflow_step_id'])
                    ->update(array_filter([
                        'status' => $this->mapStepStatus((string) $task['status']),
                        'output' => $task['result'] !== [] ? json_encode([
                            'summary' => $task['summary'],
                            'result' => $task['result'],
                            'counters' => $task['counters'],
                            'agent_run_id' => $task['agent_run_id'],
                        ]) : null,
                        'error_message' => $task['error'],
                        'attempt' => (int) ($task['attempts'] ?? 0),
                        'started_at' => $task['started_at'] ? date('Y-m-d H:i:s', strtotime((string) $task['started_at'])) : null,
                        'finished_at' => $task['finished_at'] ? date('Y-m-d H:i:s', strtotime((string) $task['finished_at'])) : null,
                        'duration_ms' => $task['duration_ms'],
                        'updated_at' => now(),
                    ], static fn ($v) => $v !== null));
            } catch (Throwable) {
            }
        }

        $this->cacheState($state);
    }

    public function recordHandoff(array &$state, array $handoff, McpRequestContext $scope): void
    {
        $state['handoffs'][] = $handoff;
        $state['logs'][] = [
            'at' => $handoff['at'] ?? now()->toIso8601String(),
            'level' => 'info',
            'event' => 'orchestration.handoff',
            'message' => sprintf(
                'Handoff %s (%s) -> %s (%s).',
                $handoff['from_agent'] ?? '',
                $handoff['from_task_id'] ?? '',
                $handoff['to_agent'] ?? '',
                $handoff['to_task_id'] ?? ''
            ),
            'meta' => $handoff,
        ];

        $this->audit->record('orchestration.handoff', $scope, [
            'actor_type' => 'agent',
            'actor_label' => (string) ($handoff['from_agent'] ?? 'orchestrator'),
            'related_type' => 'workflow_runs',
            'related_id' => $state['workflow_run_id'] ?? null,
            'message' => sprintf('Handoff %s -> %s', $handoff['from_agent'] ?? '', $handoff['to_agent'] ?? ''),
            'payload' => ['run_reference' => $state['run_reference']] + $handoff,
        ]);

        $this->cacheState($state);
    }

    public function appendLog(array &$state, string $level, string $event, string $message, array $meta = []): void
    {
        $state['logs'][] = [
            'at' => now()->toIso8601String(),
            'level' => $level,
            'event' => $event,
            'message' => $message,
            'meta' => $meta,
        ];

        if ($level === 'error') {
            $state['errors'][] = [
                'at' => now()->toIso8601String(),
                'event' => $event,
                'message' => $message,
                'meta' => $meta,
            ];
        }

        $this->cacheState($state);
    }

    public function closeRun(array &$state, McpRequestContext $scope): void
    {
        $state['finished_at'] = now()->toIso8601String();
        $this->cacheState($state);

        if (! empty($state['workflow_run_id']) && Schema::hasTable('workflow_runs')) {
            try {
                DB::table('workflow_runs')
                    ->where('id', (int) $state['workflow_run_id'])
                    ->where('sub_institute_id', $scope->selectedInstituteId)
                    ->update([
                        'status' => $this->mapRunStatus((string) $state['status']),
                        'current_step_key' => null,
                        'state' => json_encode($state),
                        'error_message' => $state['errors'] === [] ? null : implode('; ', array_column($state['errors'], 'message')),
                        'finished_at' => now(),
                        'updated_at' => now(),
                    ]);
            } catch (Throwable) {
            }
        }

        $this->audit->record('orchestration.run.completed', $scope, [
            'actor_type' => 'agent',
            'actor_label' => 'Master AI Orchestration Agent',
            'related_type' => 'workflow_runs',
            'related_id' => $state['workflow_run_id'] ?? null,
            'outcome' => $state['status'] === 'failed' ? 'failure' : 'success',
            'duration_ms' => $state['duration_ms'] ?? null,
            'knowledge_graph_used' => (bool) ($state['knowledge_graph_used'] ?? false),
            'message' => (string) ($state['summary'] ?? 'Orchestration run finished.'),
            'payload' => [
                'run_reference' => $state['run_reference'],
                'status' => $state['status'],
                'waves' => count((array) ($state['waves'] ?? [])),
                'handoffs' => count((array) ($state['handoffs'] ?? [])),
                'errors' => $state['errors'] ?? [],
            ],
        ]);
    }

    public function find(string $runReference, int $subInstituteId): ?array
    {
        $cached = Cache::get($this->cacheKey($subInstituteId, $runReference));
        if (is_array($cached) && (int) ($cached['sub_institute_id'] ?? 0) === $subInstituteId) {
            return $cached;
        }

        if (! Schema::hasTable('workflow_runs')) {
            return null;
        }

        $row = DB::table('workflow_runs')
            ->where('run_reference', $runReference)
            ->where('sub_institute_id', $subInstituteId)
            ->where('workflow_key', CentralAgentRegistry::MASTER_AGENT_KEY)
            ->first();

        if (! $row) {
            return null;
        }

        $decoded = json_decode((string) $row->state, true);
        if (is_array($decoded) && isset($decoded['run_reference'])) {
            return $decoded;
        }

        return [
            'run_reference' => $row->run_reference,
            'workflow_run_id' => (int) $row->id,
            'sub_institute_id' => (int) $row->sub_institute_id,
            'status' => $row->status,
            'started_at' => $row->started_at,
            'finished_at' => $row->finished_at,
            'error_message' => $row->error_message,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRuns(int $subInstituteId, int $limit = 30): array
    {
        $out = [];
        $seen = [];

        if (Schema::hasTable('workflow_runs')) {
            $rows = DB::table('workflow_runs')
                ->where('sub_institute_id', $subInstituteId)
                ->where('workflow_key', CentralAgentRegistry::MASTER_AGENT_KEY)
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            foreach ($rows as $row) {
                $seen[$row->run_reference] = true;
                $state = json_decode((string) $row->state, true);
                $out[] = [
                    'run_reference' => $row->run_reference,
                    'workflow_run_id' => (int) $row->id,
                    'status' => $row->status,
                    'product' => is_array($state) ? ($state['product'] ?? 'shared') : 'shared',
                    'request' => is_array($state) ? ($state['request'] ?? '') : '',
                    'task_count' => is_array($state) ? count((array) ($state['tasks'] ?? [])) : 0,
                    'handoff_count' => is_array($state) ? count((array) ($state['handoffs'] ?? [])) : 0,
                    'knowledge_graph_used' => is_array($state) ? (bool) ($state['knowledge_graph_used'] ?? false) : false,
                    'summary' => is_array($state) ? ($state['summary'] ?? null) : null,
                    'duration_ms' => is_array($state) ? ($state['duration_ms'] ?? null) : null,
                    'started_at' => $row->started_at,
                    'finished_at' => $row->finished_at,
                    'error_message' => $row->error_message,
                ];
            }
        }

        // Include any in-flight cached runs not yet flushed or when DB is unavailable
        $index = Cache::get($this->indexKey($subInstituteId), []);
        foreach (array_reverse(is_array($index) ? $index : []) as $ref) {
            if (isset($seen[$ref])) {
                continue;
            }
            $state = $this->find((string) $ref, $subInstituteId);
            if ($state !== null) {
                $out[] = [
                    'run_reference' => $state['run_reference'],
                    'workflow_run_id' => $state['workflow_run_id'] ?? null,
                    'status' => $state['status'] ?? 'running',
                    'product' => $state['product'] ?? 'shared',
                    'request' => $state['request'] ?? '',
                    'task_count' => count((array) ($state['tasks'] ?? [])),
                    'handoff_count' => count((array) ($state['handoffs'] ?? [])),
                    'knowledge_graph_used' => (bool) ($state['knowledge_graph_used'] ?? false),
                    'summary' => $state['summary'] ?? null,
                    'duration_ms' => $state['duration_ms'] ?? null,
                    'started_at' => $state['started_at'] ?? null,
                    'finished_at' => $state['finished_at'] ?? null,
                    'error_message' => null,
                ];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return array_slice($out, 0, $limit);
    }

    private function cacheState(array $state): void
    {
        Cache::put(
            $this->cacheKey((int) $state['sub_institute_id'], (string) $state['run_reference']),
            $state,
            self::CACHE_TTL_SECONDS
        );
    }

    private function indexRun(int $subInstituteId, string $runRef): void
    {
        $key = $this->indexKey($subInstituteId);
        $list = Cache::get($key, []);
        $list = is_array($list) ? $list : [];
        $list[] = $runRef;
        Cache::put($key, array_slice(array_values(array_unique($list)), -100), self::CACHE_TTL_SECONDS);
    }

    private function cacheKey(int $inst, string $ref): string
    {
        return "orchestration_run:{$inst}:{$ref}";
    }

    private function indexKey(int $inst): string
    {
        return "orchestration_runs_index:{$inst}";
    }

    private function insertWorkflowRun(
        string $runRef,
        string $requestText,
        McpRequestContext $scope,
        array $plan,
        string $product
    ): ?int {
        if (! Schema::hasTable('workflow_runs') || ! Schema::hasTable('workflow_definitions')) {
            return null;
        }

        try {
            $def = DB::table('workflow_definitions')
                ->where('workflow_key', CentralAgentRegistry::MASTER_AGENT_KEY)
                ->first();

            if (! $def) {
                return null;
            }

            return (int) DB::table('workflow_runs')->insertGetId([
                'run_reference' => $runRef,
                'definition_id' => (int) $def->id,
                'version_id' => (int) ($def->active_version_id ?: 1),
                'workflow_key' => CentralAgentRegistry::MASTER_AGENT_KEY,
                'trigger_type' => 'coordinator',
                'input' => json_encode(['request' => $requestText, 'product' => $product, 'plan' => $plan]),
                'state' => json_encode(['status' => 'running']),
                'current_step_key' => 'orchestrate',
                'status' => 'running',
                'attempt' => 1,
                'started_at' => now(),
                'initiated_by' => $scope->userId,
                'sub_institute_id' => $scope->selectedInstituteId,
                'client_id' => $scope->clientId,
                'academic_year' => $scope->academicYear,
                'term_id' => $scope->termId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $tasks
     * @return array<string, int>
     */
    private function insertWorkflowSteps(?int $runId, array $tasks): array
    {
        if ($runId === null || ! Schema::hasTable('workflow_steps')) {
            return [];
        }

        $ids = [];
        try {
            foreach ($tasks as $tid => $task) {
                $ids[$tid] = (int) DB::table('workflow_steps')->insertGetId([
                    'run_id' => $runId,
                    'step_key' => mb_substr($tid, 0, 100),
                    'step_type' => 'agent',
                    'label' => mb_substr((string) ($task['agent_name'] ?? $task['agent_key']), 0, 200),
                    'sequence' => (int) ($task['sequence'] ?? 1),
                    'input' => json_encode([
                        'agent_key' => $task['agent_key'],
                        'execution_mode' => $task['execution_mode'],
                        'depends_on' => $task['depends_on'],
                    ]),
                    'config' => json_encode($task['condition'] ?? []),
                    'status' => 'pending',
                    'attempt' => 0,
                    'max_retries' => (int) ($task['max_retries'] ?? 0),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        } catch (Throwable) {
            return [];
        }

        return $ids;
    }

    private function mapStepStatus(string $status): string
    {
        return match ($status) {
            'completed', 'completed_no_action' => 'completed',
            'running' => 'running',
            'skipped', 'blocked_by_dependency' => 'skipped',
            'failed', 'rejected', 'timed_out' => 'failed',
            default => 'pending',
        };
    }

    private function mapRunStatus(string $status): string
    {
        return match ($status) {
            'completed', 'completed_with_warnings', 'partial' => 'completed',
            'failed' => 'failed',
            'cancelled' => 'cancelled',
            default => 'running',
        };
    }
}

