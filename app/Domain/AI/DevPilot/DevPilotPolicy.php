<?php

namespace App\Domain\AI\DevPilot;

/**
 * Settings for the Autonomous Development pilot, read from `ai.dev_pilot`. Everything is off or tightest by default.
 */
class DevPilotPolicy
{
    /** Paths whose change a person must approve first (fnmatch patterns, matched against the repo-relative path). */
    public const SENSITIVE = [
        'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'phpunit.xml', 'Dockerfile', 'docker-compose*',
        'config/*', 'routes/*', 'database/*', 'migrations/*', '.github/*', '.gitignore', '.gitattributes',
        '*.sh', '*.bat', '*.cmd', '*.ps1', 'app/Http/Middleware/*', 'app/Providers/*', '*auth*', '*Auth*', '*permission*', '*security*',
    ];

    public const PROTECTED_BRANCHES = ['main', 'master', 'production', 'prod', 'release', 'develop', 'development', 'staging'];

    public function __construct(private readonly ?array $cfg = null)
    {
    }

    private function c(string $key, mixed $default): mixed
    {
        $cfg = $this->cfg ?? (array) config('ai.dev_pilot', []);

        return $cfg[$key] ?? $default;
    }

    /** The master switch. Off unless someone turns it on in the environment. */
    public function enabled(): bool
    {
        return (bool) $this->c('enabled', false);
    }

    public function sandboxRoot(): string
    {
        $set = $this->c('sandbox_root', null);

        return (string) ($set ?? storage_path('app/dev-sandbox'));
    }

    public function seedPath(): string
    {
        $set = $this->c('seed_path', null);

        return (string) ($set ?? base_path('resources/dev-pilot/sample-repo'));
    }

    public function maxFileBytes(): int
    {
        return max(1024, (int) $this->c('max_file_bytes', 200000));
    }

    public function maxFiles(): int
    {
        return max(1, (int) $this->c('max_files', 300));
    }

    public function commandTimeout(): int
    {
        return max(1, min(300, (int) $this->c('command_timeout', 60)));
    }

    public function maxOutputBytes(): int
    {
        return max(1024, (int) $this->c('max_output_bytes', 65536));
    }

    public function fixAttempts(): int
    {
        return max(0, min(5, (int) $this->c('fix_attempts', 2)));
    }

    public function maxPlanSteps(): int
    {
        return max(1, min(20, (int) $this->c('max_plan_steps', 12)));
    }

    public function aiModule(): string
    {
        return (string) $this->c('ai_module', 'agent_reasoning');
    }

    /** @return array<int, string> */
    public function testCommand(): array
    {
        $cmd = $this->c('test_command', ['php', 'tests/run.php']);

        return is_array($cmd) ? array_values(array_map('strval', $cmd)) : ['php', 'tests/run.php'];
    }

    public function baseBranch(): string
    {
        return (string) $this->c('base_branch', 'main');
    }

    /** @return array<int, string> */
    public function sensitivePatterns(): array
    {
        return array_values(array_unique(array_merge(self::SENSITIVE, (array) $this->c('sensitive_patterns', []))));
    }
}
