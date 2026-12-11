<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use Throwable;

/**
 * Connects the chat to the orchestrator. What it does is set by `ai.orchestration.chat_mode`:
 *
 *   off     nothing: the chat answers exactly as before.
 *   ticket  a question that spans two or more modules is also queued as an orchestration run, and the answer gains one
 *           line naming the ticket. (`chat_bridge=true` still selects this.)
 *   run     the chat RUNS the orchestration for such a question (or any question the person marks as a task): it plans,
 *           executes, observes and, when goal mode is on, decides and replans, streaming each step to the person as it
 *           happens, then adds the plan, the result, anything waiting on them, and what it cost to the answer.
 *
 * The normal chat answer is always kept; the orchestration is added to it. Students never reach it. Any failure here is
 * swallowed: the bridge can add to a turn but can never break one.
 */
final class ChatOrchestrationBridge
{
    public function __construct(
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly OrchestrationQueue $queue,
        private readonly ?GoalOrchestrator $goals = null,
        private readonly ?OrchestrationPolicy $policy = null,
    ) {
    }

    public function enabled(): bool
    {
        return $this->policy()->chatMode() !== 'off';
    }

    /**
     * @param  array<string, mixed>  $result  a finished AskPipeline result
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function enhance(array $result, string $question, McpRequestContext $scope, array $options = []): array
    {
        if (! $this->enabled() || ! empty($options['module']) || $scope->isStudent) {
            return $result;
        }
        if (in_array($result['answer_source'] ?? null, ['navigation', 'out_of_page'], true) || ! is_array($result['answer'] ?? null)) {
            return $result;
        }

        try {
            $plan = $this->orchestrator->plan($question, $scope, ['max_agents' => 6]);
            $tasks = (array) ($plan['tasks'] ?? []);
            $modules = array_unique(array_filter(array_map(static fn ($t) => $t['module'] ?? null, $tasks)));
            $crossModule = count($tasks) >= 2 && count($modules) >= 2;

            // The person asked for it ("run this as a task"), or the question plainly spans modules.
            $asked = ! empty($options['orchestrate']);
            if (! $crossModule && ! ($asked && $this->policy()->chatMode() === 'run')) {
                return $result;
            }

            return $this->policy()->chatMode() === 'run'
                ? $this->run($result, $question, $scope)
                : $this->ticket($result, $question, $scope, $tasks, $modules);
        } catch (Throwable) {
            // Never let the bridge affect the answer.
            return $result;
        }
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<int, array<string, mixed>>  $tasks
     * @param  array<int, string>  $modules
     * @return array<string, mixed>
     */
    private function ticket(array $result, string $question, McpRequestContext $scope, array $tasks, array $modules): array
    {
        $entry = $this->queue->submit($question, $scope, ['max_agents' => 6, 'source' => 'chat']);
        $names = array_map(static fn ($t) => (string) ($t['agent_name'] ?? $t['agent_key']), $tasks);

        $result['answer']['sections'][] = [
            'type' => 'text',
            'title' => 'Cross-module analysis queued',
            'body' => sprintf(
                'This question spans %d modules, so the AI orchestrator is also running %s in the background (ticket %s). Follow it on the Orchestration page.',
                count($modules),
                implode(', ', array_slice($names, 0, 4)),
                $entry['ticket']
            ),
        ];
        $result['orchestration'] = ['mode' => 'ticket', 'ticket' => $entry['ticket'], 'status' => $entry['status'], 'agents' => $names];

        return $result;
    }

    /** @return array<string, mixed> */
    private function run(array $result, string $question, McpRequestContext $scope): array
    {
        $sink = app()->bound(OrchestrationEventSink::class) ? app(OrchestrationEventSink::class) : null;
        $emit = static function (string $event, array $payload) use ($sink): void {
            $sink?->emit($event, $payload);
        };
        $options = ['run_timeout' => $this->policy()->chatRunTimeout()];

        $run = $this->policy()->goalEnabled() && $this->goals !== null
            ? $this->goals->run($question, $scope, $options, $emit)
            : $this->orchestrator->orchestrate($question, $scope, ['max_agents' => 6] + $options, $emit);

        foreach (self::sections($run) as $section) {
            $result['answer']['sections'][] = $section;
        }
        $result['orchestration'] = self::payload($run);

        return $result;
    }

    /**
     * The sections a finished run adds to the chat answer. Pure.
     *
     * @param  array<string, mixed>  $run
     * @return array<int, array<string, string>>
     */
    public static function sections(array $run): array
    {
        $sections = [];
        $tasks = (array) ($run['tasks'] ?? []);

        $plan = [];
        foreach ($tasks as $t) {
            $plan[] = sprintf('%s%s', $t['agent_name'] ?? $t['agent_key'], ! empty($t['depends_on']) ? ' (after ' . implode(', ', $t['depends_on']) . ')' : '');
        }
        if ($plan !== []) {
            $sections[] = ['type' => 'text', 'title' => 'Execution plan', 'body' => implode("\n", $plan)];
        }

        $trace = [];
        foreach ($tasks as $t) {
            $trace[] = sprintf(
                '%s: %s%s%s',
                $t['agent_name'] ?? $t['agent_key'],
                $t['status'],
                (int) ($t['attempts'] ?? 1) > 1 ? sprintf(' after %d attempts', (int) $t['attempts']) : '',
                ! empty($t['error']) && $t['status'] !== 'completed' ? ' - ' . mb_substr((string) $t['error'], 0, 140) : ''
            );
        }
        if ($trace !== []) {
            $sections[] = ['type' => 'text', 'title' => 'What each agent did', 'body' => implode("\n", $trace)];
        }

        $answer = (string) ($run['final_answer'] ?? $run['summary'] ?? '');
        if ($answer !== '') {
            $sections[] = ['type' => 'text', 'title' => 'Orchestrated result', 'body' => $answer];
        }

        $goal = (array) ($run['goal'] ?? []);
        if (($goal['status'] ?? null) === 'awaiting_input' && ! empty($goal['question'])) {
            $sections[] = ['type' => 'text', 'title' => 'Needs your input', 'body' => (string) $goal['question'] . ' (Run ' . ($run['run_reference'] ?? '') . ' can be resumed from where it stopped.)'];
        } elseif (in_array($run['status'] ?? '', ['partial', 'failed'], true)) {
            $sections[] = ['type' => 'text', 'title' => 'Not everything finished', 'body' => 'Run ' . ($run['run_reference'] ?? '') . ' can be resumed: only the unfinished tasks will run again.'];
        }

        return $sections;
    }

    /**
     * The structured record of the run that rides along with the answer. Pure.
     *
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    public static function payload(array $run): array
    {
        return [
            'mode' => 'run',
            'run_reference' => $run['run_reference'] ?? null,
            'status' => $run['status'] ?? null,
            'goal_status' => $run['goal']['status'] ?? null,
            'resumable' => in_array($run['status'] ?? '', ['partial', 'failed'], true) || ($run['goal']['status'] ?? null) === 'awaiting_input',
            'duration_ms' => $run['duration_ms'] ?? null,
            'tasks' => array_values(array_map(static fn (array $t) => [
                'task_id' => $t['task_id'],
                'agent_key' => $t['agent_key'],
                'status' => $t['status'],
                'attempts' => $t['attempts'] ?? 1,
                'duration_ms' => $t['duration_ms'] ?? null,
                'origin' => $t['origin'] ?? 'plan',
            ], (array) ($run['tasks'] ?? []))),
            'decisions' => $run['decisions'] ?? [],
            'usage' => $run['usage'] ?? null,
        ];
    }

    private function policy(): OrchestrationPolicy
    {
        return $this->policy ?? OrchestrationPolicy::fromConfig();
    }
}
