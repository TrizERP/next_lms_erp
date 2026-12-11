<?php

namespace App\Domain\AI\DevPilot;

use App\Domain\AI\DevPilot\Agents\CodeDevelopmentAgent;
use App\Domain\AI\DevPilot\Agents\CodeReviewAgent;
use App\Domain\AI\DevPilot\Agents\DevelopmentManagerAgent;
use App\Domain\AI\DevPilot\Agents\ErrorFixingAgent;
use App\Domain\AI\DevPilot\Agents\GitHubIntegrationAgent;
use App\Domain\AI\DevPilot\Agents\PlanningAgent;
use App\Domain\AI\DevPilot\Agents\RequirementAnalysisAgent;
use App\Domain\AI\DevPilot\Agents\RequirementAnalystAgent;
use App\Domain\AI\DevPilot\Agents\TestingAgent;

/**
 * The Autonomous Development agents as `ai_agents` manifest rows: the seven pilot agents, plus the Development Manager
 * and Requirement Analyst of the requirement-to-task workflow. This is what gets registered (by `ai:dev-pilot:register`) into the
 * existing database-driven registry; CentralAgentRegistry then discovers them like any other manifest agent.
 *
 * They are flagged `may_execute_actions` because they change files in a sandbox, which has a useful consequence: the
 * orchestrator's goal planner and agent-to-agent delegation never start them on their own. A person starts the pilot.
 */
final class DevPilotCatalog
{
    public const DOMAIN = 'autonomous_dev';

    /** The order the original seven-step pilot workflow runs them in. */
    public const ORDER = [
        'dev_requirement_analysis', 'dev_planning', 'dev_code_development', 'dev_testing', 'dev_error_fixing', 'dev_code_review', 'dev_github_integration',
    ];

    /**
     * The agents of the requirement-to-task workflow, by role. The work model's TaskType::AGENT_BY_ROLE must agree;
     * WorkRulesTest checks that it does.
     */
    public const ROLES = [
        'dev_manager' => 'manager',
        'dev_requirement_analyst' => 'analyst',
        'dev_code_development' => 'coding',
        'dev_testing' => 'testing',
        'dev_code_review' => 'review',
        'dev_github_integration' => 'integration',
    ];

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        $workspace = ['workspace' => ['type' => 'string', 'description' => 'Sandbox workspace key']];
        $requirementText = ['requirement' => ['type' => 'string', 'maxLength' => 4000]];
        $requirementId = ['requirement_id' => ['type' => 'integer', 'description' => 'dev_requirements.id in the caller\'s institute']];
        $summary = ['summary' => ['type' => 'string']];

        // [class, name, purpose, agent type, input properties, required input, output properties]
        $rows = [
            [RequirementAnalysisAgent::class, 'Requirement Analysis Agent', 'Reads a development requirement against the sandbox repository and names what has to change.', 'utility',
                $workspace + $requirementText, ['workspace', 'requirement'], $summary + ['affected_files' => ['type' => 'array'], 'risks' => ['type' => 'array']]],
            [PlanningAgent::class, 'Planning Agent', 'Breaks the analysed requirement into a dependency-ordered plan of small steps.', 'utility',
                $workspace + $requirementText + ['analysis' => ['type' => 'object']], ['workspace', 'requirement', 'analysis'], $summary + ['steps' => ['type' => 'array']]],
            [CodeDevelopmentAgent::class, 'Code Development Agent', 'Writes the code the plan calls for inside the sandbox; sensitive files wait for human approval.', 'utility',
                $workspace + $requirementText + ['plan' => ['type' => 'object'], 'task_id' => ['type' => 'integer']], ['workspace', 'requirement', 'plan'],
                $summary + ['files_written' => ['type' => 'array'], 'sensitive_files' => ['type' => 'array']]],
            [TestingAgent::class, 'Testing Agent', 'Runs the project tests through the sandbox command allowlist and reports the result.', 'utility',
                $workspace + ['test_command' => ['type' => 'array'], 'task_id' => ['type' => 'integer']], ['workspace'],
                $summary + ['passed' => ['type' => 'boolean'], 'exit_code' => ['type' => 'integer'], 'output' => ['type' => 'string']]],
            [ErrorFixingAgent::class, 'Error Fixing Agent', 'Analyses failing tests, applies a fix and re-runs the tests, within a fixed attempt limit.', 'utility',
                $workspace + $requirementText + ['test_result' => ['type' => 'object']], ['workspace', 'requirement', 'test_result'], $summary + ['tests_passed' => ['type' => 'boolean']]],
            [CodeReviewAgent::class, 'Code Review Agent', 'Reviews the change for quality, security, architecture and regressions; blocking checks are rule-based.', 'utility',
                $workspace + $requirementText + ['task_id' => ['type' => 'integer']], ['workspace', 'requirement'],
                $summary + ['verdict' => ['type' => 'string', 'enum' => ['approve', 'changes_requested']], 'tests_passed' => ['type' => 'boolean'], 'findings' => ['type' => 'array']]],
            [GitHubIntegrationAgent::class, 'GitHub Integration Agent', 'Creates a feature branch, commits and opens a pull request (recorded only), each after human approval.', 'utility',
                $workspace + $requirementText + ['plan' => ['type' => 'object'], 'review' => ['type' => 'object']], ['workspace', 'requirement', 'review'],
                $summary + ['branch' => ['type' => 'string'], 'pull_request' => ['type' => 'object']]],
            [DevelopmentManagerAgent::class, 'Development Manager Agent', 'Receives a development requirement, resolves its project and repository, prioritises its tasks, keeps their dependencies and delegates each to the right development agent.', 'coordinator',
                $workspace + $requirementId + ['mode' => ['type' => 'string', 'enum' => ['intake', 'delegate', 'status']]], ['workspace', 'requirement_id', 'mode'],
                $summary + ['assigned' => ['type' => 'object'], 'startable' => ['type' => 'array'], 'order' => ['type' => 'array']]],
            [RequirementAnalystAgent::class, 'Requirement Analyst Agent', 'Analyses functional and technical requirements into user stories, acceptance criteria, implementation steps and a structured task plan.', 'utility',
                $workspace + $requirementId, ['workspace', 'requirement_id'],
                $summary + ['user_stories' => ['type' => 'integer'], 'tasks' => ['type' => 'integer'], 'plan_hash' => ['type' => 'string'], 'warnings' => ['type' => 'array']]],
        ];

        return array_map(static fn (array $r) => [
            'agent_key' => $r[0]::key(),
            'name' => $r[1],
            'domain' => self::DOMAIN,
            'purpose' => $r[2],
            'description' => $r[2] . ' Part of the Autonomous Development pilot; runs only inside an isolated sandbox workspace.',
            'runner_class' => $r[0],
            'agent_type' => $r[3],
            'allowed_tools' => [],
            'allowed_entities' => [],
            'allowed_signal_keys' => [],
            'max_verb' => 'recommend',
            'may_execute_actions' => true,
            'input_schema' => ['type' => 'object', 'properties' => $r[4], 'required' => $r[5]],
            'output_schema' => ['type' => 'object', 'properties' => $r[6], 'required' => ['summary']],
            'allowed_roles' => ['admin'],
            'timeout_seconds' => 300,
            'max_retries' => 1,
            'config' => ['sandbox_only' => true, 'pilot' => 'autonomous_development'] + (isset(self::ROLES[$r[0]::key()]) ? ['role' => self::ROLES[$r[0]::key()]] : []),
        ], $rows);
    }
}
