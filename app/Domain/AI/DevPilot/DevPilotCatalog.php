<?php

namespace App\Domain\AI\DevPilot;

use App\Domain\AI\DevPilot\Agents\CodeDevelopmentAgent;
use App\Domain\AI\DevPilot\Agents\CodeReviewAgent;
use App\Domain\AI\DevPilot\Agents\ErrorFixingAgent;
use App\Domain\AI\DevPilot\Agents\GitHubIntegrationAgent;
use App\Domain\AI\DevPilot\Agents\PlanningAgent;
use App\Domain\AI\DevPilot\Agents\RequirementAnalysisAgent;
use App\Domain\AI\DevPilot\Agents\TestingAgent;

/**
 * The seven pilot agents as `ai_agents` manifest rows. This is what gets registered (by `ai:dev-pilot:register`) into the
 * existing database-driven registry; CentralAgentRegistry then discovers them like any other manifest agent.
 *
 * They are flagged `may_execute_actions` because they change files in a sandbox, which has a useful consequence: the
 * orchestrator's goal planner and agent-to-agent delegation never start them on their own. A person starts the pilot.
 */
final class DevPilotCatalog
{
    public const DOMAIN = 'autonomous_dev';

    /** The order the workflow runs them in. */
    public const ORDER = [
        'dev_requirement_analysis', 'dev_planning', 'dev_code_development', 'dev_testing', 'dev_error_fixing', 'dev_code_review', 'dev_github_integration',
    ];

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        $rows = [
            [RequirementAnalysisAgent::class, 'Requirement Analysis Agent', 'Reads a development requirement against the sandbox repository and names what has to change.'],
            [PlanningAgent::class, 'Planning Agent', 'Breaks the analysed requirement into a dependency-ordered plan of small steps.'],
            [CodeDevelopmentAgent::class, 'Code Development Agent', 'Writes the code the plan calls for inside the sandbox; sensitive files wait for human approval.'],
            [TestingAgent::class, 'Testing Agent', 'Runs the project tests through the sandbox command allowlist and reports the result.'],
            [ErrorFixingAgent::class, 'Error Fixing Agent', 'Analyses failing tests, applies a fix and re-runs the tests, within a fixed attempt limit.'],
            [CodeReviewAgent::class, 'Code Review Agent', 'Reviews the change for quality, security, architecture and regressions; blocking checks are rule-based.'],
            [GitHubIntegrationAgent::class, 'GitHub Integration Agent', 'Creates a feature branch, commits and opens a pull request (recorded only), each after human approval.'],
        ];

        return array_map(static fn (array $r) => [
            'agent_key' => $r[0]::key(),
            'name' => $r[1],
            'domain' => self::DOMAIN,
            'purpose' => $r[2],
            'description' => $r[2] . ' Part of the Autonomous Development pilot; runs only inside an isolated sandbox workspace.',
            'runner_class' => $r[0],
            'agent_type' => 'utility',
            'allowed_tools' => [],
            'allowed_entities' => [],
            'allowed_signal_keys' => [],
            'max_verb' => 'recommend',
            'may_execute_actions' => true,
            'allowed_roles' => ['admin'],
            'timeout_seconds' => 300,
            'max_retries' => 1,
            'config' => ['sandbox_only' => true, 'pilot' => 'autonomous_development'],
        ], $rows);
    }
}
