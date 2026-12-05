<?php

namespace App\Domain\AI\DevPilot\Sandbox;

use App\Domain\AI\DevPilot\DevPilotPolicy;

/**
 * The command allowlist. A command is an argv array (never a shell string) and must match one of the shapes below
 * exactly; everything else is refused. There is no way to run a program that is not named here, to pass a flag that is not
 * named here, or to reach the network, history rewriting or deletion.
 *
 * Allowed:   php <script>.php [plain args]
 *            git status | diff | add | commit -m <msg> | checkout -b <feature branch> | branch | log | rev-parse
 */
final class CommandPolicy
{
    /** Named only so a refusal can say WHY; none of these is ever runnable. */
    private const DESTRUCTIVE = ['rm', 'rmdir', 'del', 'erase', 'rd', 'format', 'mkfs', 'dd', 'shred', 'truncate', 'mv', 'move', 'chmod', 'chown', 'kill', 'taskkill', 'shutdown', 'reboot'];

    private const NETWORK = ['curl', 'wget', 'ssh', 'scp', 'sftp', 'ftp', 'nc', 'ncat', 'telnet', 'ping', 'nslookup', 'invoke-webrequest'];

    private const INTERPRETERS = ['sh', 'bash', 'zsh', 'cmd', 'powershell', 'pwsh', 'python', 'python3', 'node', 'perl', 'ruby', 'composer', 'npm', 'npx', 'yarn', 'pip', 'sudo', 'env', 'xargs', 'find'];

    private const GIT_DENIED = ['push', 'pull', 'fetch', 'clone', 'remote', 'config', 'reset', 'clean', 'rebase', 'merge', 'cherry-pick', 'revert', 'stash', 'tag', 'submodule', 'filter-branch', 'gc', 'prune', 'update-ref', 'reflog', 'worktree', 'rm', 'mv', 'restore', 'switch', 'apply', 'am', 'bisect', 'init', 'daemon', 'hook', 'credential'];

    public function __construct(private readonly DevPilotPolicy $policy)
    {
    }

    /**
     * @param  array<int, string>  $argv
     * @return array{tool: string, kind: string, args: array<int, string>} the validated command
     */
    public function check(array $argv, PathGuard $guard): array
    {
        $argv = array_values($argv);
        if ($argv === [] || count($argv) > 24) {
            throw new SandboxViolation('Empty or over-long command.');
        }
        foreach ($argv as $arg) {
            if (! is_string($arg) || $arg === '' || strlen($arg) > 300 || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $arg) === 1) {
                throw new SandboxViolation('Command argument is empty, too long or contains control characters.');
            }
        }

        $tool = strtolower((string) pathinfo($argv[0], PATHINFO_FILENAME));
        if ($argv[0] !== $tool && $argv[0] !== $tool . '.exe') {
            throw new SandboxViolation('Programs must be named plainly; paths are not allowed.');
        }

        if (in_array($tool, self::DESTRUCTIVE, true)) {
            throw new SandboxViolation("Destructive command refused: {$tool}.");
        }
        if (in_array($tool, self::NETWORK, true)) {
            throw new SandboxViolation("Network command refused: {$tool}.");
        }
        if (in_array($tool, self::INTERPRETERS, true)) {
            throw new SandboxViolation("Command not on the allowlist: {$tool}.");
        }

        return match ($tool) {
            'php' => $this->php($argv, $guard),
            'git' => $this->git($argv, $guard),
            default => throw new SandboxViolation("Command not on the allowlist: {$tool}."),
        };
    }

    /** @param array<int, string> $argv @return array{tool: string, kind: string, args: array<int, string>} */
    private function php(array $argv, PathGuard $guard): array
    {
        if (count($argv) < 2 || str_starts_with($argv[1], '-')) {
            throw new SandboxViolation('php may only run a script file; no flags, no -r, no stdin.');
        }
        $script = $guard->clean($argv[1]);
        if (! str_ends_with(strtolower($script), '.php')) {
            throw new SandboxViolation('Only .php scripts may be run.');
        }
        $abs = $guard->absolute($script);
        if (! is_file($abs)) {
            throw new SandboxViolation("Script not found in the workspace: {$script}");
        }

        $args = [];
        foreach (array_slice($argv, 2) as $arg) {
            if (preg_match('/^[A-Za-z0-9_.:=\/@-]{1,100}$/', $arg) !== 1 || str_contains($arg, '..') || str_starts_with($arg, '-')) {
                throw new SandboxViolation('Script argument not allowed.');
            }
            $args[] = $arg;
        }

        return ['tool' => 'php', 'kind' => 'php', 'args' => array_merge([$script], $args)];
    }

    /** @param array<int, string> $argv @return array{tool: string, kind: string, args: array<int, string>} */
    private function git(array $argv, PathGuard $guard): array
    {
        $sub = $argv[1] ?? '';
        $rest = array_slice($argv, 2);
        if ($sub === '' || str_starts_with($sub, '-')) {
            throw new SandboxViolation('git options before the subcommand are not allowed (-c, --exec-path, --git-dir...).');
        }
        if (in_array($sub, self::GIT_DENIED, true)) {
            throw new SandboxViolation("git {$sub} is not permitted: no network, history rewriting or deletion.");
        }

        $paths = function (array $items) use ($guard): array {
            $out = [];
            foreach ($items as $p) {
                $out[] = $p === '.' ? '.' : $guard->clean($p);
            }

            return $out;
        };

        switch ($sub) {
            case 'status':
                $this->only($rest, ['--short', '--porcelain', '-s', '-b', '--branch']);

                return $this->ok('read', ['status', ...$rest]);
            case 'diff':
                $flags = [];
                $files = [];
                $afterDash = false;
                foreach ($rest as $r) {
                    if ($r === '--') {
                        $afterDash = true;
                    } elseif ($afterDash) {
                        $files[] = $r;
                    } elseif (in_array($r, ['--cached', '--stat', '--name-only', '--no-color'], true)) {
                        $flags[] = $r;
                    } else {
                        throw new SandboxViolation("git diff option not allowed: {$r}");
                    }
                }

                return $this->ok('read', ['diff', ...$flags, ...($files ? ['--', ...$paths($files)] : [])]);
            case 'add':
                if ($rest !== [] && $rest[0] === '--') {
                    array_shift($rest);
                }
                if ($rest === []) {
                    throw new SandboxViolation('git add needs paths.');
                }
                foreach ($rest as $r) {
                    if (str_starts_with($r, '-')) {
                        throw new SandboxViolation('git add options are not allowed.');
                    }
                }

                return $this->ok('stage', ['add', '--', ...$paths($rest)]);
            case 'commit':
                if (count($rest) !== 2 || $rest[0] !== '-m' || $rest[1] === '' || strlen($rest[1]) > 200
                    || preg_match('/[\r\n]/', $rest[1]) === 1 || str_starts_with($rest[1], '-')) {
                    throw new SandboxViolation('The only permitted commit form is: git commit -m "<single-line message>".');
                }
                if (SecretScrubber::contains($rest[1])) {
                    throw new SandboxViolation('The commit message looks like it contains a credential.');
                }

                return $this->ok('commit', ['commit', '--no-verify', '--no-gpg-sign', '-m', $rest[1]]);
            case 'checkout':
                if (count($rest) !== 2 || $rest[0] !== '-b') {
                    throw new SandboxViolation('The only permitted checkout form is: git checkout -b <feature branch>.');
                }
                $this->branchName($rest[1]);

                return $this->ok('branch', ['checkout', '-b', $rest[1]]);
            case 'branch':
                $this->only($rest, ['--show-current', '--list']);

                return $this->ok('read', ['branch', ...$rest]);
            case 'log':
                if (count($rest) !== 3 || $rest[0] !== '--oneline' || $rest[1] !== '-n' || preg_match('/^[1-9][0-9]?$/', $rest[2]) !== 1) {
                    throw new SandboxViolation('The only permitted log form is: git log --oneline -n <1-99>.');
                }

                return $this->ok('read', ['log', ...$rest]);
            case 'rev-parse':
                $this->only($rest, ['HEAD', '--abbrev-ref']);

                return $this->ok('read', ['rev-parse', ...$rest]);
        }

        throw new SandboxViolation("git {$sub} is not on the allowlist.");
    }

    /** A feature branch only: namespaced, plain characters, never a protected name. */
    public function branchName(string $branch): void
    {
        if (preg_match('#^(dev-pilot|feature)/[a-z0-9][a-z0-9._-]{2,60}$#', $branch) !== 1 || str_contains($branch, '..') || str_ends_with($branch, '.lock') || str_ends_with($branch, '.')) {
            throw new SandboxViolation('Branch must look like dev-pilot/<name> or feature/<name>.');
        }
        if (in_array(strtolower($branch), DevPilotPolicy::PROTECTED_BRANCHES, true)) {
            throw new SandboxViolation('Protected branches cannot be created or changed.');
        }
    }

    /** @param array<int, string> $given @param array<int, string> $allowed */
    private function only(array $given, array $allowed): void
    {
        foreach ($given as $g) {
            if (! in_array($g, $allowed, true)) {
                throw new SandboxViolation("Option not allowed: {$g}");
            }
        }
    }

    /** @param array<int, string> $args @return array{tool: string, kind: string, args: array<int, string>} */
    private function ok(string $kind, array $args): array
    {
        return ['tool' => 'git', 'kind' => $kind, 'args' => $args];
    }
}
