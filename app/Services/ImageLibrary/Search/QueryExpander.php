<?php

namespace App\Services\ImageLibrary\Search;

/**
 * Turns a typed query into what the library should look for, in more than the words typed. Pure: no database, so it can be tested.
 *
 * WHY. The library finds pictures by words. That misses a teacher who types "प्रकाश संश्लेषण" for a picture described in English,
 * or "photosynthesis" for one whose keywords are Gujarati, or "light reaction" for a picture titled "Stomata". The curriculum
 * briefs (docs/image-library/briefs) already say, for every Std 10 topic, what it is called in English, Hindi and Gujarati and
 * what a good picture of it looks like. So when a query matches a topic's name or terms in ANY language, the query is widened
 * with that topic's other names, and pictures linked to the topic are boosted.
 *
 * WORDS ARE LETTERS PLUS MARKS. Devanagari and Gujarati vowel signs and the virama are "marks", not letters. A tokenizer that
 * splits on anything which is not a letter or a number cuts "प्रकाश" into meaningless fragments, so a Hindi query never matched.
 *
 * RESTRAINT. Widening a query adds noise, so it is limited: only a brief whose terms cover most of the query counts (a query that
 * merely shares one common word with a topic does not), at most two topics, and a handful of added words.
 */
final class QueryExpander
{
    /** Words too common to show a picture is about anything. */
    private const STOP = ['a', 'an', 'the', 'of', 'in', 'on', 'at', 'to', 'for', 'and', 'or', 'with', 'by', 'is', 'are', 'as', 'its', 'from', 'into', 'how', 'what', 'का', 'की', 'के', 'में', 'और', 'से', 'है', 'ना', 'નો', 'ની', 'નું', 'અને'];

    /** Share of a query's words a topic's name or term must contain before the topic counts as "what was asked for". */
    private const COVER = 0.75;

    private const MAX_TOPICS = 2;
    private const MAX_BOOLEAN = 12;
    private const MAX_LIKE = 8;

    /**
     * @param array<int,array{topic_id:int,topic_name?:string,concept_names?:string|null,visual_terms?:array<int,string>,hi_terms?:array<int,string>,gu_terms?:array<int,string>}> $briefs
     *
     * @return array{boolean:array<int,string>,like:array<int,string>,topic_ids:array<int,int>,matched:array<int,string>}
     *         boolean: Latin-script words for full-text search; like: phrases and non-Latin words for substring search;
     *         topic_ids: topics the query matched; matched: their names, for explaining a result
     */
    public static function expand(string $query, array $briefs = []): array
    {
        $words = self::words($query);
        if ($words === []) {
            return ['boolean' => [], 'like' => [], 'topic_ids' => [], 'matched' => []];
        }

        $boolean = [];
        $like = [];
        $typedLatin = false;

        foreach ($words as $w) {
            if (self::isLatin($w)) {
                $boolean[$w] = true;
                $typedLatin = true;
            } else {
                $like[$w] = true;
            }
        }
        // The whole phrase too: an exact phrase in a picture's text is a stronger match than its words scattered about.
        if (count($words) > 1) {
            $like[mb_strtolower(trim(implode(' ', $words)))] = true;
        }

        $matched = [];
        $topicIds = [];
        foreach (self::best($words, $briefs) as $brief) {
            $topicIds[] = (int) $brief['topic_id'];
            $matched[] = (string) ($brief['topic_name'] ?? '');

            // The topic's English name. As FULL-TEXT words only when the query had no English of its own (a Hindi or Gujarati query,
            // which must reach pictures described only in English); otherwise as an exact phrase, a boost and nothing more.
            $name = trim((string) ($brief['topic_name'] ?? ''));
            if ($name !== '') {
                $like[mb_strtolower($name)] = true;
                if (!$typedLatin) {
                    foreach (self::words($name) as $w) {
                        if (self::isLatin($w)) {
                            $boolean[$w] = true;
                        }
                    }
                }
            }
            // Its Hindi and Gujarati names, as exact phrases (substring search; full-text tokenising of those scripts is unreliable).
            // The brief's `visual_terms` are NOT used: they are descriptors ("diagram", "labelled") that match hundreds of unrelated pictures.
            foreach (array_merge(array_slice((array) ($brief['hi_terms'] ?? []), 0, 2), array_slice((array) ($brief['gu_terms'] ?? []), 0, 2)) as $term) {
                $term = mb_strtolower(trim((string) $term));
                if ($term !== '') {
                    $like[$term] = true;
                }
            }
        }

        return [
            'boolean' => array_slice(array_keys($boolean), 0, self::MAX_BOOLEAN),
            'like' => array_slice(array_values(array_filter(array_keys($like), fn ($l) => $l !== '')), 0, self::MAX_LIKE),
            'topic_ids' => array_values(array_unique($topicIds)),
            'matched' => array_values(array_filter($matched)),
        ];
    }

    /**
     * The words of a text, lower-cased: letters, marks and digits, at least two characters, common words dropped.
     * Marks are kept (see the class note), so Hindi and Gujarati words stay whole.
     *
     * @return array<int,string>
     */
    public static function words(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($text)) ?: [] as $w) {
            if (mb_strlen($w) >= 2 && !in_array($w, self::STOP, true)) {
                $out[$w] = true;
            }
        }

        return array_keys($out);
    }

    /** True for a word written in the Latin script (what full-text search handles); false for Devanagari, Gujarati and the rest. */
    public static function isLatin(string $word): bool
    {
        return preg_match('/^[\p{Latin}\p{N}]+$/u', $word) === 1;
    }

    /**
     * The briefs whose names or terms cover most of the query, best first, at most MAX_TOPICS.
     *
     * @param array<int,string> $words
     * @param array<int,array<string,mixed>> $briefs
     *
     * @return array<int,array<string,mixed>>
     */
    private static function best(array $words, array $briefs): array
    {
        $scored = [];
        foreach ($briefs as $brief) {
            $terms = array_merge(
                [(string) ($brief['topic_name'] ?? '')],
                array_map('trim', explode('|', (string) ($brief['concept_names'] ?? ''))),
                array_map('strval', (array) ($brief['visual_terms'] ?? [])),
                array_map('strval', (array) ($brief['hi_terms'] ?? [])),
                array_map('strval', (array) ($brief['gu_terms'] ?? [])),
            );

            $best = 0.0;
            foreach ($terms as $term) {
                $termWords = self::words($term);
                if ($termWords === []) {
                    continue;
                }
                $best = max($best, self::overlap($words, $termWords));
            }
            if ($best >= self::COVER) {
                $scored[] = [$best, $brief];
            }
        }

        usort($scored, fn ($x, $y) => $y[0] <=> $x[0]);

        return array_map(fn ($s) => $s[1], array_slice($scored, 0, self::MAX_TOPICS));
    }

    /**
     * How well a term and a query describe the same thing, 0-1: the larger of the share of the QUERY the term covers and (when the
     * term is itself a specific phrase) the share of the TERM the query covers. A word matches whole, or with a plural 's'/'es'.
     *
     * @param array<int,string> $query
     * @param array<int,string> $term
     */
    private static function overlap(array $query, array $term): float
    {
        $shared = count(array_filter($query, fn ($w) => self::has($term, $w)));
        $queryShare = $shared / count($query);

        // A one-word term ("light") inside a long query says almost nothing, so the reverse share only counts for a longer term.
        $termShare = count($term) >= 2 ? count(array_filter($term, fn ($w) => self::has($query, $w))) / count($term) : 0.0;

        return max($queryShare, $termShare);
    }

    /** @param array<int,string> $words */
    private static function has(array $words, string $w): bool
    {
        foreach ($words as $x) {
            if ($x === $w || $x === $w . 's' || $x === $w . 'es' || $w === $x . 's' || $w === $x . 'es') {
                return true;
            }
        }

        return false;
    }
}
