<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Agents\Agent;
use App\Domain\AI\Agents\AgentContext;

/**
 * The registered runner class of every generated agent (it is what `ai_agents.runner_class` names), so the Central
 * Agent Registry accepts the agent as a real, available one.
 *
 * A generated agent is a STAGE of its module's automation, not a free-standing analyst: it only does its work when the
 * orchestrator drives the whole sequence (so hand-offs, checkpoints and approvals apply). Called alone, it says so
 * and returns its own definition instead of doing partial work.
 */
final class GeneratedAgent implements Agent
{
    public function run(AgentContext $context): array
    {
        return [
            'runs_alone' => false,
            'message' => 'This agent is one stage of a generated module automation. Start the automation from the AI System page; the orchestrator runs every stage in order with hand-offs and checkpoints.',
        ];
    }

    public function summarize(array $result): string
    {
        return (string) ($result['message'] ?? 'Generated agent.');
    }
}
