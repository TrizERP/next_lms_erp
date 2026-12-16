<?php

namespace App\Domain\AI\DevPilot\Sandbox;

use App\Domain\AI\DevPilot\Approval\ApprovalProof;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Approval\DevApprovalGate;
use App\Domain\AI\DevPilot\Audit\DevAuditTrail;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use Closure;

/**
 * One isolated working copy: `<root>/<institute>/<runKey>/repo` (what agents see) beside `.../control` (approvals, audit,
 * recordings: never reachable through this class's file API). The institute is a path segment taken from the caller's
 * authenticated scope, so a workspace can only be opened by the institute that created it.
 */
final class SandboxWorkspace
{
    private function __construct(
        public readonly string $runKey,
        public readonly int $instituteId,
        private readonly string $base,
        private readonly string $repo,
        private readonly string $control,
        private readonly PathGuard $guard,
        private readonly CommandRunner $runner,
        private readonly DevAuditTrail $audit,
        private readonly DevPilotPolicy $policy,
    ) {
    }

    public static function validRunKey(string $runKey): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{7,63}$/', $runKey) === 1;
    }

    /** @param (Closure(string, array<string, mixed>): void)|null $mirror */
    public static function create(DevPilotPolicy $policy, int $instituteId, string $runKey, ?string $seedPath = null, ?Closure $mirror = null): self
    {
        if ($instituteId <= 0 || ! self::validRunKey($runKey)) {
            throw new SandboxViolation('Invalid institute or workspace name.');
        }
        $root = self::root($policy);
        $base = $root . DIRECTORY_SEPARATOR . $instituteId . DIRECTORY_SEPARATOR . $runKey;
        if (file_exists($base)) {
            throw new SandboxViolation('That workspace already exists.');
        }
        $repo = $base . DIRECTORY_SEPARATOR . 'repo';
        $control = $base . DIRECTORY_SEPARATOR . 'control';
        foreach ([$repo, $control] as $dir) {
            if (! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new \RuntimeException('Could not create the workspace directory.');
            }
        }

        $seed = $seedPath ?? $policy->seedPath();
        if ($seed === '' || ! is_dir($seed)) {
            throw new SandboxViolation('The sample repository to start from is not available.');
        }

        try {
            self::copyTree(realpath($seed), realpath($repo), $policy, new PathGuard((string) realpath($repo), $policy));
            $ws = self::assemble($policy, $instituteId, $runKey, $base, $mirror);
            $ws->runner->initRepository();
            $ws->audit->record('dev_pilot.workspace.created', ['seed' => basename($seed), 'files' => count($ws->tree())]);

            return $ws;
        } catch (\Throwable $e) {
            self::removeTree($base);
            throw $e;
        }
    }

    /** @param (Closure(string, array<string, mixed>): void)|null $mirror */
    public static function open(DevPilotPolicy $policy, int $instituteId, string $runKey, ?Closure $mirror = null): self
    {
        if ($instituteId <= 0 || ! self::validRunKey($runKey)) {
            throw new SandboxViolation('Invalid institute or workspace name.');
        }
        $base = self::root($policy) . DIRECTORY_SEPARATOR . $instituteId . DIRECTORY_SEPARATOR . $runKey;
        if (! is_dir($base . DIRECTORY_SEPARATOR . 'repo') || ! is_dir($base . DIRECTORY_SEPARATOR . 'control')) {
            throw new SandboxViolation('No such workspace in your institute.');
        }

        return self::assemble($policy, $instituteId, $runKey, $base, $mirror);
    }

    private static function root(DevPilotPolicy $policy): string
    {
        $root = $policy->sandboxRoot();
        if (! is_dir($root) && ! @mkdir($root, 0775, true) && ! is_dir($root)) {
            throw new \RuntimeException('The sandbox root is not writable.');
        }

        return (string) realpath($root);
    }

    private static function assemble(DevPilotPolicy $policy, int $instituteId, string $runKey, string $base, ?Closure $mirror): self
    {
        $realBase = (string) realpath($base);
        $repo = $realBase . DIRECTORY_SEPARATOR . 'repo';
        $control = $realBase . DIRECTORY_SEPARATOR . 'control';
        $guard = new PathGuard($repo, $policy);
        $audit = new DevAuditTrail($control, $runKey, $instituteId, $mirror);

        $runner = new CommandRunner($guard, $policy, $audit, $repo, $control);
        $runner->relocateGitDir();

        return new self($runKey, $instituteId, $realBase, $repo, $control, $guard, $runner, $audit, $policy);
    }

    public function repoPath(): string
    {
        return $this->repo;
    }

    public function controlPath(): string
    {
        return $this->control;
    }

    public function audit(): DevAuditTrail
    {
        return $this->audit;
    }

    public function guard(): PathGuard
    {
        return $this->guard;
    }

    public function runner(): CommandRunner
    {
        return $this->runner;
    }

    public function gate(): DevApprovalGate
    {
        return new DevApprovalGate($this->control, $this->audit);
    }

    /** @return array<int, array{path: string, bytes: int}> */
    public function tree(): array
    {
        $out = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($this->repo, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $f) => $f->getFilename() !== '.git' && ! $f->isLink()
        ));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($this->repo) + 1));
                if (! $this->guard->isSecret($rel)) {
                    $out[] = ['path' => $rel, 'bytes' => (int) $file->getSize()];
                }
            }
        }
        usort($out, static fn ($a, $b) => strcmp($a['path'], $b['path']));

        return array_slice($out, 0, $this->policy->maxFiles());
    }

    public function exists(string $path): bool
    {
        try {
            return is_file($this->guard->absolute($this->guard->clean($path)));
        } catch (SandboxViolation) {
            return false;
        }
    }

    public function read(string $path): string
    {
        $abs = $this->guard->absolute($this->guard->clean($path));
        if (! is_file($abs)) {
            throw new SandboxViolation("No such file: {$path}");
        }
        if (filesize($abs) > $this->policy->maxFileBytes()) {
            throw new SandboxViolation("File is too large to read: {$path}");
        }

        return (string) file_get_contents($abs);
    }

    /**
     * Validate every proposed file, then write them all or none. A change to a sensitive path needs a proof for exactly
     * those files and that content: the check is here, at the write, so no caller can skip it.
     *
     * @param  array<string, string>  $files  path => content
     * @return array<int, array{path: string, bytes: int, sensitive: bool}>
     */
    public function applyFiles(array $files, ?ApprovalProof $proof = null): array
    {
        $clean = [];
        foreach ($files as $path => $content) {
            if (! is_string($content)) {
                throw new SandboxViolation('File content must be text.');
            }
            $rel = $this->guard->clean((string) $path);
            if (strlen($content) > $this->policy->maxFileBytes()) {
                throw new SandboxViolation("File is too large: {$rel}");
            }
            if (str_contains($content, "\0")) {
                throw new SandboxViolation("Binary content is not allowed: {$rel}");
            }
            if (SecretScrubber::contains($content)) {
                throw new SandboxViolation("The content of {$rel} looks like it contains a credential; refusing to write it.");
            }
            $this->guard->absolute($rel);
            $clean[$rel] = $content;
        }
        if (count($clean) > 50) {
            throw new SandboxViolation('Too many files in one change.');
        }

        $sensitive = $this->sensitiveSubset($clean);
        if ($sensitive !== [] && ($proof === null || ! $proof->covers('file_change', ArtifactHash::fileChange($sensitive)))) {
            $this->audit->record('dev_pilot.write.refused', ['paths' => array_keys($sensitive), 'reason' => 'no matching approval']);
            throw new SandboxViolation('Changing ' . implode(', ', array_keys($sensitive)) . ' needs a person\'s approval for exactly this content.');
        }

        $existing = array_column($this->tree(), 'path');
        if (count(array_unique(array_merge($existing, array_keys($clean)))) > $this->policy->maxFiles()) {
            throw new SandboxViolation('The workspace file limit would be exceeded.');
        }

        $written = [];
        foreach ($clean as $rel => $content) {
            $abs = $this->guard->absolute($rel);
            $dir = dirname($abs);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new \RuntimeException("Could not create a directory for {$rel}.");
            }
            // The directory now exists: confirm it still resolves inside the repo before writing.
            $realDir = realpath($dir);
            if ($realDir === false || ! $this->guard->inside($realDir)) {
                throw new SandboxViolation("Path resolves outside the sandbox: {$rel}");
            }
            file_put_contents($abs, $content);
            $written[] = ['path' => $rel, 'bytes' => strlen($content), 'sensitive' => isset($sensitive[$rel])];
        }
        $this->audit->record('dev_pilot.files.written', ['files' => $written, 'approval' => $proof?->approvalId]);

        return $written;
    }

    /**
     * What writing these files would change, as unified diffs against the files as they are now. Shown to the approver next to
     * the new content, so a decision is made on the actual change.
     *
     * @param  array<string, string>  $files
     * @return array<string, string> path => diff
     */
    public function diffFor(array $files): array
    {
        $out = [];
        foreach ($files as $path => $content) {
            $rel = $this->guard->clean((string) $path);
            $abs = $this->repo . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $old = is_file($abs) && ! is_link($abs) ? (string) file_get_contents($abs) : null;
            $out[$rel] = mb_substr(UnifiedDiff::make($rel, $old, (string) $content), 0, 20000);
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    public function sensitiveSubset(array $files): array
    {
        $out = [];
        foreach ($files as $path => $content) {
            $rel = $this->guard->clean((string) $path);
            if ($this->guard->isSensitive($rel)) {
                $out[$rel] = $content;
            }
        }

        return $out;
    }

    private static function copyTree(string $from, string $to, DevPilotPolicy $policy, PathGuard $guard): void
    {
        $count = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($from) + 1));
            // Credentials (.env, keys, ...) are never copied in: a script run in the sandbox could read them.
            if ($item->isLink() || preg_match('#(^|/)\.git(/|$)#', $rel) === 1 || $guard->isSecret($rel)) {
                continue;
            }
            $target = $to . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if ($item->isDir()) {
                @mkdir($target, 0775, true);
            } else {
                if (++$count > $policy->maxFiles()) {
                    throw new SandboxViolation('The sample repository is too large.');
                }
                copy($item->getPathname(), $target);
            }
        }
    }

    private static function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            @chmod($f->getPathname(), 0777);
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
