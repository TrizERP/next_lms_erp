<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Work\FrontendTypeCheck;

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
        if (trim($output) === '' || str_starts_with(trim($output), 'The tests did not pass')) {
            [$passed, , $output] = $this->runChecks($workspace, $command);
            if ($passed) {
                return ['summary' => 'Tests already pass; nothing to fix.', 'skipped' => true, 'passed' => true, 'attempts' => 0, 'history' => []];
            }
        }

        for ($attempt = 1; $attempt <= $this->policy->fixAttempts(); $attempt++) {
            $files = $this->remember($workspace, 'fix:' . hash('sha256', $requirement . $output) . ":{$attempt}", function () use ($context, $workspace, $requirement, $output): array {
                $targets = $this->targetFiles($workspace, $output);
                $contextBody = $targets !== [] ? $this->numberedErrorContext($workspace, $targets, $output) : $this->digest($workspace, 12000);
                $allowedNote = $targets !== [] ? ' Likely files: ' . implode(', ', $targets) . '.' : '';
                $problem = '';
                for ($try = 1; $try <= 2; $try++) {
                    $answer = $this->ask(
                        $context,
                        'You fix failing tests and compiler errors. Reply with JSON only: {"files":[{"path":string,"edits":[{"find":string,"replace":string}]}]}. '
                        . 'For an existing file give EDITS (never the whole file): each "find" is an exact, unique piece copied verbatim from the current file '
                        . '(omit line numbers) and "replace" is what it becomes. Only for a new file give {"path":string,"content":string}. '
                        . 'Fix the code, never weaken or delete the tests. Never include credentials.' . $allowedNote,
                        "Requirement:\n{$requirement}\n\nTest output:\n{$output}\n\n{$contextBody}"
                            . ($problem !== '' ? "\n\nYour previous answer was refused: {$problem}\nAnswer again with a different, exact, unique \"find\"." : ''),
                        8000
                    );

                    try {
                        $proposed = $this->applyEdits($workspace, [], $answer, null);
                    } catch (\RuntimeException $e) {
                        $problem = $e->getMessage();
                        if ($try === 2) {
                            throw $e;
                        }

                        continue;
                    }
                    // The prompt says "never weaken the tests"; this enforces it. A fix may change code, not the checks that judge it.
                    foreach (array_keys($proposed) as $path) {
                        if (preg_match('#(^|/)(tests?|spec|__tests__)(/|$)#i', $path) === 1) {
                            throw new \App\Domain\AI\DevPilot\Sandbox\SandboxViolation("The fix agent may not change tests: {$path}");
                        }
                    }

                    return $proposed;
                }

                throw new \RuntimeException('The fix agent produced no usable edit.');
            });

            $sensitive = $workspace->sensitiveSubset($files);
            $proof = $sensitive === [] ? null : $workspace->gate()->require(
                'file_change',
                ArtifactHash::fileChange($sensitive),
                sprintf('Fix attempt %d changes %d sensitive file(s): %s', $attempt, count($sensitive), implode(', ', array_keys($sensitive))),
                ['files' => array_map(static fn (string $c) => mb_substr($c, 0, 6000), $sensitive), 'diffs' => $workspace->diffFor($sensitive)]
            );
            $workspace->applyFiles($files, $proof);

            [$passed, $exitCode, $output] = $this->runChecks($workspace, $command);
            $history[] = ['attempt' => $attempt, 'files' => array_keys($files), 'passed' => $passed, 'exit_code' => $exitCode];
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

    /**
     * @param  array<int, string>  $command
     * @return array{0: bool, 1: int, 2: string}
     */
    private function runChecks(SandboxWorkspace $workspace, array $command): array
    {
        $run = $workspace->runner()->run($command);
        $passed = $run['exit'] === 0 && ! $run['timed_out'];
        $types = FrontendTypeCheck::check($workspace->repoPath(), $this->policy->frontendRoot());
        if ($types['status'] === 'failed') {
            $passed = false;
            $run['exit'] = $run['exit'] === 0 ? 1 : $run['exit'];
        }
        $output = mb_substr(($types['status'] === 'failed' ? FrontendTypeCheck::describe($types['problems']) . "\n" : '') . $run['stdout'] . "\n" . $run['stderr'], 0, 4000);

        return [$passed, (int) $run['exit'], $output];
    }

    /** @return array<int, string> */
    private function targetFiles(SandboxWorkspace $workspace, string $output): array
    {
        $candidates = [];
        if (preg_match_all('/(?:^|\s)([A-Za-z0-9_.\-\/]+\.(?:php|tsx?|jsx?|blade\.php))\b/m', $output, $m)) {
            foreach ($m[1] as $p) {
                $candidates[] = ltrim($p, '/');
            }
        }
        $status = $workspace->runner()->run(['git', 'status', '--porcelain']);
        foreach (preg_split('/\r?\n/', (string) ($status['stdout'] ?? '')) ?: [] as $line) {
            $cleaned = preg_replace('/^\s*[MADRCU?!]{1,2}\s+/', '', $line);
            if (is_string($cleaned) && $cleaned !== '') {
                $candidates[] = trim($cleaned, " \t\"");
            }
        }
        $out = [];
        foreach (array_unique($candidates) as $p) {
            if ($p !== '' && preg_match('#(^|/)(tests?|spec|__tests__)(/|$)#i', $p) !== 1 && $workspace->exists($p)) {
                $out[] = $p;
            }
        }

        return array_slice($out, 0, 8);
    }
}
