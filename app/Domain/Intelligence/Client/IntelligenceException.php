<?php

namespace App\Domain\Intelligence\Client;

use RuntimeException;

/**
 * The one exception the client throws.
 *
 * The message is the gateway's own safe sentence, or a fixed one for failures that happened on this side. It never
 * holds a response body, a URL or a token, so it can be shown to a user and written to a log.
 */
final class IntelligenceException extends RuntimeException
{
    /** Codes the gateway never sends; the client raises them itself. */
    public const NETWORK_ERROR = 'network_error';

    public const TIMEOUT = 'timeout';

    public const INVALID_RESPONSE = 'invalid_response';

    public const NOT_CONFIGURED = 'not_configured';

    /**
     * @param  array<string, mixed>|null  $fieldErrors
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 0,
        public readonly ?string $traceId = null,
        public readonly ?array $fieldErrors = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message);
    }

    /** Whether repeating the same request later can succeed. */
    public function retryable(): bool
    {
        return in_array($this->errorCode, [
            'rate_limited',
            'engine_unavailable',
            'provider_unavailable',
            self::NETWORK_ERROR,
            self::TIMEOUT,
        ], true);
    }
}
