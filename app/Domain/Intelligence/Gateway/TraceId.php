<?php

namespace App\Domain\Intelligence\Gateway;

/**
 * The correlation id of one gateway call.
 *
 * It arrives in the `X-Trace-Id` header, in the body's `trace_id`, in both (they must agree), or in neither
 * (the gateway makes one). It is then echoed in the response and written on the usage and audit rows, so
 * one call can be followed from the product through the gateway to the engine.
 */
final class TraceId
{
    private const PATTERN = '/^[A-Za-z0-9._-]{8,64}$/D';

    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    public static function generate(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
    }

    /**
     * Settle on one id from what the caller sent.
     *
     * @throws GatewayException when a value is malformed, or the header and body disagree
     */
    public static function reconcile(?string $header, mixed $body): string
    {
        $header = $header === null || $header === '' ? null : $header;
        $bodyValue = is_string($body) && $body !== '' ? $body : null;

        if ($body !== null && ! is_string($body)) {
            throw GatewayException::validationFailed(['trace_id' => ['trace_id must be a string.']]);
        }

        foreach (['X-Trace-Id header' => $header, 'trace_id' => $bodyValue] as $label => $value) {
            if ($value !== null && ! self::isValid($value)) {
                throw GatewayException::invalidRequest("The {$label} is not a valid trace id (8 to 64 letters, digits, dot, dash or underscore).");
            }
        }

        if ($header !== null && $bodyValue !== null && $header !== $bodyValue) {
            throw GatewayException::invalidRequest('The X-Trace-Id header and the body trace_id must match.');
        }

        return $header ?? $bodyValue ?? self::generate();
    }
}
