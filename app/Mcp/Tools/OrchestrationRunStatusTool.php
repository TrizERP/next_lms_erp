<?php

namespace App\Mcp\Tools;

use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Mcp\AbstractMcpTool;
use App\Mcp\Concerns\RequiresAdministrator;
use App\Services\Mcp\McpRequestContext;

/**
 * Where an orchestration run or a queued request stands: its status, each task (agent, wave, attempts, what it waited for,
 * its one-line result), and whether the run was checkpointed and written to the graph. Read only, institute scoped.
 */
class OrchestrationRunStatusTool extends AbstractMcpTool
{
    use RequiresAdministrator;

    public function __construct(
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationQueue $queue,
    ) {
    }

    public function name(): string
    {
        return 'orchestration.run_status';
    }

    public function description(): string
    {
        return 'Status of one orchestration run or queued request, by its reference (a QUEUE-… ticket or an ORCH-… run): the run '
            .'status and summary, every task with its agent, status, wave, attempts, dependencies and result, the number of '
            .'handoffs, whether a checkpoint was saved and whether the run reached the knowledge graph. A task waiting for a '
            .'person is reported as awaiting_approval. Only runs of the caller\'s institute are visible. This changes nothing.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'run_reference' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_\\-]+$', 'maxLength' => 80, 'description' => 'The QUEUE-… ticket or ORCH-… run reference.'],
            ],
            'required' => ['run_reference'],
            'additionalProperties' => false,
        ];
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'read', 'required_permission' => 'orchestration.read'];
    }

    protected function administratorOnlyMessage(): string
    {
        return 'Orchestration runs are limited to school administrators, and your login is not one.';
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);

        $ref = (string) ($arguments['run_reference'] ?? '');
        $inst = $context->selectedInstituteId;
        $state = $ref !== '' ? $this->store->find($ref, $inst) : null;

        if (! is_array($state) || ! isset($state['tasks'])) {
            // A queued request that has not started has no run state yet; its row still says where it stands.
            $entry = $ref !== '' ? $this->queue->find($ref, $inst) : null;

            return $entry === null
                ? ['found' => false, 'run_reference' => $ref, 'message' => 'No such run or queued request in this institute.']
                : ['found' => true, 'run_reference' => $ref, 'kind' => 'queued_request', 'status' => $entry['status'], 'request' => $entry['request'], 'attempts' => $entry['attempts'], 'error' => $entry['error'], 'tasks' => []];
        }

        $tasks = [];
        $counts = [];
        foreach ((array) $state['tasks'] as $t) {
            $status = (string) ($t['status'] ?? 'unknown');
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $tasks[] = [
                'task_id' => $t['task_id'] ?? null,
                'agent_key' => $t['agent_key'] ?? null,
                'agent_name' => $t['agent_name'] ?? null,
                'status' => $status,
                'wave' => $t['wave'] ?? null,
                'attempts' => $t['attempts'] ?? null,
                'duration_ms' => $t['duration_ms'] ?? null,
                'depends_on' => $t['depends_on'] ?? [],
                'summary' => isset($t['summary']) ? mb_substr((string) $t['summary'], 0, 400) : null,
                'error' => isset($t['error']) ? mb_substr((string) $t['error'], 0, 400) : null,
            ];
        }

        return [
            'found' => true,
            'run_reference' => $ref,
            'kind' => 'run',
            'status' => $state['status'] ?? null,
            'request' => $state['request'] ?? null,
            'summary' => isset($state['summary']) ? mb_substr((string) $state['summary'], 0, 1500) : null,
            'duration_ms' => $state['duration_ms'] ?? null,
            'task_counts' => $counts,
            'tasks' => $tasks,
            'handoffs' => count((array) ($state['handoffs'] ?? [])),
            'checkpointed_at' => $state['checkpointed_at'] ?? null,
            'resumes' => $state['resumes'] ?? 0,
            'neo4j_projected' => (bool) ($state['neo4j_projected'] ?? false),
        ];
    }
}
