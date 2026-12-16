<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\Agent;
use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Model\DevModel;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\Support\AiAuditLogger;
use Closure;

use RuntimeException;

/**
 * What the seven pilot agents share. The rules that must hold for all of them are here, not in each agent:
 * the master switch, the role check, opening the workspace from the CALLER's institute (never from input), the audit
 * lines around every run, and the failure types the orchestrator reads (InvalidArgument = never retry).
 */
abstract class AbstractDevAgent implements Agent
{
    public function __construct(
        protected readonly DevPilotPolicy $policy,
        protected readonly DevModel $model,
        protected readonly ?AiAuditLogger $auditLogger = null,
    ) {
    }

    abstract public static function key(): string;

    /** @return array<string, mixed> must include a `summary` string */
    abstract protected function execute(AgentContext $context, SandboxWorkspace $workspace): array;

    final public function run(AgentContext $context): array
    {
        if (! $this->policy->enabled()) {
            throw new SandboxViolation('Autonomous Development is switched off (ai.dev_pilot.enabled).');
        }
        if ($context->scope->isStudent || ! in_array($context->scope->role, ['admin', 'staff'], true)) {
            throw new SandboxViolation('Autonomous Development is not available to this role.');
        }

        $instituteId = (int) $context->scope->selectedInstituteId;
        $workspace = $this->workspace($context, $instituteId, $this->mirror($context));
        $workspace->audit()->record('dev_pilot.agent.started', ['agent' => static::key(), 'user_id' => $context->scope->userId]);

        try {
            $result = $this->execute($context, $workspace);
        } catch (\Throwable $e) {
            $workspace->audit()->record('dev_pilot.agent.stopped', ['agent' => static::key(), 'error' => $e->getMessage(), 'type' => class_basename($e)]);
            throw $e;
        }

        $workspace->audit()->record('dev_pilot.agent.finished', ['agent' => static::key(), 'summary' => $result['summary'] ?? '']);

        return $result;
    }

    public function summarize(array $result): string
    {
        return (string) ($result['summary'] ?? '');
    }

    /**
     * The workspace this run acts in, always under the CALLER's institute. Opens an existing one; an agent that is
     * allowed to prepare a workspace (the Development Manager's intake) overrides this.
     *
     * @param  (Closure(string, array<string, mixed>): void)|null  $mirror
     */
    protected function workspace(AgentContext $context, int $instituteId, ?Closure $mirror): SandboxWorkspace
    {
        return SandboxWorkspace::open($this->policy, $instituteId, (string) ($context->input['workspace'] ?? ''), $mirror);
    }

    /** Mirror the pilot's audit lines into the platform's audit table. */
    private function mirror(AgentContext $context): ?Closure
    {
        $logger = $this->auditLogger;
        if ($logger === null) {
            return null;
        }

        return static function (string $event, array $payload) use ($logger, $context): void {
            $logger->record($event, $context->scope, [
                'actor_type' => 'agent',
                'actor_label' => 'Autonomous Development',
                'message' => $event,
                'payload' => $payload,
            ]);
        };
    }

    /**
     * One model call that must return usable JSON. A null answer is a transient provider problem (retryable); a malformed
     * one is checked by the caller.
     *
     * @return array<string, mixed>
     */
    protected function ask(AgentContext $context, string $system, string $user, int $maxTokens = 3000): array
    {
        $answer = $this->model->json($context->scope, $system, $user, $maxTokens);
        if ($answer === null) {
            throw new RuntimeException('The model returned nothing usable (is a model configured for the dev pilot module?).');
        }

        return $answer;
    }

    /**
     * Run `$make` once and keep what it returned: a rerun after an approval must act on the SAME proposal the person
     * approved, not on a fresh, different model answer.
     *
     * @param  Closure(): array<string, mixed>  $make
     * @return array<string, mixed>
     */
    protected function remember(SandboxWorkspace $workspace, string $key, Closure $make): array
    {
        $dir = $workspace->controlPath() . DIRECTORY_SEPARATOR . 'proposals';
        @mkdir($dir, 0775, true);
        $file = $dir . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        if (is_file($file)) {
            $saved = json_decode((string) file_get_contents($file), true);
            if (is_array($saved)) {
                return $saved;
            }
        }
        $value = $make();
        file_put_contents($file, json_encode($value, JSON_UNESCAPED_SLASHES), LOCK_EX);

        return $value;
    }

    /** @return array<string, mixed> */
    protected function array(AgentContext $context, string $name): array
    {
        $value = $context->input[$name] ?? [];

        return is_array($value) ? $value : [];
    }

    protected function requirement(AgentContext $context): string
    {
        $text = trim((string) ($context->input['requirement'] ?? ''));
        if ($text === '' || mb_strlen($text) > 4000) {
            throw new SandboxViolation('A requirement of 1-4000 characters is needed.');
        }

        return $text;
    }

    /** A short text digest of the repository: the file list plus the start of the small text files. */
    protected function digest(SandboxWorkspace $workspace, int $budget = 14000): string
    {
        $lines = [];
        $used = 0;
        foreach ($workspace->tree() as $file) {
            $lines[] = sprintf('- %s (%d bytes)', $file['path'], $file['bytes']);
        }
        $out = "Files:\n" . implode("\n", $lines) . "\n";
        foreach ($workspace->tree() as $file) {
            if ($file['bytes'] > 6000 || ! preg_match('/\.(php|md|json|txt|js|ts|tsx|jsx|css|html|yml|yaml)$/i', $file['path']) || $used > $budget) {
                continue;
            }
            try {
                $body = $workspace->read($file['path']);
            } catch (SandboxViolation) {
                continue;
            }
            $used += strlen($body);
            $out .= "\n=== {$file['path']} ===\n{$body}\n";
        }

        return $out;
    }

    /**
     * Build context for fixing compiler/test errors: a numbered excerpt around each reported line so the model
     * targets the exact line, followed by the full verbatim file so "find" edits match character-for-character.
     *
     * @param  array<int, string>  $paths
     */
    protected function numberedErrorContext(SandboxWorkspace $workspace, array $paths, string $errorOutput = ''): string
    {
        $out = '';
        $budget = 60000;
        foreach ($paths as $path) {
            if (! $workspace->exists($path)) {
                continue;
            }
            $text = $workspace->read($path);
            $lines = preg_split('/\r?\n/', $text) ?: [];
            $hits = $this->errorLinesFor($path, $errorOutput);
            if ($hits !== [] && $lines !== []) {
                $out .= "\n=== failing lines in {$path} (line numbers for reference only; omit them from \"find\") ===\n";
                foreach (array_slice($hits, 0, 5) as $ln) {
                    $start = max(1, $ln - 8);
                    $end = min(count($lines), $ln + 8);
                    for ($i = $start; $i <= $end; $i++) {
                        $marker = $i === $ln ? '>' : ' ';
                        $out .= sprintf("%s %4d | %s\n", $marker, $i, $lines[$i - 1] ?? '');
                    }
                    $out .= "---\n";
                }
            }
            $slice = mb_substr($text, 0, $budget);
            $out .= "\n=== current {$path} ===\n{$slice}\n";
            $budget = max(8000, $budget - strlen($slice));
        }

        return $out;
    }

    /** @return array<int, int> */
    private function errorLinesFor(string $path, string $errorOutput): array
    {
        if ($errorOutput === '') {
            return [];
        }
        $quoted = preg_quote($path, '#');
        $lines = [];
        if (preg_match_all("#{$quoted}[^\\n]*?line\\s+(\\d+)#i", $errorOutput, $m)) {
            foreach ($m[1] as $n) {
                $lines[] = (int) $n;
            }
        }
        if (preg_match_all("#{$quoted}:(\\d+)#", $errorOutput, $m)) {
            foreach ($m[1] as $n) {
                $lines[] = (int) $n;
            }
        }

        return array_values(array_unique(array_filter($lines, static fn (int $n) => $n > 0)));
    }

    /**
     * Take a model's {files:[{path,content}]} proposal and keep only valid, permitted ones.
     *
     * @param  array<string, mixed>  $answer
     * @param  array<int, string>|null  $allowedPaths  when set, only these paths may appear
     * @return array<string, string>
     */
    protected function proposedFiles(SandboxWorkspace $workspace, array $answer, ?array $allowedPaths = null): array
    {
        $files = [];
        foreach ((array) ($answer['files'] ?? []) as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null) || ! is_string($f['content'] ?? null)) {
                continue;
            }
            $path = $workspace->guard()->clean($f['path']);
            if ($allowedPaths !== null && ! in_array($path, $allowedPaths, true)) {
                throw new SandboxViolation("The model proposed a file outside the plan: {$path}");
            }
            if ($workspace->exists($path) && strlen($f['content']) < strlen($workspace->read($path)) * 0.6) {
                throw new RuntimeException("The model returned a much shorter {$path} than the current one; refused as it looks cut off.");
            }
            $files[$path] = $f['content'];
        }
        if ($files === []) {
            throw new RuntimeException('The model proposed no usable files.');
        }

        return $files;
    }

    /**
     * Turn the model's answer into whole new file contents: edits are applied to the current text, so the rest of the file is
     * kept exactly; an edit that does not match exactly once is refused rather than guessed.
     *
     * @param  array<string, string>  $proposed
     * @param  array<int, string>|null  $paths  when set, only these paths may appear
     * @return array<string, string>
     */
    protected function applyEdits(SandboxWorkspace $workspace, array $proposed, array $answer, ?array $paths = null): array
    {
        $out = [];
        foreach ((array) ($answer['files'] ?? []) as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null)) {
                continue;
            }
            $path = $workspace->guard()->clean($f['path']);
            if ($paths !== null && ! in_array($path, $paths, true)) {
                throw new SandboxViolation("The model proposed a file outside the plan: {$path}");
            }
            $exists = isset($proposed[$path]) || $workspace->exists($path);
            if (isset($f['edits']) && is_array($f['edits'])) {
                if (! $exists) {
                    throw new RuntimeException("The model gave edits for {$path}, which does not exist yet.");
                }
                $text = $out[$path] ?? $proposed[$path] ?? $workspace->read($path);
                foreach ($f['edits'] as $e) {
                    $find = is_array($e) && is_string($e['find'] ?? null) ? $e['find'] : '';
                    $replace = is_array($e) && is_string($e['replace'] ?? null) ? $e['replace'] : null;
                    if ($find === '' || $replace === null) {
                        throw new RuntimeException("An edit to {$path} had no \"find\" or no \"replace\".");
                    }
                    $text = $this->replaceOnce($text, $find, $replace, $path);
                }
                $out[$path] = $text;
            } elseif (is_string($f['content'] ?? null)) {
                if ($exists) {
                    $old = $proposed[$path] ?? $workspace->read($path);
                    if (strlen($f['content']) < strlen($old) * 0.6) {
                        throw new RuntimeException("The model returned a much shorter {$path} than the current one; refused as it looks cut off.");
                    }
                }
                $out[$path] = $f['content'];
            }
        }
        if ($out === []) {
            throw new RuntimeException('The model proposed no usable files.');
        }

        return $out;
    }

    /**
     * Replace one piece of a file. The model copies text with "\n" line ends and may drop trailing spaces, while the file may
     * use "\r\n": so match exactly first, then line by line ignoring line ends and surrounding spaces. Zero or several matches
     * are refused (never guessed), with a message the model can act on.
     */
    protected function replaceOnce(string $text, string $find, string $replace, string $path): string
    {
        $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $count = substr_count($text, $find);
        if ($count === 1) {
            return str_replace($find, $replace, $text);
        }
        if ($count > 1) {
            throw new RuntimeException("The \"find\" text for {$path} appears {$count} times; include more surrounding lines so it is unique.");
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $want = array_map('trim', explode("\n", trim(str_replace("\r\n", "\n", $find), "\n")));
        $n = count($want);
        $hits = [];
        for ($i = 0; $i + $n <= count($lines); $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (trim($lines[$i + $j]) !== $want[$j]) {
                    continue 2;
                }
            }
            $hits[] = $i;
        }
        if (count($hits) !== 1) {
            throw new RuntimeException(count($hits) === 0
                ? "The \"find\" text for {$path} was not found in the file; copy whole lines exactly from the current file."
                : "The \"find\" text for {$path} matches " . count($hits) . ' places; include more surrounding lines so it is unique.');
        }

        $new = explode("\n", rtrim(str_replace("\r\n", "\n", $replace), "\n"));
        array_splice($lines, $hits[0], $n, $new);

        return implode($eol, $eol === "\r\n" ? array_map(static fn (string $l) => rtrim($l, "\r"), $lines) : $lines);
    }

    /** @param array<string, string> $files @return array<int, array{path: string, bytes: int, sensitive: bool}> */
    protected function applyProposed(SandboxWorkspace $workspace, array $files): array
    {
        $sensitive = $workspace->sensitiveSubset($files);
        $proof = null;
        if ($sensitive !== []) {
            $proof = $workspace->gate()->require(
                'file_change',
                ArtifactHash::fileChange($sensitive),
                sprintf('Change %d sensitive file(s): %s', count($sensitive), implode(', ', array_keys($sensitive))),
                ['files' => array_map(static fn (string $c) => mb_substr($c, 0, 6000), $sensitive), 'diffs' => $workspace->diffFor($sensitive)]
            );
        }

        return $workspace->applyFiles($files, $proof);
    }
}
