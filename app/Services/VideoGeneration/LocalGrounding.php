<?php

namespace App\Services\VideoGeneration;

/**
 * Gives a scene that has no textbook sentence behind it the textbook sentence that its narration most closely restates, without a model
 * call. A sentence is attached only when most of ITS words appear in the narration, and it is copied verbatim from the textbook, so the
 * validator's "quote is really in the textbook" check still holds. Anything weaker is left for the model to repair, and the fact check
 * still judges the claims either way: a quote proves where a scene came from, not that everything in it is true.
 */
final class LocalGrounding
{
    private const MIN_SENTENCE_WORDS = 6;
    private const MIN_CONTAINMENT = 0.55;

    /**
     * @param list<array<string,mixed>> $scenes
     * @param list<string> $sceneIds scenes the validator reported as ungrounded
     * @param array<string,mixed> $brief ChapterBrief::build()
     * @return array{0:list<array<string,mixed>>,1:list<string>} the scenes and the ids that were grounded
     */
    public static function attach(array $scenes, array $sceneIds, array $brief): array
    {
        $sentences = array_values(array_filter(
            array_map('trim', preg_split('/(?<=[.!?])\s+/u', (string) $brief['textbook']) ?: []),
            fn ($s) => count(self::words($s)) >= self::MIN_SENTENCE_WORDS
        ));
        $wanted = array_flip($sceneIds);
        $grounded = [];

        foreach ($scenes as $i => $scene) {
            if (!isset($wanted[$scene['id']])) {
                continue;
            }
            $narration = array_flip(self::words((string) ($scene['narration'] ?? '')));
            $best = null;
            $bestScore = 0.0;
            foreach ($sentences as $sentence) {
                $words = self::words($sentence);
                $hit = count(array_filter($words, fn ($w) => isset($narration[$w])));
                $score = $hit / max(1, count($words));
                if ($score > $bestScore) {
                    $best = $sentence;
                    $bestScore = $score;
                }
            }
            if ($best !== null && $bestScore >= self::MIN_CONTAINMENT) {
                $scenes[$i]['source_refs'] = array_merge((array) ($scene['source_refs'] ?? []), [['quote' => mb_substr($best, 0, 300)]]);
                $grounded[] = (string) $scene['id'];
            }
        }

        return [$scenes, $grounded];
    }

    /** @return list<string> distinct lowercase words of four letters or more */
    private static function words(string $text): array
    {
        preg_match_all('/[a-z0-9]{4,}/', mb_strtolower($text), $m);

        return array_values(array_unique($m[0]));
    }
}
