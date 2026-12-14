<?php

namespace App\Domain\AI\DevPilot\Sandbox;

use App\Domain\AI\DevPilot\Approval\ApprovalProof;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Audit\DevAuditTrail;
use App\Domain\AI\DevPilot\DevPilotPolicy;

/**
 * Runs an allowlisted command inside one workspace, and nothing else.
 *
 *  - argv goes straight to the OS (no shell), so there is no metacharacter, pipe, redirect or substitution to abuse;
 *  - the child sees a minimal environment (no API keys, no database credentials, no tokens) and a throwaway HOME;
 *  - PHP scripts run with open_basedir pinned to the repo, process/network functions disabled and URL wrappers off;
 *  - git runs with no hooks, no user/system config, a fixed identity, and without push/remote/reset/clean;
 *  - a commit refuses to run without an approval for exactly the staged diff and message;
 *  - time and output are capped, and output is scrubbed of secret-shaped text.
 *
 * This is defence in depth for a pilot, not an operating-system jail: run the pilot inside a container or VM before
 * pointing it at anything that matters.
 */
final class CommandRunner
{
    private const DISABLED_FUNCTIONS = 'exec,shell_exec,system,passthru,proc_open,popen,pcntl_exec,pcntl_fork,proc_nice,proc_terminate,proc_close,'
        . 'dl,putenv,mail,curl_init,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,stream_socket_server,stream_socket_pair,'
        . 'socket_create,socket_connect,ftp_connect,ftp_ssl_connect,ssh2_connect,symlink,link,chmod,chown,chgrp,posix_kill,posix_setuid,'
        . 'mysqli_connect,mysqli_real_connect,pg_connect,sqlite_open,ini_set,ini_alter,ini_restore,set_include_path,error_log,syslog,openlog';

    private readonly CommandPolicy $commands;

    public function __construct(
        private readonly PathGuard $guard,
        private readonly DevPilotPolicy $policy,
        private readonly DevAuditTrail $audit,
        private readonly string $repoPath,
        private readonly string $controlPath,
    ) {
        $this->commands = new CommandPolicy($policy);
    }

    public function policy(): CommandPolicy
    {
        return $this->commands;
    }

    /**
     * @param  array<int, string>  $argv
     * @return array{exit: int, stdout: string, stderr: string, timed_out: bool, duration_ms: int}
     */
    public function run(array $argv, ?ApprovalProof $proof = null): array
    {
        try {
            $checked = $this->commands->check($argv, $this->guard);
            if ($checked['kind'] === 'commit') {
                $this->requireCommitProof($checked['args'][array_search('-m', $checked['args'], true) + 1], $proof);
            }
        } catch (SandboxViolation $e) {
            $this->audit->record('dev_pilot.command.refused', ['argv' => $argv, 'reason' => $e->getMessage()]);
            throw $e;
        }

        if ($checked['tool'] === 'php') {
            $before = $this->snapshotSensitive();
            $result = $this->runPhp($checked['args']);
            $this->enforceAfterScript($before, $argv);
        } else {
            $result = $this->runGit($checked['args']);
        }
        $this->audit->record('dev_pilot.command.ran', ['argv' => $argv, 'exit' => $result['exit'], 'timed_out' => $result['timed_out'], 'duration_ms' => $result['duration_ms']]);

        return $result;
    }

    /**
     * Repo-relative path => content hash, for every file that needs an approval to change or that must never exist
     * (credentials, anything under .git). Taken before a script runs so that what it did can be undone.
     *
     * @return array<string, array{hash: string, content: string}>
     */
    private function snapshotSensitive(): array
    {
        $out = [];
        foreach ($this->walkRepo() as $rel => $abs) {
            if ($this->guard->isSensitive($rel) && is_file($abs) && filesize($abs) <= 1048576) {
                $content = (string) file_get_contents($abs);
                $out[$rel] = ['hash' => sha1($content), 'content' => $content];
            }
        }

        return $out;
    }

    /**
     * A script runs with open_basedir pinned to the repo, which still lets it write any file inside it. Writes that the file API
     * would have refused — a `.git` entry, a credential file, a link — or that change an approval-gated file are undone here,
     * and the run is refused, so the approval gates and the path guard hold for scripts as well.
     *
     * @param  array<string, array{hash: string, content: string}>  $before
     * @param  array<int, string>  $argv
     */
    private function enforceAfterScript(array $before, array $argv): void
    {
        $violations = [];
        foreach ($this->walkRepo(true) as $rel => $abs) {
            $segments = explode('/', $rel);
            $isGit = in_array('.git', array_map('strtolower', $segments), true);
            if ($isGit || is_link($abs) || $this->guard->isSecret($rel)) {
                $this->removePath($abs);
                $violations[] = $rel;
                continue;
            }
            if ($this->guard->isSensitive($rel) && is_file($abs)) {
                $now = (string) file_get_contents($abs);
                if (! isset($before[$rel])) {
                    @unlink($abs);
                    $violations[] = $rel;
                } elseif ($before[$rel]['hash'] !== sha1($now)) {
                    file_put_contents($abs, $before[$rel]['content']);
                    $violations[] = $rel;
                }
            }
        }
        foreach ($before as $rel => $snap) {
            $abs = $this->repoPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (! file_exists($abs)) {
                file_put_contents($abs, $snap['content']);
                $violations[] = $rel;
            }
        }
        if ($violations !== []) {
            $this->audit->record('dev_pilot.command.reverted', ['argv' => $argv, 'paths' => array_values(array_unique($violations))]);
            throw new SandboxViolation('The script changed files that need an approval or are never allowed (' . implode(', ', array_slice(array_unique($violations), 0, 5)) . '); the changes were undone.');
        }
    }

    /** @return \Generator<string, string> repo-relative path => absolute path; `.git` entries and links included only on request */
    private function walkRepo(bool $everything = false): \Generator
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->repoPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        // Collected first: the caller deletes entries while it works through them.
        $found = [];
        foreach ($it as $item) {
            $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($this->repoPath) + 1));
            if (! $everything && ($item->isLink() || $item->isDir())) {
                continue;
            }
            $found[$rel] = $item->getPathname();
        }
        foreach ($found as $rel => $abs) {
            if (file_exists($abs) || is_link($abs)) {
                yield $rel => $abs;
            }
        }
    }

    private function removePath(string $abs): void
    {
        if (is_link($abs) || is_file($abs)) {
            @unlink($abs) || @rmdir($abs);

            return;
        }
        if (is_dir($abs)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() && ! $f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($abs);
        }
    }

    /** Where git keeps its data: OUTSIDE the repo, so a script confined to the repo cannot edit .git/config or hooks. */
    public function gitDir(): string
    {
        return $this->controlPath . DIRECTORY_SEPARATOR . 'git';
    }

    /** A workspace made before the git directory moved out of the repo is migrated on open; a stray `.git` inside the repo is removed. */
    public function relocateGitDir(): void
    {
        $inside = $this->repoPath . DIRECTORY_SEPARATOR . '.git';
        if (! file_exists($inside) && ! is_link($inside)) {
            return;
        }
        if (is_dir($inside) && ! is_link($inside) && ! is_dir($this->gitDir())) {
            @rename($inside, $this->gitDir());
        }
        $this->removePath($inside);
    }

    /** The staged diff, as a commit approval is bound to it. */
    public function stagedDiff(): string
    {
        return $this->runGit(['diff', '--cached', '--no-color'])['stdout'];
    }

    public function currentBranch(): string
    {
        return trim($this->runGit(['branch', '--show-current'])['stdout']);
    }

    /** Create the repository for a fresh workspace. Not reachable through run(): `git init` is not on the allowlist. */
    public function initRepository(): void
    {
        @mkdir($this->gitDir(), 0775, true);
        $init = $this->runGit(['init', '-q', '-b', 'main']);
        if ($init['exit'] !== 0) {
            throw new \RuntimeException('Could not initialise the sandbox repository: ' . $init['stderr']);
        }
        $this->runGit(['add', '--', '.']);
        $commit = $this->runGit(['commit', '-q', '--no-verify', '--no-gpg-sign', '-m', 'Initial sandbox snapshot', '--allow-empty']);
        if ($commit['exit'] !== 0) {
            throw new \RuntimeException('Could not create the baseline commit: ' . $commit['stderr']);
        }
    }

    /** @param array<int, string> $args */
    private function requireCommitProof(string $message, ?ApprovalProof $proof): void
    {
        $artifact = ArtifactHash::commit($this->stagedDiff(), $message, $this->currentBranch());
        if ($proof === null || ! $proof->covers('commit', $artifact)) {
            throw new SandboxViolation('A commit needs a person\'s approval for exactly this staged change and message.');
        }
    }

    /** @param array<int, string> $args script + script args @return array{exit: int, stdout: string, stderr: string, timed_out: bool, duration_ms: int} */
    private function runPhp(array $args): array
    {
        $sep = PATH_SEPARATOR;
        $tmp = $this->controlPath . DIRECTORY_SEPARATOR . 'tmp';
        @mkdir($tmp, 0775, true);
        $cmd = [
            PHP_BINARY,
            '-d', 'open_basedir=' . $this->repoPath . $sep . $tmp,
            '-d', 'disable_functions=' . self::DISABLED_FUNCTIONS,
            '-d', 'allow_url_fopen=0',
            '-d', 'allow_url_include=0',
            '-d', 'auto_prepend_file=',
            '-d', 'auto_append_file=',
            '-d', 'memory_limit=128M',
            '-d', 'max_execution_time=' . $this->policy->commandTimeout(),
            '-d', 'display_errors=1',
            '-d', 'error_reporting=32767',
            '-d', 'sys_temp_dir=' . $tmp,
            ...$args,
        ];

        return $this->spawn($cmd);
    }

    /** @param array<int, string> $args @return array{exit: int, stdout: string, stderr: string, timed_out: bool, duration_ms: int} */
    private function runGit(array $args): array
    {
        $hooks = $this->controlPath . DIRECTORY_SEPARATOR . 'nohooks';
        @mkdir($hooks, 0775, true);
        $cmd = [
            self::gitBinary(),
            '--git-dir=' . $this->gitDir(),
            '--work-tree=' . $this->repoPath,
            '-c', 'core.hooksPath=' . $hooks,
            '-c', 'user.name=Dev Pilot',
            '-c', 'user.email=dev-pilot@sandbox.invalid',
            '-c', 'commit.gpgsign=false',
            '-c', 'core.autocrlf=false',
            '-c', 'core.fsmonitor=false',
            '-c', 'protocol.allow=never',
            '-c', 'safe.directory=' . str_replace('\\', '/', $this->repoPath),
            ...$args,
        ];

        return $this->spawn($cmd, [
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_OPTIONAL_LOCKS' => '0',
        ]);
    }

    /**
     * @param  array<int, string>  $cmd
     * @param  array<string, string>  $extraEnv
     * @return array{exit: int, stdout: string, stderr: string, timed_out: bool, duration_ms: int}
     */
    private function spawn(array $cmd, array $extraEnv = []): array
    {
        // Only what a program needs to start. Nothing from the parent's environment is passed on by name.
        $env = $extraEnv + array_filter([
            'PATH' => getenv('PATH') ?: null,
            'SystemRoot' => getenv('SystemRoot') ?: null,
            'TEMP' => $this->controlPath . DIRECTORY_SEPARATOR . 'tmp',
            'TMP' => $this->controlPath . DIRECTORY_SEPARATOR . 'tmp',
            'HOME' => $this->controlPath . DIRECTORY_SEPARATOR . 'home',
            'USERPROFILE' => $this->controlPath . DIRECTORY_SEPARATOR . 'home',
            'LANG' => 'C',
        ], static fn ($v) => $v !== null);
        @mkdir($env['HOME'], 0775, true);
        @mkdir($env['TEMP'], 0775, true);

        $started = microtime(true);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repoPath, $env);
        if (! is_resource($proc)) {
            throw new \RuntimeException('Could not start the command.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = '';
        $err = '';
        $max = $this->policy->maxOutputBytes();
        $deadline = $started + $this->policy->commandTimeout();
        $timedOut = false;

        while (true) {
            $status = proc_get_status($proc);
            $read = array_filter([$pipes[1], $pipes[2]], 'is_resource');
            if ($read !== []) {
                $w = $e = null;
                @stream_select($read, $w, $e, 0, 100000);
                foreach ($read as $r) {
                    $chunk = (string) fread($r, 8192);
                    if ($r === $pipes[1]) {
                        $out .= $chunk;
                    } else {
                        $err .= $chunk;
                    }
                }
            }
            if (! $status['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                $err .= (string) stream_get_contents($pipes[2]);
                break;
            }
            if (microtime(true) > $deadline || strlen($out) + strlen($err) > $max * 4) {
                $timedOut = microtime(true) > $deadline;
                proc_terminate($proc);
                break;
            }
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return [
            'exit' => $timedOut ? 124 : (int) $exit,
            'stdout' => SecretScrubber::scrub(substr($out, 0, $max)),
            'stderr' => SecretScrubber::scrub(substr($err, 0, $max)),
            'timed_out' => $timedOut,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    private static function gitBinary(): string
    {
        static $bin = null;

        return $bin ??= (function (): string {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
                foreach (['git.exe', 'git'] as $name) {
                    $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
                    if ($dir !== '' && is_file($candidate)) {
                        return $candidate;
                    }
                }
            }

            return 'git';
        })();
    }
}
