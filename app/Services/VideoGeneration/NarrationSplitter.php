<?php

namespace App\Services\VideoGeneration;

/**
 * Makes questions in a script short enough for a student to follow and for the voice to rise on: a long question that joins two questions with
 * "or" / "and" ("Have you ever wondered how X works or how Y forms?") becomes two shorter ones ("... how X works? Or how Y forms?"). The words and
 * the meaning are kept; only the sentence boundary moves. Nothing else in the narration is touched.
 *
 * This runs when a plan is written, so the teacher sees (and approves) the split narration. It never edits narration that has already been approved
 * by itself: see VideoProject reopen / "narration_revision".
 */
final class NarrationSplitter
{
    /** A question longer than this many words is looked at. */
    public const MAX_QUESTION_WORDS = 16;

    /** @return array{text:string,changes:list<array{from:string,to:string}>} */
    public static function questions(string $narration): array
    {
        $changes = [];
        $out = [];
        foreach (Narration::sentences($narration) as $sentence) {
            $split = self::splitOne($sentence);
            if ($split !== null) {
                $changes[] = ['from' => $sentence, 'to' => $split];
                $out[] = $split;
            } else {
                $out[] = $sentence;
            }
        }

        return ['text' => implode(' ', $out), 'changes' => $changes];
    }

    /** The split form of one sentence, or null when it should stay as it is. */
    public static function splitOne(string $sentence): ?string
    {
        $sentence = trim($sentence);
        if (!str_ends_with($sentence, '?') || Narration::wordCount($sentence) <= self::MAX_QUESTION_WORDS) {
            return null;
        }
        // "<first question>[,] or|and <second question that starts with a question word>?"
        if (!preg_match('/^(.{20,}?)\s*,?\s+(or|and)\s+((?:how|what|why|when|where|who|whom|which|whether|if|can|could|do|does|is|are)\b.+)\?$/iu', $sentence, $m)) {
            return null;
        }
        $first = rtrim($m[1], " ,");
        $second = $m[3];
        if (Narration::wordCount($first) < 5 || Narration::wordCount($second) < 3) {
            return null;
        }
        $joiner = ucfirst(strtolower($m[2]));

        return $first . '? ' . $joiner . ' ' . $second . '?';
    }

    /** Questions that are still long after splitting, for the validator. @return list<string> */
    public static function longQuestions(string $narration): array
    {
        return array_values(array_filter(Narration::sentences($narration), fn ($s) => str_ends_with($s, '?') && Narration::wordCount($s) > self::MAX_QUESTION_WORDS + 4));
    }
}
