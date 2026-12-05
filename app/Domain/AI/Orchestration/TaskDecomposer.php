<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use InvalidArgumentException;

/**
 * Decomposes complex requests into a validated DAG of agent sub-tasks
 * supporting sequential, parallel, conditional, and dependency-based execution.
 */
final class TaskDecomposer
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly AgentSelector $selector,
    ) {
    }

    /**
     * Build an execution DAG from either:
     *   - Explicit `tasks` supplied by the caller (custom sequential/parallel/conditional DAG), OR
     *   - A natural-language `request` decomposed via Neo4j + CentralAgentRegistry selection.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *   mode: string,
     *   knowledge_graph_used: bool,
     *   selection_rationale: array<int, array<string, mixed>>,
     *   rejected_candidates: array<int, array<string, mixed>>,
     *   tasks: array<int, array<string, mixed>>
     * }
     */
    public function decompose(
        string $request,
        McpRequestContext $scope,
        array $options = []
    ): array {
        $product = isset($options['product']) ? (string) $options['product'] : null;
        $explicitTasks = is_array($options['tasks'] ?? null) ? $options['tasks'] : [];
        $sharedInput = is_array($options['input'] ?? null) ? $options['input'] : [];

        if ($explicitTasks !== []) {
            $normalized = $this->normalizeExplicitTasks($explicitTasks, $scope, $sharedInput);
            $this->validateDag($normalized);

            return [
                'mode' => 'explicit_dag',
                'knowledge_graph_used' => false,
                'selection_rationale' => array_map(
                    static fn (array $t) => [
                        'agent_key' => $t['agent_key'],
                        'task_id' => $t['task_id'],
                        'reason' => 'explicitly_specified',
                    ],
                    $normalized
                ),
                'rejected_candidates' => [],
                'tasks' => $normalized,
            ];
        }

        $selection = $this->selector->select(
            $request,
            $scope,
            $product,
            (array) ($options['entities'] ?? []),
            (array) ($options['capabilities'] ?? []),
            (int) ($options['max_agents'] ?? 6)
        );

        $selected = $selection['selected'];
        $tasks = [];
        $agentToTaskId = [];

        foreach ($selected as $idx => $item) {
            /** @var AgentDescriptor $descriptor */
            $descriptor = $item['descriptor'];
            $taskId = 'task_' . ($idx + 1) . '_' . preg_replace('/[^a-z0-9_]+/i', '_', $descriptor->key);
            $agentToTaskId[$descriptor->key] = $taskId;

            $tasks[] = [
                'task_id' => $taskId,
                'agent_key' => $descriptor->key,
                'agent_name' => $descriptor->name,
                'product' => $descriptor->product,
                'module' => $descriptor->module,
                'execution_mode' => 'parallel',
                'depends_on' => [],
                'condition' => [],
                'input' => $sharedInput,
                'input_mapping' => [],
                'required' => true,
                // null = the platform default (config ai.orchestration.retry.default_retries)
                'max_retries' => null,
                'score' => $item['score'],
                'reasons' => $item['reasons'],
                'descriptor_dependencies' => $item['graph_dependencies'] ?? $descriptor->dependencies,
            ];
        }

        // Wire declared dependencies between selected agents automatically (dependency-based DAG!).
        foreach ($tasks as &$task) {
            $deps = [];
            foreach ($task['descriptor_dependencies'] as $depAgentKey) {
                if (isset($agentToTaskId[$depAgentKey]) && $agentToTaskId[$depAgentKey] !== $task['task_id']) {
                    $deps[] = $agentToTaskId[$depAgentKey];
                }
            }

            if ($deps !== []) {
                $task['depends_on'] = array_values(array_unique($deps));
                $task['execution_mode'] = 'sequential';
                $task['input_mapping'] = $this->defaultInputMapping($deps);
            }
            unset($task['descriptor_dependencies']);
        }
        unset($task);

        // If 2+ tasks exist and any task is a cross-module synthesizer (like brain:cross_module),
        // make it depend on all upstream domain collectors so it synthesizes their results!
        $collectorTaskIds = [];
        $synthesizerIndices = [];
        foreach ($tasks as $idx => $task) {
            if (in_array($task['agent_key'], ['brain:cross_module', 'brain:execution_center'], true)) {
                $synthesizerIndices[] = $idx;
            } else {
                $collectorTaskIds[] = $task['task_id'];
            }
        }
        if ($collectorTaskIds !== [] && $synthesizerIndices !== []) {
            foreach ($synthesizerIndices as $idx) {
                $tasks[$idx]['depends_on'] = array_values(array_unique(array_merge($tasks[$idx]['depends_on'], $collectorTaskIds)));
                $tasks[$idx]['execution_mode'] = 'sequential';
                $tasks[$idx]['input_mapping'] = $this->defaultInputMapping($tasks[$idx]['depends_on']);
            }
        }

        // If the request specifically asks for conditional escalation (e.g., "if ... then ..."),
        // attach a safe conditional flag when downstream predictive/follow-up tasks depend on upstream detections.
        if (preg_match('/\b(if|when|whenever|only if)\b/i', $request) && count($tasks) >= 2) {
            $tasks = $this->applyConditionalChain($tasks);
        }

        if ($tasks !== []) {
            $this->validateDag($tasks);
        }

        $rationale = array_map(
            static fn (array $t) => [
                'task_id' => $t['task_id'],
                'agent_key' => $t['agent_key'],
                'product' => $t['product'],
                'score' => $t['score'] ?? null,
                'reasons' => $t['reasons'] ?? [],
                'depends_on' => $t['depends_on'],
                'execution_mode' => $t['execution_mode'],
            ],
            $tasks
        );

        return [
            'mode' => 'auto_decomposed',
            'knowledge_graph_used' => $selection['knowledge_graph_used'],
            'selection_rationale' => $rationale,
            'rejected_candidates' => $selection['rejected'],
            'tasks' => $tasks,
        ];
    }

    /**
     * Turn "if ... then ..." wording into a conditional chain between the independent (root) tasks only.
     *
     * Each root task after the first waits for the previous ROOT task and runs only if it completed. Tasks that already
     * have dependencies (synthesizers, graph-declared dependants) are left alone: chaining them to their list
     * neighbour used to point an upstream collector at a downstream synthesizer and create a cycle, which made every
     * "if ..." request fail at planning. Roots never depend on each other, so the chain cannot loop. If the result is
     * still not a valid DAG, the original plan is returned unchanged.
     *
     * @param  array<int, array<string, mixed>>  $tasks
     * @return array<int, array<string, mixed>>
     */
    public function applyConditionalChain(array $tasks): array
    {
        $original = $tasks;
        $prevRootId = null;

        foreach ($tasks as $i => $task) {
            if (($task['depends_on'] ?? []) !== []) {
                continue;
            }
            if ($prevRootId !== null) {
                $tasks[$i]['depends_on'] = [$prevRootId];
                $tasks[$i]['execution_mode'] = 'conditional';
                $tasks[$i]['condition'] = [
                    ['field' => "tasks.{$prevRootId}.status", 'operator' => 'eq', 'value' => 'completed'],
                ];
            }
            $prevRootId = $task['task_id'];
        }

        try {
            $this->validateDag($tasks);
        } catch (InvalidArgumentException) {
            return $original;
        }

        return $tasks;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawTasks
     * @param  array<string, mixed>  $sharedInput
     * @return array<int, array<string, mixed>>
     */
    private function normalizeExplicitTasks(array $rawTasks, McpRequestContext $scope, array $sharedInput): array
    {
        $out = [];
        $seenIds = [];

        foreach ($rawTasks as $idx => $raw) {
            if (! is_array($raw)) {
                throw new InvalidArgumentException("Task at index {$idx} must be an object.");
            }

            $agentKey = trim((string) ($raw['agent_key'] ?? ''));
            if ($agentKey === '') {
                throw new InvalidArgumentException("Task at index {$idx} is missing agent_key.");
            }

            if ($agentKey === CentralAgentRegistry::MASTER_AGENT_KEY) {
                throw new InvalidArgumentException('The master orchestrator cannot invoke itself recursively.');
            }

            $descriptor = $this->registry->find($agentKey, $scope->selectedInstituteId);
            if (! $descriptor) {
                throw new InvalidArgumentException("Unknown agent '{$agentKey}' in Central Agent Registry.");
            }
            if (! $descriptor->available) {
                throw new InvalidArgumentException("Agent '{$agentKey}' is unavailable: " . ($descriptor->unavailableReason ?? 'unavailable'));
            }
            if (! $descriptor->permitsRole($scope->role)) {
                throw new InvalidArgumentException("Role '{$scope->role}' is not permitted to invoke agent '{$agentKey}'.");
            }

            $taskId = trim((string) ($raw['task_id'] ?? ('task_' . ($idx + 1))));
            if (isset($seenIds[$taskId])) {
                throw new InvalidArgumentException("Duplicate task_id '{$taskId}'.");
            }
            $seenIds[$taskId] = true;

            $mode = strtolower((string) ($raw['execution_mode'] ?? ($raw['depends_on'] ?? [] ? 'sequential' : 'parallel')));
            if (! in_array($mode, ['sequential', 'parallel', 'conditional'], true)) {
                $mode = 'sequential';
            }

            $taskInput = is_array($raw['input'] ?? null) ? $raw['input'] : [];
            $mergedInput = array_merge($sharedInput, $taskInput);

            $out[] = [
                'task_id' => $taskId,
                'agent_key' => $descriptor->key,
                'agent_name' => $descriptor->name,
                'product' => $descriptor->product,
                'module' => $descriptor->module,
                'execution_mode' => $mode,
                'depends_on' => array_values(array_filter(array_map('strval', (array) ($raw['depends_on'] ?? [])), 'strlen')),
                'condition' => is_array($raw['condition'] ?? null) ? $raw['condition'] : [],
                'input' => $mergedInput,
                'input_mapping' => is_array($raw['input_mapping'] ?? null) ? $raw['input_mapping'] : [],
                'required' => (bool) ($raw['required'] ?? true),
                'reason' => isset($raw['reason']) ? mb_substr((string) $raw['reason'], 0, 240) : null,
                'max_retries' => isset($raw['max_retries']) ? max(0, min((int) $raw['max_retries'], 3)) : null,
            ];
        }

        return $out;
    }

    /**
     * Validate that every dependency exists and the task graph is acyclic (Kahn's algorithm).
     *
     * @param  array<int, array<string, mixed>>  $tasks
     */
    public function validateDag(array $tasks): void
    {
        $byId = [];
        $inDegree = [];
        $children = [];

        foreach ($tasks as $t) {
            $id = $t['task_id'];
            $byId[$id] = $t;
            $inDegree[$id] = 0;
            $children[$id] = [];
        }

        foreach ($tasks as $t) {
            $id = $t['task_id'];
            foreach ($t['depends_on'] as $dep) {
                if (! isset($byId[$dep])) {
                    throw new InvalidArgumentException("Task '{$id}' depends on unknown task '{$dep}'.");
                }
                if ($dep === $id) {
                    throw new InvalidArgumentException("Task '{$id}' cannot depend on itself.");
                }
                $inDegree[$id]++;
                $children[$dep][] = $id;
            }
        }

        $queue = [];
        foreach ($inDegree as $id => $deg) {
            if ($deg === 0) {
                $queue[] = $id;
            }
        }

        $visited = 0;
        while ($queue !== []) {
            $cur = array_shift($queue);
            $visited++;
            foreach ($children[$cur] as $child) {
                $inDegree[$child]--;
                if ($inDegree[$child] === 0) {
                    $queue[] = $child;
                }
            }
        }

        if ($visited !== count($tasks)) {
            throw new InvalidArgumentException('Task dependency graph contains a cycle.');
        }
    }

    /**
     * @param  array<int, string>  $depTaskIds
     * @return array<string, string>
     */
    private function defaultInputMapping(array $depTaskIds): array
    {
        $mapping = [];
        foreach ($depTaskIds as $depId) {
            $mapping['upstream_' . $depId] = "tasks.{$depId}.summary";
        }

        return $mapping;
    }
}
