<?php

namespace App\Services\VideoGeneration;

use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use RuntimeException;

/**
 * Which Gemini key video planning uses, kept apart from the rest of the application.
 *
 * LOCAL DEVELOPMENT KEY. A developer machine cannot read the keys saved in AI Providers: they are encrypted with the APP_KEY of the server that saved
 * them, and that key must never be copied to a laptop. Instead the developer puts a separate, development-only Gemini key in their own .env
 * (VIDEO_LOCAL_GEMINI_ENABLED=true, VIDEO_LOCAL_GEMINI_API_KEY=...). It is honoured only when ALL of these hold:
 *   - the application environment is exactly "local" (never production, staging or testing), by both app()->environment() and config('app.env')
 *   - video_generation.local_gemini.enabled is true
 *   - the key is not empty
 * It then replaces the database key for video planning calls only (PlanCompleter); no other AI feature reads it.
 *
 * The key is never logged, returned or put in a message. Anything that must refer to it uses mask().
 *
 * UNDECRYPTABLE STORED KEY. When a stored key still starts with "enc:" after resolution its decryption failed (another environment's APP_KEY) and
 * what is left is ciphertext. It must never be sent to Google as if it were a key: assertUsable() stops the video path with a clear message instead.
 */
final class VideoGeminiKey
{
    /** ResolvedAiConfiguration::$source of the local key; GeminiClient does not rotate away from a configuration with this source. */
    public const SOURCE = 'local_development_key';

    /** The local development key when every condition holds, else null. */
    public static function local(): ?string
    {
        if (!app()->environment('local') || (string) config('app.env') !== 'local') {
            return null;
        }
        if (!(bool) config('video_generation.local_gemini.enabled', false)) {
            return null;
        }
        $key = trim((string) config('video_generation.local_gemini.key'), " \t\n\r\0\x0B'\"");

        return $key === '' ? null : $key;
    }

    /** The one-leg configuration video planning uses with the local key (the model is the central configuration's), or null when not honoured. */
    public static function localConfiguration(): ?ResolvedAiConfiguration
    {
        $key = self::local();
        if ($key === null) {
            return null;
        }
        $model = trim((string) config('ai.provider.gemini.model', ''));
        $model = preg_replace('#^models/#', '', $model) ?? $model;

        return new ResolvedAiConfiguration('gemini', $model === '' ? null : $model, $key, self::SOURCE, null, 'local', null, null, null, PlanCompleter::MODULE);
    }

    /** Is the key still ciphertext (decryption failed)? */
    public static function isCiphertext(?string $key): bool
    {
        return $key !== null && str_starts_with(ltrim($key), 'enc:');
    }

    /**
     * Stops a plan that would send ciphertext to Google.
     *
     * @param iterable<ResolvedAiConfiguration> $configurations
     */
    public static function assertUsable(iterable $configurations): void
    {
        foreach ($configurations as $configuration) {
            if ($configuration->provider === 'gemini' && self::isCiphertext($configuration->apiKey)) {
                throw new RuntimeException("The stored Gemini key could not be decrypted with this environment's APP_KEY. Use a local development key (VIDEO_LOCAL_GEMINI_ENABLED) or run the planning on the server where the key was saved.");
            }
        }
    }

    /** A safe description of a key: its length and, for a key long enough, its first four and last two characters. Never the key. */
    public static function mask(?string $key): string
    {
        $key = trim((string) $key);
        $n = mb_strlen($key);
        if ($n === 0) {
            return 'not set';
        }
        if ($n < 16) {
            return $n . ' characters';
        }

        return mb_substr($key, 0, 4) . '...' . mb_substr($key, -2) . ' (' . $n . ' characters)';
    }
}
