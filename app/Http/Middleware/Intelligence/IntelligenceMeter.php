<?php

namespace App\Http\Middleware\Intelligence;

use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\Intelligence\Auth\Principal;
use App\Domain\Intelligence\Gateway\ApiVersioning;
use App\Domain\Intelligence\Gateway\CallContext;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Gateway\TraceId;
use App\Domain\Intelligence\Metering\GatewayUsageRecorder;
use App\Services\Mcp\McpRequestContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The outermost gateway layer. It owns three things so no other layer has to:
 *
 *  - the trace id: settled before anything else, stamped on every response (including refusals), and
 *    written on the usage and audit rows;
 *  - the response contract: layers that are not ours (McpRateLimit, McpContextHydrator) answer in the old
 *    envelope, so their responses are brought up to `trace_id` + `code` before they leave;
 *  - the record: one `ai_usage_events` row and one `ai_audit_logs` row per AUTHENTICATED call. A call that
 *    never authenticated has no tenant to attribute a row to and is not recorded, so an unauthenticated
 *    probe cannot fill the usage table.
 *
 * Nothing thrown inside is allowed to escape as a raw 500: it is reported and answered with a safe message.
 */
final class IntelligenceMeter
{
    public function __construct(
        private readonly GatewayUsageRecorder $usage,
        private readonly AiAuditLogger $audit,
    ) {
    }

    public function handle(Request $request, Closure $next)
    {
        $startedAt = microtime(true);

        try {
            $traceId = TraceId::reconcile($request->header('X-Trace-Id'), null);
        } catch (GatewayException $exception) {
            return $this->versioned(GatewayResponder::failure($exception, TraceId::generate()), $request);
        }
        $request->attributes->set('intelligence.trace_id', $traceId);

        try {
            $response = $next($request);
        } catch (GatewayException $exception) {
            $response = GatewayResponder::failure($exception, $this->traceOf($request, $traceId));
        } catch (Throwable $exception) {
            // Logged in full server-side; the caller gets nothing internal.
            report($exception);
            $response = GatewayResponder::failure(GatewayException::internal(), $this->traceOf($request, $traceId));
        } finally {
            $this->takeJobId($request);
            CallContext::end();
        }

        // A body trace_id may have replaced the generated one inside IntelligenceAuth.
        $traceId = $this->traceOf($request, $traceId);
        $response = $this->versioned(GatewayResponder::normalize($response, $traceId), $request);

        $this->record($request, $response, $traceId, (int) round((microtime(true) - $startedAt) * 1000));

        return $response;
    }

    /** The API version, plus the deprecation headers of the endpoint called (the route name is the endpoint's identity). */
    private function versioned(Response $response, Request $request): Response
    {
        $endpoint = (string) preg_replace('/^intelligence\./', '', (string) $request->route()?->getName());

        foreach (ApiVersioning::headers($endpoint, (array) config('intelligence.versioning', [])) as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    /**
     * A job created during the call is attached to CallContext by the code that created it, and CallContext is gone
     * by the time the usage row is written, so its job id is carried over onto the call record first.
     */
    private function takeJobId(Request $request): void
    {
        $call = $request->attributes->get('intelligence.call');
        $jobId = CallContext::current()['job_id'] ?? null;

        if (is_array($call) && is_string($jobId) && $jobId !== '') {
            $call['job_id'] = $jobId;
            $request->attributes->set('intelligence.call', $call);
        }
    }

    private function traceOf(Request $request, string $fallback): string
    {
        return (string) $request->attributes->get('intelligence.trace_id', $fallback);
    }

    private function record(Request $request, Response $response, string $traceId, int $latencyMs): void
    {
        $call = $request->attributes->get('intelligence.call');
        if (! is_array($call)) {
            return;
        }

        $status = $response->getStatusCode();
        $code = $this->errorCode($response);
        $outcome = $status < 400 ? 'ok' : 'error';

        $this->usage->record([
            'product' => $call['product'],
            'module' => $call['module'],
            'endpoint' => $call['endpoint'],
            'trace_id' => $traceId,
            'task_type' => $call['task_type'],
            'job_id' => $call['job_id'] ?? null,
            'tenant_id' => $call['tenant_id'],
            'user_id' => $call['user_id'],
            'latency_ms' => $latencyMs,
            'outcome' => $outcome,
            'error' => $code,
        ]);

        $principal = $request->attributes->get('intelligence.principal');
        $context = $request->attributes->get('mcp_context');

        // Never the input, the prompt or any personal data: the identity, the route and the outcome.
        $this->audit->record('intelligence.' . $call['endpoint'], $context instanceof McpRequestContext ? $context : null, [
            'outcome' => $status < 400 ? 'success' : (in_array($status, [401, 403, 429], true) ? 'rejected' : 'failed'),
            'message' => $code,
            'duration_ms' => $latencyMs,
            'request_id' => $traceId,
            'actor_type' => $principal instanceof Principal && $principal->isService() ? 'service' : 'user',
            'actor_id' => $call['user_id'],
            'actor_label' => $call['product'],
            'sub_institute_id' => $call['tenant_id'],
            'payload' => [
                'endpoint' => $call['endpoint'],
                'product' => $call['product'],
                'module' => $call['module'],
                'task_type' => $call['task_type'],
                'status' => $status,
                'trace_id' => $traceId,
            ],
        ]);
    }

    private function errorCode(Response $response): ?string
    {
        if (! $response instanceof JsonResponse || $response->getStatusCode() < 400) {
            return null;
        }

        $body = $response->getData(true);

        return is_array($body) && isset($body['code']) && is_string($body['code']) ? $body['code'] : null;
    }
}
