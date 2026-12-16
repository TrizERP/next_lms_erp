<?php

namespace App\Services\Documents\Textbook;

/**
 * Name normalising and matching shared by chapter matching, topic/concept matching and storage.
 *
 * Matching to rows that already exist is deliberately stricter than the curriculum's chapter matching: a topic or a
 * concept is only treated as "the same" when its normalised name is equal or at least 90 per cent alike. The curriculum
 * rule that accepts a contained name (e.g. "Force" inside "Force and laws of motion") would merge different ideas.
 */
final class TextbookNames
{
    public static function norm(string $s): string
    {
        $s = mb_strtolower(str_replace(['’', '‘', '´'], "'", $s));

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $s) ?? $s;
    }

    /** Similarity 0..1 between two names (normalised inside). */
    public static function similarity(string $a, string $b): float
    {
        $a = self::norm($a);
        $b = self::norm($b);
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b) {
            return 1.0;
        }
        // similar_text is quadratic-ish; a large length gap can never reach the 0.9 bar, so skip it.
        $la = mb_strlen($a);
        $lb = mb_strlen($b);
        if (min($la, $lb) / max($la, $lb) < 0.6) {
            return min($la, $lb) / max($la, $lb) * 0.5;
        }
        similar_text($a, $b, $pct);

        return round($pct / 100, 4);
    }

    public static function same(string $a, string $b): bool
    {
        return self::similarity($a, $b) >= 0.9;
    }

    /** Significant lower-case tokens (length >= 3), for outcome matching. @return list<string> */
    public static function tokens(string $s): array
    {
        $s = mb_strtolower($s);
        preg_match_all('/[\p{L}\p{N}]{3,}/u', $s, $m);

        return array_values(array_unique($m[0] ?? []));
    }
}
