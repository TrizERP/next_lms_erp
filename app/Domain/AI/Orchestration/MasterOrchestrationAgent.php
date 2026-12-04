<?php

namespace App\Domain\AI\Orchestration;

use App\Domain\AI\Agents\Agent;
use App\Domain\AI\Agents\AgentContext;

/**
 * The Master AI Orchestration Agent (`ai_master_orchestrator`), implementing the
 * platform's standard `Agent` contract so it can be invoked directly through
 * `AgentRunner`, `AgentController`, or `WorkflowController` as well as `/api/ai/orchestration/*`.
 */
final class MasterOrchestrationAgent implements Agent
{
    public function __construct(private readonly WorkflowOrchestrator $orchestrator)
    {
    }

    public function run(AgentContext $context): array
    {
        $requestText = (string) ($context->input['request'] ?? $context->input['question'] ?? 'Run cross-module intelligence check');
        $options = [
            'product' => $context->input['product'] ?? 'shared',
            'tasks' => $context->input['tasks'] ?? [],
            'input' => $context->input,
            'entities' => (array) ($context->input['entities'] ?? []),
            'capabilities' => (array) ($context->input['capabilities'] ?? []),
            'max_agents' => (int) ($context->input['max_agents'] ?? 5),
        ];

        $run = $this->orchestrator->orchestrate($requestText, $context->scope, $options);

        return [
            'run_reference' => $run['run_reference'],
            'status' => $run['status'],
            'knowledge_graph_used' => $run['knowledge_graph_used'],
            'neo4j_projected' => $run['neo4j_projected'],
            'waves' => $run['waves'],
            'handoffs' => $run['handoffs'],
            'tasks' => $run['tasks'],
            'aggregated_results' => $run['aggregated_results'],
            'summary' => $run['summary'],
            'confidence' => $run['status'] === 'completed' ? 0.95 : 0.65,
        ];
    }

    public function summarize(array $result): string
    {
        return (string) ($result['summary'] ?? 'Master AI Orchestration Agent completed.');
    }
}
