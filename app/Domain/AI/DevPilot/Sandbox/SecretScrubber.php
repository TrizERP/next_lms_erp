<?php

namespace App\Domain\AI\DevPilot\Sandbox;

/**
 * Keeps secrets out of everything an agent can see or store: command output, audit lines, approval details.
 * It also tells the file writer when content looks like a credential, so an agent cannot write one into the repo.
 */
final class SecretScrubber
{
    private const PATTERNS = [
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|$)/s',
        '/\bAKIA[0-9A-Z]{16}\b/',
        '/\bgh[pousr]_[A-Za-z0-9]{20,}\b/',
        '/\bgithub_pat_[A-Za-z0-9_]{20,}\b/',
        '/\bsk-[A-Za-z0-9_-]{20,}\b/',
        '/\bAIza[0-9A-Za-z_-]{30,}\b/',
        '/\bxox[abprs]-[A-Za-z0-9-]{10,}\b/',
        '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/',
        '/(?i)\b(api[_-]?key|secret|token|passw(or)?d|authorization|bearer|private[_-]?key)\b\s*[:=]\s*[\'"]?[^\s\'",;]{6,}/',
    ];

    /** True when the text contains something shaped like a credential, or a live secret from this process's environment. */
    public static function contains(string $text): bool
    {
        foreach (self::PATTERNS as $p) {
            if (preg_match($p, $text) === 1) {
                return true;
            }
        }

        foreach (self::liveSecrets() as $secret) {
            if (str_contains($text, $secret)) {
                return true;
            }
        }

        return false;
    }

    public static function scrub(string $text): string
    {
        foreach (self::liveSecrets() as $secret) {
            $text = str_replace($secret, '[redacted]', $text);
        }
        foreach (self::PATTERNS as $p) {
            $text = (string) preg_replace($p, '[redacted]', $text);
        }

        return $text;
    }

    /** @param array<mixed> $data @return array<mixed> */
    public static function scrubArray(array $data): array
    {
        array_walk_recursive($data, static function (&$v) {
            if (is_string($v)) {
                $v = self::scrub($v);
            }
        });

        return $data;
    }

    /** Values of this process's own secret-looking environment variables (DB passwords, API keys...). @return array<int, string> */
    private static function liveSecrets(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $out = [];
        foreach (array_merge($_ENV, $_SERVER, getenv() ?: []) as $name => $value) {
            if (is_string($name) && is_string($value) && strlen($value) >= 8 && strlen($value) <= 400
                && preg_match('/(KEY|SECRET|TOKEN|PASSWORD|PASSWD|CREDENTIAL|PRIVATE|DB_USERNAME|DB_HOST)/i', $name)) {
                $out[$value] = $value;
            }
        }

        return $cache = array_values($out);
    }
}
