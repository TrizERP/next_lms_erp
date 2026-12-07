<?php

namespace App\Mcp\Tools;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Mcp\AbstractMcpTool;
use App\Mcp\Concerns\RequiresAdministrator;
use App\Services\Mcp\McpRequestContext;

/**
 * The agent registry as an MCP client sees it: which agents exist for the caller's institute, what each is for, what it may
 * do, and whether it can run now. Read only; it lists the registry and starts nothing.
 */
class OrchestrationAgentsTool extends AbstractMcpTool
{
    use RequiresAdministrator;

    private const MAX = 200;

    public function __construct(private readonly CentralAgentRegistry $registry)
    {
    }

    public function name(): string
    {
        return 'orchestration.agents';
    }

    public function description(): string
    {
        return 'List the AI agents registered with the central orchestrator for this institute: key, name, product, module, '
            .'purpose, capabilities, the most it may do (max_verb), whether it may execute actions, and whether it is available '
            .'now (with the reason when it is not). Use it to find the agent keys a request would be planned over. Only agents '
            .'the caller\'s role is allowed to use are listed. This starts nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'product' => ['type' => 'string', 'enum' => ['all', 'k12', 'people_competency', 'enterprise_brain', 'shared'], 'description' => 'Only this product\'s agents. Default: all.'],
                'module' => ['type' => 'string', 'description' => 'Only agents of this module, for example exam_assessment.'],
                'available_only' => ['type' => 'boolean', 'default' => false],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX, 'default' => 100],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'orchestration.read'];
    }

    protected function administratorOnlyMessage(): string
    {
        return 'The agent registry is limited to school administrators, and your login is not one.';
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        $product = isset($arguments['product']) && $arguments['product'] !== 'all' ? (string) $arguments['product'] : null;
        $module = isset($arguments['module']) ? (string) $arguments['module'] : null;
        $limit = max(1, min(self::MAX, (int) ($arguments['limit'] ?? 100)));
        $availableOnly = (bool) ($arguments['available_only'] ?? false);

        $agents = [];
        foreach ($this->registry->all($context->selectedInstituteId, $product) as $d) {
            if (! $d->permitsRole($context->role)) {
                continue;
            }
            if ($module !== null && $d->module !== $module) {
                continue;
            }
            if ($availableOnly && ! $d->available) {
                continue;
            }

            $agents[] = [
                'key' => $d->key,
                'name' => $d->name,
                'product' => $d->product,
                'module' => $d->module,
                'agent_type' => $d->agentType,
                'purpose' => $d->purpose,
                'capabilities' => $d->capabilities,
                'dependencies' => $d->dependencies,
                'max_verb' => $d->maxVerb,
                'may_execute_actions' => $d->mayExecuteActions,
                'available' => $d->available,
                'unavailable_reason' => $d->unavailableReason,
            ];
        }

        return [
            'institute_id' => $context->selectedInstituteId,
            'total' => count($agents),
            'agents' => array_slice($agents, 0, $limit),
            'truncated' => count($agents) > $limit,
        ];
    }
}
