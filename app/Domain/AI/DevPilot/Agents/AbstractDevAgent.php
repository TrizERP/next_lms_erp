<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\Agent;
use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\DevPilotPolicy;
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
            if ($file['bytes'] > 6000 || ! preg_match('/\.(php|md|json|txt|js|ts|css|html|yml|yaml)$/i', $file['path']) || $used > $budget) {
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
            $files[$path] = $f['content'];
        }
        if ($files === []) {
            throw new RuntimeException('The model proposed no usable files.');
        }

        return $files;
    }
}
