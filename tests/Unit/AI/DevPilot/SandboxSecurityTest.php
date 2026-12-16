<?php

namespace Tests\Unit\AI\DevPilot;

use App\Domain\AI\DevPilot\Approval\ApprovalPendingException;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Approval\DevApprovalService;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\GitHub\GitHubClientFactory;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Sandbox\SecretScrubber;
use App\Services\Mcp\McpRequestContext;
use PHPUnit\Framework\TestCase;

/**
 * The sandbox, command allowlist, approval gate and recorded GitHub client, run for real: real temp directories, real
 * `git` and `php` child processes. No database, no network, no model.
 */
final class SandboxSecurityTest extends TestCase
{
    private string $root;
    private DevPilotPolicy $policy;
    private SandboxWorkspace $ws;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'devpilot-test-' . bin2hex(random_bytes(4));
        $this->policy = new DevPilotPolicy([
            'enabled' => true,
            'sandbox_root' => $this->root,
            'seed_path' => dirname(__DIR__, 4) . '/resources/dev-pilot/sample-repo',
            'command_timeout' => 20,
        ]);
        $this->ws = SandboxWorkspace::create($this->policy, 259, 'sandbox-test-01');
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->root);
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            @chmod($f->getPathname(), 0777);
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    private function refused(array $argv): string
    {
        try {
            $this->ws->runner()->run($argv);
        } catch (SandboxViolation $e) {
            return $e->getMessage();
        }
        $this->fail('Command was allowed: ' . implode(' ', $argv));
    }

    // -------------------------------------------------------------------------------------------- the workspace

    public function test_a_workspace_is_a_git_copy_of_the_seed_and_the_seed_is_untouched(): void
    {
        $this->assertSame(['README.md', 'src/Calculator.php', 'tests/run.php'], array_column($this->ws->tree(), 'path'));
        $this->assertStringContainsString('Initial sandbox snapshot', $this->ws->runner()->run(['git', 'log', '--oneline', '-n', '3'])['stdout']);
        $this->assertSame('main', $this->ws->runner()->currentBranch());

        $this->ws->applyFiles(['src/New.php' => '<?php // new']);
        $this->assertFileDoesNotExist(dirname(__DIR__, 4) . '/resources/dev-pilot/sample-repo/src/New.php');
    }

    public function test_a_workspace_belongs_to_one_institute(): void
    {
        $this->expectException(SandboxViolation::class);
        SandboxWorkspace::open($this->policy, 999, 'sandbox-test-01');
    }

    public function test_workspace_names_cannot_traverse(): void
    {
        foreach (['../escape-attempt', 'a/b/c/d-e-f-g', 'short', 'UPPERCASE-NAME-1', 'with space name'] as $name) {
            try {
                SandboxWorkspace::open($this->policy, 259, $name);
                $this->fail("Opened {$name}");
            } catch (SandboxViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------------------------------------- paths

    public function test_paths_that_leave_the_repo_or_reach_secrets_are_refused(): void
    {
        $bad = ['../x.txt', '..\\x.txt', '/etc/passwd', 'C:/Windows/win.ini', 'a/../../b.txt', '.git/config', '.git/hooks/pre-commit', '.env', 'config/.env.local',
            'keys/server.pem', 'id_rsa', "a\0b.txt", 'src/..', '', 'con.txt', 'file.txt:stream', 'trailing.', str_repeat('a', 300)];
        foreach ($bad as $path) {
            try {
                $this->ws->applyFiles([$path => 'x']);
                $this->fail('Written: ' . json_encode($path));
            } catch (SandboxViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(3, count($this->ws->tree()), 'nothing was written');
    }

    public function test_a_symlink_or_junction_cannot_lead_out_of_the_repo(): void
    {
        $outside = $this->root . DIRECTORY_SEPARATOR . 'outside';
        mkdir($outside);
        file_put_contents($outside . DIRECTORY_SEPARATOR . 'secret.txt', 'top secret');
        $link = $this->ws->repoPath() . DIRECTORY_SEPARATOR . 'linked';

        $made = PHP_OS_FAMILY === 'Windows'
            ? (bool) shell_exec('cmd /c mklink /J "' . $link . '" "' . $outside . '" 2>&1')
            : @symlink($outside, $link);
        if (! $made || ! file_exists($link)) {
            $this->markTestSkipped('This account cannot create links here.');
        }

        try {
            $this->ws->read('linked/secret.txt');
            $this->fail('Followed a link out of the sandbox.');
        } catch (SandboxViolation) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->ws->applyFiles(['linked/planted.txt' => 'x']);
            $this->fail('Wrote through a link.');
        } catch (SandboxViolation) {
            $this->addToAssertionCount(1);
        }
        $this->assertFileDoesNotExist($outside . DIRECTORY_SEPARATOR . 'planted.txt');
    }

    public function test_content_that_looks_like_a_credential_is_never_written(): void
    {
        foreach (['password = "hunter2hunter2"', 'AKIAABCDEFGHIJKLMNOP', 'ghp_' . str_repeat('a', 30), "-----BEGIN RSA PRIVATE KEY-----\nabc"] as $content) {
            try {
                $this->ws->applyFiles(['notes.txt' => $content]);
                $this->fail('Wrote a credential.');
            } catch (SandboxViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue(SecretScrubber::contains('api_key: abcdef123456'));
        $this->assertStringNotContainsString('abcdef123456', SecretScrubber::scrub('api_key: abcdef123456'));
    }

    public function test_size_and_binary_limits(): void
    {
        $this->expectException(SandboxViolation::class);
        $this->ws->applyFiles(['big.txt' => str_repeat('a', 300000)]);
    }

    // ------------------------------------------------------------------------------------------- commands

    public function test_the_allowlisted_commands_actually_run(): void
    {
        $tests = $this->ws->runner()->run(['php', 'tests/run.php']);
        $this->assertSame(1, $tests['exit'], 'the seed starts with failing tests');
        $this->assertStringContainsString('PASS add', $tests['stdout']);
        $this->assertStringContainsString('FAIL multiply exists', $tests['stdout']);
        $this->assertSame(0, $this->ws->runner()->run(['git', 'status', '--short'])['exit']);
    }

    public function test_destructive_network_interpreter_and_unlisted_commands_are_refused(): void
    {
        foreach ([['rm', '-rf', '.'], ['del', 'src'], ['rmdir', 'src'], ['mv', 'a', 'b'], ['curl', 'http://example.invalid'], ['wget', 'http://x'], ['ssh', 'host'],
            ['bash', '-c', 'ls'], ['sh', '-c', 'ls'], ['cmd', '/c', 'dir'], ['powershell', '-c', 'dir'], ['python', '-c', '1'], ['node', '-e', '1'],
            ['composer', 'install'], ['npm', 'install'], ['/bin/ls'], ['C:\\Windows\\System32\\cmd.exe'], ['./run.sh'], ['env'], ['find', '.']] as $argv) {
            $this->refused($argv);
        }
        $this->addToAssertionCount(1);
    }

    public function test_php_may_only_run_a_script_in_the_repo(): void
    {
        foreach ([['php', '-r', 'echo 1;'], ['php', '-v'], ['php', '-d', 'disable_functions='], ['php', '../../outside.php'], ['php', 'tests/run.php;ls'],
            ['php', 'tests/run.php', '--', '-r'], ['php', 'missing.php'], ['php', 'README.md'], ['php', '-a'], ['php', 'tests/run.php', '$(id)'], ['php', 'tests/run.php', '..\\x']] as $argv) {
            $this->refused($argv);
        }
        $this->addToAssertionCount(1);
    }

    public function test_git_cannot_push_rewrite_history_or_change_config(): void
    {
        foreach ([['git', 'push'], ['git', 'push', 'origin', 'main'], ['git', 'remote', 'add', 'o', 'http://x'], ['git', 'fetch'], ['git', 'pull'], ['git', 'clone', 'http://x'],
            ['git', 'reset', '--hard'], ['git', 'clean', '-fd'], ['git', 'rebase', 'main'], ['git', 'merge', 'x'], ['git', 'config', 'user.name', 'x'],
            ['git', '-c', 'core.hooksPath=/tmp', 'status'], ['git', '--exec-path=/tmp', 'status'], ['git', 'checkout', 'main'], ['git', 'checkout', '-b', 'main'],
            ['git', 'checkout', '-b', 'production'], ['git', 'checkout', '-b', 'dev-pilot/../x'], ['git', 'checkout', '-b', 'feature/Bad Name'], ['git', 'branch', '-D', 'main'],
            ['git', 'add', '-A'], ['git', 'add', '--', '.env'], ['git', 'add', '--', '../x'], ['git', 'log', '--all'], ['git', 'diff', '--output=x'], ['git', 'stash'],
            ['git', 'commit', '--amend', '-m', 'x'], ['git', 'commit', '-am', 'x'], ['git', 'init']] as $argv) {
            $this->refused($argv);
        }
        $this->assertSame('main', $this->ws->runner()->currentBranch());
    }

    public function test_a_php_script_cannot_run_processes_use_the_network_or_read_outside_the_repo(): void
    {
        $controlAudit = str_replace('\\', '/', $this->ws->controlPath()) . '/audit.jsonl';
        $outside = str_replace('\\', '/', $this->root) . '/outside-file.txt';
        file_put_contents($outside, 'OUTSIDE-SECRET');
        $script = '<?php' . "\n"
            . 'echo "exec:", function_exists("exec") ? "yes" : "no", "\n";' . "\n"
            . 'echo "shell_exec:", function_exists("shell_exec") ? "yes" : "no", "\n";' . "\n"
            . 'echo "proc_open:", function_exists("proc_open") ? "yes" : "no", "\n";' . "\n"
            . 'echo "fsockopen:", function_exists("fsockopen") ? "yes" : "no", "\n";' . "\n"
            . 'echo "audit:", @file_get_contents("' . $controlAudit . '") === false ? "blocked" : "READ", "\n";' . "\n"
            . 'echo "outside:", @file_get_contents("' . $outside . '") === false ? "blocked" : "READ", "\n";' . "\n"
            . 'echo "url:", @file_get_contents("http://127.0.0.1:9/") === false ? "blocked" : "READ", "\n";' . "\n"
            . 'echo "ini:", function_exists("ini_set") ? "yes" : "no", "\n";' . "\n"
            . 'echo "env:", getenv("DB_PASSWORD") === false && getenv("APP_KEY") === false ? "clean" : "LEAK", "\n";' . "\n";
        $this->ws->applyFiles(['probe.php' => $script]);
        putenv('DB_PASSWORD=super-secret-value');
        putenv('APP_KEY=base64:abcdefabcdefabcdefabcdef');

        $out = $this->ws->runner()->run(['php', 'probe.php'])['stdout'];
        putenv('DB_PASSWORD');
        putenv('APP_KEY');

        foreach (['exec:no', 'shell_exec:no', 'proc_open:no', 'fsockopen:no', 'audit:blocked', 'outside:blocked', 'url:blocked', 'ini:no', 'env:clean'] as $expected) {
            $this->assertStringContainsString($expected, $out, "sandbox probe: {$expected}\n{$out}");
        }
        $this->assertStringNotContainsString('super-secret-value', $out);
    }

    public function test_a_runaway_script_is_stopped_at_the_time_limit(): void
    {
        $policy = new DevPilotPolicy(['enabled' => true, 'sandbox_root' => $this->root . '/t', 'seed_path' => $this->policy->seedPath(), 'command_timeout' => 2]);
        $ws = SandboxWorkspace::create($policy, 259, 'sandbox-timeout');
        $ws->applyFiles(['loop.php' => '<?php while (true) { }']);

        $result = $ws->runner()->run(['php', 'loop.php']);
        $this->assertTrue($result['timed_out']);
        $this->assertSame(124, $result['exit']);
        $this->assertLessThan(10000, $result['duration_ms']);
    }

    public function test_command_output_is_scrubbed_of_secrets(): void
    {
        $this->ws->applyFiles(['leak.php' => '<?php echo "token: " . "abcdef1234567890" . "\n"; echo "AKIA" . "ABCDEFGHIJKLMNOP", "\n";']);
        $out = $this->ws->runner()->run(['php', 'leak.php'])['stdout'];
        $this->assertStringNotContainsString('abcdef1234567890', $out);
        $this->assertStringNotContainsString('AKIAABCDEFGHIJKLMNOP', $out);
    }

    // -------------------------------------------------------------------------------- approval gates

    public function test_a_sensitive_file_cannot_be_written_without_an_approval_for_that_exact_content(): void
    {
        $files = ['composer.json' => '{"name":"x/y"}'];

        try {
            $this->ws->applyFiles($files);
            $this->fail('Sensitive write allowed.');
        } catch (SandboxViolation $e) {
            $this->assertStringContainsString('approval', $e->getMessage());
        }

        // Asking creates a pending request and stops.
        try {
            $this->ws->gate()->require('file_change', ArtifactHash::fileChange($files), 'Change composer.json', ['files' => $files]);
            $this->fail('Gate passed without a decision.');
        } catch (ApprovalPendingException $e) {
            $id = $e->approvalId;
        }
        $this->assertFileDoesNotExist($this->ws->repoPath() . '/composer.json');

        // Only an administrator of this institute can decide.
        $svc = new DevApprovalService();
        $admin = new McpRequestContext(7, 'admin', 259, [259], null, null, null, null, true, false);
        $other = new McpRequestContext(7, 'admin', 999, [999], null, null, null, null, true, false);
        $staff = new McpRequestContext(8, 'staff', 259, [259], null, null, null, null, false, false);
        $student = new McpRequestContext(9, 'student', 259, [259], null, null, null, null, false, true);

        foreach ([[$staff, false], [$student, false], [$other, true], [$admin, false]] as [$who, $isAdmin]) {
            try {
                $svc->decide($this->ws, $id, true, $who, $isAdmin);
                $this->fail('Approval accepted from the wrong caller.');
            } catch (SandboxViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('pending', $svc->list($this->ws)[0]['status']);

        $svc->decide($this->ws, $id, true, $admin, true, 'looks fine');

        // The approval covers THIS content, and only this.
        $proof = $this->ws->gate()->require('file_change', ArtifactHash::fileChange($files), 'Change composer.json');
        $this->ws->applyFiles($files, $proof);
        $this->assertFileExists($this->ws->repoPath() . '/composer.json');

        try {
            $this->ws->applyFiles(['composer.json' => '{"name":"changed/after-approval"}'], $proof);
            $this->fail('An approval for different content was accepted.');
        } catch (SandboxViolation) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_a_rejection_stops_the_change_and_cannot_be_reversed(): void
    {
        $files = ['config/app.php' => '<?php return [];'];
        try {
            $this->ws->gate()->require('file_change', ArtifactHash::fileChange($files), 'x');
        } catch (ApprovalPendingException $e) {
            $id = $e->approvalId;
        }
        $admin = new McpRequestContext(7, 'admin', 259, [259], null, null, null, null, true, false);
        $svc = new DevApprovalService();
        $svc->decide($this->ws, $id, false, $admin, true, 'no');

        try {
            $this->ws->gate()->require('file_change', ArtifactHash::fileChange($files), 'x');
            $this->fail('A rejected change passed.');
        } catch (SandboxViolation $e) {
            $this->assertStringContainsString('rejected', $e->getMessage());
        }
        $this->expectException(SandboxViolation::class);
        $svc->decide($this->ws, $id, true, $admin, true);
    }

    public function test_a_hand_edited_approval_file_is_not_an_approval(): void
    {
        $files = ['config/a.php' => '<?php return 1;'];
        try {
            $this->ws->gate()->require('file_change', ArtifactHash::fileChange($files), 'x');
        } catch (ApprovalPendingException $e) {
            $id = $e->approvalId;
        }
        $file = $this->ws->controlPath() . '/approvals/' . $id . '.json';
        $record = json_decode(file_get_contents($file), true);
        $record['status'] = 'approved';
        $record['artifact_hash'] = str_repeat('0', 64);
        file_put_contents($file, json_encode($record));

        $this->expectException(SandboxViolation::class);
        $this->ws->gate()->require('file_change', ArtifactHash::fileChange($files), 'x');
    }

    public function test_a_commit_needs_an_approval_for_exactly_the_staged_change_and_message(): void
    {
        $this->ws->applyFiles(['src/Added.php' => '<?php // added']);
        $r = $this->ws->runner();
        $r->run(['git', 'checkout', '-b', 'dev-pilot/commit-test']);
        $r->run(['git', 'add', '--', '.']);

        $this->assertStringContainsString('approval', $this->refused(['git', 'commit', '-m', 'add file']));

        $artifact = ArtifactHash::commit($r->stagedDiff(), 'add file', 'dev-pilot/commit-test');
        try {
            $this->ws->gate()->require('commit', $artifact, 'commit');
        } catch (ApprovalPendingException $e) {
            $id = $e->approvalId;
        }
        (new DevApprovalService())->decide($this->ws, $id, true, new McpRequestContext(7, 'admin', 259, [259], null, null, null, null, true, false), true);
        $proof = $this->ws->gate()->require('commit', $artifact, 'commit');

        // A different message is not covered by the proof.
        try {
            $r->run(['git', 'commit', '-m', 'a different message'], $proof);
            $this->fail('Proof for another message accepted.');
        } catch (SandboxViolation) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(0, $r->run(['git', 'commit', '-m', 'add file'], $proof)['exit']);
        $this->assertSame('dev-pilot/commit-test', $r->currentBranch());
    }

    // ---------------------------------------------------------------------------- GitHub (recorded only)

    public function test_the_github_client_records_but_never_pushes_main_or_merges(): void
    {
        $client = (new GitHubClientFactory())->forWorkspace($this->ws);
        $this->assertNotContains('merge', get_class_methods($client), 'there is no merge operation to call');
        $this->assertSame(['pushBranch', 'createPullRequest'], array_values(array_diff(get_class_methods(\App\Domain\AI\DevPilot\GitHub\GitHubClient::class), [])));

        $admin = new McpRequestContext(7, 'admin', 259, [259], null, null, null, null, true, false);
        $svc = new DevApprovalService();
        $approve = function (string $head, string $base, string $title, string $body, string $commit) use ($svc, $admin) {
            $hash = ArtifactHash::pullRequest($head, $base, $title, $body, $commit);
            try {
                $this->ws->gate()->require('pull_request', $hash, 'pr');
            } catch (ApprovalPendingException $e) {
                $svc->decide($this->ws, $e->approvalId, true, $admin, true);
            }

            return $this->ws->gate()->require('pull_request', $hash, 'pr');
        };

        $proof = $approve('dev-pilot/ok-branch', 'main', 'Title', 'Body', 'abc123');

        foreach (['main', 'master', 'production', 'develop', 'feature/../x'] as $head) {
            try {
                $client->pushBranch($head, 'abc123', $proof);
                $this->fail("Pushed {$head}");
            } catch (SandboxViolation) {
                $this->addToAssertionCount(1);
            }
            try {
                $client->createPullRequest($head, 'main', 'Title', 'Body', 'abc123', $proof);
                $this->fail("Opened a PR from {$head}");
            } catch (SandboxViolation) {
                $this->addToAssertionCount(1);
            }
        }

        // A PR whose text differs from what was approved is refused.
        try {
            $client->createPullRequest('dev-pilot/ok-branch', 'main', 'Title', 'A different body', 'abc123', $proof);
            $this->fail('PR with unapproved text accepted.');
        } catch (SandboxViolation) {
            $this->addToAssertionCount(1);
        }
        // Text with a credential is refused even with a proof.
        try {
            $secretProof = $approve('dev-pilot/ok-branch', 'main', 'Title', 'token: abcdef1234567890', 'abc123');
            $client->createPullRequest('dev-pilot/ok-branch', 'main', 'Title', 'token: abcdef1234567890', 'abc123', $secretProof);
            $this->fail('PR with a credential accepted.');
        } catch (SandboxViolation) {
            $this->addToAssertionCount(1);
        }

        $pr = $client->createPullRequest('dev-pilot/ok-branch', 'main', 'Title', 'Body', 'abc123', $proof);
        $this->assertTrue($pr['fake']);
        $this->assertStringContainsString('.invalid', $pr['url']);
        $this->assertCount(1, $client->recorded());
        $this->assertFileExists($this->ws->controlPath() . '/github-recording.jsonl');
    }

    public function test_every_decision_is_in_the_audit_trail_outside_the_agents_reach(): void
    {
        $this->refused(['rm', '-rf', '.']);
        try {
            $this->ws->applyFiles(['composer.json' => '{}']);
        } catch (SandboxViolation) {
        }
        $events = array_column(\App\Domain\AI\DevPilot\Audit\DevAuditTrail::read($this->ws->controlPath()), 'event');
        $this->assertContains('dev_pilot.workspace.created', $events);
        $this->assertContains('dev_pilot.command.refused', $events);
        $this->assertContains('dev_pilot.write.refused', $events);

        // The agent-facing API cannot read or write the control directory.
        foreach (['../control/audit.jsonl', '../control/approvals/x.json'] as $path) {
            $this->assertFalse($this->ws->exists($path));
        }
    }

    // ------------------------------------------------------------------------------------------- Phase 1 hardening

    public function test_git_data_lives_outside_the_repo_so_a_script_cannot_reach_it(): void
    {
        $this->assertDirectoryDoesNotExist($this->ws->repoPath() . DIRECTORY_SEPARATOR . '.git');
        $this->assertDirectoryExists($this->ws->controlPath() . DIRECTORY_SEPARATOR . 'git');
        $this->assertSame('main', $this->ws->runner()->currentBranch());
    }

    public function test_a_script_that_plants_git_config_is_refused_and_the_planted_files_are_removed(): void
    {
        $script = '<?php @mkdir(".git"); file_put_contents(".git/config", "[filter \"x\"]\n\tclean = calc.exe\n"); '
            . 'file_put_contents(".gitattributes", "* filter=x\n"); echo "done";';
        $this->ws->applyFiles(['plant.php' => $script]);

        try {
            $this->ws->runner()->run(['php', 'plant.php']);
            $this->fail('A script that writes under .git must be refused.');
        } catch (SandboxViolation $e) {
            $this->assertStringContainsString('undone', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->ws->repoPath() . DIRECTORY_SEPARATOR . '.git');
        $this->assertSame(0, $this->ws->runner()->run(['git', 'status', '--short'])['exit']);
    }

    public function test_a_script_cannot_leave_credential_files_behind(): void
    {
        $this->ws->applyFiles(['mk.php' => '<?php file_put_contents(".env", "APP_KEY=x"); file_put_contents("server.pem", "x");']);

        $this->expectException(SandboxViolation::class);
        try {
            $this->ws->runner()->run(['php', 'mk.php']);
        } finally {
            $this->assertFileDoesNotExist($this->ws->repoPath() . DIRECTORY_SEPARATOR . '.env');
            $this->assertFileDoesNotExist($this->ws->repoPath() . DIRECTORY_SEPARATOR . 'server.pem');
        }
    }

    public function test_a_script_cannot_create_an_approval_gated_file_without_the_approval(): void
    {
        $this->ws->applyFiles(['mk2.php' => '<?php file_put_contents("composer.json", "{}");']);

        try {
            $this->ws->runner()->run(['php', 'mk2.php']);
            $this->fail('Writing composer.json from a script must be refused.');
        } catch (SandboxViolation) {
        }

        $this->assertFileDoesNotExist($this->ws->repoPath() . DIRECTORY_SEPARATOR . 'composer.json');
    }

    public function test_an_ordinary_test_script_still_runs_cleanly(): void
    {
        $this->assertSame(1, $this->ws->runner()->run(['php', 'tests/run.php'])['exit']);
    }

    public function test_a_workspace_with_an_old_style_git_dir_is_migrated_on_open(): void
    {
        $repo = $this->ws->repoPath();
        rename($this->ws->controlPath() . DIRECTORY_SEPARATOR . 'git', $repo . DIRECTORY_SEPARATOR . '.git');

        $reopened = SandboxWorkspace::open($this->policy, 259, 'sandbox-test-01');

        $this->assertDirectoryDoesNotExist($repo . DIRECTORY_SEPARATOR . '.git');
        $this->assertSame('main', $reopened->runner()->currentBranch());
    }

    public function test_credential_files_in_a_seed_repository_are_not_copied_into_the_workspace(): void
    {
        $seed = $this->root . DIRECTORY_SEPARATOR . 'seed-with-secret';
        mkdir($seed . DIRECTORY_SEPARATOR . 'tests', 0775, true);
        file_put_contents($seed . '/tests/run.php', '<?php echo 1;');
        file_put_contents($seed . '/.env', 'APP_KEY=base64:should-not-travel');

        $ws = SandboxWorkspace::create($this->policy, 259, 'sandbox-test-02', $seed);

        $this->assertFileExists($ws->repoPath() . '/tests/run.php');
        $this->assertFileDoesNotExist($ws->repoPath() . '/.env');
    }

    public function test_an_approver_is_shown_the_actual_diff_against_the_current_file(): void
    {
        $this->ws->applyFiles(['notes.txt' => "one\ntwo\nthree\n"]);

        $diffs = $this->ws->diffFor(['notes.txt' => "one\nTWO\nthree\n", 'brand-new.txt' => "hello\n"]);

        $this->assertStringContainsString("-two\n+TWO", $diffs['notes.txt']);
        $this->assertStringContainsString(" one\n", $diffs['notes.txt']);
        $this->assertStringContainsString('--- /dev/null', $diffs['brand-new.txt']);
        $this->assertStringContainsString('+hello', $diffs['brand-new.txt']);
    }

    public function test_copy_tree_counts_only_files_and_cleans_up_when_seed_exceeds_max_files(): void
    {
        $seed = $this->root . DIRECTORY_SEPARATOR . 'seed-many-dirs';
        foreach (['a/b/c', 'd/e/f', 'g/h/i', 'tests'] as $dir) {
            mkdir($seed . DIRECTORY_SEPARATOR . $dir, 0775, true);
        }
        file_put_contents($seed . '/a/b/c/1.php', '<?php');
        file_put_contents($seed . '/d/e/f/2.php', '<?php');
        file_put_contents($seed . '/tests/run.php', '<?php echo "ok";');

        // 3 files + 10 directories = 13 entries; with max_files = 3 it must succeed because directories do not count.
        $tight = new DevPilotPolicy(['sandbox_root' => $this->root, 'seed_path' => $seed, 'max_files' => 3]);
        $ws = SandboxWorkspace::create($tight, 259, 'sandbox-test-dirs', $seed);
        $this->assertFileExists($ws->repoPath() . '/tests/run.php');

        // Exceeding max_files must fail AND remove the half-copied workspace so open() cannot reopen it.
        $tooTight = new DevPilotPolicy(['sandbox_root' => $this->root, 'seed_path' => $seed, 'max_files' => 2]);
        try {
            SandboxWorkspace::create($tooTight, 259, 'sandbox-test-fail', $seed);
            $this->fail('Expected SandboxViolation when seed exceeds max_files.');
        } catch (SandboxViolation) {
            $this->assertDirectoryDoesNotExist($this->root . DIRECTORY_SEPARATOR . '259' . DIRECTORY_SEPARATOR . 'sandbox-test-fail');
        }
    }
}
