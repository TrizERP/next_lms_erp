<?php

namespace App\Http\Middleware\Intelligence;

use App\Domain\Intelligence\Auth\InvalidServiceToken;
use App\Domain\Intelligence\Auth\Principal;
use App\Domain\Intelligence\Auth\ServiceTokenVerifier;
use App\Domain\Intelligence\Auth\TenantResolver;
use App\Domain\Intelligence\Gateway\CallContext;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\EnvelopeRules;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Gateway\TraceId;
use App\Http\Middleware\McpAuth;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The gateway's front door: who is calling, for which tenant, with what envelope.
 *
 *  1. Authenticates the bearer token: a product service token (its own secret and claims) or the existing
 *     user token (verified by McpAuth itself, not re-implemented here).
 *  2. Parses and validates the envelope (POST) or takes the tenant from `X-Tenant-Id` (GET).
 *  3. Resolves the tenant against what the TOKEN allows. The body only ever chooses among those.
 *  4. Narrows `mcp_auth` to that single tenant, so McpRateLimit, McpContextHydrator and every engine
 *     behind them see an ordinary single-institute call and need no change.
 *
 * Runs inside IntelligenceMeter, which owns the trace id and records the call.
 */
final class IntelligenceAuth
{
    /**
     * POST routes that act on a job the caller already holds an id for. They carry no request envelope (the job id
     * says what, the token says who and which tenant), so they are admitted like a read. The value is the task type
     * the call is metered under. Listing a route here is the ONLY way a POST skips the envelope.
     */
    private const TOKEN_SCOPED = [
        'intelligence.jobs_cancel' => 'job_cancel',
        'intelligence.jobs_approval' => 'job_approval',
    ];

    /**
     * @param  array<int, string>  $products  Accepted product names.
     */
    public function __construct(
        private readonly ServiceTokenVerifier $serviceTokens,
        private readonly McpAuth $userTokens,
        private readonly TenantResolver $tenants,
        private readonly EnvelopeRules $rules,
        private readonly array $products,
    ) {
    }

    public function handle(Request $request, Closure $next)
    {
        $traceId = (string) $request->attributes->get('intelligence.trace_id', TraceId::generate());

        try {
            $principal = $this->authenticate($request);

            $tokenScoped = self::TOKEN_SCOPED[(string) $request->route()?->getName()] ?? null;

            if ($request->isMethod('GET') || $request->isMethod('HEAD') || $tokenScoped !== null) {
                $this->admitRead($request, $principal, $tokenScoped);
            } else {
                $this->admitEnvelope($request, $principal, $traceId);
            }
        } catch (GatewayException $exception) {
            return GatewayResponder::failure($exception, (string) $request->attributes->get('intelligence.trace_id', $traceId));
        }

        return $next($request);
    }

    /**
     * @throws GatewayException
     */
    private function authenticate(Request $request): Principal
    {
        $jwt = $request->bearerToken();
        if ($jwt === null || $jwt === '') {
            throw GatewayException::unauthenticated();
        }

        if (ServiceTokenVerifier::claimedType($jwt) === ServiceTokenVerifier::TYPE) {
            try {
                return $this->serviceTokens->verify($jwt);
            } catch (InvalidServiceToken) {
                // The caller is told nothing about WHICH check failed.
                throw GatewayException::unauthenticated();
            }
        }

        $denied = $this->userTokens->handle($request, static fn () => null);
        if ($denied instanceof JsonResponse) {
            throw GatewayException::unauthenticated();
        }

        $auth = (array) $request->attributes->get('mcp_auth', []);
        $tenants = array_values(array_filter(
            array_map('intval', array_map('trim', explode(',', (string) ($auth['sub_institute_id'] ?? '')))),
            static fn (int $id): bool => $id > 0
        ));

        return new Principal(
            kind: Principal::USER,
            userId: (int) ($auth['user_id'] ?? 0),
            product: null,
            allowedTenants: $tenants,
            superAdmin: (int) ($auth['is_admin'] ?? 0) === 2,
            auth: $auth,
        );
    }

    /**
     * @throws GatewayException
     */
    private function admitEnvelope(Request $request, Principal $principal, string $traceId): void
    {
        $body = $request->json()->all();
        if ($body === [] && trim((string) $request->getContent()) !== '' && ! $request->isJson()) {
            throw GatewayException::invalidRequest('The body must be JSON (Content-Type: application/json).');
        }

        $traceId = TraceId::reconcile($request->header('X-Trace-Id'), $body['trace_id'] ?? null);
        $request->attributes->set('intelligence.trace_id', $traceId);

        $envelope = $this->rules->parse($body, $traceId, $this->products);

        $this->checkProduct($principal, $envelope->product);
        $tenant = $this->tenants->resolve($principal, $envelope->tenantId);

        $this->bind($request, $principal, $tenant, $envelope->product, $envelope->module, $envelope->taskType, $envelope);
    }

    /**
     * A GET has no envelope: the token supplies the product and the tenant, optionally narrowed by `X-Tenant-Id`.
     *
     * @throws GatewayException
     */
    private function admitRead(Request $request, Principal $principal, ?string $fixedTaskType = null): void
    {
        $requested = $request->header('X-Tenant-Id');
        $tenant = $this->tenants->resolve($principal, $requested === null || $requested === '' ? null : (string) $requested);

        $product = $principal->product ?? 'k12';
        $taskType = $fixedTaskType ?? (string) $request->query('task_type', 'read');

        // A read has no calling module; the usage row says so rather than guessing one.
        $this->bind($request, $principal, $tenant, $product, 'gateway', preg_match('/^[a-z0-9_]{2,64}$/D', $taskType) === 1 ? $taskType : 'read', null);
    }

    /**
     * A service token speaks for one product. A user token is a K-12 user, so it can only speak for K-12:
     * G2G and EB users are not in this application.
     *
     * @throws GatewayException
     */
    private function checkProduct(Principal $principal, string $product): void
    {
        $expected = $principal->product ?? 'k12';

        if ($product !== $expected) {
            throw GatewayException::productMismatch();
        }
    }

    private function bind(Request $request, Principal $principal, int $tenant, string $product, string $module, string $taskType, ?Envelope $envelope): void
    {
        // Narrow, never widen: from here on the call is a single-institute call.
        $auth = $principal->auth;
        $auth['sub_institute_id'] = (string) $tenant;
        $request->attributes->set('mcp_auth', $auth);

        $endpoint = $this->endpointName($request);
        $effectiveProduct = $principal->product ?? $product;

        $call = [
            'endpoint' => $endpoint,
            'trace_id' => (string) $request->attributes->get('intelligence.trace_id'),
            'product' => $effectiveProduct,
            'module' => $module,
            'task_type' => $taskType,
            'job_id' => null,
        ];

        $request->attributes->set('intelligence.principal', $principal);
        $request->attributes->set('intelligence.envelope', $envelope);
        $request->attributes->set('intelligence.tenant', $tenant);
        $request->attributes->set('intelligence.call', $call + ['tenant_id' => $tenant, 'user_id' => $principal->userId]);

        CallContext::begin($call);
    }

    private function endpointName(Request $request): string
    {
        $name = (string) $request->route()?->getName();

        return str_starts_with($name, 'intelligence.') ? substr($name, strlen('intelligence.')) : 'unknown';
    }
}
