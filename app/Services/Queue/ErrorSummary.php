<?php

namespace App\Services\Queue;

/**
 * A short error text that is safe to store and to show: whitespace collapsed, anything that looks like a key or a token masked, and cut
 * to a fixed length. The one place this is done (the provider governor and the generation run tracker both use it), so a secret that
 * slips into an exception message by accident does not reach a log, a cache entry or a table.
 */
final class ErrorSummary
{
    public static function clean(?string $text, int $max = 160): string
    {
        $text = preg_replace('/\s+/', ' ', (string) $text) ?? '';
        $text = preg_replace('/(sk-[A-Za-z0-9_\-]{8,}|AIza[0-9A-Za-z_\-]{10,}|Bearer\s+\S+|api[_-]?key[=:]\s*\S+)/i', '***', $text) ?? '';

        return mb_substr(trim($text), 0, $max);
    }
}
