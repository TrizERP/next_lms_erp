<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Sandbox\UnifiedDiff;
use App\Models\AutonomousDev\DevRepository;
use App\Models\AutonomousDev\DevTask;
use App\Services\Mcp\McpRequestContext;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Carries a finished requirement's sandbox changes into the real application.
 *
 * The agents only ever write inside a sandbox copy of the repository seed. This is the one step that touches the real
 * folder, and it is deliberately narrow: switched off unless AI_DEV_PILOT_LIVE_APPLY is on, only for a requirement that is
 * Done with a completed testing task, only files that differ from the seed, never over a live file that changed since the
 * seed was taken, never configuration, database, dependency or credential files, every overwritten file backed up first,
 * PHP linted after writing with everything restored if a file fails, and the whole act audited in the workspace trail.
 * The administrator picks the files, so the call is the approval.
 */
final class LiveApplyService
{
    /** Never written to the live application by this service, whatever the sandbox holds. */
    private const DENY = [
        '.env*', '.git/*', '.github/*', 'vendor/*', 'node_modules/*', 'storage/*', 'bootstrap/*', 'database/*', 'config/*',
        'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'public/index.php', 'tests/run.php',
        '.next/*', 'next.config.*', 'tsconfig.json', 'pnpm-lock.yaml', 'yarn.lock',
    ];

    /** Sandbox paths under this folder belong to the Next.js frontend application, not to the Laravel one. */
    public const FRONTEND_PREFIX = 'frontend/';

    public function __construct(private readonly DevPilotPolicy $policy, private readonly RequirementService $requirements)
    {
    }

    /**
     * Every file the sandbox changed, with the diff against the live file and whether it may be applied.
     *
     * @return array<string, mixed>
     */
    public function changes(McpRequestContext $scope, int $requirementId): array
    {
        [$requirement, $ws, $seed] = $this->open($scope, $requirementId);
        $live = $this->liveRoot();
        $files = [];

        foreach ($ws->tree() as $entry) {
            $path = $entry['path'];
            $seedFile = $seed . '/' . $path;
            try {
                $new = $ws->read($path);
            } catch (SandboxViolation) {
                continue; // unreadable or oversized files are never applied
            }
            $inSeed = is_file($seedFile);
            if ($inSeed && hash_equals(sha1_file($seedFile) ?: '', sha1($new))) {
                continue; // unchanged
            }

            $liveFile = $this->absolute($path);
            $liveExists = $liveFile !== null && is_file($liveFile);
            $old = $liveExists ? (string) file_get_contents($liveFile) : null;
            $reason = $liveExists && $old === $new
                ? 'Already applied to the live module. You can commit it to git below.'
                : ($liveFile === null
                ? 'The frontend application folder is not on this server (AI_DEV_PILOT_FRONTEND_ROOT).'
                : $this->blocked($path, $inSeed, $liveExists, $inSeed ? (string) file_get_contents($seedFile) : null, $old));

            $files[] = [
                'path' => $path,
                'repo' => $this->isFrontend($path) ? 'frontend' : 'backend',
                'status' => $inSeed ? 'modified' : 'new',
                'bytes' => strlen($new),
                'blocked' => $reason !== null,
                'reason' => $reason,
                'diff' => mb_substr(UnifiedDiff::make($path, $old, $new), 0, 30000),
            ];
        }

        return [
            'requirement' => ['id' => $requirement->id, 'reference' => $requirement->reference],
            'live_apply_enabled' => $this->policy->liveApplyEnabled(),
            'files' => $files,
        ];
    }

    /**
     * Write the chosen files into the real application.
     *
     * @param  array<int, string>  $paths
     * @return array<string, mixed>
     */
    public function apply(McpRequestContext $scope, int $requirementId, array $paths): array
    {
        if (! $this->policy->liveApplyEnabled()) {
            throw WorkException::conflict('Applying changes to the live application is switched off for this installation (AI_DEV_PILOT_LIVE_APPLY).');
        }
        $paths = array_values(array_unique(array_map('strval', $paths)));
        if ($paths === []) {
            throw WorkException::invalid('Choose at least one file to apply.');
        }

        $report = $this->changes($scope, $requirementId);
        $byPath = [];
        foreach ($report['files'] as $f) {
            $byPath[$f['path']] = $f;
        }
        foreach ($paths as $p) {
            if (! isset($byPath[$p])) {
                throw WorkException::invalid("{$p} is not a changed file of this requirement.");
            }
            if ($byPath[$p]['blocked']) {
                throw WorkException::invalid("{$p} cannot be applied: {$byPath[$p]['reason']}");
            }
        }

        [$requirement, $ws] = $this->open($scope, $requirementId);
        $backup = storage_path('app/dev-live-backups/' . $requirement->reference . '-' . date('Ymd-His'));
        $written = [];   // path => existed before
        try {
            foreach ($paths as $p) {
                $target = (string) $this->absolute($p);
                $this->assertInside($target, $this->rootOf($p));
                $existed = is_file($target);
                if ($existed) {
                    $copy = $backup . '/' . $p;
                    $this->ensureDir(dirname($copy));
                    if (! @copy($target, $copy)) {
                        throw WorkException::conflict("Could not back up {$p}; nothing was changed.");
                    }
                }
                $this->ensureDir(dirname($target));
                $tmp = $target . '.devpilot.tmp';
                if (@file_put_contents($tmp, $ws->read($p)) === false || ! @rename($tmp, $target)) {
                    @unlink($tmp);
                    throw WorkException::conflict("Could not write {$p}.");
                }
                $written[$p] = $existed;
                if (str_ends_with(strtolower($p), '.php')) {
                    $lint = new Process([PHP_BINARY, '-l', $target]);
                    $lint->run();
                    if (! $lint->isSuccessful()) {
                        throw WorkException::invalid("{$p} has a PHP syntax error, so nothing was applied.");
                    }
                }
            }
            // The sandbox tests only parse PHP, so a TypeScript mistake in a Next.js file would pass them and then fail `next build`.
            $typeCheck = $this->typeCheck(array_keys($written));
            if ($typeCheck['status'] === 'failed') {
                $lines = array_map(static fn (array $x) => "{$x['file']}:{$x['line']} {$x['message']}", array_slice($typeCheck['problems'], 0, 5));
                throw WorkException::invalid('The frontend change has TypeScript errors, so nothing was applied (the next build would fail): ' . implode(' | ', $lines));
            }
        } catch (\Throwable $e) {
            foreach ($written as $p => $existed) {
                $target = (string) $this->absolute($p);
                $existed ? @copy($backup . '/' . $p, $target) : @unlink($target);
            }
            throw $e;
        }

        $ws->audit()->record('dev_pilot.live.applied', ['requirement' => $requirement->reference, 'files' => array_keys($written), 'backup' => basename($backup), 'user' => $scope->userId]);

        return ['applied' => array_keys($written), 'backup' => basename($backup), 'type_check' => $typeCheck, 'restore_hint' => 'Overwritten files were copied to storage/app/dev-live-backups/' . basename($backup) . '.'];
    }

    /**
     * TypeScript check of the written Next.js files, using the frontend's own compiler. Skipped (and said so) when there is nothing to
     * check or node / the frontend folder is not available here; it never blocks an apply it could not run.
     *
     * @param  array<int, string>  $written  sandbox paths that were just written
     * @return array{status: string, reason: string|null, problems: array<int, array{file: string, line: int, message: string}>}
     */
    private function typeCheck(array $written): array
    {
        $rels = [];
        foreach ($written as $p) {
            if ($this->isFrontend($p) && preg_match('/\.tsx?$/i', $p) === 1) {
                $rels[] = substr($p, strlen(self::FRONTEND_PREFIX));
            }
        }
        if ($rels === []) {
            return ['status' => 'none', 'reason' => 'No TypeScript file was changed.', 'problems' => []];
        }
        $root = $this->policy->frontendRoot();
        $node = (new ExecutableFinder())->find('node');
        if ($root === '' || ! is_dir($root) || $node === null) {
            return ['status' => 'skipped', 'reason' => $node === null ? 'node is not available on this server.' : 'The frontend folder is not on this server.', 'problems' => []];
        }
        $run = new Process([$node, __DIR__ . '/ts-check.cjs', ...$rels], $root, null, null, 180);
        try {
            $run->run();
        } catch (\Throwable $e) {
            return ['status' => 'skipped', 'reason' => 'The TypeScript check could not run: ' . $e->getMessage(), 'problems' => []];
        }
        $out = json_decode(trim($run->getOutput()), true);
        if (! is_array($out) || ! isset($out['status'])) {
            return ['status' => 'skipped', 'reason' => 'The TypeScript check gave no result.', 'problems' => []];
        }

        return ['status' => (string) $out['status'], 'reason' => $out['reason'] ?? null, 'problems' => array_values($out['problems'] ?? [])];
    }

    /**
     * The sandbox's changed files that are ALREADY in the live application with exactly the sandbox's content (that is, applied),
     * with the folder each belongs to. What a git publish may commit: nothing else, and nothing that was not applied.
     *
     * @return array<int, array{path: string, repo: string, root: string, rel: string}>
     */
    public function appliedFiles(McpRequestContext $scope, int $requirementId): array
    {
        [, $ws, $seed] = $this->open($scope, $requirementId);
        $out = [];
        foreach ($ws->tree() as $entry) {
            $path = $entry['path'];
            try {
                $new = $ws->read($path);
            } catch (SandboxViolation) {
                continue;
            }
            $seedFile = $seed . '/' . $path;
            if (is_file($seedFile) && hash_equals(sha1_file($seedFile) ?: '', sha1($new))) {
                continue;
            }
            $abs = $this->absolute($path);
            if ($abs === null || ! is_file($abs) || ! hash_equals(sha1($new), sha1_file($abs) ?: '')) {
                continue;
            }
            foreach (self::DENY as $pattern) {
                $rel = $this->relative($path);
                if (fnmatch($pattern, $rel) || fnmatch($pattern, basename($rel))) {
                    continue 2;
                }
            }
            $out[] = ['path' => $path, 'repo' => $this->isFrontend($path) ? 'frontend' : 'backend', 'root' => $this->rootOf($path), 'rel' => $this->relative($path)];
        }

        return $out;
    }

    public function isFrontend(string $path): bool
    {
        return str_starts_with($path, self::FRONTEND_PREFIX);
    }

    /** The path inside its own application folder. */
    private function relative(string $path): string
    {
        return $this->isFrontend($path) ? substr($path, strlen(self::FRONTEND_PREFIX)) : $path;
    }

    /** The real folder a sandbox path is written into. */
    private function rootOf(string $path): string
    {
        if (! $this->isFrontend($path)) {
            return $this->liveRoot();
        }
        $set = $this->policy->frontendRoot();
        $root = $set !== '' ? realpath($set) : false;
        if ($root === false || ! is_dir($root)) {
            throw WorkException::conflict('The frontend application folder is not available on this server.');
        }

        return rtrim(str_replace('\\', '/', $root), '/');
    }

    /** The absolute live path of a sandbox path, or null when its application folder is not here. */
    private function absolute(string $path): ?string
    {
        try {
            return $this->rootOf($path) . '/' . $this->relative($path);
        } catch (WorkException) {
            return null;
        }
    }

    /** @return array{0: \App\Models\AutonomousDev\DevRequirement, 1: SandboxWorkspace, 2: string} */
    public function open(McpRequestContext $scope, int $requirementId): array
    {
        $requirement = $this->requirements->find($scope, $requirementId);
        if ($requirement->status !== RequirementStatus::Done->value) {
            throw WorkException::conflict('Only a finished requirement can be applied to the live application.');
        }
        $tested = DevTask::forInstitute($requirement->sub_institute_id)->where('requirement_id', $requirement->id)
            ->where('task_type', 'testing')->where('status', TaskStatus::Completed->value)->exists();
        if (! $tested) {
            throw WorkException::conflict('This requirement has no completed testing task, so it will not be applied.');
        }
        if (! $requirement->workspace_key) {
            throw WorkException::conflict('This requirement has no workspace.');
        }
        $repository = DevRepository::forInstitute($requirement->sub_institute_id)->find($requirement->repository_id);
        if ($repository === null || ! $repository->seed_path) {
            throw WorkException::conflict('The requirement\'s repository has no seed folder to compare against.');
        }
        $seed = str_replace('\\', '/', (new SeedPathGuard($this->policy))->resolve((string) $repository->seed_path));

        try {
            $ws = SandboxWorkspace::open($this->policy, $requirement->sub_institute_id, (string) $requirement->workspace_key);
        } catch (SandboxViolation $e) {
            throw WorkException::conflict($e->getMessage());
        }

        return [$requirement, $ws, $seed];
    }

    public function liveRoot(): string
    {
        $root = realpath($this->policy->liveRoot());
        if ($root === false || ! is_dir($root)) {
            throw WorkException::conflict('The live application folder is not available.');
        }

        return rtrim(str_replace('\\', '/', $root), '/');
    }

    private function blocked(string $sandboxPath, bool $inSeed, bool $liveExists, ?string $seedContent, ?string $liveContent): ?string
    {
        $path = $this->relative($sandboxPath);
        if (! $this->isFrontend($sandboxPath) && str_starts_with($path, 'database/migrations/')) {
            return 'A database change. Review and run it from the Database changes section, which asks for its own confirmation.';
        }
        foreach (self::DENY as $pattern) {
            if (fnmatch($pattern, $path) || fnmatch($pattern, basename($path))) {
                return 'Configuration, database, dependency and credential files are never applied automatically; make this change by hand.';
            }
        }
        if ($inSeed && ! $liveExists) {
            return 'The live application no longer has this file.';
        }
        if ($inSeed && $liveExists && $seedContent !== $liveContent) {
            return 'The live file changed after the sandbox was made. Applying would overwrite those newer edits.';
        }
        if (! $inSeed && $liveExists) {
            return 'A file with this name already exists in the live application.';
        }

        return null;
    }

    private function assertInside(string $target, string $live): void
    {
        $probe = $target;
        while (! file_exists($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                throw WorkException::invalid('The path does not resolve.');
            }
            $probe = $parent;
        }
        $real = realpath($probe);
        if ($real === false || ! SeedPathGuard::inside($real, $live)) {
            throw WorkException::invalid('The path resolves outside the live application folder.');
        }
    }

    private function ensureDir(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw WorkException::conflict('Could not create a folder for the change.');
        }
    }
}
