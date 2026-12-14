<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;

/**
 * 5. When the tests failed, reads the failure, proposes a fix, applies it (same sensitive-file approval as the coding
 * agent) and re-runs the tests, up to a fixed number of attempts. When the tests already passed it does nothing.
 */
final class ErrorFixingAgent extends AbstractDevAgent
{
    public static function key(): string
    {
        return 'dev_error_fixing';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $test = $this->array($context, 'test_result');
        if (($test['passed'] ?? false) === true) {
            return ['summary' => 'Tests already pass; nothing to fix.', 'skipped' => true, 'passed' => true, 'attempts' => 0, 'history' => []];
        }

        $requirement = $this->requirement($context);
        $command = is_array($test['command'] ?? null) ? $test['command'] : explode(' ', (string) ($test['command'] ?? '')) ;
        $command = array_values(array_filter(array_map('strval', $command), static fn ($p) => $p !== '')) ?: $this->policy->testCommand();

        $history = [];
        $passed = false;
        $output = (string) ($test['output'] ?? '');

        for ($attempt = 1; $attempt <= $this->policy->fixAttempts(); $attempt++) {
            $files = $this->remember($workspace, 'fix:' . hash('sha256', $requirement . $output) . ":{$attempt}", function () use ($context, $workspace, $requirement, $output): array {
                $answer = $this->ask(
                    $context,
                    'You fix failing tests. Reply with JSON only: {"files":[{"path":string,"content":string}]} giving the COMPLETE new '
                    . 'content of every file you change. Fix the code, never weaken or delete the tests. Never include credentials.',
                    "Requirement:\n{$requirement}\n\nTest output:\n{$output}\n\n" . $this->digest($workspace, 12000),
                    6000
                );

                $proposed = $this->proposedFiles($workspace, $answer);
                // The prompt says "never weaken the tests"; this enforces it. A fix may change code, not the checks that judge it.
                foreach (array_keys($proposed) as $path) {
                    if (preg_match('#(^|/)(tests?|spec|__tests__)(/|$)#i', $path) === 1) {
                        throw new \App\Domain\AI\DevPilot\Sandbox\SandboxViolation("The fix agent may not change tests: {$path}");
                    }
                }

                return $proposed;
            });

            $sensitive = $workspace->sensitiveSubset($files);
            $proof = $sensitive === [] ? null : $workspace->gate()->require(
                'file_change',
                ArtifactHash::fileChange($sensitive),
                sprintf('Fix attempt %d changes %d sensitive file(s): %s', $attempt, count($sensitive), implode(', ', array_keys($sensitive))),
                ['files' => array_map(static fn (string $c) => mb_substr($c, 0, 6000), $sensitive), 'diffs' => $workspace->diffFor($sensitive)]
            );
            $workspace->applyFiles($files, $proof);

            $run = $workspace->runner()->run($command);
            $passed = $run['exit'] === 0 && ! $run['timed_out'];
            $output = mb_substr($run['stdout'] . "\n" . $run['stderr'], 0, 4000);
            $history[] = ['attempt' => $attempt, 'files' => array_keys($files), 'passed' => $passed, 'exit_code' => $run['exit']];
            $workspace->audit()->record('dev_pilot.fix.attempt', end($history));

            if ($passed) {
                break;
            }
        }

        return [
            'summary' => $passed ? sprintf('Fixed after %d attempt(s); tests pass.', count($history)) : sprintf('Tests still fail after %d attempt(s).', count($history)),
            'skipped' => false,
            'passed' => $passed,
            'attempts' => count($history),
            'history' => $history,
            'output' => $output,
        ];
    }
}
