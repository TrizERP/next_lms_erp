<?php

namespace Tests\Unit\Intelligence;

use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\Intelligence\Auth\ServiceTokenIssuer;
use App\Domain\Intelligence\Auth\ServiceTokenVerifier;
use App\Domain\Intelligence\Auth\TenantResolver;
use App\Domain\Intelligence\Gateway\CallContext;
use App\Domain\Intelligence\Gateway\EnvelopeRules;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Metering\GatewayUsageRecorder;
use App\Domain\Intelligence\Metering\QuotaGuard;
use App\Http\Middleware\Intelligence\IntelligenceAuth;
use App\Http\Middleware\Intelligence\IntelligenceMeter;
use App\Http\Middleware\Intelligence\IntelligenceQuota;
use App\Http\Middleware\McpAuth;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;

/**
 * The gateway's three middleware, run as the route runs them (Meter, then Auth, then Quota, then the
 * handler), over an in-memory SQLite database. McpRateLimit and McpContextHydrator are existing classes
 * and are not re-tested here.
 */
class GatewayMiddlewareTest extends TestCase
{
    use GatewayHarness;

    private const SECRET = 'unit-test-secret-not-used-anywhere-else';
    private const PRODUCTS = ['k12', 'g2g', 'eb'];

    /** @var array<int, array{0: string, 1: ?McpRequestContext, 2: array<string, mixed>}> */
    private array $audited = [];

    /** @var array<string, mixed>|null What the handler saw on the request. */
    private ?array $seen = null;

    private int $handlerCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootHarness();
        $this->usageTable();
        $this->audited = [];
        $this->seen = null;
        $this->handlerCalls = 0;
    }

    protected function tearDown(): void
    {
        CallContext::end();
        parent::tearDown();
    }

    // ---- plumbing ----------------------------------------------------------

    private function token(string $product = 'g2g', array $tenants = [41], int $ttl = 3600): string
    {
        return (new ServiceTokenIssuer(self::SECRET, 'scholar-intelligence', 86400, self::PRODUCTS))->issue($product, 9001, $tenants, $ttl);
    }

    /** @param array<string, mixed> $quota */
    private function stack(array $quota = []): array
    {
        $audit = new class($this->audited) extends AiAuditLogger {
            public function __construct(private array &$sink)
            {
            }

            public function record(string $eventType, ?McpRequestContext $context = null, array $options = []): ?int
            {
                $this->sink[] = [$eventType, $context, $options];

                return 1;
            }
        };

        $meter = new IntelligenceMeter(new GatewayUsageRecorder($this->capsule->getConnection()), $audit);
        $auth = new IntelligenceAuth(
            new ServiceTokenVerifier(self::SECRET, 'scholar-intelligence', 86400, 30, self::PRODUCTS),
            new McpAuth(),
            new TenantResolver(),
            new EnvelopeRules(),
            self::PRODUCTS,
        );
        $quotaConfig = $quota + ['default_per_minute' => 1000, 'per_minute' => [], 'per_day' => [], 'per_user_hour' => []];
        $quotaMiddleware = new IntelligenceQuota(new QuotaGuard($this->rateLimiter(), $quotaConfig));

        return [$meter, $auth, $quotaMiddleware];
    }

    private function request(?string $bearer, array|string $body, array $headers = [], string $route = 'intelligence.generate'): Request
    {
        $server = $headers + ['CONTENT_TYPE' => 'application/json'];
        if ($bearer !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        }

        $request = Request::create('/api/intelligence/v1/generate', 'POST', [], [], [], $server, is_array($body) ? json_encode($body) : $body);
        $request->setRouteResolver(fn () => (new Route('POST', 'generate', []))->name($route));

        return $request;
    }

    private function body(array $override = []): array
    {
        return $override + [
            'tenant_id' => '41', 'product' => 'g2g', 'module' => 'competency',
            'user_context' => ['user_id' => 'emp-5521', 'role' => 'staff'],
            'task_type' => 'generate_text', 'input' => ['mode' => 'completion'],
        ];
    }

    /** Sends the request through the stack; $handler is the controller. */
    private function send(Request $request, ?callable $handler = null, array $quota = []): JsonResponse
    {
        [$meter, $auth, $quotaMiddleware] = $this->stack($quota);

        $handler ??= function (Request $r): JsonResponse {
            $this->handlerCalls++;
            $this->seen = [
                'tenant' => $r->attributes->get('intelligence.tenant'),
                'mcp_auth' => $r->attributes->get('mcp_auth'),
                'context' => CallContext::current(),
            ];

            return GatewayResponder::success('ok', ['result' => ['text' => 'hello']], (string) $r->attributes->get('intelligence.trace_id'));
        };

        return $meter->handle($request, fn (Request $r) => $auth->handle($r, fn (Request $r2) => $quotaMiddleware->handle($r2, $handler)));
    }

    private function json(JsonResponse $response): array
    {
        return $response->getData(true);
    }

    private function usageRows(): array
    {
        return $this->capsule->getConnection()->table('ai_usage_events')->get()->map(fn ($r) => (array) $r)->all();
    }

    // ---- authentication ----------------------------------------------------

    public function test_a_valid_service_call_reaches_the_handler_scoped_to_one_tenant(): void
    {
        $response = $this->send($this->request($this->token('g2g', [41, 42]), $this->body(['tenant_id' => '42'])));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $this->handlerCalls);
        $this->assertSame(42, $this->seen['tenant']);
        // The existing McpRateLimit and McpContextHydrator now see an ordinary single-institute call.
        $this->assertSame('42', $this->seen['mcp_auth']['sub_institute_id']);
        $this->assertSame(0, $this->seen['mcp_auth']['is_admin']);
        $this->assertSame('generate', $this->seen['context']['endpoint']);
        $this->assertSame('g2g', $this->seen['context']['product']);
    }

    public function test_the_response_carries_the_trace_id_in_header_and_body(): void
    {
        $response = $this->send($this->request($this->token(), $this->body(), ['HTTP_X_TRACE_ID' => 'trace-from-client-1']));

        $this->assertSame('trace-from-client-1', $response->headers->get('X-Trace-Id'));
        $this->assertSame('trace-from-client-1', $this->json($response)['trace_id']);
    }

    public function test_a_body_trace_id_is_adopted_and_a_conflicting_header_is_refused(): void
    {
        $adopted = $this->send($this->request($this->token(), $this->body(['trace_id' => 'trace-from-body-1'])));
        $this->assertSame('trace-from-body-1', $adopted->headers->get('X-Trace-Id'));

        $conflict = $this->send($this->request($this->token(), $this->body(['trace_id' => 'trace-from-body-1']), ['HTTP_X_TRACE_ID' => 'a-different-trace']));
        $this->assertSame(400, $conflict->getStatusCode());
        $this->assertSame('invalid_request', $this->json($conflict)['code']);
    }

    public function test_no_token_or_a_bad_token_is_unauthenticated_and_says_nothing_more(): void
    {
        $missing = $this->send($this->request(null, $this->body()));
        $badSignature = $this->send($this->request(substr($this->token(), 0, -3) . 'abc', $this->body()));
        $expired = $this->send($this->request((new ServiceTokenIssuer(self::SECRET, 'scholar-intelligence', 86400, self::PRODUCTS))->issue('g2g', 9001, [41], 3600, null, time() - 7200), $this->body()));

        foreach ([$missing, $badSignature, $expired] as $response) {
            $this->assertSame(401, $response->getStatusCode());
            $this->assertSame('unauthenticated', $this->json($response)['code']);
            $this->assertNotEmpty($response->headers->get('X-Trace-Id'));
        }
        // The caller cannot tell which check failed.
        $this->assertSame($this->json($missing)['message'], $this->json($badSignature)['message']);
        $this->assertSame($this->json($badSignature)['message'], $this->json($expired)['message']);
        $this->assertSame(0, $this->handlerCalls);
    }

    public function test_an_unauthenticated_call_is_not_recorded_so_probes_cannot_fill_the_usage_table(): void
    {
        $this->send($this->request(null, $this->body()));
        $this->send($this->request('junk.token.here', $this->body()));

        $this->assertSame([], $this->usageRows());
        $this->assertSame([], $this->audited);
    }

    // ---- tenancy and product ----------------------------------------------

    public function test_a_tenant_outside_the_token_is_refused_before_the_handler(): void
    {
        $response = $this->send($this->request($this->token('g2g', [41]), $this->body(['tenant_id' => '99'])));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('tenant_mismatch', $this->json($response)['code']);
        $this->assertSame(0, $this->handlerCalls);
    }

    public function test_a_product_other_than_the_tokens_is_refused(): void
    {
        $response = $this->send($this->request($this->token('g2g'), $this->body(['product' => 'eb'])));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('product_mismatch', $this->json($response)['code']);
        $this->assertSame(0, $this->handlerCalls);
    }

    public function test_a_multi_tenant_token_must_name_its_tenant(): void
    {
        $body = $this->body();
        unset($body['tenant_id']);

        $response = $this->send($this->request($this->token('g2g', [41, 42]), $body));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertArrayHasKey('tenant_id', $this->json($response)['errors']);
    }

    // ---- envelope ----------------------------------------------------------

    public function test_an_invalid_envelope_lists_every_problem(): void
    {
        $response = $this->send($this->request($this->token(), ['tenant_id' => '41', 'product' => 'g2g']));

        $this->assertSame(422, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame('validation_failed', $body['code']);
        foreach (['module', 'task_type', 'user_context'] as $field) {
            $this->assertArrayHasKey($field, $body['errors']);
        }
        $this->assertSame(0, $this->handlerCalls);
    }

    public function test_a_body_that_is_not_json_is_refused(): void
    {
        $response = $this->send($this->request($this->token(), 'tenant_id=41', ['CONTENT_TYPE' => 'text/plain']));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('invalid_request', $this->json($response)['code']);
    }

    // ---- quota -------------------------------------------------------------

    public function test_a_refused_call_does_not_reach_the_handler_and_names_when_to_retry(): void
    {
        [$meter, $auth, $quotaMiddleware] = $this->stack(['per_minute' => ['generate' => 1]]);
        $handler = function (Request $r): JsonResponse {
            $this->handlerCalls++;

            return GatewayResponder::success('ok', [], (string) $r->attributes->get('intelligence.trace_id'));
        };
        $send = fn (): JsonResponse => $meter->handle(
            $this->request($this->token(), $this->body()),
            fn (Request $r) => $auth->handle($r, fn (Request $r2) => $quotaMiddleware->handle($r2, $handler))
        );

        $first = $send();
        $second = $send();

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(429, $second->getStatusCode());
        $this->assertSame('rate_limited', $this->json($second)['code']);
        $this->assertGreaterThanOrEqual(1, (int) $second->headers->get('Retry-After'));
        $this->assertSame(1, $this->handlerCalls);
    }

    public function test_the_student_hourly_limit_applies_per_student_not_per_product(): void
    {
        [$meter, $auth, $quotaMiddleware] = $this->stack(['per_user_hour' => ['generate' => ['student' => 1, 'staff' => 100]]]);
        $handler = fn (Request $r): JsonResponse => GatewayResponder::success('ok', [], (string) $r->attributes->get('intelligence.trace_id'));
        $as = fn (string $userId): JsonResponse => $meter->handle(
            $this->request($this->token(), $this->body(['user_context' => ['user_id' => $userId, 'role' => 'student']])),
            fn (Request $r) => $auth->handle($r, fn (Request $r2) => $quotaMiddleware->handle($r2, $handler))
        );

        $this->assertSame(200, $as('stu-1')->getStatusCode());
        $second = $as('stu-1');
        $this->assertSame(429, $second->getStatusCode());
        $this->assertSame('quota_exceeded', $this->json($second)['code']);
        // A different student of the same product is unaffected.
        $this->assertSame(200, $as('stu-2')->getStatusCode());
    }

    // ---- recording ---------------------------------------------------------

    public function test_every_authenticated_call_leaves_a_usage_row_and_an_audit_event_without_the_input(): void
    {
        $this->send($this->request($this->token(), $this->body(['input' => ['mode' => 'completion', 'messages' => [['role' => 'user', 'content' => 'a private question about Asha']]]])));

        $rows = $this->usageRows();
        $this->assertCount(1, $rows);
        $this->assertSame('intelligence_gateway', $rows[0]['source']);
        $this->assertSame('generate', $rows[0]['endpoint']);
        $this->assertSame('g2g', $rows[0]['product']);
        $this->assertSame('competency', $rows[0]['product_module']);
        $this->assertNull($rows[0]['ai_module'], 'ai_module means the AI capability and is not set by the gateway row');
        $this->assertSame('generate_text', $rows[0]['task_type']);
        $this->assertSame(41, (int) $rows[0]['sub_institute_id']);
        $this->assertSame(9001, (int) $rows[0]['user_id']);
        $this->assertSame('ok', $rows[0]['outcome']);
        $this->assertNotEmpty($rows[0]['trace_id']);
        // Tokens and cost belong to the model's own row, never this one.
        $this->assertNull($rows[0]['input_tokens']);
        $this->assertNull($rows[0]['estimated_cost_usd']);

        $this->assertCount(1, $this->audited);
        [$event, , $options] = $this->audited[0];
        $this->assertSame('intelligence.generate', $event);
        $this->assertSame('service', $options['actor_type']);
        $this->assertSame('g2g', $options['actor_label']);
        $this->assertSame($rows[0]['trace_id'], $options['request_id']);
        $this->assertStringNotContainsString('Asha', json_encode($options));
        $this->assertStringNotContainsString('private question', json_encode($options));
    }

    public function test_the_usage_row_and_the_model_row_share_the_trace_id(): void
    {
        $response = $this->send($this->request($this->token(), $this->body(), ['HTTP_X_TRACE_ID' => 'trace-shared-0001']), function (Request $r): JsonResponse {
            // What UsageTrackingModelClient does when a model is called inside the gateway call.
            $context = CallContext::current();
            $r->attributes->set('model_row_trace', $context['trace_id']);

            return GatewayResponder::success('ok', [], (string) $r->attributes->get('intelligence.trace_id'));
        });

        $this->assertSame('trace-shared-0001', $this->usageRows()[0]['trace_id']);
        $this->assertSame('trace-shared-0001', $response->headers->get('X-Trace-Id'));
    }

    public function test_an_unexpected_failure_is_a_safe_500_that_is_reported_and_recorded(): void
    {
        $response = $this->send($this->request($this->token(), $this->body()), function (): JsonResponse {
            throw new \RuntimeException('SQLSTATE[HY000]: secret connection string at /var/www/app');
        });

        $this->assertSame(500, $response->getStatusCode());
        $body = $this->json($response);
        $this->assertSame('internal_error', $body['code']);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($body));
        $this->assertStringNotContainsString('/var/www', json_encode($body));
        $this->assertCount(1, $this->reported);

        $rows = $this->usageRows();
        $this->assertSame('error', $rows[0]['outcome']);
        $this->assertSame('internal_error', $rows[0]['error']);
    }

    public function test_the_call_context_never_outlives_the_request(): void
    {
        $this->send($this->request($this->token(), $this->body()));
        $this->assertNull(CallContext::current());

        $this->send($this->request($this->token(), $this->body()), function (): JsonResponse {
            throw new \RuntimeException('boom');
        });
        $this->assertNull(CallContext::current());
    }

    public function test_a_response_from_an_existing_layer_is_brought_up_to_the_contract(): void
    {
        // McpRateLimit answers in the old envelope: no trace_id, no code.
        $response = $this->send($this->request($this->token(), $this->body()), fn (): JsonResponse => new JsonResponse([
            'success' => false, 'message' => 'Too many requests.', 'data' => null, 'errors' => null,
        ], 429));

        $body = $this->json($response);
        $this->assertSame('rate_limited', $body['code']);
        $this->assertNotEmpty($body['trace_id']);
        $this->assertSame($body['trace_id'], $response->headers->get('X-Trace-Id'));
    }

    public function test_a_get_takes_the_tenant_from_the_token_and_an_optional_header(): void
    {
        $get = function (string $token, array $headers = []): JsonResponse {
            $request = Request::create('/api/intelligence/v1/models', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] + $headers);
            $request->setRouteResolver(fn () => (new Route('GET', 'models', []))->name('intelligence.models'));

            return $this->send($request);
        };

        $single = $get($this->token('g2g', [41]));
        $this->assertSame(200, $single->getStatusCode());
        $this->assertSame(41, $this->seen['tenant']);

        $multi = $get($this->token('g2g', [41, 42]), ['HTTP_X_TENANT_ID' => '42']);
        $this->assertSame(42, $this->seen['tenant']);

        $ambiguous = $get($this->token('g2g', [41, 42]));
        $this->assertSame(400, $ambiguous->getStatusCode());

        $outside = $get($this->token('g2g', [41, 42]), ['HTTP_X_TENANT_ID' => '99']);
        $this->assertSame(403, $outside->getStatusCode());
        $this->assertSame('tenant_mismatch', $this->json($outside)['code']);
    }

    public function test_only_the_job_cancel_and_approval_posts_skip_the_envelope(): void
    {
        foreach (['intelligence.jobs_cancel' => 'job_cancel', 'intelligence.jobs_approval' => 'job_approval'] as $route => $task) {
            $this->seen = null;
            $response = $this->send($this->request($this->token('g2g', [41]), ['approval_id' => '1', 'decision' => 'approve'], [], $route));

            $this->assertSame(200, $response->getStatusCode(), $route);
            $this->assertSame(41, $this->seen['tenant']);
            $this->assertSame($task, $this->seen['context']['task_type']);
            $this->assertSame('g2g', $this->seen['context']['product']);
            $this->assertSame(substr($route, strlen('intelligence.')), $this->seen['context']['endpoint']);
        }

        // Every other POST still needs the envelope, whatever its body looks like.
        foreach (['intelligence.generate', 'intelligence.workflows', 'intelligence.signals', 'intelligence.recommend'] as $route) {
            $calls = $this->handlerCalls;
            $response = $this->send($this->request($this->token('g2g', [41]), ['approval_id' => '1', 'decision' => 'approve'], [], $route));

            $this->assertSame(422, $response->getStatusCode(), $route);
            $this->assertSame($calls, $this->handlerCalls, $route);
        }
    }

    public function test_the_token_scoped_posts_still_resolve_the_tenant_from_the_token(): void
    {
        $post = fn (string $token, array $headers = []): JsonResponse => $this->send($this->request($token, [], $headers, 'intelligence.jobs_cancel'));

        $this->assertSame(200, $post($this->token('g2g', [41]))->getStatusCode());
        $this->assertSame(400, $post($this->token('g2g', [41, 42]))->getStatusCode());
        $this->assertSame(200, $post($this->token('g2g', [41, 42]), ['HTTP_X_TENANT_ID' => '42'])->getStatusCode());
        $this->assertSame(42, $this->seen['tenant']);
        $outside = $post($this->token('g2g', [41, 42]), ['HTTP_X_TENANT_ID' => '99']);
        $this->assertSame(403, $outside->getStatusCode());
        $this->assertSame('tenant_mismatch', $this->json($outside)['code']);
        $this->assertSame(401, $post(substr($this->token('g2g', [41]), 0, -3) . 'abc')->getStatusCode());
    }

    public function test_the_job_a_handler_attaches_is_on_the_usage_row(): void
    {
        $this->send($this->request($this->token(), $this->body()), function (Request $r): JsonResponse {
            CallContext::attachJob('job_0123456789abcdef01234567');

            return GatewayResponder::success('ok', [], (string) $r->attributes->get('intelligence.trace_id'));
        });

        $this->assertSame('job_0123456789abcdef01234567', $this->usageRows()[0]['job_id']);
    }

    // ---- versioning and deprecation headers --------------------------------

    private function setVersioning(array $versioning): void
    {
        \Illuminate\Container\Container::getInstance()->make('config')->set('intelligence.versioning', $versioning);
    }

    public function test_every_response_says_which_api_version_answered_even_a_refusal(): void
    {
        $this->setVersioning(['version' => 'v1']);

        $ok = $this->send($this->request($this->token(), $this->body()));
        $unauthenticated = $this->send($this->request(null, $this->body()));
        [$meter, $auth, $quotaMiddleware] = $this->stack(['per_minute' => ['generate' => 1]]);
        $call = fn (): JsonResponse => $meter->handle($this->request($this->token(), $this->body()), fn (Request $r) => $auth->handle($r, fn (Request $r2) => $quotaMiddleware->handle($r2, fn (Request $r3) => GatewayResponder::success('ok', [], (string) $r3->attributes->get('intelligence.trace_id')))));
        $call();
        $limited = $call();

        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame(401, $unauthenticated->getStatusCode());
        $this->assertSame(429, $limited->getStatusCode());
        foreach ([$ok, $unauthenticated, $limited] as $response) {
            $this->assertSame('v1', $response->headers->get('X-Intelligence-Api-Version'));
            $this->assertNull($response->headers->get('Deprecation'));
            $this->assertNull($response->headers->get('Sunset'));
        }
    }

    public function test_a_deprecated_endpoint_announces_it_on_success_and_on_refusal_and_other_endpoints_do_not(): void
    {
        $this->setVersioning(['version' => 'v1', 'deprecations' => ['generate' => ['deprecated_at' => '2020-01-01', 'sunset' => '2099-01-01', 'successor' => 'https://api.example.test/v2']]]);

        $ok = $this->send($this->request($this->token(), $this->body()));
        $unauthenticated = $this->send($this->request(null, $this->body()));
        $other = $this->send($this->request($this->token(), $this->body(), [], 'intelligence.models'));

        foreach ([$ok, $unauthenticated] as $response) {
            $this->assertNotNull($response->headers->get('Deprecation'));
            $this->assertSame('Thu, 01 Jan 2099 00:00:00 GMT', $response->headers->get('Sunset'));
            $this->assertSame('<https://api.example.test/v2>; rel="successor-version"', $response->headers->get('Link'));
        }
        $this->assertNull($other->headers->get('Deprecation'), 'models is not deprecated');
        $this->assertSame('v1', $other->headers->get('X-Intelligence-Api-Version'));
    }

    public function test_deprecating_an_endpoint_changes_no_answer_only_headers(): void
    {
        $this->setVersioning([]);
        $before = $this->send($this->request($this->token(), $this->body(), ['HTTP_X_TRACE_ID' => 'trace-same-0001']));
        $this->setVersioning(['deprecations' => ['*' => ['deprecated_at' => '2020-01-01', 'sunset' => '2020-02-01']]]);
        $after = $this->send($this->request($this->token(), $this->body(), ['HTTP_X_TRACE_ID' => 'trace-same-0001']));

        $this->assertSame(200, $after->getStatusCode(), 'a sunset date in the past still serves the call: removal is a release, not a clock');
        $this->assertSame($this->json($before), $this->json($after));
    }
}
