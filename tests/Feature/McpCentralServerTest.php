<?php

namespace Tests\Feature;

use App\Mcp\AbstractMcpTool;
use App\Mcp\Tools\AttendanceDailyTool;
use App\Mcp\Tools\GithubFileReadTool;
use App\Mcp\Tools\GithubIssueCommentTool;
use App\Mcp\Tools\GithubPullsListTool;
use App\Mcp\Tools\GithubRepositoryGetTool;
use App\Mcp\ToolRegistry;
use App\Services\Mcp\McpAuditService;
use App\Services\Mcp\McpConfirmationService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request as McpRequest;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

/**
 * The central MCP server's registry, GitHub integration and secure-execution controls.
 *
 * Nothing here reaches the database or the network: GitHub is replaced with Http::fake (so these prove the
 * server's behaviour, not GitHub's), confirmations live in memory, the audit sink is captured, and the
 * idempotency store is the array cache. No repository is contacted and nothing is committed or posted.
 */
class McpCentralServerTest extends TestCase
{
    private const SECRET = 'ghp_TEST_SECRET_TOKEN_VALUE';

    private InMemoryConfirmations $confirmations;

    private CapturingAudit $audit;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mcp.github.token' => self::SECRET,
            'mcp.github.api_url' => 'https://api.github.test',
            'mcp.github.allowed_repositories' => ['acme/widgets'],
            'mcp.github.sandbox_repositories' => ['acme/sandbox'],
            'mcp.github.read_retries' => 2,
            'mcp.github.retry_backoff_ms' => 0,
            'mcp.github.timeout_seconds' => 3,
            'mcp.idempotency.ttl_minutes' => 60,
            'mcp.audit.enabled' => true,
        ]);

        Cache::flush();
        $this->confirmations = new InMemoryConfirmations();
        $this->audit = new CapturingAudit();
        $this->app->instance(McpAuditService::class, $this->audit);

        // handle() reads these off the shared request; start every test from a clean one.
        foreach (['X-MCP-Client', 'Idempotency-Key', 'Authorization', 'X-MCP-Client-Timestamp', 'X-MCP-Client-Signature'] as $h) {
            request()->headers->remove($h);
        }
    }

    // ------------------------------------------------------------------ helpers

    private function ctx(int $user = 1, int $institute = 259, bool $admin = true): McpRequestContext
    {
        return new McpRequestContext($user, $admin ? 'admin' : 'staff', $institute, [$institute], null, null, null, null, $admin, false);
    }

    /** @param  array<int, AbstractMcpTool>  $extra */
    private function registry(array $extra = []): ToolRegistry
    {
        return new ToolRegistry(array_merge([
            app(GithubRepositoryGetTool::class),
            app(GithubPullsListTool::class),
            app(GithubFileReadTool::class),
            app(GithubIssueCommentTool::class),
        ], $extra), $this->confirmations);
    }

    private function invoke(ToolRegistry $r, string $tool, array $args, ?McpRequestContext $c = null, ?string $token = null, ?string $key = null, ?string $client = null): array
    {
        return $r->execute($tool, $args, $c ?? $this->ctx(), $token, $key, $client);
    }

    private function comment(array $over = []): array
    {
        return array_merge(['repository' => 'acme/sandbox', 'issue_number' => 7, 'body' => 'Build is green.'], $over);
    }

    /** Preview then confirm, as a client does. */
    private function confirmComment(ToolRegistry $r, ?string $key, ?McpRequestContext $c = null, ?string $client = 'orchestrator', array $args = []): array
    {
        $args = $args ?: $this->comment();
        $preview = $this->invoke($r, 'github.issue.comment', $args, $c, null, null, $client);
        $this->assertSame('preview', $preview['mode']);

        return $this->invoke($r, 'github.issue.comment', $args, $c, $preview['confirmation']['token'], $key, $client);
    }

    private function posts(): int
    {
        return count(array_filter(Http::recorded()->all(), fn ($pair) => $pair[0]->method() === 'POST'));
    }

    private function okOrCreated(array $created = ['id' => 5, 'html_url' => 'https://github.test/c/5']): \Closure
    {
        return fn (HttpRequest $r) => $r->method() === 'POST' ? Http::response($created, 201) : Http::response([], 200);
    }

    // ------------------------------------------------------------------ Task 1: the server publishes the tools

    public function test_github_tools_are_published_by_the_one_central_registry(): void
    {
        $names = array_column(app(ToolRegistry::class)->definitions(), 'name');

        foreach (['github.repository.get', 'github.pulls.list', 'github.file.read', 'github.issue.comment'] as $tool) {
            $this->assertContains($tool, $names);
        }
    }

    public function test_the_pulls_list_is_trimmed_to_the_documented_fields(): void
    {
        Http::fake(['api.github.test/*' => Http::response([
            ['number' => 3, 'title' => 'Fix', 'state' => 'open', 'draft' => false, 'user' => ['login' => 'dev'], 'head' => ['ref' => 'f'], 'base' => ['ref' => 'main'], 'html_url' => 'u', 'secret_field' => 'x'],
        ], 200)]);

        $result = $this->invoke($this->registry(), 'github.pulls.list', ['repository' => 'acme/widgets'])['result'];

        $this->assertSame(1, $result['count']);
        $this->assertSame('dev', $result['pulls'][0]['author']);
        $this->assertArrayNotHasKey('secret_field', $result['pulls'][0]);
    }

    // ------------------------------------------------------------------ Task 2: the registry metadata

    public function test_every_registered_tool_declares_version_capabilities_tenant_scope_and_permissions(): void
    {
        $problems = [];

        foreach (app(ToolRegistry::class)->catalogue() as $entry) {
            $name = $entry['name'];
            if (! preg_match('/^\d+\.\d+\.\d+$/', $entry['version'])) {
                $problems[] = "{$name}: version {$entry['version']} is not semver";
            }
            if ($entry['capabilities'] === [] || ! in_array($entry['capabilities'][0], ['read', 'write'], true)) {
                $problems[] = "{$name}: no read/write capability";
            }
            if (! in_array($entry['tenant_scope'], ['institute', 'platform'], true)) {
                $problems[] = "{$name}: bad tenant scope";
            }
            foreach (['roles', 'required_permission', 'risk', 'requires_confirmation'] as $key) {
                if (! array_key_exists($key, $entry['permissions']) || $entry['permissions'][$key] === '') {
                    $problems[] = "{$name}: permissions.{$key} missing";
                }
            }
            if (strlen($entry['fingerprint']) !== 64) {
                $problems[] = "{$name}: no fingerprint";
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_the_metadata_reaches_a_standard_client_in_tools_list_meta(): void
    {
        $published = app(GithubIssueCommentTool::class)->toArray();

        $this->assertSame('1.0.0', $published['_meta']['lms/version']);
        $this->assertSame('platform', $published['_meta']['lms/tenant_scope']);
        $this->assertContains('external:github', $published['_meta']['lms/capabilities']);
        $this->assertContains('confirm', $published['_meta']['lms/capabilities']);
        $this->assertSame('github.comment', $published['_meta']['lms/permissions']['required_permission']);
        $this->assertArrayHasKey('idempotency_key', (array) $published['inputSchema']['properties']);
    }

    public function test_a_tools_own_version_changes_its_fingerprint_and_nothing_else_does(): void
    {
        $a = new VersionedStub('1.0.0');
        $b = new VersionedStub('1.1.0');

        $this->assertNotSame($a->registryEntry()['fingerprint'], $b->registryEntry()['fingerprint']);
        $this->assertSame($a->registryEntry()['fingerprint'], (new VersionedStub('1.0.0'))->registryEntry()['fingerprint']);
    }

    // ------------------------------------------------------------------ Task 3 (server half): authorisation, secrets, validation

    public function test_an_approved_repository_is_read_with_the_server_held_token_and_the_token_never_comes_back(): void
    {
        Http::fake(['api.github.test/*' => Http::response(['default_branch' => 'main', 'private' => true, 'description' => 'Widgets'], 200)]);

        $result = $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'ACME/Widgets']);

        $this->assertSame('main', $result['result']['default_branch']);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer '.self::SECRET) && str_ends_with($r->url(), '/repos/acme/widgets'));
        $this->assertStringNotContainsString(self::SECRET, json_encode($result));
    }

    public function test_an_unapproved_repository_is_denied_before_any_request_is_made(): void
    {
        Http::fake();

        try {
            $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'someone/else']);
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_non_administrator_is_denied_the_github_tools(): void
    {
        Http::fake();

        try {
            $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'acme/widgets'], $this->ctx(2, 259, false));
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_path_that_climbs_out_of_the_repository_is_refused(): void
    {
        Http::fake();

        try {
            $this->invoke($this->registry(), 'github.file.read', ['repository' => 'acme/widgets', 'path' => '../../etc/passwd']);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_malformed_repository_name_is_refused(): void
    {
        Http::fake();

        $this->expectException(ValidationException::class);

        $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'https://github.com/acme/widgets']);
    }

    public function test_a_file_is_decoded_and_an_oversize_file_is_refused(): void
    {
        Http::fake(['api.github.test/*' => Http::response(['type' => 'file', 'size' => 5, 'sha' => 'abc', 'content' => base64_encode('hello')], 200)]);

        $result = $this->invoke($this->registry(), 'github.file.read', ['repository' => 'acme/widgets', 'path' => 'README.md']);
        $this->assertSame('hello', $result['result']['content']);

        config(['mcp.github.max_file_bytes' => 3]);
        $this->expectException(ValidationException::class);
        $this->invoke($this->registry(), 'github.file.read', ['repository' => 'acme/widgets', 'path' => 'README.md']);
    }

    public function test_a_missing_token_gives_a_clear_error_and_no_request(): void
    {
        config(['mcp.github.token' => '']);
        Http::fake();

        try {
            $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'acme/widgets']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not configured', $e->errors()['github'][0]);
            Http::assertNothingSent();
        }
    }

    public function test_an_upstream_error_message_is_sanitised(): void
    {
        Http::fake(['api.github.test/*' => Http::response(['message' => 'Bad credentials '.self::SECRET], 401)]);

        try {
            $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'acme/widgets']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $message = $e->errors()['github'][0];
            $this->assertStringNotContainsString(self::SECRET, $message);
            $this->assertStringContainsString('401', $message);
        }
    }

    // ------------------------------------------------------------------ Task 4: retries and timeouts

    public function test_a_read_is_retried_on_5xx_and_then_succeeds(): void
    {
        Http::fake(['api.github.test/*' => Http::sequence()->push([], 503)->push([], 503)->push(['default_branch' => 'main'], 200)]);

        $result = $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'acme/widgets']);

        $this->assertSame('main', $result['result']['default_branch']);
        Http::assertSentCount(3);
    }

    public function test_retries_are_bounded_and_a_persistent_failure_is_reported(): void
    {
        Http::fake(['api.github.test/*' => Http::response([], 503)]);

        try {
            $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'acme/widgets']);
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }

        Http::assertSentCount(3); // 1 try + read_retries(2); never more
    }

    public function test_a_client_error_is_not_retried(): void
    {
        Http::fake(['api.github.test/*' => Http::response([], 404)]);

        try {
            $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'acme/widgets']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException) {
        }

        Http::assertSentCount(1);
    }

    public function test_a_timeout_is_retried_a_bounded_number_of_times_then_reported(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        try {
            $this->invoke($this->registry(), 'github.repository.get', ['repository' => 'acme/widgets']);
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('could not be reached', $e->getMessage());
        }

        $this->assertSame(3, $attempts); // 1 try + read_retries(2); never more
    }

    public function test_every_tool_declares_a_timeout_and_a_config_override_wins(): void
    {
        // client timeout 3s x (1 + 2 retries) + 10s margin
        $this->assertSame(19, app(GithubRepositoryGetTool::class)->timeoutSeconds());
        $this->assertSame(60, app(AttendanceDailyTool::class)->timeoutSeconds());

        config(['mcp.execution.tool_timeouts' => ['attendance.daily' => 7]]);
        $this->assertSame(7, app(AttendanceDailyTool::class)->timeoutSeconds());

        foreach (app(ToolRegistry::class)->catalogue() as $entry) {
            $this->assertGreaterThan(0, $entry['timeout_seconds'], $entry['name']);
        }
    }

    public function test_a_write_is_never_blindly_retried(): void
    {
        Http::fake(['api.github.test/*' => fn (HttpRequest $r) => $r->method() === 'POST' ? Http::response([], 503) : Http::response([], 200)]);

        try {
            $this->confirmComment($this->registry(), 'k-1');
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, $this->posts());
    }

    // ------------------------------------------------------------------ Task 4: sandbox restriction

    public function test_a_write_to_a_repository_that_is_only_readable_is_refused_at_preview(): void
    {
        Http::fake();

        try {
            $this->invoke($this->registry(), 'github.issue.comment', $this->comment(['repository' => 'acme/widgets']));
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_preview_posts_nothing_and_a_confirmed_call_posts_exactly_once(): void
    {
        Http::fake(['api.github.test/*' => $this->okOrCreated()]);
        $r = $this->registry();

        $preview = $this->invoke($r, 'github.issue.comment', $this->comment());
        $this->assertSame('preview', $preview['mode']);
        $this->assertSame(0, $this->posts());

        $done = $this->invoke($r, 'github.issue.comment', $this->comment(), null, $preview['confirmation']['token'], 'key-1');
        $this->assertTrue($done['result']['posted']);
        $this->assertSame(1, $this->posts());

        // The token is single use.
        $this->expectException(ValidationException::class);
        $this->invoke($r, 'github.issue.comment', $this->comment(), null, $preview['confirmation']['token'], 'key-other');
    }

    public function test_the_confirmed_call_posts_the_previewed_text_not_the_resent_one(): void
    {
        Http::fake(['api.github.test/*' => $this->okOrCreated()]);
        $r = $this->registry();

        $preview = $this->invoke($r, 'github.issue.comment', $this->comment(['body' => 'approved text']));
        $this->invoke($r, 'github.issue.comment', $this->comment(['body' => 'SWAPPED text']), null, $preview['confirmation']['token'], 'k');

        Http::assertSent(fn (HttpRequest $q) => $q->method() === 'POST' && str_contains($q['body'], 'approved text') && ! str_contains($q['body'], 'SWAPPED'));
    }

    // ------------------------------------------------------------------ Task 4: idempotency

    public function test_the_same_idempotency_key_posts_once_and_replays_the_first_result(): void
    {
        Http::fake(['api.github.test/*' => $this->okOrCreated()]);
        $r = $this->registry();

        $first = $this->confirmComment($r, 'run-42:comment');
        $second = $this->confirmComment($r, 'run-42:comment');

        $this->assertSame(1, $this->posts());
        $this->assertTrue($first['result']['posted']);
        $this->assertTrue($second['idempotent_replay']);
        $this->assertSame($first['result']['comment_id'], $second['result']['comment_id']);
    }

    public function test_a_lost_cache_does_not_duplicate_the_comment_because_the_marker_is_found_on_github(): void
    {
        $posted = [];
        Http::fake(['api.github.test/*' => function (HttpRequest $r) use (&$posted) {
            if ($r->method() === 'POST') {
                $posted[] = ['id' => 11 + count($posted), 'body' => $r['body'], 'html_url' => 'u'];

                return Http::response(end($posted), 201);
            }

            return Http::response($posted, 200);
        }]);
        $r = $this->registry();

        $this->confirmComment($r, 'run-9:comment');
        Cache::flush(); // the idempotency record is gone (eviction, restart)
        $again = $this->confirmComment($r, 'run-9:comment');

        $this->assertCount(1, $posted);
        $this->assertFalse($again['result']['posted']);
        $this->assertTrue($again['result']['already_posted']);
    }

    public function test_reusing_a_key_for_a_different_request_is_refused_not_replayed(): void
    {
        Http::fake(['api.github.test/*' => $this->okOrCreated()]);
        $r = $this->registry();
        $this->confirmComment($r, 'same-key');

        $this->expectException(ValidationException::class);
        $this->confirmComment($r, 'same-key', null, 'orchestrator', $this->comment(['body' => 'a different comment']));
    }

    public function test_a_failed_write_stores_nothing_so_it_can_be_retried_with_the_same_key(): void
    {
        $tool = new CountingWriteTool(failFirst: true);
        $r = $this->registry([$tool]);

        try {
            $this->invoke($r, 'test.write', ['n' => 1], null, null, 'k-fail');
            $this->fail('first attempt should fail');
        } catch (RuntimeException) {
        }

        $this->invoke($r, 'test.write', ['n' => 1], null, null, 'k-fail');
        $this->assertSame(2, $tool->runs);
        $this->invoke($r, 'test.write', ['n' => 1], null, null, 'k-fail');
        $this->assertSame(2, $tool->runs, 'the success is now stored; a third call replays it');
    }

    public function test_a_second_request_with_the_same_key_while_the_first_runs_gets_a_conflict(): void
    {
        $tool = new CountingWriteTool();
        $r = $this->registry([$tool]);
        $c = $this->ctx();
        $base = 'mcp:idem:'.hash('sha256', implode('|', ['test.write', $c->selectedInstituteId, $c->userId, 'busy']));
        $held = Cache::lock($base.':lock', 30);
        $this->assertTrue($held->get());

        try {
            $this->invoke($r, 'test.write', ['n' => 1], $c, null, 'busy');
            $this->fail('expected a conflict');
        } catch (ConflictHttpException) {
            $this->assertSame(0, $tool->runs);
        } finally {
            $held->release();
        }
    }

    public function test_an_invalid_idempotency_key_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->invoke($this->registry([new CountingWriteTool()]), 'test.write', ['n' => 1], null, null, 'bad key with spaces!');
    }

    // ------------------------------------------------------------------ tenant isolation

    public function test_an_idempotency_key_is_private_to_the_institute_and_the_user(): void
    {
        $tool = new CountingWriteTool();
        $r = $this->registry([$tool]);

        $this->invoke($r, 'test.write', ['n' => 1], $this->ctx(1, 259), null, 'shared-key');
        $this->invoke($r, 'test.write', ['n' => 1], $this->ctx(1, 260), null, 'shared-key'); // other institute
        $this->invoke($r, 'test.write', ['n' => 1], $this->ctx(2, 259), null, 'shared-key'); // other user
        $this->assertSame(3, $tool->runs);

        $replay = $this->invoke($r, 'test.write', ['n' => 1], $this->ctx(1, 259), null, 'shared-key');
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame(3, $tool->runs);
    }

    public function test_a_confirmation_from_one_institute_or_user_cannot_be_spent_by_another(): void
    {
        Http::fake(['api.github.test/*' => $this->okOrCreated()]);
        $r = $this->registry();
        $preview = $this->invoke($r, 'github.issue.comment', $this->comment(), $this->ctx(1, 259));

        foreach ([$this->ctx(1, 260), $this->ctx(9, 259)] as $other) {
            try {
                $this->invoke($r, 'github.issue.comment', $this->comment(), $other, $preview['confirmation']['token'], 'k');
                $this->fail('should be refused');
            } catch (ValidationException) {
                $this->assertSame(0, $this->posts());
            }
        }
    }

    public function test_the_new_tools_accept_no_institute_or_tenant_argument(): void
    {
        foreach ([GithubRepositoryGetTool::class, GithubPullsListTool::class, GithubFileReadTool::class, GithubIssueCommentTool::class] as $class) {
            $props = array_keys((array) app($class)->definition()['input_schema']['properties']);
            $this->assertSame([], array_values(array_intersect($props, ['institute_id', 'sub_institute_id', 'tenant_id', 'syear'])), $class);
        }
    }

    // ------------------------------------------------------------------ pilot allow-list

    public function test_a_restricted_client_may_call_only_its_approved_tools(): void
    {
        Http::fake(['api.github.test/*' => Http::response(['default_branch' => 'main'], 200)]);
        $tool = new CountingWriteTool();
        $r = $this->registry([$tool]);

        $this->assertSame('main', $this->invoke($r, 'github.repository.get', ['repository' => 'acme/widgets'], null, null, null, 'orchestrator')['result']['default_branch']);

        try {
            $this->invoke($r, 'test.write', ['n' => 1], null, null, 'k', 'orchestrator'); // not on the list
            $this->fail('should be refused');
        } catch (AuthorizationException) {
            $this->assertSame(0, $tool->runs);
        }
    }

    public function test_a_restricted_client_cannot_use_a_write_that_is_not_sandbox_restricted_even_if_listed(): void
    {
        config(['mcp.clients.orchestrator.allowed_tools' => ['test.write']]);
        $tool = new CountingWriteTool();

        try {
            $this->invoke($this->registry([$tool]), 'test.write', ['n' => 1], null, null, 'k', 'orchestrator');
            $this->fail('should be refused');
        } catch (AuthorizationException) {
            $this->assertSame(0, $tool->runs);
        }
    }

    public function test_a_restricted_clients_write_must_carry_an_idempotency_key(): void
    {
        Http::fake();

        try {
            $this->invoke($this->registry(), 'github.issue.comment', $this->comment(), null, '11111111-1111-4111-8111-111111111111', null, 'orchestrator');
            $this->fail('should be refused');
        } catch (ValidationException) {
            Http::assertNothingSent();
        }
    }

    public function test_an_unknown_client_name_does_not_restrict_anything(): void
    {
        $tool = new CountingWriteTool();
        $this->invoke($this->registry([$tool]), 'test.write', ['n' => 1], null, null, null, 'some-other-client');

        $this->assertSame(1, $tool->runs);
    }

    // ------------------------------------------------------------------ signed client identity

    private function sign(string $client, int $ts, string $bearer, string $secret): string
    {
        return hash_hmac('sha256', $client.'.'.$ts.'.'.hash('sha256', $bearer), $secret);
    }

    public function test_a_valid_signature_verifies_the_client_and_a_bad_one_is_refused(): void
    {
        config(['mcp.clients.orchestrator.secret' => 's3cret']);
        $policy = app(\App\Services\Mcp\McpClientPolicy::class);
        $now = time();

        $this->assertSame(['orchestrator', true], $policy->identify('Orchestrator', (string) $now, $this->sign('orchestrator', $now, 'tok', 's3cret'), 'tok'));

        foreach ([
            'wrong secret' => [(string) $now, $this->sign('orchestrator', $now, 'tok', 'other'), 'tok'],
            'no signature' => [(string) $now, null, 'tok'],
            'no timestamp' => [null, $this->sign('orchestrator', $now, 'tok', 's3cret'), 'tok'],
            'stale' => [(string) ($now - 3600), $this->sign('orchestrator', $now - 3600, 'tok', 's3cret'), 'tok'],
            'future' => [(string) ($now + 3600), $this->sign('orchestrator', $now + 3600, 'tok', 's3cret'), 'tok'],
            'another users token' => [(string) $now, $this->sign('orchestrator', $now, 'tok', 's3cret'), 'someone-elses-token'],
        ] as $why => [$ts, $sig, $bearer]) {
            try {
                $policy->identify('orchestrator', $ts, $sig, $bearer);
                $this->fail("Accepted: {$why}");
            } catch (AuthorizationException $e) {
                $this->assertSame('The client identity could not be verified.', $e->getMessage(), $why);
            }
        }
    }

    public function test_without_a_configured_secret_the_name_is_accepted_but_reported_unverified_and_an_unknown_client_is_ignored(): void
    {
        config(['mcp.clients.orchestrator.secret' => '']);
        $policy = app(\App\Services\Mcp\McpClientPolicy::class);

        $this->assertSame(['orchestrator', false], $policy->identify('orchestrator', null, null, 'tok'));
        $this->assertSame([null, false], $policy->identify('not-configured', null, null, 'tok'));
        $this->assertSame([null, false], $policy->identify(null, null, null, 'tok'));
    }

    public function test_a_forged_client_name_over_the_official_transport_is_refused_and_audited_as_unverified(): void
    {
        config(['mcp.clients.orchestrator.secret' => 's3cret']);
        Http::fake();
        $tool = app(GithubRepositoryGetTool::class);
        request()->attributes->set('mcp_context', $this->ctx());
        request()->headers->set('X-MCP-Client', 'orchestrator');

        try {
            $tool->handle(new McpRequest(['repository' => 'acme/widgets']), $this->registry());
            $this->fail('A forged client identity was accepted.');
        } catch (AuthorizationException) {
            Http::assertNothingSent();
            $this->assertSame('error', $this->audit->rows[0]['outcome']);
            $this->assertSame(403, $this->audit->rows[0]['status_code']);
            $this->assertFalse($this->audit->rows[0]['input_payload']['client_verified']);
        }
    }

    public function test_a_properly_signed_call_over_the_official_transport_is_audited_as_verified(): void
    {
        config(['mcp.clients.orchestrator.secret' => 's3cret']);
        Http::fake(['api.github.test/*' => Http::response(['default_branch' => 'main'], 200)]);
        $tool = app(GithubRepositoryGetTool::class);
        $now = time();
        request()->attributes->set('mcp_context', $this->ctx());
        request()->headers->set('Authorization', 'Bearer abc.def.ghi');
        request()->headers->set('X-MCP-Client', 'orchestrator');
        request()->headers->set('X-MCP-Client-Timestamp', (string) $now);
        request()->headers->set('X-MCP-Client-Signature', $this->sign('orchestrator', $now, 'abc.def.ghi', 's3cret'));

        $tool->handle(new McpRequest(['repository' => 'acme/widgets']), $this->registry());

        $this->assertSame('success', $this->audit->rows[0]['outcome']);
        $this->assertTrue($this->audit->rows[0]['input_payload']['client_verified']);
        $this->assertStringNotContainsString('s3cret', json_encode($this->audit->rows));

        foreach (['Authorization', 'X-MCP-Client-Timestamp', 'X-MCP-Client-Signature'] as $h) {
            request()->headers->remove($h);
        }
    }

    // ------------------------------------------------------------------ audit

    public function test_calls_over_the_official_transport_leave_audit_events_for_success_denial_replay_and_preview(): void
    {
        Http::fake(['api.github.test/*' => fn (HttpRequest $r) => $r->method() === 'POST' ? Http::response(['id' => 5], 201) : Http::response(['default_branch' => 'main'], 200)]);
        $r = $this->registry();
        $comment = app(GithubIssueCommentTool::class);
        $repo = app(GithubRepositoryGetTool::class);
        request()->attributes->set('mcp_context', $this->ctx());
        request()->headers->set('X-MCP-Client', 'orchestrator');

        $repo->handle(new McpRequest(['repository' => 'acme/widgets']), $r);

        try {
            $repo->handle(new McpRequest(['repository' => 'nobody/nothing']), $r);
        } catch (AuthorizationException) {
        }

        $structured = static fn ($response) => $response->mergeStructuredContent([])['structuredContent']['result'];

        request()->headers->set('Idempotency-Key', 'audit-1');
        $preview = $structured($comment->handle(new McpRequest($this->comment()), $r));
        $comment->handle(new McpRequest($this->comment() + ['confirmation_token' => $preview['confirmation']['token']]), $r);

        $preview2 = $structured($comment->handle(new McpRequest($this->comment()), $r));
        $comment->handle(new McpRequest($this->comment() + ['confirmation_token' => $preview2['confirmation']['token']]), $r);

        $outcomes = array_map(fn ($row) => $row['tool_name'].':'.$row['outcome'].':'.$row['status_code'], $this->audit->rows);
        $this->assertSame([
            'github.repository.get:success:200',
            'github.repository.get:error:403',
            'github.issue.comment:preview:200',
            'github.issue.comment:success:200',
            'github.issue.comment:preview:200',
            'github.issue.comment:replayed:200',
        ], $outcomes);

        $row = $this->audit->rows[3];
        $this->assertSame(259, $row['sub_institute_id']);
        $this->assertSame(1, $row['user_id']);
        $this->assertSame('orchestrator', $row['input_payload']['client']);
        $this->assertSame('1.0.0', $row['input_payload']['version']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($this->audit->rows));
        $this->assertArrayNotHasKey('idempotency_key', $row['input_payload']['arguments']);
        $this->assertArrayNotHasKey('confirmation_token', $row['input_payload']['arguments']);
    }

    public function test_the_idempotency_key_header_is_honoured_over_the_official_transport(): void
    {
        $tool = new CountingWriteTool();
        $r = $this->registry([$tool]);
        request()->attributes->set('mcp_context', $this->ctx());
        request()->headers->set('Idempotency-Key', 'hdr-1');

        $tool->handle(new McpRequest(['n' => 1]), $r);
        $tool->handle(new McpRequest(['n' => 1]), $r);

        $this->assertSame(1, $tool->runs);
    }
}

// ---------------------------------------------------------------------- doubles

class CapturingAudit extends McpAuditService
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public function log(array $payload): void
    {
        $this->rows[] = $payload;
    }
}

class InMemoryConfirmations extends McpConfirmationService
{
    /** @var array<string, array<string, mixed>> */
    private array $store = [];

    public function create(string $toolName, array $arguments, McpRequestContext $context, array $preview): array
    {
        $token = (string) Str::uuid();
        $this->store[$token] = ['toolName' => $toolName, 'arguments' => $arguments, 'preview' => $preview, 'user' => $context->userId, 'institute' => $context->selectedInstituteId, 'used' => false];

        return ['token' => $token, 'expires_at' => now()->addMinutes(10)->toIso8601String()];
    }

    public function consume(string $token, string $toolName, McpRequestContext $context): array
    {
        $r = $this->store[$token] ?? null;
        if (! $r || $r['toolName'] !== $toolName || $r['user'] !== $context->userId || $r['institute'] !== $context->selectedInstituteId) {
            throw ValidationException::withMessages(['confirmation_token' => ['Confirmation token is invalid.']]);
        }
        if ($r['used']) {
            throw ValidationException::withMessages(['confirmation_token' => ['Confirmation token has already been used.']]);
        }
        $this->store[$token]['used'] = true;

        return ['token' => $token, 'arguments' => $r['arguments'], 'preview' => $r['preview']];
    }
}

class CountingWriteTool extends AbstractMcpTool
{
    public int $runs = 0;

    public function __construct(private readonly bool $failFirst = false)
    {
    }

    public function name(): string
    {
        return 'test.write';
    }

    public function description(): string
    {
        return 'A test-only one-shot write.';
    }

    protected function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']], 'additionalProperties' => false];
    }

    protected function isReadOnly(): bool
    {
        return false;
    }

    protected function allowedRoles(): array
    {
        return ['admin', 'staff'];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        $this->runs++;
        if ($this->failFirst && $this->runs === 1) {
            throw new RuntimeException('boom');
        }

        return ['ok' => true, 'n' => $arguments['n'] ?? null];
    }
}

class VersionedStub extends AbstractMcpTool
{
    public function __construct(private readonly string $v)
    {
    }

    public function name(): string
    {
        return 'test.versioned';
    }

    public function description(): string
    {
        return 'stub';
    }

    public function version(): string
    {
        return $this->v;
    }

    protected function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        return [];
    }
}
