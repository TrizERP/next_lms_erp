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

    /** Off by default: nothing the agents wrote in a sandbox reaches the real application unless this is switched on. */
    public function liveApplyEnabled(): bool
    {
        return (bool) $this->c('live_apply_enabled', false);
    }

    /** The application folder approved sandbox changes are written into. Paths in the sandbox are relative to this folder. */
    public function liveRoot(): string
    {
        $set = (string) $this->c('live_root', '');

        return $set !== '' ? $set : base_path();
    }

    /** Where seed folders built automatically from a module's real files are kept. Always an allowed seed root. */
    public function seedBuildRoot(): string
    {
        $set = (string) $this->c('seed_build_root', '');

        return $set !== '' ? $set : dirname(__DIR__, 4) . '/storage/app/dev-seeds';
    }

    /** The Next.js (frontend) application folder. Sandbox paths starting with "frontend/" belong here. Empty when it is not on this machine. */
    public function frontendRoot(): string
    {
        $set = (string) $this->c('frontend_root', '');
        if ($set !== '') {
            return $set;
        }
        $guess = dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . 'lms_k12';

        return is_dir($guess) ? $guess : '';
    }

    /** Off by default: committing and pushing applied changes to the administrator's git branch needs this switch AND a confirmation. */
    public function gitPublishEnabled(): bool
    {
        return (bool) $this->c('git_publish_enabled', false);
    }

    /** A git identity/home setting (git_author_name, git_author_email, git_home); '' when not set. */
    public function gitSetting(string $key): string
    {
        return (string) $this->c($key, '');
    }

    /** Branches changes are never committed to directly. @return array<int, string> */
    public function protectedBranches(): array
    {
        $set = (string) $this->c('protected_branches', 'main,master,production,prod,release');

        return array_values(array_filter(array_map('trim', explode(',', $set))));
    }

    /** Off by default: running a database migration an agent wrote needs this switch AND an administrator's confirmation. */
    public function migrateEnabled(): bool
    {
        return (bool) $this->c('migrate_enabled', false);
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

    /**
     * Folders a registered repository's seed path must resolve inside. A repository row can name any folder, so without
     * this an administrator could point a sandbox at the application's own source or at system files.
     *
     * @return array<int, string>
     */
    public function seedRoots(): array
    {
        $set = array_values(array_filter(array_map('strval', (array) $this->c('seed_roots', [])), static fn (string $p) => trim($p) !== ''));

        return $set !== [] ? $set : [dirname($this->seedPath())];
    }

    /** Most top-level tasks one requirement may be broken into. Bounds model output and the work one run can start. */
    public function maxTasksPerRequirement(): int
    {
        return max(1, min(100, (int) $this->c('max_tasks_per_requirement', 25)));
    }

    public function maxSubtasksPerTask(): int
    {
        return max(0, min(50, (int) $this->c('max_subtasks_per_task', 10)));
    }

    /** The most seconds one call of the requirement-to-task workflow keeps running agents before it stops (resumably). */
    public function runTimeout(): int
    {
        return max(60, min(7200, (int) $this->c('run_timeout', 1800)));
    }

    /** Whether a person must approve an analysed task plan before the Development Manager delegates any of it. */
    public function requiresPlanApproval(): bool
    {
        return (bool) $this->c('require_plan_approval', true);
    }

    public function maxFileBytes(): int
    {
        return max(1024, (int) $this->c('max_file_bytes', 200000));
    }

    public function maxFiles(): int
    {
        return max(1, (int) $this->c('max_files', 400));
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
