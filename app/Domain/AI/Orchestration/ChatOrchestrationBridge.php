<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use Throwable;

/**
 * Connects the chatbot to the orchestrator without changing the chatbot's answer.
 *
 * Off unless ai.orchestration.chat_bridge is true (env AI_ORCHESTRATION_CHAT_BRIDGE, default false). When on, a
 * question the planner splits across two or more modules is also queued as an orchestration run, and the answer
 * gains one short section naming the ticket. The normal answer is returned untouched, and any failure here is
 * swallowed: the bridge can add to a turn but can never break one.
 */
final class ChatOrchestrationBridge
{
    public function __construct(
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly OrchestrationQueue $queue,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) config('ai.orchestration.chat_bridge', false);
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
            if (count($tasks) < 2 || count($modules) < 2) {
                return $result;
            }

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
            $result['orchestration'] = ['ticket' => $entry['ticket'], 'status' => $entry['status'], 'agents' => $names];
        } catch (Throwable) {
            // Never let the bridge affect the answer.
        }

        return $result;
    }
}
