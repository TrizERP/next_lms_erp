<?php

namespace App\Domain\Intelligence\Gateway;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one place a gateway response is shaped.
 *
 * It keeps the envelope the existing /api/ai controllers already return
 * (`success`, `message`, `data`, `errors`) and adds `trace_id` always and `code` on errors, so a client
 * that reads the old shape reads the new one unchanged. Builds JsonResponse directly rather than going
 * through the `response()` helper, so it works the same in a middleware and in a unit test.
 */
final class GatewayResponder
{
    public static function success(string $message, mixed $data, string $traceId, int $status = 200): JsonResponse
    {
        return self::stamp(new JsonResponse([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'errors' => null,
            'trace_id' => $traceId,
        ], $status), $traceId);
    }

    public static function failure(GatewayException $exception, string $traceId): JsonResponse
    {
        $response = new JsonResponse([
            'success' => false,
            'message' => $exception->getMessage(),
            'code' => $exception->errorCode,
            'data' => null,
            'errors' => $exception->errors,
            'trace_id' => $traceId,
        ], $exception->status);

        foreach ($exception->headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return self::stamp($response, $traceId);
    }

    /**
     * Brings a response from a layer that is not ours (McpRateLimit, McpContextHydrator) up to the contract:
     * `trace_id` always, and a stable `code` on errors. A body that is not our JSON shape is left alone.
     */
    public static function normalize(Response $response, string $traceId): Response
    {
        if (! $response instanceof JsonResponse) {
            $response->headers->set('X-Trace-Id', $traceId);

            return $response;
        }

        $body = $response->getData(true);
        if (is_array($body) && array_key_exists('success', $body)) {
            $body['trace_id'] ??= $traceId;
            if ($body['success'] === false) {
                $body['code'] ??= self::codeForStatus($response->getStatusCode());
            }
            $response->setData($body);
        }

        return self::stamp($response, $traceId);
    }

    public static function codeForStatus(int $status): string
    {
        return match (true) {
            $status === 400 => 'invalid_request',
            $status === 401 => 'unauthenticated',
            $status === 403 => 'forbidden',
            $status === 404 => 'not_found',
            $status === 409 => 'conflict',
            $status === 422 => 'validation_failed',
            $status === 429 => 'rate_limited',
            $status === 502, $status === 503 => 'engine_unavailable',
            default => 'internal_error',
        };
    }

    public static function stamp(JsonResponse $response, string $traceId): JsonResponse
    {
        $response->headers->set('X-Trace-Id', $traceId);

        return $response;
    }
}
