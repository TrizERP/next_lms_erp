<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Work\FrontendTypeCheck;

/** 4. Runs the project's tests through the sandbox's allowlist and reports exactly what happened. A failing test is a result, not an error. */
final class TestingAgent extends AbstractDevAgent
{
    public static function key(): string
    {
        return 'dev_testing';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $command = $this->command($context);
        $run = $workspace->runner()->run($command);
        $passed = $run['exit'] === 0 && ! $run['timed_out'];
        // The sandbox cannot start programs, so the frontend's TypeScript check runs here, outside it.
        $types = FrontendTypeCheck::check($workspace->repoPath(), $this->policy->frontendRoot());
        $typeFailed = $types['status'] === 'failed';
        if ($typeFailed) {
            $passed = false;
            $run['exit'] = $run['exit'] === 0 ? 1 : $run['exit'];
        }

        return [
            'summary' => $passed ? 'Tests passed.' : ($run['timed_out'] ? 'Tests timed out.' : ($typeFailed ? 'Tests failed: the frontend change has TypeScript errors.' : 'Tests failed (exit ' . $run['exit'] . ').')),
            'passed' => $passed,
            'exit_code' => $run['exit'],
            'timed_out' => $run['timed_out'],
            'command' => implode(' ', $command),
            'type_check' => ['status' => $types['status'], 'reason' => $types['reason']],
            'output' => mb_substr(($typeFailed ? FrontendTypeCheck::describe($types['problems']) . "\n" : '') . $run['stdout'] . ($run['stderr'] !== '' ? "\n" . $run['stderr'] : ''), 0, 4000),
            'duration_ms' => $run['duration_ms'],
        ];
    }

    /** @return array<int, string> */
    private function command(AgentContext $context): array
    {
        $given = $context->input['test_command'] ?? null;

        // Whatever is given still goes through the command allowlist when it runs.
        return is_array($given) && $given !== [] ? array_values(array_map('strval', $given)) : $this->policy->testCommand();
    }
}
