<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotCatalog;

/**
 * The integration contract between the requirement-to-task workflow and the orchestration engine, as data.
 *
 * Nothing here is configuration: every part is read from the code that enforces it (the planning graph, the status
 * enums, the agent catalogue), so the published contract cannot drift from the behaviour. It is what an external
 * orchestrator (a LangGraph service, say) needs to drive or mirror the workflow: the nodes and edges, which agent
 * serves each task type, the status machines, the events a run emits, and the calls that move it forward.
 */
final class WorkflowContract
{
    public const VERSION = '1.0';

    /** @return array<string, mixed> */
    public static function describe(string $routePrefix): array
    {
        $planning = RequirementToTaskWorkflow::planningTasks();
        $agents = [];
        foreach (DevPilotCatalog::definitions() as $d) {
            $role = DevPilotCatalog::ROLES[$d['agent_key']] ?? null;
            if ($role === null) {
                continue;   // the original seven-step pilot's own agents are not part of this workflow
            }
            $agents[$d['agent_key']] = [
                'role' => $role,
                'name' => $d['name'],
                'purpose' => $d['purpose'],
                'input_schema' => $d['input_schema'],
                'output_schema' => $d['output_schema'],
            ];
        }

        $nodes = [];
        $edges = [];
        foreach ($planning as $t) {
            $nodes[] = ['id' => $t['task_id'], 'agent_key' => $t['agent_key'], 'input' => $t['input'] ?? new \stdClass(), 'reason' => $t['reason']];
            foreach ((array) ($t['depends_on'] ?? []) as $from) {
                $edges[] = ['from' => $from, 'to' => $t['task_id'], 'type' => 'finish_to_start'];
            }
        }

        $p = '/' . trim($routePrefix, '/') . '/autonomous-dev';

        return [
            'version' => self::VERSION,
            'engine' => [
                'name' => 'php-workflow-orchestrator',
                'note' => 'Runs on the shared Central Agent Registry and WorkflowOrchestrator. An external graph engine drives it through the calls below; it does not need to host the agents.',
                'run_product' => RequirementToTaskWorkflow::PRODUCT,
                'run_module' => RequirementToTaskWorkflow::MODULE,
            ],
            'graph' => [
                'planning' => ['nodes' => $nodes, 'edges' => $edges],
                'execution' => [
                    'description' => 'After planning, each task of the approved plan is added to the same run as one node, one at a time (they share one sandbox), most urgent first, once its dependencies are settled.',
                    'node_id_pattern' => 'dev_task_{task_id}_{n}',
                    'node_origin' => 'dev_task',
                    'agent_by_task_type' => array_map(static fn (TaskType $t) => $t->defaultAgentKey(), array_combine(TaskType::values(), TaskType::cases())),
                    'task_input' => [
                        'common' => ['workspace', 'requirement', 'requirement_id', 'task_id', 'task_reference'],
                        'coding' => ['plan (one step: the task\'s affected_files)'],
                        'testing' => ['test_command (the repository\'s own)'],
                        'review' => [],
                        'integration' => ['plan (completed coding tasks)', 'review (latest approving review)'],
                    ],
                    'task_failure_rules' => [
                        'dev_testing' => 'fails the task unless result.passed is true',
                        'dev_code_review' => 'fails the task unless result.verdict is approve',
                        'dev_github_integration' => 'never retried automatically',
                    ],
                ],
            ],
            'agents' => $agents,
            'statuses' => [
                'requirement' => self::machine(RequirementStatus::cases()),
                'task' => self::machine(TaskStatus::cases()),
            ],
            'pauses' => [
                ['kind' => 'clarification', 'cause' => 'The analyst needs answers.', 'resolve' => "POST {$p}/requirements/{id}/clarifications, then POST {$p}/requirements/{id}/advance"],
                ['kind' => 'task_plan', 'cause' => 'The analysed plan needs an administrator.', 'resolve' => "POST {$p}/approvals/{id}/decision, then advance"],
                ['kind' => 'task', 'cause' => 'A task touches a sensitive file.', 'resolve' => "POST {$p}/approvals/{id}/decision, then advance"],
                ['kind' => 'file_change|commit|pull_request', 'cause' => 'A sandbox gate: mirrored into approvals; deciding it decides the sandbox record too.', 'resolve' => "POST {$p}/approvals/{id}/decision, then advance"],
            ],
            'events' => [
                'orchestration' => [
                    'orchestration.started', 'orchestration.resumed', 'orchestration.wave.started', 'orchestration.wave.completed', 'orchestration.handoff',
                    'orchestration.task.started', 'orchestration.task.completed', 'orchestration.task.failed', 'orchestration.task.awaiting_approval',
                    'orchestration.task.blocked', 'orchestration.task.skipped', 'orchestration.completed',
                ],
                'work' => ['dev.task.launched', 'dev.task.completed', 'dev.task.failed', 'dev.task.awaiting_approval', 'dev.task.rejected', 'dev.task.blocked', 'dev.task.retry'],
                'note' => 'Events carry ids and one-line messages, never agent results; read results from a task\'s execution records.',
            ],
            'calls' => [
                'start' => ['method' => 'POST', 'path' => "{$p}/requirements/{id}/start", 'allowed_when' => 'requirement is draft, needs_clarification, analysed or rejected'],
                'advance' => ['method' => 'POST', 'path' => "{$p}/requirements/{id}/advance", 'effect' => 'Continues the same run: resumes what paused, retries failed tasks once, adds tasks until a person is needed, time is up or the requirement is done.'],
                'progress' => ['method' => 'GET', 'path' => "{$p}/requirements/{id}/progress"],
                'tasks' => ['method' => 'GET', 'path' => "{$p}/requirements/{id}/tasks"],
                'decide' => ['method' => 'POST', 'path' => "{$p}/approvals/{id}/decision", 'body' => ['decision' => 'approve|reject', 'note' => 'optional']],
            ],
            'guarantees' => [
                'tenant' => 'Every call is scoped to the institute in the caller\'s token; ids from other institutes are 404.',
                'concurrency' => 'One start or advance per requirement at a time; a second gets 409.',
                'idempotency' => 'advance is safe to repeat: it only runs what is runnable and re-asks nothing already decided.',
                'time' => 'One call runs agents for at most ai.dev_pilot.run_timeout seconds, then stops resumably.',
                'access' => 'Administrators only, and only while ai.dev_pilot.enabled is true.',
            ],
        ];
    }

    /**
     * @param  array<int, RequirementStatus|TaskStatus>  $cases
     * @return array{states: array<int, string>, terminal: array<int, string>, transitions: array<string, array<int, string>>}
     */
    private static function machine(array $cases): array
    {
        $transitions = [];
        foreach ($cases as $case) {
            $transitions[$case->value] = array_map(static fn ($n) => $n->value, $case->next());
        }

        return [
            'states' => array_keys($transitions),
            'terminal' => array_values(array_keys(array_filter($transitions, static fn (array $n) => $n === []))),
            'transitions' => $transitions,
        ];
    }
}
