<?php

namespace App\Domain\Intelligence\Gateway;

use RuntimeException;

/**
 * A refusal the gateway itself raises, carrying the stable `code` the contract promises
 * (docs/intelligence-api/openapi.yaml, ErrorCode) and the HTTP status that goes with it.
 *
 * The message is written for the caller and is safe to show. Nothing internal goes in it.
 */
final class GatewayException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $errors  Field-level detail for validation failures.
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message,
        public readonly ?array $errors = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function invalidRequest(string $message): self
    {
        return new self('invalid_request', 400, $message);
    }

    public static function unauthenticated(string $message = 'A valid bearer token is required.'): self
    {
        return new self('unauthenticated', 401, $message);
    }

    public static function forbidden(string $message = 'You are not permitted to do this.'): self
    {
        return new self('forbidden', 403, $message);
    }

    public static function tenantMismatch(): self
    {
        return new self('tenant_mismatch', 403, 'The tenant in the request is outside the scope of the token.');
    }

    public static function productMismatch(): self
    {
        return new self('product_mismatch', 403, 'The product in the request does not match the token.');
    }

    /** The thing asked for does not exist for this caller. Also what a job in another tenant or product looks like. */
    public static function notFound(string $message = 'No such resource.'): self
    {
        return new self('not_found', 404, $message);
    }

    /** The request is well formed but not possible in the current state (a finished job, a reused idempotency key). */
    public static function conflict(string $message): self
    {
        return new self('conflict', 409, $message);
    }

    /** @param  array<string, mixed>  $errors */
    public static function validationFailed(array $errors, string $message = 'The request was not valid.'): self
    {
        return new self('validation_failed', 422, $message, $errors);
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self('rate_limited', 429, 'Too many requests. Try again shortly.', null, ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    public static function quotaExceeded(int $retryAfter, string $message = 'The usage quota for this tenant has been reached. Try again later.'): self
    {
        return new self('quota_exceeded', 429, $message, null, ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    public static function internal(): self
    {
        return new self('internal_error', 500, 'The request could not be completed.');
    }

    public static function engineUnavailable(string $message = 'The service behind this call could not answer. Try again shortly.'): self
    {
        return new self('engine_unavailable', 502, $message);
    }

    public static function providerUnavailable(string $message = 'The AI provider could not answer.', int $status = 502, array $headers = []): self
    {
        return new self('provider_unavailable', $status, $message, null, $headers);
    }

    /** No provider is configured for the module: an administrator action, not a transient failure. */
    public static function notConfigured(string $message): self
    {
        return new self('engine_unavailable', 503, $message);
    }

    /** The usage-limit counters could not be read, and the deployment is set to refuse rather than serve an unmetered call. */
    public static function limitsUnavailable(): self
    {
        return new self('engine_unavailable', 503, 'Usage limits could not be checked right now. Try again shortly.', null, ['Retry-After' => '5']);
    }
}
