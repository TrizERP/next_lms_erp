<?php

namespace App\Mcp\Tools;

use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Mcp\AbstractMcpTool;
use App\Mcp\Concerns\RequiresAdministrator;
use App\Mcp\ConfirmableMcpToolInterface;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Ask the central orchestrator to work on a request.
 *
 * Any product (or any MCP client) can raise an AI task here, and the engine decides which agents take it. The call is a
 * two-step: the first returns the PLAN (which agents were chosen, what each waits for, what was left out) and queues nothing;
 * only a confirmed second call puts the request on the queue, with the caller's own scope. The queue never executes
 * anything by itself: the supervisor tick does, so this tool neither runs an agent nor writes a case.
 */
class OrchestrationSubmitTool extends AbstractMcpTool implements ConfirmableMcpToolInterface
{
    use RequiresAdministrator;

    private const PRODUCTS = ['all', 'k12', 'people_competency', 'enterprise_brain', 'shared'];

    public function __construct(
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly OrchestrationQueue $queue,
    ) {
    }

    public function name(): string
    {
        return 'orchestration.submit';
    }

    public function description(): string
    {
        return 'Queue an AI task for the central orchestrator, for example "compare attendance with exam results". Previews '
            .'first: it shows the agents the engine would choose, their order and dependencies, and any it left out, and queues '
            .'nothing. After explicit confirmation the request is queued under the caller\'s own institute and role; the '
            .'supervisor tick then runs it. Use orchestration.run_status with the returned ticket to follow it.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'request' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 2000, 'description' => 'What the agents should work out, in words.'],
                'product' => ['type' => 'string', 'enum' => self::PRODUCTS, 'description' => 'Limit planning to one product\'s agents. Default: all.'],
                'max_agents' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'default' => 6],
            ],
            'required' => ['request'],
            'additionalProperties' => false,
        ];
    }

    protected function isReadOnly(): bool
    {
        return false;
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'approval', 'required_permission' => 'orchestration.submit', 'requires_confirmation' => true];
    }

    protected function administratorOnlyMessage(): string
    {
        return 'Queueing orchestration requests is limited to school administrators, and your login is not one.';
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        return $this->preview($arguments, $context);
    }

    public function preview(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);
        $options = $this->options($arguments);

        try {
            $plan = $this->orchestrator->plan((string) $options['request'], $context, $options);
        } catch (InvalidArgumentException $e) {
            // The same refusal the REST endpoint gives: an impossible plan is rejected now, not failed later in the queue.
            throw ValidationException::withMessages(['request' => [$e->getMessage()]]);
        }

        return [
            'request' => $options['request'],
            'will_queue' => true,
            'will_run_now' => false,
            'note' => 'Confirming queues this request. The supervisor tick runs it afterwards; agents may open cases for a person to review.',
            'knowledge_graph_used' => (bool) ($plan['knowledge_graph_used'] ?? false),
            'agents' => array_map(static fn (array $t): array => [
                'task_id' => $t['task_id'],
                'agent_key' => $t['agent_key'],
                'agent_name' => $t['agent_name'] ?? $t['agent_key'],
                'module' => $t['module'] ?? null,
                'after' => $t['depends_on'] ?? [],
                'why' => $t['reasons'] ?? [],
            ], (array) ($plan['tasks'] ?? [])),
            'left_out' => count((array) ($plan['rejected_candidates'] ?? [])),
        ];
    }

    public function executeConfirmed(array $arguments, McpRequestContext $context, array $confirmation): array
    {
        $this->authorize($context);

        $payload = is_array($confirmation['arguments'] ?? null) ? $confirmation['arguments'] : $arguments;
        $options = $this->options($payload);

        $entry = $this->queue->submit((string) $options['request'], $context, $options);

        return [
            'queued' => true,
            'ticket' => $entry['ticket'],
            'status' => $entry['status'],
            'follow_with' => 'orchestration.run_status',
        ];
    }

    /** @return array<string, mixed> */
    private function options(array $arguments): array
    {
        $request = trim((string) ($arguments['request'] ?? ''));
        if (mb_strlen($request) < 3 || mb_strlen($request) > 2000) {
            throw ValidationException::withMessages(['request' => ['The request must be between 3 and 2000 characters.']]);
        }

        $product = (string) ($arguments['product'] ?? 'all');
        if (! in_array($product, self::PRODUCTS, true)) {
            throw ValidationException::withMessages(['product' => ['Unknown product.']]);
        }

        return [
            'request' => $request,
            'product' => $product,
            'max_agents' => max(1, min(12, (int) ($arguments['max_agents'] ?? 6))),
        ];
    }
}
