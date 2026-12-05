<?php

namespace App\Services\ImageLibrary\Review;

/**
 * The objective part of checking Hindi and Gujarati search terms: is each term actually written in the right script?
 *
 * A reviewer (a person or an AI) decides whether a term is the right TEXTBOOK term; this decides the things that need no judgement. A Hindi
 * term must be Devanagari and a Gujarati term Gujarati script, with no Latin letters mixed in (the English term is already searched
 * separately), and each is a short phrase, not a sentence. A term failing this is dropped whatever any reviewer said, so a mistake
 * such as English or the wrong script slipping into a Gujarati list cannot reach the database.
 */
final class BriefTermCheck
{
    public const HINDI = 'Devanagari';
    public const GUJARATI = 'Gujarati';

    public const MAX_TERMS = 6;
    private const MAX_WORDS = 6;
    private const MAX_LENGTH = 60;

    /**
     * @param array<int,mixed> $terms
     * @param string $script  HINDI or GUJARATI
     *
     * @return array<int,string> the terms that pass, trimmed, without duplicates, at most MAX_TERMS
     */
    public static function clean(array $terms, string $script): array
    {
        $out = [];
        foreach ($terms as $term) {
            $term = is_scalar($term) ? trim((string) preg_replace('/\s+/u', ' ', (string) $term)) : '';
            if (self::valid($term, $script) && !in_array($term, $out, true)) {
                $out[] = $term;
            }
            if (count($out) >= self::MAX_TERMS) {
                break;
            }
        }

        return $out;
    }

    public static function valid(string $term, string $script): bool
    {
        if ($term === '' || mb_strlen($term) > self::MAX_LENGTH || count(preg_split('/\s+/u', $term) ?: []) > self::MAX_WORDS) {
            return false;
        }
        // At least one letter of the right script, and no Latin letters at all.
        return preg_match('/\p{' . $script . '}/u', $term) === 1 && preg_match('/\p{Latin}/u', $term) !== 1;
    }

    /** True when the list changed (a term removed or reordered), so a caller can report what a check dropped. */
    public static function changed(array $before, array $after): bool
    {
        return array_values($before) !== array_values($after);
    }
}
