<?php

namespace App\Domain\Intelligence\Gateway;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns an exception thrown INSIDE a gateway call into the gateway's own response.
 *
 * Why this exists: Laravel's router converts an exception into a response at the innermost step of the pipeline, before any middleware sees it.
 * IntelligenceMeter's `catch (GatewayException)` therefore never runs for an exception thrown by a controller, and without this a `422 validation_failed`
 * or `403 forbidden` raised by an endpoint would leave the application as a generic 500 with no `code` and no `trace_id`. (The middleware's own
 * refusals are unaffected: IntelligenceAuth and IntelligenceQuota return their responses instead of throwing.)
 *
 *  - GatewayException: its own status, code and safe message.
 *  - Any other error: the fixed `internal_error` answer. The exception is still reported by the application's handler (full detail, server side),
 *    and nothing about it reaches the caller.
 *  - HTTP exceptions (a 404 for an unknown route, a 405) keep the framework's own answer.
 *
 * Applies only to requests under the gateway's route prefix. Register it with the application's exception handling, see AiServiceProvider / bootstrap/app.php.
 */
final class GatewayExceptionRenderer
{
    public static function render(Throwable $exception, Request $request, string $routePrefix): ?JsonResponse
    {
        $prefix = trim($routePrefix, '/');
        if ($prefix === '' || ! $request->is($prefix, $prefix . '/*')) {
            return null;
        }

        if ($exception instanceof HttpExceptionInterface) {
            return null;
        }

        $traceId = (string) $request->attributes->get('intelligence.trace_id', '');
        if ($traceId === '') {
            $traceId = TraceId::generate();
        }

        return GatewayResponder::failure(
            $exception instanceof GatewayException ? $exception : GatewayException::internal(),
            $traceId
        );
    }
}
