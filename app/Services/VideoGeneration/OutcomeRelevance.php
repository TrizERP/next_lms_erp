<?php

namespace App\Services\VideoGeneration;

/**
 * Decides which learning outcomes belong to THIS chapter.
 *
 * The curriculum tables tag every outcome of the whole year with the chapter id, so the tag alone says nothing. The only reliable evidence
 * is the chapter's own concepts (names, definitions, learning objectives) and its topics. Deterministic, no model:
 *
 *   relevant   most of the outcome's content words appear in the chapter's concept corpus   -> mandatory for plan approval
 *   uncertain  some do (or a concept/topic name is named in the outcome)                    -> reported for review, never blocks, never dropped
 *   other      nothing of substance does                                                    -> belongs to another chapter, never blocks
 *
 * Outcomes that share a sub-theme code with a relevant one (C-MAT1.1-LO-1 / C-MAT1.1-LO-2) are kept together: a sibling of a relevant outcome is at
 * least "uncertain" so it is never silently excluded.
 */
final class OutcomeRelevance
{
    /** Words that carry no subject meaning in a learning outcome. */
    private const GENERIC = [
        'the', 'and', 'for', 'with', 'using', 'use', 'used', 'that', 'this', 'from', 'into', 'such', 'as', 'of', 'in', 'on', 'to', 'by', 'or', 'an', 'a',
        'is', 'are', 'be', 'it', 'its', 'their', 'them', 'these', 'those', 'different', 'various', 'many', 'much', 'given', 'possible', 'example',
        'solve', 'find', 'apply', 'verify', 'establish', 'represent', 'estimate', 'construct', 'generalise', 'generalize', 'prove', 'identify',
        'problem', 'problems', 'concept', 'concepts', 'daily', 'life', 'situation', 'situations', 'based', 'related', 'through', 'between', 'out',
        'explain', 'describe', 'define', 'state', 'list', 'discuss', 'understand', 'compare', 'analyse', 'analyze', 'solving', 'finding', 'applying', 'number', 'numbers', 'method', 'methods', 'relationship', 'reasoning', 'pattern', 'patterns', 'objects', 'shapes', 'real',
    ];

    /**
     * @param  list<array{code:string,text:string}>  $outcomes
     * @param  list<array<string,mixed>>             $concepts  brief concepts (name, topic, definition, objectives)
     * @param  list<array<string,mixed>>             $topics
     * @return list<array{code:string,text:string,relevance:string,score:float,matched:list<string>}>
     */
    public static function classify(array $outcomes, array $concepts, array $topics, string $chapterName): array
    {
        $names = [$chapterName];
        $corpus = [$chapterName];
        foreach ($concepts as $c) {
            $names[] = (string) ($c['name'] ?? '');
            $names[] = (string) ($c['topic'] ?? '');
            $corpus[] = (string) ($c['name'] ?? '');
            $corpus[] = (string) ($c['definition'] ?? '');
            foreach ((array) ($c['objectives'] ?? []) as $o) {
                $corpus[] = (string) $o;
            }
        }
        foreach ($topics as $t) {
            $names[] = (string) ($t['name'] ?? '');
        }
        $corpusStems = self::stems(implode(' ', $corpus));
        $nameStems = self::stems(implode(' ', $names));
        $titleStems = self::stems($chapterName);

        $rows = [];
        foreach ($outcomes as $o) {
            $words = self::stems($o['text']);
            if ($words === []) {
                $rows[] = $o + ['relevance' => 'uncertain', 'score' => 0.0, 'matched' => []];

                continue;
            }
            $matched = array_values(array_intersect($words, $corpusStems));
            $inNames = array_values(array_intersect($words, $nameStems));
            $inTitle = array_values(array_intersect($words, $titleStems));
            $score = round(count($matched) / count($words), 2);
            // A word of the chapter TITLE is decisive; a lone word shared with a concept name ("properties") only upgrades to uncertain.
            $relevance = ($score >= 0.5 && count($matched) >= 3) || ($score >= 0.75 && $inNames !== []) || $inTitle !== [] || count($inNames) >= 3 ? 'relevant' : ($score >= 0.25 || $inNames !== [] ? 'uncertain' : 'other');
            $rows[] = $o + ['relevance' => $relevance, 'score' => $score, 'matched' => $matched];
        }

        // Siblings: the same sub-theme code ("C-MAT1.1") as a relevant outcome is never silently excluded.
        $groups = [];
        foreach ($rows as $r) {
            if ($r['relevance'] === 'relevant') {
                $groups[self::group($r['code'])] = true;
            }
        }
        foreach ($rows as &$r) {
            if ($r['relevance'] === 'other' && isset($groups[self::group($r['code'])])) {
                $r['relevance'] = 'uncertain';
            }
        }
        unset($r);

        return $rows;
    }

    private static function group(string $code): string
    {
        return preg_replace('/-LO-\d+$/i', '', $code) ?? $code;
    }

    /** @return list<string> distinct, lower-case, crudely stemmed content words */
    private static function stems(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            if (mb_strlen($w) < 4 || in_array($w, self::GENERIC, true) || is_numeric($w)) {
                continue;
            }
            $w = preg_replace('/ies$/u', 'y', $w) ?? $w;
            $w = preg_replace('/(ations|ation|ings|ing|es|s|ed)$/u', '', $w) ?: $w;
            $w = mb_strlen($w) > 5 ? rtrim($w, 'y') : $w;
            $out[$w] = true;
        }

        return array_keys($out);
    }
}
