<?php

namespace App\Services\VideoGeneration;

/** Spoken-text helpers shared by the plan, the validator, the voice and the subtitles, so all of them see the same sentences. */
final class Narration
{
    /** Spoken text only: model replies sometimes carry markdown marks the voice would read out. */
    public static function clean(string $text): string
    {
        $text = preg_replace('/[*_#`>]+/', '', $text);

        return trim((string) preg_replace('/\s+/', ' ', (string) $text));
    }

    /** @return list<string> */
    public static function sentences(string $narration): array
    {
        $parts = preg_split('/(?<=[.!?])\s+/u', trim($narration), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn ($s) => $s !== ''));
    }

    public static function wordCount(string $text): int
    {
        return preg_match_all('/[\p{L}\p{N}\'-]+/u', $text);
    }

    /** Estimated speaking time in seconds (about 140 words a minute) plus the pauses between sentences. */
    public static function seconds(string $narration, float $pause = 0.45): float
    {
        $n = count(self::sentences($narration));

        return self::wordCount($narration) / 2.3 + max(0, $n - 1) * $pause;
    }
}
