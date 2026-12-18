<?php

namespace Tests\Unit\AI\DevPilot;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\GitPublishService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Process\Process;

/** Real git, in throw-away folders: only the applied files are committed, protected branches are refused, the push is truthful. */
class GitPublishTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/devpilot-git-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rm($this->tmp);
    }

    private function rm(string $d): void
    {
        if (! is_dir($d)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            @chmod($f->getPathname(), 0777);
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($d);
    }

    private function git(string $cwd, string ...$a): string
    {
        $p = new Process(array_merge(['git', '-c', 'user.name=t', '-c', 'user.email=t@t'], $a), $cwd);
        $p->mustRun();

        return trim($p->getOutput());
    }

    /** @return array{0: string, 1: string} [work clone, bare remote] */
    private function repo(string $branch): array
    {
        $remote = $this->tmp . '/remote.git';
        $work = $this->tmp . '/work';
        mkdir($remote);
        $this->git($remote, 'init', '--bare', '-b', 'main');
        $this->git($this->tmp, 'clone', $remote, 'work');
        file_put_contents($work . '/b.txt', "one\n");
        file_put_contents($work . '/c.txt', "other\n");
        $this->git($work, 'add', '.');
        $this->git($work, 'commit', '-m', 'init');
        $this->git($work, 'push', 'origin', 'main');
        if ($branch !== 'main') {
            $this->git($work, 'checkout', '-b', $branch);
        }

        return [$work, $remote];
    }

    private function service(array $cfg = []): GitPublishService
    {
        $svc = (new \ReflectionClass(GitPublishService::class))->newInstanceWithoutConstructor();
        $policy = new DevPilotPolicy(['protected_branches' => 'main,master'] + $cfg);
        (new \ReflectionProperty(GitPublishService::class, 'policy'))->setValue($svc, $policy);

        return $svc;
    }

    private function call(GitPublishService $svc, string $m, mixed ...$a): mixed
    {
        $r = new ReflectionMethod($svc, $m);

        return $r->invoke($svc, ...$a);
    }

    public function test_only_the_applied_files_are_committed_and_pushed_to_the_branch(): void
    {
        [$work, $remote] = $this->repo('dev');
        file_put_contents($work . '/b.txt', "one\ntwo\n");   // applied change (modified)
        file_put_contents($work . '/new.txt', "new\n");       // applied change (new)
        file_put_contents($work . '/c.txt', "unrelated edit\n"); // someone else's edit: must stay out

        $svc = $this->service();
        $plan = $this->call($svc, 'inspect', $work, 'backend', ['b.txt', 'new.txt']);
        $this->assertNull($plan['blocked']);
        $this->assertSame('dev', $plan['branch']);
        $this->assertEqualsCanonicalizing(['modified', 'new'], array_column($plan['files'], 'state'));

        $res = $this->call($svc, 'publishOne', $plan, "feat: x\n\nbody");
        $this->assertNull($res['error']);
        $this->assertTrue($res['pushed']);
        $this->assertNotEmpty($res['commit']);

        $this->assertSame("b.txt\nnew.txt", str_replace("\r", '', $this->git($work, 'show', '--name-only', '--format=', 'HEAD')));
        $this->assertStringContainsString('c.txt', $this->git($work, 'status', '--porcelain'), 'the unrelated edit stays uncommitted');
        $this->assertSame($this->git($work, 'rev-parse', 'HEAD'), $this->git($remote, 'rev-parse', 'dev'), 'the branch reached the remote');
    }

    public function test_a_protected_branch_is_refused(): void
    {
        [$work] = $this->repo('main');
        file_put_contents($work . '/b.txt', "changed\n");

        $plan = $this->call($this->service(), 'inspect', $work, 'backend', ['b.txt']);
        $this->assertStringContainsString('protected branch', (string) $plan['blocked']);
    }

    public function test_a_failed_push_is_reported_as_not_pushed(): void
    {
        [$work, $remote] = $this->repo('dev');
        $this->rm($remote);
        file_put_contents($work . '/b.txt', "changed\n");

        $svc = $this->service();
        $plan = $this->call($svc, 'inspect', $work, 'backend', ['b.txt']);
        $res = $this->call($svc, 'publishOne', $plan, 'feat: y');

        $this->assertFalse($res['pushed']);
        $this->assertStringContainsString('committed locally', (string) $res['error']);
        $this->assertNotEmpty($res['commit']);
    }

    public function test_files_that_are_already_committed_are_not_committed_again(): void
    {
        [$work] = $this->repo('dev');

        $plan = $this->call($this->service(), 'inspect', $work, 'backend', ['b.txt']);
        $this->assertTrue($plan['done']);
        $this->assertNull($plan['blocked']);
    }

    public function test_the_commit_uses_the_administrators_git_identity_even_when_the_server_has_no_home(): void
    {
        [$work] = $this->repo('dev');
        $home = $this->tmp . '/home';
        mkdir($home);
        file_put_contents($home . '/.gitconfig', "[user]\n\tname = Real Admin\n\temail = admin@example.test\n");
        file_put_contents($work . '/b.txt', "changed\n");

        $svc = $this->service(['git_home' => $home]);
        $plan = $this->call($svc, 'inspect', $work, 'backend', ['b.txt']);
        // The repository has no identity of its own, so only the home folder given above can supply one.
        $res = $this->call($svc, 'publishOne', $plan, 'feat: z');

        $this->assertNull($res['error'], (string) $res['error']);
        $this->assertSame('Real Admin <admin@example.test>', $this->git($work, 'log', '-1', '--format=%an <%ae>'));
    }

    public function test_a_repository_the_change_did_not_touch_is_still_listed_with_its_branch_and_blocks_nothing(): void
    {
        [$work] = $this->repo('dev');

        $plan = $this->call($this->service(), 'inspect', $work, 'frontend', []);
        $this->assertSame('dev', $plan['branch']);
        $this->assertNull($plan['blocked']);
        $this->assertStringContainsString('nothing to commit', (string) $plan['note']);
    }

    public function test_a_commit_whose_push_failed_can_be_pushed_again_without_a_new_commit(): void
    {
        [$work, $remote] = $this->repo('dev');
        $bak = $this->tmp . '/remote-away.git';
        rename($remote, $bak);                                  // the remote is unreachable
        file_put_contents($work . '/b.txt', "changed\n");

        $svc = $this->service();
        $plan = $this->call($svc, 'inspect', $work, 'backend', ['b.txt']);
        $first = $this->call($svc, 'publishOne', $plan, 'feat: a');
        $this->assertFalse($first['pushed']);
        $head = $this->git($work, 'rev-parse', 'HEAD');

        $again = $this->call($svc, 'inspect', $work, 'backend', ['b.txt']);
        $this->assertNull($again['blocked'], 'a committed-but-unpushed file is not "nothing to do"');
        $this->assertTrue($again['push_only']);
        $this->assertSame('committed, not pushed', $again['files'][0]['state']);

        rename($bak, $remote);                                  // the network is back
        $second = $this->call($svc, 'publishOne', $again, 'unused');
        $this->assertNull($second['error'], (string) $second['error']);
        $this->assertTrue($second['pushed']);
        $this->assertSame($head, $this->git($work, 'rev-parse', 'HEAD'), 'no extra commit was made');
        $this->assertSame($head, $this->git($remote, 'rev-parse', 'dev'));

        $done = $this->call($svc, 'inspect', $work, 'backend', ['b.txt']);
        $this->assertTrue($done['done']);
        $this->assertStringContainsString('already committed and pushed', (string) $done['note']);
    }

    public function test_git_succeeds_even_when_server_environment_omits_system_root(): void
    {
        [$work] = $this->repo('dev');
        $saved = [$_SERVER['SystemRoot'] ?? null, $_SERVER['WINDIR'] ?? null, getenv('SystemRoot'), getenv('WINDIR')];
        unset($_SERVER['SystemRoot'], $_SERVER['WINDIR']);
        if (function_exists('putenv')) {
            @putenv('SystemRoot=');
            @putenv('WINDIR=');
        }
        try {
            $out = $this->call($this->service(), 'git', $work, ['rev-parse', '--abbrev-ref', 'HEAD']);
            $this->assertTrue($out['ok'], (string) $out['out']);
            $this->assertSame('dev', trim((string) $out['out']));
        } finally {
            if ($saved[0] !== null) {
                $_SERVER['SystemRoot'] = $saved[0];
            }
            if ($saved[1] !== null) {
                $_SERVER['WINDIR'] = $saved[1];
            }
            if (function_exists('putenv')) {
                if (is_string($saved[2]) && $saved[2] !== '') {
                    @putenv('SystemRoot=' . $saved[2]);
                }
                if (is_string($saved[3]) && $saved[3] !== '') {
                    @putenv('WINDIR=' . $saved[3]);
                }
            }
        }
    }
}
