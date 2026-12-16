<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Sandbox\SecretScrubber;
use App\Domain\AI\DevPilot\Work\FrontendTypeCheck;

/**
 * 6. Reviews the change. The blocking checks are deterministic and do not depend on the model: it re-runs the tests itself
 * rather than trusting upstream, scans the added lines for credentials and dangerous calls, and flags sensitive files.
 * The model adds quality, architecture and regression comments on top, and can only make the verdict stricter.
 */
final class CodeReviewAgent extends AbstractDevAgent
{
    /** Added-line patterns that block approval. */
    private const DANGEROUS = [
        '/\b(eval|exec|shell_exec|system|passthru|proc_open|popen|pcntl_exec)\s*\(/' => 'Calls a process or code-execution function.',
        '/\bunserialize\s*\(/' => 'Uses unserialize on possibly untrusted data.',
        '/\b(curl_exec|fsockopen|file_get_contents\s*\(\s*[\'"]https?:)/' => 'Makes a network call.',
        '/\bDROP\s+(TABLE|DATABASE)\b|\bTRUNCATE\s+TABLE\b|\bDELETE\s+FROM\b(?![^;]*\bWHERE\b)/i' => 'Contains a destructive SQL statement.',
        '/\b(var_dump|dd|dump|print_r)\s*\(/' => 'Leaves debugging output in the code.',
    ];

    public static function key(): string
    {
        return 'dev_code_review';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->requirement($context);
        $rounds = 0;
        $fixedFiles = [];
        while (true) {
            $r = $this->review($context, $workspace, $requirement);
            if ($r['approve'] || $rounds >= $this->policy->fixAttempts()) {
                break;
            }
            // The review found something to correct: have the model fix exactly what it named, then review the new code again.
            $touched = $this->fix($context, $workspace, $requirement, $r, $rounds + 1);
            if ($touched === []) {
                break;
            }
            $fixedFiles = array_values(array_unique(array_merge($fixedFiles, $touched)));
            $rounds++;
        }

        $blocking = $r['blocking'];
        $approve = $r['approve'];

        return [
            'summary' => $approve
                ? sprintf('Approved: %d file(s), tests pass, no blocking findings%s.', count($r['changed']), $rounds > 0 ? " (after {$rounds} fix round(s))" : '')
                : sprintf('Changes requested: %d blocking finding(s)%s%s.', count($blocking), $r['model_objects'] ? ', model objects' : '', $rounds > 0 ? " (still after {$rounds} fix round(s))" : '') . $this->firstProblem($r['findings']),
            'verdict' => $approve ? 'approve' : 'changes_requested',
            'tests_passed' => $r['tests_passed'],
            'files_changed' => $r['changed'],
            'findings' => $r['findings'],
            'blocking_findings' => $blocking,
            'fix_rounds' => $rounds,
            'files_fixed' => $fixedFiles,
        ];
    }

    /**
     * One review of the current sandbox state: tests re-run, rules over the added lines, then the model's own comments.
     *
     * @return array<string, mixed>
     */
    private function review(AgentContext $context, SandboxWorkspace $workspace, string $requirement): array
    {
        $runner = $workspace->runner();

        $runner->run(['git', 'add', '--', '.']);
        $diff = $runner->stagedDiff();
        $changed = $this->changedFiles($diff);

        $tests = $runner->run($this->policy->testCommand());
        $testsPassed = $tests['exit'] === 0 && ! $tests['timed_out'];
        $types = FrontendTypeCheck::check($workspace->repoPath(), $this->policy->frontendRoot());

        $findings = [];
        if ($types['status'] === 'failed') {
            $testsPassed = false;
            foreach ($types['problems'] as $p) {
                $findings[] = ['severity' => 'high', 'file' => 'frontend/' . $p['file'], 'message' => "TypeScript (line {$p['line']}): {$p['message']}", 'source' => 'rule'];
            }
        }
        foreach ($this->addedLines($diff) as [$file, $line]) {
            if (SecretScrubber::contains($line)) {
                $findings[] = ['severity' => 'high', 'file' => $file, 'message' => 'An added line looks like it contains a credential.', 'source' => 'rule'];
            }
            foreach (self::DANGEROUS as $pattern => $message) {
                if (preg_match($pattern, $line) === 1) {
                    $findings[] = ['severity' => str_contains($message, 'debugging') ? 'medium' : 'high', 'file' => $file, 'message' => $message, 'source' => 'rule'];
                }
            }
        }
        foreach ($changed as $file) {
            if ($workspace->guard()->isSensitive($file)) {
                $findings[] = ['severity' => 'medium', 'file' => $file, 'message' => 'Sensitive file changed; it needed (and has) a person\'s approval.', 'source' => 'rule'];
            }
        }
        if (! $testsPassed) {
            $findings[] = ['severity' => 'high', 'file' => '', 'message' => 'The tests do not pass.', 'source' => 'rule'];
        }
        if ($changed === []) {
            $findings[] = ['severity' => 'high', 'file' => '', 'message' => 'There is no change to review.', 'source' => 'rule'];
        }

        $answer = $this->ask(
            $context,
            'You review a code change for quality, security, architecture and regression risk. Reply with JSON only: '
            . '{"verdict":"approve"|"changes_requested","findings":[{"severity":"high"|"medium"|"low","file":string,"message":string}]}. '
            . 'Check above all that the change really does what the requirement asks end to end (for example a form field name must match what the controller reads). '
            . 'Request changes only for real defects, and name each one precisely.',
            "Requirement:\n{$requirement}\n\nDiff:\n" . mb_substr($diff, 0, 16000),
            2500
        );
        foreach (array_slice((array) ($answer['findings'] ?? []), 0, 20) as $f) {
            if (is_array($f)) {
                $severity = in_array($f['severity'] ?? '', ['high', 'medium', 'low'], true) ? $f['severity'] : 'low';
                $findings[] = ['severity' => $severity, 'file' => mb_substr((string) ($f['file'] ?? ''), 0, 200), 'message' => mb_substr((string) ($f['message'] ?? ''), 0, 400), 'source' => 'model'];
            }
        }

        $blocking = array_values(array_filter($findings, static fn ($f) => $f['severity'] === 'high'));
        $modelObjects = ($answer['verdict'] ?? '') === 'changes_requested';

        return [
            'approve' => $blocking === [] && ! $modelObjects,
            'blocking' => $blocking,
            'model_objects' => $modelObjects,
            'findings' => $findings,
            'changed' => $changed,
            'tests_passed' => $testsPassed,
        ];
    }

    /**
     * Ask the model to correct the findings with edits to the changed files, and write them (the same sensitive-file approval
     * as the coding agent). Tests and other files outside the change are never touched. Returns the files it changed.
     *
     * @param  array<string, mixed>  $r
     * @return array<int, string>
     */
    private function fix(AgentContext $context, SandboxWorkspace $workspace, string $requirement, array $r, int $round): array
    {
        $paths = array_values(array_filter(
            array_map('strval', $r['changed']),
            fn (string $p) => preg_match('#(^|/)(tests?|spec|__tests__)(/|$)#i', $p) !== 1 && $workspace->exists($p)
        ));
        if ($paths === []) {
            return [];
        }
        $problems = array_values(array_filter($r['findings'], static fn ($f) => in_array($f['severity'], ['high', 'medium'], true) && ! str_contains((string) $f['message'], 'approval')));
        $list = '';
        foreach ($problems as $f) {
            $list .= '- [' . $f['severity'] . '] ' . ($f['file'] !== '' ? $f['file'] . ': ' : '') . $f['message'] . "\n";
        }
        if ($list === '') {
            $list = "- The reviewer asked for changes without naming a defect; re-check the change against the requirement and fix any mismatch between the screen, the controller and the data.\n";
        }
        $current = '';
        foreach ($paths as $p) {
            $current .= "\n=== current {$p} ===\n" . mb_substr($workspace->read($p), 0, 60000) . "\n";
        }

        try {
            $files = $this->remember($workspace, 'review-fix:' . hash('sha256', $requirement . $list . $current) . ":{$round}", function () use ($context, $workspace, $requirement, $list, $current, $paths): array {
                $problem = '';
                for ($try = 1; $try <= 3; $try++) {
                    $answer = $this->ask(
                        $context,
                        'You correct a code change after a review. Reply with JSON only: {"files":[{"path":string,"edits":[{"find":string,"replace":string}]}]}. '
                        . 'Each "find" is an exact, unique piece (one to three whole lines, keep the indentation) of the CURRENT file and "replace" is what it becomes. '
                        . 'Fix exactly the review findings, change nothing else, never touch tests. Only these paths may appear: ' . implode(', ', $paths) . '. Never include credentials.',
                        "Requirement:\n{$requirement}\n\nReview findings:\n{$list}\n{$current}"
                            . ($problem !== '' ? "\n\nYour previous answer was refused: {$problem}\nAnswer again with a different, exact, unique \"find\"." : ''),
                        6000
                    );
                    try {
                        return $this->applyEdits($workspace, [], $answer, $paths);
                    } catch (\RuntimeException $e) {
                        $problem = $e->getMessage();
                        if ($try === 3) {
                            throw $e; // not cached: a retry asks the model again
                        }
                    }
                }

                throw new \RuntimeException('The model gave no usable fix.');
            });
        } catch (\RuntimeException) {
            return []; // the review then simply stays at "changes requested", with its findings
        }
        if ($files === []) {
            return [];
        }
        $this->applyProposed($workspace, $files);

        return array_keys($files);
    }

    /** @param array<int, array<string, mixed>> $findings */
    private function firstProblem(array $findings): string
    {
        foreach ($findings as $f) {
            if (in_array($f['severity'], ['high', 'medium'], true)) {
                return ' First problem: ' . mb_substr(($f['file'] !== '' ? $f['file'] . ': ' : '') . $f['message'], 0, 200);
            }
        }

        return '';
    }

    /** @return array<int, string> */
    private function changedFiles(string $diff): array
    {
        preg_match_all('#^diff --git a/(.+?) b/#m', $diff, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function addedLines(string $diff): array
    {
        $out = [];
        $file = '';
        foreach (preg_split('/\r?\n/', $diff) ?: [] as $line) {
            if (str_starts_with($line, 'diff --git')) {
                preg_match('#b/(.+)$#', $line, $m);
                $file = $m[1] ?? '';
            } elseif (str_starts_with($line, '+') && ! str_starts_with($line, '+++')) {
                $out[] = [$file, substr($line, 1)];
            }
        }

        return $out;
    }
}
