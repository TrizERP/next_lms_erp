<?php

namespace App\Services\lms\H5P;

/**
 * Server-side rules for interactive video answers: what is graded, whether an answer is right,
 * what a learner may see, and when an attempt is complete.
 *
 * Pure functions on plain arrays so they can be unit tested without a database. The controller
 * persists results through the existing PAL xAPI pipeline (pal_telemetry_events etc.); nothing
 * here needs a schema change.
 */
class InteractiveVideoAssessment
{
    public const CHOICE_TYPES = ['multiple_choice', 'true_false'];

    /** Typed answers: the learner's answer is a JSON list (typed texts, or the option keys they placed). */
    public const TYPED_TYPES = ['fill_blanks', 'drag_words', 'match_pairs'];

    public const GRADED_TYPES = ['multiple_choice', 'true_false', 'fill_blanks', 'drag_words', 'match_pairs'];

    /** A question is scored only if it is a gradable kind that actually has a stored correct answer. */
    public static function isScored(array $interaction): bool
    {
        return in_array($interaction['interaction_type'] ?? null, self::GRADED_TYPES, true)
            && trim((string) ($interaction['correct_answer'] ?? '')) !== '';
    }

    /** Same answer regardless of case and extra whitespace. */
    public static function normalize(mixed $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', (string) $value) ?? '';

        return mb_strtolower(trim($collapsed));
    }

    /**
     * Grade a typed answer. Returns per blank / pair results, or null when the stored answer is unusable.
     *
     * @return array{correct:bool,details:bool[]}|null
     */
    public static function gradeTyped(array $interaction, mixed $answer): ?array
    {
        $type = $interaction['interaction_type'] ?? null;
        $expected = InteractiveVideoContent::decodeList($interaction['correct_answer'] ?? null);
        if ($expected === null || $expected === [] || ! in_array($type, self::TYPED_TYPES, true)) {
            return null;
        }
        $given = InteractiveVideoContent::decodeList($answer) ?? [];
        $options = self::optionsOf($interaction);
        $details = [];

        foreach (array_values($expected) as $i => $want) {
            $got = $given[$i] ?? '';
            if ($type === 'fill_blanks') {
                $typed = self::normalize($got);
                $accepted = array_map([self::class, 'normalize'], is_array($want) ? $want : [$want]);
                $details[] = $typed !== '' && in_array($typed, $accepted, true);
            } elseif ($type === 'drag_words') {
                $label = $options[(string) $got] ?? null;
                $details[] = $label !== null && self::normalize($label) === self::normalize($want);
            } else {
                $right = is_array($options['right'] ?? null) ? $options['right'] : [];
                $picked = (string) $got;
                $details[] = $picked !== '' && (
                    $picked === (string) $want
                    // Two pairs may share the same right-hand text; either is then right.
                    || (isset($right[$picked], $right[(string) $want]) && self::normalize($right[$picked]) === self::normalize($right[(string) $want]))
                );
            }
        }

        return ['correct' => $details !== [] && ! in_array(false, $details, true), 'details' => $details];
    }

    private static function optionsOf(array $interaction): array
    {
        $options = $interaction['options'] ?? null;
        $decoded = is_string($options) ? json_decode($options, true) : (is_array($options) ? $options : null);

        return is_array($decoded) ? $decoded : [];
    }

    /** How many answers a typed question expects (blanks, or terms to match). */
    public static function expectedCount(array $interaction): int
    {
        if (($interaction['interaction_type'] ?? null) === 'match_pairs') {
            $left = self::optionsOf($interaction)['left'] ?? [];

            return is_array($left) ? count($left) : 0;
        }

        return InteractiveVideoContent::blankCount((string) ($interaction['question'] ?? ''));
    }

    /** Whether the answer is a complete, well formed answer to this question (any kind). */
    public static function isValidAnswer(array $interaction, mixed $answer): bool
    {
        $type = $interaction['interaction_type'] ?? null;
        if (! in_array($type, self::TYPED_TYPES, true)) {
            return self::isValidChoice($interaction, $answer);
        }
        if (! is_string($answer) || strlen($answer) > 2000) {
            return false;
        }
        $given = InteractiveVideoContent::decodeList($answer);
        if ($given === null || count($given) !== self::expectedCount($interaction) || $given === []) {
            return false;
        }
        $options = self::optionsOf($interaction);
        $valid = $type === 'drag_words' ? array_keys($options) : ($type === 'match_pairs' && is_array($options['right'] ?? null) ? array_keys($options['right']) : null);
        $seen = [];
        foreach ($given as $entry) {
            if (! is_string($entry) && ! is_int($entry)) {
                return false;
            }
            $entry = (string) $entry;
            if (trim($entry) === '' || mb_strlen($entry) > 120) {
                return false;
            }
            if ($valid !== null) {
                if (! in_array($entry, array_map('strval', $valid), true) || isset($seen[$entry])) {
                    return false;
                }
                $seen[$entry] = true;
            }
        }

        return true;
    }

    /** true / false, or null when the interaction is not scored (info card, or no stored answer). */
    public static function grade(array $interaction, mixed $answer): ?bool
    {
        if (! self::isScored($interaction)) {
            return null;
        }
        if (in_array($interaction['interaction_type'], self::TYPED_TYPES, true)) {
            return self::gradeTyped($interaction, $answer)['correct'] ?? null;
        }

        return trim((string) $answer) === trim((string) $interaction['correct_answer']);
    }

    /** An answer must be one of the question's option keys, otherwise it is not an answer at all. */
    public static function isValidChoice(array $interaction, mixed $answer): bool
    {
        if (! is_scalar($answer) || trim((string) $answer) === '') {
            return false;
        }
        $options = $interaction['options'] ?? null;
        $decoded = is_string($options) ? json_decode($options, true) : (is_array($options) ? $options : null);
        if (! is_array($decoded) || $decoded === []) {
            // True/false rows created before options were stored always have keys 1 and 2.
            return ($interaction['interaction_type'] ?? null) === 'true_false'
                && in_array(trim((string) $answer), ['1', '2'], true);
        }

        return in_array(trim((string) $answer), array_map('strval', array_keys($decoded)), true);
    }

    /**
     * The same interaction as a learner may see it: the correct answer is removed until the learner
     * has submitted their own.
     */
    public static function forLearner(array $interaction): array
    {
        unset($interaction['correct_answer']);

        return $interaction;
    }

    /**
     * Progress of one attempt.
     *
     * @param  array<int,array>  $interactions  every interaction of the video (with id and correct_answer)
     * @param  array<int,bool>   $answers       interaction id => was the recorded answer correct
     * @return array{total:int,scored:int,answered:int,correct:int,percent:?int,complete:bool,missing:int[]}
     */
    public static function summarise(array $interactions, array $answers): array
    {
        $scored = 0;
        $answered = 0;
        $correct = 0;
        $missing = [];
        foreach ($interactions as $interaction) {
            if (! self::isScored($interaction)) {
                continue;
            }
            $scored++;
            $id = (int) $interaction['id'];
            if (array_key_exists($id, $answers)) {
                $answered++;
                if ($answers[$id] === true) {
                    $correct++;
                }
            } else {
                $missing[] = $id;
            }
        }

        return [
            'total' => count($interactions),
            'scored' => $scored,
            'answered' => $answered,
            'correct' => $correct,
            'percent' => $scored > 0 ? (int) round($correct / $scored * 100) : null,
            'complete' => $missing === [],
            'missing' => $missing,
        ];
    }

    /** Attempt ids are client generated, so they are only ever used as a grouping key and must be a plain token. */
    public static function isValidRegistration(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^[A-Za-z0-9-]{8,64}$/', $value);
    }

    /** Whether an xAPI statement is about an interactive video and carries a claimed result. */
    public static function isClientResultForInteractiveVideo(array $statement): bool
    {
        $object = (string) ($statement['object']['id'] ?? '');
        $key = (string) ($statement['context']['extensions']['h5p_node_key'] ?? '');
        $about = (bool) preg_match('/(^|[:\/])(h5p_)?interactive_video:\d+$/', $object)
            || (bool) preg_match('/^(h5p_)?interactive_video:\d+$/', $key);
        if (! $about) {
            return false;
        }
        $result = $statement['result'] ?? null;

        return is_array($result) && (
            array_key_exists('success', $result) || array_key_exists('score', $result) || array_key_exists('completion', $result)
        );
    }
}
