<?php

namespace App\Domain\AI\Support;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A failed HTTP answer from an OpenAI-compatible provider (DeepSeek, OpenRouter, ...), with the two facts the provider governor needs and
 * the old message text could not carry: the status and the Retry-After the provider sent.
 *
 * The MESSAGE is exactly what these clients always threw ("The AI provider returned 402: ..."), and it is still a RuntimeException, so
 * the fallback chain's `returned (\d{3})` rule and every caller that reads the message behave as before.
 */
class ProviderHttpException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message, $status);
    }

    public static function fromResponse(Response $response): self
    {
        return new self(
            sprintf('The AI provider returned %d: %s', $response->status(), mb_substr($response->body(), 0, 300)),
            $response->status(),
            self::retryAfterOf($response->header('Retry-After'))
        );
    }

    /** Retry-After is delta-seconds or an HTTP date; anything else is no hint at all. */
    public static function retryAfterOf(?string $header): ?int
    {
        $header = trim((string) $header);

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $at = strtotime($header);

        return $at === false ? null : max(0, $at - time());
    }
}
