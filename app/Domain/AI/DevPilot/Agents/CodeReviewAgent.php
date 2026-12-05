<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Sandbox\SecretScrubber;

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
        $runner = $workspace->runner();

        $runner->run(['git', 'add', '--', '.']);
        $diff = $runner->stagedDiff();
        $changed = $this->changedFiles($diff);

        $tests = $runner->run($this->policy->testCommand());
        $testsPassed = $tests['exit'] === 0 && ! $tests['timed_out'];

        $findings = [];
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
            . '{"verdict":"approve"|"changes_requested","findings":[{"severity":"high"|"medium"|"low","file":string,"message":string}]}.',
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
        $approve = $blocking === [] && ! $modelObjects;

        return [
            'summary' => $approve ? sprintf('Approved: %d file(s), tests pass, no blocking findings.', count($changed)) : sprintf('Changes requested: %d blocking finding(s)%s.', count($blocking), $modelObjects ? ', model objects' : ''),
            'verdict' => $approve ? 'approve' : 'changes_requested',
            'tests_passed' => $testsPassed,
            'files_changed' => $changed,
            'findings' => $findings,
            'blocking_findings' => $blocking,
        ];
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
