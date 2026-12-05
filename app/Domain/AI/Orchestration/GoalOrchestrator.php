<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\Mcp\McpRequestContext;
use InvalidArgumentException;
use Throwable;

/**
 * The autonomous loop:  Goal -> Plan -> Execute -> Observe -> Decide -> Replan -> Complete.
 *
 *   Plan     GoalPlanner proposes a DAG over the agents this caller may use (model-based, validated, or the rule-based
 *            decomposer when no model is configured).
 *   Execute  WorkflowOrchestrator runs it: dependencies, parallel waves, retries, checkpoints.
 *   Observe  GoalEvaluator reads what the agents actually returned.
 *   Decide   complete | replan | ask a human | abandon  (a model decides when configured, otherwise a rule).
 *   Replan   new tasks are added to the SAME run through the orchestrator's delegation checks and executed.
 *
 * It stops, with the run intact and resumable, when the goal is met, when a person is needed, when the goal cannot be
 * met, or when the iteration / task / time budget is spent. Every decision is stored on the run and written to the
 * audit log. It adds no authority: agents still run through AgentRunner's role, tenant and verb checks, and anything
 * consequential still stops at its existing human approval gate.
 */
final class GoalOrchestrator
{
    public function __construct(
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly GoalPlanner $planner,
        private readonly GoalEvaluator $evaluator,
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationPolicy $policy,
        private readonly AiAuditLogger $audit,
    ) {
    }

    /**
     * @param  array<string, mixed>  $options  product, module, run_timeout, adopt, input
     * @param  callable|null  $onEvent  fn(string $event, array $payload): void
     * @return array<string, mixed> the finished run state, with `goal` (status, decisions, final answer)
     */
    public function run(string $goal, McpRequestContext $scope, array $options = [], ?callable $onEvent = null): array
    {
        if (! $this->policy->goalEnabled()) {
            throw new InvalidArgumentException('Goal mode is switched off (ai.orchestration.goal.enabled).');
        }

        $startedAt = microtime(true);
        $emit = static function (string $event, array $payload) use ($onEvent): void {
            if ($onEvent !== null) {
                $onEvent($event, $payload);
            }
        };
        $moduleKey = isset($options['module']) ? (string) $options['module'] : null;

        $plan = $this->planner->plan($goal, $scope, $moduleKey);
        if ($plan['refusal'] !== null) {
            return $this->refused($goal, $scope, $options, $plan, $emit, $startedAt);
        }

        $opts = $options;
        if ($plan['tasks'] !== []) {
            $opts['tasks'] = $plan['tasks'];
        }

        try {
            $state = $this->orchestrator->open($goal, $scope, $opts, $emit);
        } catch (InvalidArgumentException $e) {
            if ($plan['tasks'] === []) {
                throw $e;
            }
            // The model's plan was refused by the orchestrator's own checks (role, availability): use the rules instead.
            unset($opts['tasks']);
            $plan['source'] = 'rules';
            $plan['note'] = 'The model plan was rejected: ' . $e->getMessage();
            $state = $this->orchestrator->open($goal, $scope, $opts, $emit);
        }

        $state['goal'] = [
            'text' => $goal,
            'intent' => $plan['intent'],
            'plan_source' => $plan['source'],
            'plan_note' => $plan['note'],
            'module' => $moduleKey,
            'iteration' => 0,
            'status' => 'running',
            'question' => null,
        ];
        $state['decisions'] = [];

        $emit('orchestration.goal.planned', [
            'run_reference' => $state['run_reference'],
            'intent' => $plan['intent'],
            'source' => $plan['source'],
            'tasks' => array_values(array_map(static fn (array $t) => [
                'task_id' => $t['task_id'],
                'agent_key' => $t['agent_key'],
                'agent_name' => $t['agent_name'],
                'depends_on' => $t['depends_on'],
                'reason' => $t['reason'] ?? null,
            ], $state['tasks'])),
        ]);

        if ($state['tasks'] === []) {
            $state['goal']['status'] = 'abandoned';
            $state['goal']['question'] = 'No agent available to you can work on this goal.';
            $state['final_answer'] = $state['goal']['question'];
            $state['status'] = 'completed';
            $state['summary'] = $state['goal']['question'];
            $state['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            $this->store->closeRun($state, $scope);
            $emit('orchestration.completed', ['run_reference' => $state['run_reference'], 'status' => 'completed', 'summary' => $state['summary']]);

            return $state;
        }

        return $this->loop($state, $scope, $options, $emit, $startedAt);
    }

    /**
     * Continue a goal run a person (or a recovered worker) picked up again. Finished work is kept; the iteration
     * budget starts afresh because a person chose to continue.
     *
     * @return array<string, mixed>
     */
    public function resume(string $runReference, McpRequestContext $scope, ?callable $onEvent = null): array
    {
        $startedAt = microtime(true);
        $emit = static function (string $event, array $payload) use ($onEvent): void {
            if ($onEvent !== null) {
                $onEvent($event, $payload);
            }
        };

        $state = $this->orchestrator->reopen($runReference, $scope, $emit);
        if ($state === null) {
            return (array) $this->orchestrator->checkpointOf($runReference, $scope->selectedInstituteId);
        }
        if (! isset($state['goal'])) {
            return $this->orchestrator->resume($runReference, $scope, $onEvent);
        }
        $state['goal']['iteration'] = 0;
        $state['goal']['status'] = 'running';
        $state['goal']['question'] = null;

        return $this->loop($state, $scope, [], $emit, $startedAt);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $options
     * @param  callable(string, array<string, mixed>): void  $emit
     * @return array<string, mixed>
     */
    private function loop(array $state, McpRequestContext $scope, array $options, callable $emit, float $startedAt): array
    {
        $runTimeout = isset($options['run_timeout']) ? (int) $options['run_timeout'] : null;
        $moduleKey = $state['goal']['module'] ?? null;
        $max = $this->policy->goalIterations();

        while (true) {
            $iteration = (int) $state['goal']['iteration'] + 1;
            $state['goal']['iteration'] = $iteration;

            // Execute whatever is pending (the first pass runs the plan; later passes run the replanned tasks).
            $this->orchestrator->execute($state, $scope, $emit, $runTimeout);

            // Observe + Decide
            $verdict = $this->evaluator->evaluate($state, $scope, $iteration, $moduleKey);
            $decision = $this->record($state, $scope, $iteration, $verdict, $emit);

            if ($decision['decision'] === 'replan') {
                $added = $this->orchestrator->delegate($state, '', $decision['tasks'], $scope, $emit, 'replan');
                if ($added !== [] && $iteration < $max) {
                    $emit('orchestration.goal.replanned', ['iteration' => $iteration, 'task_ids' => $added]);
                    $this->store->checkpoint($state, $scope);

                    continue;
                }
                $state['goal']['status'] = 'awaiting_input';
                $state['goal']['question'] = $decision['question'] ?? 'Nothing more can be run automatically; how should this continue?';
                break;
            }

            if ($decision['decision'] === 'complete') {
                $state['goal']['status'] = 'completed';
                $state['final_answer'] = $decision['answer'];
            } elseif ($decision['decision'] === 'ask_human') {
                $state['goal']['status'] = 'awaiting_input';
                $state['goal']['question'] = $decision['question'];
                $state['final_answer'] = GoalEvaluator::plainAnswer($state);
            } else { // abandon
                $state['goal']['status'] = 'abandoned';
                $state['goal']['question'] = $decision['reason'];
                $state['final_answer'] = $decision['reason'];
            }
            break;
        }

        if (empty($state['final_answer'])) {
            $state['final_answer'] = GoalEvaluator::plainAnswer($state);
        }
        $state['usage'] = $this->usageFor((int) ($state['workflow_run_id'] ?? 0), $scope->selectedInstituteId);

        $final = $this->orchestrator->finalize($state, $scope, $emit, $startedAt);
        $emit('orchestration.goal.finished', [
            'run_reference' => $final['run_reference'],
            'goal_status' => $final['goal']['status'],
            'answer' => $final['final_answer'],
            'question' => $final['goal']['question'],
            'iterations' => $final['goal']['iteration'],
        ]);

        return $final;
    }

    /**
     * Store one decision on the run and in the audit log, and tell the listener.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $verdict
     * @param  callable(string, array<string, mixed>): void  $emit
     * @return array<string, mixed> the verdict
     */
    private function record(array &$state, McpRequestContext $scope, int $iteration, array $verdict, callable $emit): array
    {
        $entry = [
            'at' => now()->toIso8601String(),
            'iteration' => $iteration,
            'decision' => $verdict['decision'],
            'reason' => $verdict['reason'],
            'source' => $verdict['source'],
            'new_tasks' => array_values(array_map(static fn (array $t) => $t['agent_key'], $verdict['tasks'])),
        ];
        $state['decisions'][] = $entry;
        $this->store->appendLog($state, 'info', 'orchestration.goal.decision', sprintf('Iteration %d: %s (%s).', $iteration, $verdict['decision'], $verdict['source']), $entry);
        $emit('orchestration.goal.decision', $entry);

        try {
            $this->audit->record('orchestration.goal.decision', $scope, [
                'actor_type' => 'agent',
                'actor_label' => 'Master AI Orchestration Agent',
                'related_type' => 'workflow_runs',
                'related_id' => $state['workflow_run_id'] ?? null,
                'message' => sprintf('Goal decision: %s - %s', $verdict['decision'], $verdict['reason']),
                'payload' => ['run_reference' => $state['run_reference']] + $entry,
            ]);
        } catch (Throwable) {
        }

        return $verdict;
    }

    /**
     * Tokens, calls and cost recorded against this run, from ai_usage_events (what providers actually reported).
     *
     * @return array<string, mixed>
     */
    public function usageFor(int $workflowRunId, int $subInstituteId): array
    {
        return OrchestrationMetrics::usageForRun($workflowRunId, $subInstituteId);
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $plan
     * @param  callable(string, array<string, mixed>): void  $emit
     * @return array<string, mixed>
     */
    private function refused(string $goal, McpRequestContext $scope, array $options, array $plan, callable $emit, float $startedAt): array
    {
        // An empty plan, opened directly: going through open() with no tasks would make the decomposer pick agents.
        $state = $this->store->openRun($goal, $scope, ['mode' => 'goal_refused', 'tasks' => []], (string) ($options['product'] ?? 'shared'), isset($options['adopt']) && is_array($options['adopt']) ? $options['adopt'] : null);
        $state['goal'] = ['text' => $goal, 'intent' => $plan['intent'], 'plan_source' => $plan['source'], 'iteration' => 0, 'status' => 'abandoned', 'question' => $plan['refusal']];
        $state['decisions'] = [['at' => now()->toIso8601String(), 'iteration' => 0, 'decision' => 'abandon', 'reason' => $plan['refusal'], 'source' => 'llm', 'new_tasks' => []]];
        $state['final_answer'] = $plan['refusal'];
        $state['status'] = 'completed';
        $state['summary'] = (string) $plan['refusal'];
        $state['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
        $this->store->closeRun($state, $scope);
        $emit('orchestration.goal.finished', ['run_reference' => $state['run_reference'], 'goal_status' => 'abandoned', 'answer' => $plan['refusal'], 'question' => $plan['refusal'], 'iterations' => 0]);

        return $state;
    }
}
