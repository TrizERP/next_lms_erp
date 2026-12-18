<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Services\Mcp\McpRequestContext;
use Symfony\Component\Process\Process;

/**
 * Takes the files of a finished requirement that were already applied to the live application and puts exactly those files on
 * the administrator's own git branch: `git add` and `git commit` of those paths only (anything else that is modified or staged
 * stays out), then `git push` of that branch. Backend files go to the backend repository, frontend files to the frontend one.
 *
 * Switched off unless AI_DEV_PILOT_GIT_PUBLISH is on. It never commits on a protected branch (main, master, production ...),
 * never on a detached HEAD, never forces a push, never touches a file that is not an applied change of this requirement, and
 * never reports a push that did not happen: each repository's result says what was committed and what was pushed.
 */
final class GitPublishService
{
    public function __construct(private readonly DevPilotPolicy $policy, private readonly LiveApplyService $live)
    {
    }

    /**
     * What a publish would do, per repository, without changing anything.
     *
     * @return array<string, mixed>
     */
    public function preview(McpRequestContext $scope, int $requirementId): array
    {
        return ['enabled' => $this->policy->gitPublishEnabled()] + $this->plan($scope, $requirementId);
    }

    /**
     * @return array<string, mixed>
     */
    public function publish(McpRequestContext $scope, int $requirementId, ?string $only = null): array
    {
        if (! $this->policy->gitPublishEnabled()) {
            throw WorkException::conflict('Committing to git is switched off for this installation (AI_DEV_PILOT_GIT_PUBLISH).');
        }
        $plan = $this->plan($scope, $requirementId);
        // $only ('backend' or 'frontend') sends one repository at a time; null keeps the original behaviour of sending every changed one.
        $plan['repositories'] = array_values(array_filter($plan['repositories'], static fn (array $r) => $r['files'] !== [] && ! $r['done'] && ($only === null || $r['kind'] === $only)));
        if ($plan['repositories'] === []) {
            throw WorkException::conflict('There are no applied files to commit. Apply the change to the live module first.');
        }
        foreach ($plan['repositories'] as $r) {
            if ($r['blocked'] !== null) {
                throw WorkException::conflict("{$r['name']}: {$r['blocked']} Nothing was committed.");
            }
        }

        [$requirement] = $this->live->open($scope, $requirementId);
        $message = $this->message($requirement->reference, (string) $requirement->title);
        $results = [];
        foreach ($plan['repositories'] as $r) {
            $results[] = $this->publishOne($r, $message);
        }

        [, $ws] = $this->live->open($scope, $requirementId);
        $ws->audit()->record('dev_pilot.git.published', [
            'requirement' => $requirement->reference,
            'user' => $scope->userId,
            'repositories' => array_map(static fn (array $x) => ['name' => $x['name'], 'branch' => $x['branch'], 'commit' => $x['commit'], 'pushed' => $x['pushed']], $results),
        ]);

        return ['repositories' => $results];
    }

    /** @return array{repositories: array<int, array<string, mixed>>} */
    private function plan(McpRequestContext $scope, int $requirementId): array
    {
        $groups = [];
        foreach ($this->live->appliedFiles($scope, $requirementId) as $f) {
            $groups[$f['root']]['repo'] = $f['repo'];
            $groups[$f['root']]['files'][] = $f['rel'];
        }

        $repos = [];
        foreach ($groups as $root => $g) {
            $repos[] = $this->inspect($root, $g['repo'], $g['files']);
        }
        // Both repositories are always shown, so it is clear which branch each one is on, even when this change did not touch one.
        foreach (['backend' => $this->liveRootOrNull(), 'frontend' => $this->frontendRootOrNull()] as $kind => $root) {
            if ($root !== null && ! isset($groups[$root])) {
                $repos[] = $this->inspect($root, $kind, []);
            }
        }
        usort($repos, static fn (array $a, array $b) => [$a['kind'] === 'backend' ? 0 : 1] <=> [$b['kind'] === 'backend' ? 0 : 1]);

        return ['repositories' => $repos];
    }

    /**
     * @param  array<int, string>  $files  paths relative to $root
     * @return array<string, mixed>
     */
    private function inspect(string $root, string $kind, array $files): array
    {
        $out = ['name' => $kind === 'frontend' ? 'Frontend repository' : 'Backend repository', 'kind' => $kind, 'root' => $root, 'branch' => null, 'remote' => null,
            'files' => [], 'blocked' => null, 'top' => null, 'note' => null, 'push_only' => false, 'done' => false];

        $top = $this->git($root, ['rev-parse', '--show-toplevel']);
        if (! $top['ok']) {
            $out['blocked'] = 'This folder is not a git repository.';

            return $out;
        }
        $top = rtrim(str_replace('\\', '/', trim($top['out'])), '/');
        $out['top'] = $top;
        $branch = trim($this->git($top, ['rev-parse', '--abbrev-ref', 'HEAD'])['out']);
        $out['branch'] = $branch;
        $remote = $this->git($top, ['remote', 'get-url', 'origin']);
        $out['remote'] = $remote['ok'] ? preg_replace('#//[^/@]*@#', '//', trim($remote['out'])) : null;

        if ($files === []) {
            // nothing to commit here: report the branch, block nothing
        } elseif ($branch === '' || $branch === 'HEAD') {
            $out['blocked'] = 'The repository is on a detached HEAD. Check out your branch first.';
        } elseif (in_array($branch, $this->policy->protectedBranches(), true)) {
            $out['blocked'] = "The repository is on the protected branch \"{$branch}\". Switch to your own branch first.";
        } elseif ($out['remote'] === null) {
            $out['blocked'] = 'The repository has no "origin" remote to push to.';
        }

        $rootRel = ltrim(substr(rtrim(str_replace('\\', '/', $root), '/'), strlen($top)), '/');
        foreach ($files as $rel) {
            $path = ($rootRel !== '' ? $rootRel . '/' : '') . $rel;
            $status = trim($this->git($top, ['status', '--porcelain', '--', $path])['out']);
            $out['files'][] = ['path' => $path, 'state' => $status === '' ? 'already committed' : (str_starts_with($status, '??') ? 'new' : 'modified')];
        }
        if ($files === []) {
            $out['note'] = 'No ' . $kind . ' file was changed by this requirement; nothing to commit here.';
            $out['blocked'] = null;
        } elseif ($out['blocked'] === null && array_filter($out['files'], static fn (array $f) => $f['state'] !== 'already committed') === []) {
            // Already committed: either fully done, or committed here but the push failed earlier, in which case only the push is left.
            $unpushed = $this->unpushed($top, $branch, array_map(static fn (array $f) => $f['path'], $out['files']));
            if ($unpushed === []) {
                $out['done'] = true;
                $out['note'] = 'Every one of these files is already committed and pushed; there is nothing to do here.';
            } else {
                $out['push_only'] = true;
                foreach ($out['files'] as &$f) {
                    $f['state'] = in_array($f['path'], $unpushed, true) ? 'committed, not pushed' : 'already committed';
                }
                unset($f);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function publishOne(array $r, string $message): array
    {
        $top = (string) $r['top'];
        $paths = array_values(array_map(static fn (array $f) => $f['path'], array_filter($r['files'], static fn (array $f) => $f['state'] !== 'already committed')));
        $res = ['name' => $r['name'], 'branch' => $r['branch'], 'files' => $paths, 'commit' => null, 'pushed' => false, 'error' => null];

        if (! empty($r['push_only'])) {
            // Committed earlier, push failed: push again, commit nothing new.
            $res['commit'] = trim($this->git($top, ['rev-parse', '--short', 'HEAD'])['out']);
            $push = $this->git($top, ['push', 'origin', (string) $r['branch']], 180);
            if (! $push['ok']) {
                $res['error'] = 'The files are committed locally, but the push failed: ' . $this->short($push['out']);

                return $res;
            }
            $res['pushed'] = true;

            return $res;
        }

        $add = $this->git($top, array_merge(['add', '--'], $paths));
        if (! $add['ok']) {
            $res['error'] = 'git add failed: ' . $this->short($add['out']);

            return $res;
        }
        // Explicit paths: only these files are committed, whatever else is modified or staged.
        $commit = $this->git($top, array_merge(['commit', '-m', $message, '--'], $paths), 60);
        if (! $commit['ok']) {
            $res['error'] = 'git commit failed: ' . $this->short($commit['out']);

            return $res;
        }
        $res['commit'] = trim($this->git($top, ['rev-parse', '--short', 'HEAD'])['out']);

        $push = $this->git($top, ['push', 'origin', (string) $r['branch']], 180);
        if (! $push['ok']) {
            $res['error'] = 'The files were committed locally, but the push failed: ' . $this->short($push['out']);

            return $res;
        }
        $res['pushed'] = true;

        return $res;
    }

    private function liveRootOrNull(): ?string
    {
        $r = realpath($this->policy->liveRoot());

        return $r !== false ? rtrim(str_replace('\\', '/', $r), '/') : null;
    }

    private function frontendRootOrNull(): ?string
    {
        $set = $this->policy->frontendRoot();
        $r = $set !== '' ? realpath($set) : false;

        return $r !== false ? rtrim(str_replace('\\', '/', $r), '/') : null;
    }

    /**
     * The folder holding the administrator's .gitconfig (their name and email). A web server process often runs without HOME, and
     * git then refuses to commit ("Author identity unknown"), so the home folder is found here instead of being assumed.
     */
    private function gitHome(): ?string
    {
        $set = $this->policy->gitSetting('git_home');
        $candidates = array_filter([
            $set,
            (string) getenv('HOME'),
            (string) getenv('USERPROFILE'),
            (string) getenv('HOMEDRIVE') . (string) getenv('HOMEPATH'),
            DIRECTORY_SEPARATOR === '\\' ? 'C:\\Users\\' . get_current_user() : '',
        ]);
        foreach ($candidates as $dir) {
            if (is_file($dir . DIRECTORY_SEPARATOR . '.gitconfig')) {
                return $dir;
            }
        }

        return null;
    }

    /**
     * Of these paths, the ones changed by a commit that is on this branch locally but not on origin yet.
     *
     * @param  array<int, string>  $paths
     * @return array<int, string>
     */
    private function unpushed(string $top, string $branch, array $paths): array
    {
        // Commits on this branch that no ref of origin contains yet (also right when the branch is new on the remote).
        $out = $this->git($top, array_merge(['log', 'HEAD', '--not', '--remotes=origin', '--name-only', '--format=', '--'], $paths));
        if (! $out['ok']) {
            return [];
        }
        $changed = array_filter(array_map('trim', explode("\n", str_replace("\r", '', $out['out']))));

        return array_values(array_intersect($paths, $changed));
    }

    private function message(string $reference, string $title): string
    {
        $title = trim((string) preg_replace('/\s+/', ' ', preg_replace('/^\[[^\]]*\]\s*/', '', $title)));

        $title = $title !== '' ? $title : 'module change';
        $subject = mb_strlen($title) > 72 ? rtrim(mb_substr($title, 0, 69)) . '...' : $title;

        return 'feat: ' . $subject . "\n\nRequirement " . $reference . ' (Dev Pilot). Written in a sandbox, tested, applied and reviewed by an administrator.';
    }

    private function short(string $out): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $out)), 0, 300);
    }

    /**
     * @param  array<int, string>  $args
     * @return array{ok: bool, out: string}
     */
    private function git(string $cwd, array $args, int $timeout = 30): array
    {
        $env = ['GIT_TERMINAL_PROMPT' => '0', 'GIT_ASKPASS' => 'echo', 'LC_ALL' => 'C'];
        $home = $this->gitHome();
        if (DIRECTORY_SEPARATOR === '\\') {
            // Web SAPIs and `php artisan serve` can omit Windows OS variables; without SystemRoot/WINDIR, git's
            // libcurl DNS resolver fails with "getaddrinfo() thread failed to start".
            $winDefaults = [
                'SystemRoot' => 'C:\\Windows',
                'WINDIR' => 'C:\\Windows',
                'SYSTEMDRIVE' => 'C:',
                'COMSPEC' => 'C:\\Windows\\system32\\cmd.exe',
                'TEMP' => sys_get_temp_dir(),
                'TMP' => sys_get_temp_dir(),
            ];
            foreach (['SystemRoot', 'WINDIR', 'SYSTEMDRIVE', 'COMSPEC', 'PATH', 'TEMP', 'TMP', 'APPDATA', 'LOCALAPPDATA'] as $var) {
                $val = getenv($var);
                if ((! is_string($val) || $val === '') && $var === 'PATH') {
                    $val = getenv('Path');
                }
                if (is_string($val) && $val !== '') {
                    $env[$var] = $val;
                } elseif (isset($_SERVER[$var]) && is_string($_SERVER[$var]) && $_SERVER[$var] !== '') {
                    $env[$var] = $_SERVER[$var];
                } elseif ($var === 'PATH' && isset($_SERVER['Path']) && is_string($_SERVER['Path']) && $_SERVER['Path'] !== '') {
                    $env[$var] = $_SERVER['Path'];
                } elseif (isset($winDefaults[$var])) {
                    $env[$var] = $winDefaults[$var];
                }
            }
            if ($home !== null) {
                if (! isset($env['APPDATA']) && is_dir($home . '\\AppData\\Roaming')) {
                    $env['APPDATA'] = $home . '\\AppData\\Roaming';
                }
                if (! isset($env['LOCALAPPDATA']) && is_dir($home . '\\AppData\\Local')) {
                    $env['LOCALAPPDATA'] = $home . '\\AppData\\Local';
                }
            }
        }
        if ($home !== null) {
            $env['HOME'] = $home;
            $env['USERPROFILE'] = $home;
        }
        $name = $this->policy->gitSetting('git_author_name');
        $email = $this->policy->gitSetting('git_author_email');
        if ($name !== '' && $email !== '') {
            $env['GIT_AUTHOR_NAME'] = $name;
            $env['GIT_AUTHOR_EMAIL'] = $email;
            $env['GIT_COMMITTER_NAME'] = $name;
            $env['GIT_COMMITTER_EMAIL'] = $email;
        }
        $p = new Process(array_merge(['git'], $args), $cwd, $env);
        $p->setTimeout($timeout);
        try {
            $p->run();
        } catch (\Throwable $e) {
            return ['ok' => false, 'out' => $e->getMessage()];
        }

        return ['ok' => $p->isSuccessful(), 'out' => $p->getOutput() . $p->getErrorOutput()];
    }
}
