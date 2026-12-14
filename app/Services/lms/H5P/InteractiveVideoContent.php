<?php

namespace App\Services\lms\H5P;

/**
 * How the typed-answer interaction kinds of an interactive video are stored, using the existing
 * h5p_video_interactions columns only (no schema change). Pure PHP, unit testable.
 *
 *   text_input   question = info text; options = {"title":".."} (optional)
 *   fill_blanks  question = sentence with ___ ; correct_answer = JSON [["alt","alt"],["alt"]]
 *   drag_words   question = sentence with ___ ; options = {"1":"word",...} (answers + extra words, shuffled);
 *                correct_answer = JSON ["word", ...] per blank
 *   match_pairs  question = instruction; options = {"left":{"1":".."},"right":{"1":".."}} (right side shuffled);
 *                correct_answer = JSON ["rightKey", ...] per left item
 *
 * correct_answer is a varchar(255), so the answer must fit; problems() says so instead of letting
 * the database silently cut the JSON.
 */
class InteractiveVideoContent
{
    public const BLANK = '___';
    public const KINDS = ['fill_blanks', 'drag_words', 'match_pairs'];
    public const MAX_ANSWER_CHARS = 255;
    public const MAX_PAIRS = 8;

    public static function blankCount(string $question): int
    {
        return substr_count($question, self::BLANK);
    }

    /** @return array<int,mixed>|null a JSON list, or null when the value is not one */
    public static function decodeList(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return array_is_list($raw) ? $raw : null;
        }
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) && array_is_list($decoded) ? $decoded : null;
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * What to store for the kinds that need more than the plain question/options/correct columns.
     * Call only after problems() found nothing.
     *
     * @param  array<string,mixed>  $posted  one interaction as the form posts it
     * @return array{options: ?array, correct_answer: ?string}
     */
    public static function stored(array $posted): array
    {
        $type = $posted['interaction_type'] ?? null;

        if ($type === 'text_input') {
            $options = $posted['options'] ?? [];
            $title = is_array($options) ? trim((string) ($options[0] ?? '')) : '';

            return [
                'options' => $title !== '' ? ['title' => mb_substr($title, 0, 120)] : null,
                'correct_answer' => isset($posted['correct_answer']) && $posted['correct_answer'] !== '' ? (string) $posted['correct_answer'] : null,
            ];
        }

        if ($type === 'fill_blanks') {
            $answers = array_map(
                static fn ($alternatives) => array_values(array_filter(array_map(
                    static fn ($a) => trim((string) $a),
                    (array) $alternatives
                ), static fn ($a) => $a !== '')),
                self::decodeList($posted['correct_answer'] ?? null) ?? []
            );

            return ['options' => null, 'correct_answer' => self::json($answers)];
        }

        if ($type === 'drag_words') {
            $words = array_map(static fn ($w) => trim((string) $w), self::decodeList($posted['correct_answer'] ?? null) ?? []);
            $bank = array_values(array_filter(array_map(
                static fn ($w) => trim((string) $w),
                is_array($posted['options'] ?? null) ? $posted['options'] : []
            ), static fn ($w) => $w !== ''));
            // The stored order must not reveal which words are the answers.
            shuffle($bank);

            return ['options' => self::keyed($bank), 'correct_answer' => self::json($words)];
        }

        // match_pairs
        $pairs = self::pairs($posted['correct_answer'] ?? null);
        $count = count($pairs);
        $order = range(0, $count - 1);
        for ($attempt = 0; $attempt < 12 && $count > 1; $attempt++) {
            shuffle($order);
            if ($order !== range(0, $count - 1)) {
                break;
            }
        }
        $left = [];
        $right = [];
        $mapping = array_fill(0, $count, '');
        foreach ($pairs as $i => $pair) {
            $left[(string) ($i + 1)] = $pair[0];
        }
        foreach ($order as $position => $original) {
            $right[(string) ($position + 1)] = $pairs[$original][1];
            $mapping[$original] = (string) ($position + 1);
        }

        return ['options' => ['left' => $left, 'right' => $right], 'correct_answer' => self::json($mapping)];
    }

    /** @return array<int,array{0:string,1:string}> */
    public static function pairs(mixed $raw): array
    {
        $out = [];
        foreach (self::decodeList($raw) ?? [] as $pair) {
            if (is_array($pair) && count($pair) >= 2) {
                $out[] = [trim((string) $pair[0]), trim((string) $pair[1])];
            }
        }

        return $out;
    }

    /** @return array<string,string> */
    private static function keyed(array $list): array
    {
        $out = [];
        foreach (array_values($list) as $i => $item) {
            $out[(string) ($i + 1)] = $item;
        }

        return $out;
    }

    /**
     * What is wrong with a posted fill_blanks / drag_words / match_pairs interaction, or null if usable.
     *
     * @param  array<string,mixed>  $posted
     */
    public static function problem(array $posted): ?string
    {
        $type = $posted['interaction_type'] ?? null;
        $question = (string) ($posted['question'] ?? '');

        if ($type === 'fill_blanks' || $type === 'drag_words') {
            $blanks = self::blankCount($question);
            if ($blanks < 1) {
                return 'the sentence needs at least one blank.';
            }
            $list = self::decodeList($posted['correct_answer'] ?? null);
            if ($list === null || count($list) !== $blanks) {
                return 'give one answer for every blank.';
            }
            foreach ($list as $answer) {
                $values = is_array($answer) ? $answer : [$answer];
                $values = array_filter(array_map(static fn ($a) => trim((string) $a), $values), static fn ($a) => $a !== '');
                if ($values === []) {
                    return 'every blank needs an answer.';
                }
            }
            if (mb_strlen(self::json($list)) > self::MAX_ANSWER_CHARS) {
                return 'the answers are too long. Use fewer or shorter blanks.';
            }
            if ($type === 'drag_words') {
                $bank = array_map(static fn ($w) => mb_strtolower(trim((string) $w)), is_array($posted['options'] ?? null) ? $posted['options'] : []);
                foreach ($list as $word) {
                    $needle = mb_strtolower(trim((string) $word));
                    $at = array_search($needle, $bank, true);
                    if ($at === false) {
                        return 'the word bank must contain every answer.';
                    }
                    unset($bank[$at]);
                }
            }

            return null;
        }

        if ($type === 'match_pairs') {
            $pairs = self::pairs($posted['correct_answer'] ?? null);
            if (count($pairs) < 2 || count($pairs) > self::MAX_PAIRS) {
                return 'add between 2 and '.self::MAX_PAIRS.' pairs.';
            }
            foreach ($pairs as $pair) {
                if ($pair[0] === '' || $pair[1] === '') {
                    return 'fill in both sides of every pair.';
                }
            }
        }

        return null;
    }
}
