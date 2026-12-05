<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Services\Mcp\McpRequestContext;
use Throwable;

/**
 * Turns a user's goal into a dependency-aware plan over the registered specialist agents, using the model the
 * `agent_reasoning` AI module is configured for (provider, model and key all come from the AI Control Plane).
 *
 * The model proposes; the code disposes. What a plan can name is limited before the model is asked, and what it
 * returns is validated again afterwards:
 *
 *   - only agents the CALLER may use (available, role permitted) are put in front of the model, and an agent that can
 *     execute actions is never offered, so a goal can read and analyse but cannot start a write on its own;
 *   - an unknown agent, a missing dependency, a duplicate or an over-long plan is dropped, never executed;
 *   - `persist` (the switch that makes a pipeline save its output) is removed from every model-supplied input.
 *
 * With no model configured, or an unusable answer, the plan is empty and the caller falls back to the rule-based
 * decomposer, so goal mode degrades to the earlier behaviour instead of failing.
 */
class GoalPlanner
{
    /** Input keys a model may never set: they switch an agent from reading to writing. */
    public const FORBIDDEN_INPUT = ['persist', 'apply', 'execute', 'send', 'confirm', 'approve'];

    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly AiModelClientFactory $clients,
        private readonly OrchestrationPolicy $policy,
    ) {
    }

    /**
     * @return array{source: string, intent: string, tasks: array<int, array<string, mixed>>, refusal: string|null, note: string|null}
     */
    public function plan(string $goal, McpRequestContext $scope, ?string $moduleKey = null, ?int $runId = null): array
    {
        $catalog = $this->catalog($scope);
        if ($catalog === []) {
            return $this->empty('No agent is available to this role.');
        }

        try {
            $client = $this->clients->for($this->policy->goalModule(), $scope->selectedInstituteId, $moduleKey);
            if (! $client->isConfigured()) {
                return $this->empty('No model is configured for goal planning.');
            }

            $raw = OrchestrationUsageContext::within($runId, $scope->userId, 'orchestration.goal.plan', fn () => $client->json([
                ['role' => 'system', 'content' => $this->system($catalog)],
                ['role' => 'user', 'content' => "Goal:\n" . $goal],
            ], null, 1200));
        } catch (Throwable $e) {
            return $this->empty('The planning model failed: ' . $e->getMessage());
        }

        if (! is_array($raw)) {
            return $this->empty('The planning model returned nothing usable.');
        }

        return self::validate($raw, array_keys($catalog), $this->policy->goalMaxTasks());
    }

    /**
     * Agents this caller may have planned for them: key => descriptor facts shown to the model.
     *
     * @return array<string, array<string, mixed>>
     */
    public function catalog(McpRequestContext $scope): array
    {
        $out = [];
        foreach ($this->registry->all($scope->selectedInstituteId) as $d) {
            if ($d->key === CentralAgentRegistry::MASTER_AGENT_KEY || ! $d->available || $d->mayExecuteActions || ! $d->permitsRole($scope->role)) {
                continue;
            }
            $out[$d->key] = [
                'name' => $d->name,
                'purpose' => mb_substr($d->purpose, 0, 160),
                'capabilities' => array_slice($d->capabilities, 0, 5),
            ];
        }

        return $out;
    }

    /**
     * Validate a model's plan. Pure: no model, no registry, no database.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<int, string>  $catalogKeys
     * @return array{source: string, intent: string, tasks: array<int, array<string, mixed>>, refusal: string|null, note: string|null}
     */
    public static function validate(array $raw, array $catalogKeys, int $maxTasks): array
    {
        $intent = mb_substr(trim((string) ($raw['intent'] ?? '')), 0, 300);
        $refusal = isset($raw['refusal']) && is_string($raw['refusal']) && trim($raw['refusal']) !== '' ? trim($raw['refusal']) : null;
        if (($raw['can_answer'] ?? true) === false && $refusal === null) {
            $refusal = 'The goal cannot be answered with the available agents.';
        }

        $tasks = [];
        $ids = [];
        $seen = [];
        foreach ((array) ($raw['tasks'] ?? []) as $t) {
            if (! is_array($t) || count($tasks) >= $maxTasks) {
                continue;
            }
            $key = trim((string) ($t['agent_key'] ?? ''));
            if (! in_array($key, $catalogKeys, true)) {
                continue;
            }
            $id = preg_replace('/[^a-z0-9_]+/i', '_', (string) ($t['task_id'] ?? ('t' . (count($tasks) + 1))));
            $id = $id === '' || isset($ids[$id]) ? 't' . (count($tasks) + 1) : $id;
            $input = self::cleanInput((array) ($t['input'] ?? []));

            $sig = WorkflowOrchestrator::signature($key, $input);
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            $ids[$id] = true;

            $tasks[] = [
                'task_id' => $id,
                'agent_key' => $key,
                'depends_on' => array_values(array_map('strval', (array) ($t['depends_on'] ?? []))),
                'input' => $input,
                'reason' => mb_substr((string) ($t['reason'] ?? ''), 0, 240),
            ];
        }

        // A dependency must name a task that survived; anything else is dropped, and a cycle is broken by dropping all
        // edges (independent tasks are always safe to run).
        foreach ($tasks as $i => $t) {
            $tasks[$i]['depends_on'] = array_values(array_filter($t['depends_on'], static fn (string $d) => isset($ids[$d]) && $d !== $t['task_id']));
        }
        if (self::hasCycle($tasks)) {
            foreach ($tasks as $i => $_) {
                $tasks[$i]['depends_on'] = [];
            }
        }

        return ['source' => 'llm', 'intent' => $intent, 'tasks' => $tasks, 'refusal' => $refusal, 'note' => null];
    }

    /** Remove every key a model may not set, at any depth of the top two levels. @param array<string, mixed> $input */
    public static function cleanInput(array $input): array
    {
        $out = [];
        foreach ($input as $k => $v) {
            if (in_array(strtolower((string) $k), self::FORBIDDEN_INPUT, true)) {
                continue;
            }
            $out[$k] = is_array($v) ? self::cleanInput($v) : $v;
        }

        return $out;
    }

    /** @param array<int, array<string, mixed>> $tasks */
    public static function hasCycle(array $tasks): bool
    {
        $deps = [];
        foreach ($tasks as $t) {
            $deps[$t['task_id']] = $t['depends_on'];
        }
        $state = [];
        $visit = function (string $n) use (&$visit, &$state, $deps): bool {
            if (($state[$n] ?? 0) === 1) {
                return true;
            }
            if (($state[$n] ?? 0) === 2) {
                return false;
            }
            $state[$n] = 1;
            foreach ($deps[$n] ?? [] as $d) {
                if ($visit($d)) {
                    return true;
                }
            }
            $state[$n] = 2;

            return false;
        };
        foreach (array_keys($deps) as $n) {
            if ($visit((string) $n)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{source: string, intent: string, tasks: array<int, mixed>, refusal: string|null, note: string|null} */
    private function empty(string $note): array
    {
        return ['source' => 'rules', 'intent' => '', 'tasks' => [], 'refusal' => null, 'note' => $note];
    }

    /** @param array<string, array<string, mixed>> $catalog */
    private function system(array $catalog): string
    {
        $lines = [];
        foreach ($catalog as $key => $a) {
            $lines[] = sprintf('- %s: %s (%s). Does: %s', $key, $a['name'], implode(', ', $a['capabilities']) ?: 'general', $a['purpose']);
        }
        $max = $this->policy->goalMaxTasks();

        return "You plan work for a school ERP's specialist read-only analysis agents.\n"
            . "Break the user's goal into the smallest set of agent tasks that answers it. Use ONLY these agents:\n"
            . implode("\n", $lines) . "\n\n"
            . "Rules:\n- At most {$max} tasks; prefer fewer. Use each agent at most once unless inputs differ.\n"
            . "- depends_on lists task_ids whose output a task needs; independent tasks have [] so they run in parallel.\n"
            . "- input is {} unless the agent needs a parameter such as limit, days or standard_id.\n"
            . "- Never invent an agent. If the goal cannot be served by these agents set can_answer=false and give a short refusal.\n"
            . "- Reply with JSON only: {\"intent\":string,\"can_answer\":bool,\"refusal\":string|null,\"tasks\":[{\"task_id\":string,\"agent_key\":string,\"depends_on\":[string],\"input\":{},\"reason\":string}]}";
    }
}
