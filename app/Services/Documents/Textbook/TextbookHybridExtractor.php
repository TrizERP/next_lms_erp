<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Extracts teachable concepts from unheaded narrative topics and substantial uncovered prose segments
 * offline without AI. Combines explicit inline definitions/principles/glosses with refined narrative
 * concept mining while preserving verbatim page-text provenance for evidence and descriptions.
 */
final class TextbookHybridExtractor
{
    /** Generic non-concept modifiers or bare geopolitical/temporal words when unseeded. */
    private const GENERIC_CONCEPT = '/^(?:(?:northern|southern|eastern|western|central|coastal)\s+(?:india|asia|europe|areas?|regions?|cities|ports?)|present[- ]day\s+.+|stiff\s+resistance|heavy\s+tax(?:es)?|local\s+(?:people|groups|rulers|populations|languages|traders)|major\s+(?:developments?|powers?|changes?|centres?)|new\s+(?:developments?|groups?)|(?:turkish|turkic|mughal|british|european|foreign)\s+(?:control|forces|empire|state|authority|rule|ambitions?|invasions?)|turkish|turkic|mughal|mughals|french|english|dutch|portuguese|italian|persian|european|indian|hindu|muslim|guru|state|forces|resistance|rulers?|kingdoms?|empires?|periods?|centur(?:y|ies)|regions?|pradesh|religious|spiritual|political|cultural|economic|social|administrative|commercial)$/iu';

    public function __construct(
        private readonly TextbookConceptMiner $miner,
        private readonly float $reviewThreshold = 0.6,
    ) {
    }

    /**
     * Extracts concepts from a topic's prose blocks using inline definitions + refined narrative mining.
     *
     * @param list<array{page:int,text:string,source:string}> $blocks clean prose blocks inside the topic
     * @param array<int,string> $pageText normalised full page texts keyed by 1-based page number
     * @param array<int,bool> $reviewPages pages flagged for engine review
     * @param array<int,bool> $trustedTextPages pages with reliable born-digital text layer
     * @param array<string,float> $generic chapter-wide term document frequencies
     * @param array<string,int> $existingKeys P::key($name) => index already present on this topic (never duplicated)
     * @param callable(string):?string $badNameChecker returns error string if candidate name is invalid
     * @return list<array<string,mixed>>
     */
    public function extract(
        string $topicName,
        array $blocks,
        array $pageText,
        array $reviewPages,
        array $trustedTextPages,
        array $generic,
        array $existingKeys,
        callable $badNameChecker,
        int $minWordsForExtract = 60,
        bool $supplementalOnly = false,
    ): array {
        if ($blocks === []) {
            return [];
        }
        $totalWords = 0;
        foreach ($blocks as $b) {
            $totalWords += P::words($b['text']);
        }
        if ($totalWords < $minWordsForExtract) {
            return [];
        }

        $topicKey = P::key($topicName);
        $segmenter = new TextbookIdeaSegmenter();
        $units = $segmenter->segment($topicName, $blocks, $pageText);
        if ($units === []) {
            return [];
        }

        $seenKeys = $existingKeys;
        $out = [];
        foreach ($units as $u) {
            $name = P::norm((string) ($u['name'] ?? ''));
            $nk = P::key($name);
            if ($nk === '' || isset($seenKeys[$nk]) || $this->overlapsExisting($nk, $seenKeys) || $badNameChecker($name, (string) $u['kind']) !== null) {
                continue;
            }
            if (preg_match(self::GENERIC_CONCEPT, $name) === 1 || $this->isLocationNounOnly($name, $blocks)) {
                continue;
            }
            if ($supplementalOnly && ($nk === $topicKey || $this->isTopicRestatement($nk, $topicKey))) {
                continue;
            }

            $page = (int) $u['page'];
            $pt = $pageText[$page] ?? '';
            $ev = P::norm((string) $u['evidence']);
            $desc = P::norm((string) $u['description']);
            if ($ev === '' || !str_contains($pt, $ev)) {
                continue;
            }
            if ($desc === '' || !str_contains($pt, $desc)) {
                $desc = $ev;
            }

            $conf = (float) ($u['conf'] ?? 0.72);
            $flags = (array) ($u['flags'] ?? ['thematic_idea_unit']);
            if (isset($reviewPages[$page])) {
                $conf -= isset($trustedTextPages[$page]) ? 0.05 : 0.15;
                $flags[] = 'engine_marked_page_for_review';
            }
            $conf = max(0.0, min(1.0, round($conf, 2)));

            $seenKeys[$nk] = count($out);
            $out[] = [
                'name' => $name,
                'kind' => (string) $u['kind'],
                'description' => $desc,
                'definition' => $u['definition'] ?? null,
                'content' => (string) ($u['content'] ?? $desc),
                'page' => $page,
                'pages' => (array) ($u['pages'] ?? [$page]),
                'evidence' => $ev,
                'confidence' => $conf,
                'needs_review' => $conf < $this->reviewThreshold,
                'flags' => array_values(array_unique($flags)),
                'key_terms' => [],
            ];
        }

        return $out;
    }

    /** @return array{name:string,kind:string,definition:?string,conf:float,flag:string,use_prev?:bool}|null */
    private function detectInlineConcept(string $s, ?string $prev = null): ?array
    {
        if (($pn = P::principle($s)) !== null) {
            return ['name' => $pn, 'kind' => 'principle', 'definition' => P::clip($s, 400), 'conf' => 0.85, 'flag' => 'inline_principle'];
        }
        if (($d = P::definition($s)) !== null && !$d['uncertain']) {
            return ['name' => $d['term'], 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => $d['conf'], 'flag' => 'inline_definition'];
        }
        if (($id = P::inlineDefinition($s)) !== null) {
            return ['name' => $id['term'], 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => $id['conf'], 'flag' => $id['pattern']];
        }
        // Two-sentence anaphoric definition: "<TopicNoun> began to... It was a <category>..."
        if ($prev !== null && preg_match('/^(?:It|This)\s+(?:is|was)\s+(?:a|an)\s+(?:[\p{L}\p{M}\-]+\s+){0,2}(?:mystical\s+dimension|tradition|system|process|instrument|practice|institution|doctrine|philosophy|network|policy|method|movement|theory|branch|phenomenon)\b/iu', $s) === 1
            && preg_match('/^(?<t>[\p{Lu}\p{Lo}][\p{L}\p{M}\'’\-]{2,25}(?:\s+[\p{Lu}\p{Lo}][\p{L}\p{M}\'’\-]{2,20})?)\s+(?:began|emerged|arose|developed|grew|spread|started|originated|flourished)\b/u', $prev, $pm) === 1) {
            $comb = $prev . ' ' . $s;

            return ['name' => $pm['t'], 'kind' => 'definition', 'definition' => P::clip($comb, 400), 'conf' => 0.8, 'flag' => 'anaphoric_definition', 'use_prev' => true];
        }
        if (($sv = P::subjectIs($s)) !== null && $sv['conf'] >= 0.7) {
            return ['name' => $sv['term'], 'kind' => $sv['kind'], 'definition' => P::clip($s, 400), 'conf' => $sv['conf'], 'flag' => 'inline_subject'];
        }

        return null;
    }

    private function cleanDisplayName(string $name): string
    {
        $name = P::trimSet(P::norm($name), " \t\"“”‘’'(),;:-");
        if (preg_match('/^\p{Ll}/u', $name) === 1 && preg_match('/^[a-z]/u', $name) === 1) {
            $name = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
        }

        return $name;
    }

    /** @param array<string,mixed> $existingKeys */
    private function overlapsExisting(string $nk, array $existingKeys): bool
    {
        $nContent = P::tokens($nk);
        foreach (array_keys($existingKeys) as $ek) {
            if ($ek === $nk) {
                return true;
            }
            $eContent = P::tokens($ek);
            // Only treat as duplicate when both keys share the exact same content tokens (e.g. "The Cell" vs "Cell"),
            // never when one adds a distinct modifying concept ("Proposition" vs "Converse of a Proposition").
            if ($nContent !== [] && $eContent !== [] && count($nContent) === count($eContent)
                && array_diff($nContent, $eContent) === [] && array_diff($eContent, $nContent) === []) {
                return true;
            }
        }

        return false;
    }

    private function isTopicRestatement(string $nk, string $topicKey): bool
    {
        $nTok = P::tokens($nk);
        $tTok = P::tokens($topicKey);
        if ($nTok === [] || $tTok === []) {
            return false;
        }
        // Only reject single-word fragments like "Jats" in "Jat Resistance", never full distinct entities ("Vijayanagara", "Ahom", "Marathas").
        if (count($nTok) === 1 && count($tTok) <= 2 && count(array_intersect($nTok, $tTok)) === 1) {
            return true;
        }

        return count($nTok) >= 2 && count(array_intersect($nTok, $tTok)) >= count($tTok) - 1;
    }

    /**
     * Checks whether a single capitalized word behaves purely as a geographical location ("in Bengal", "from Assam")
     * rather than a defined subject/movement/institution across the topic's blocks.
     *
     * @param list<array{page:int,text:string,source:string}> $blocks
     */
    private function isLocationNounOnly(string $name, array $blocks): bool
    {
        if (P::words($name) !== 1 || mb_strlen($name) < 4) {
            return false;
        }
        $q = preg_quote($name, '/');
        $total = 0;
        $loc = 0;
        foreach ($blocks as $b) {
            if (preg_match_all('/(?:\b(?:in|from|to|across|into|near|of|around)\s+)?\b' . $q . '\b(?:\s+(?:region|province|valley|hills?|coast|plains?))?/iu', $b['text'], $m) > 0) {
                foreach ($m[0] as $hit) {
                    $total++;
                    if (preg_match('/^(?:in|from|to|across|into|near)\s+|\s+(?:region|province|valley|hills?|coast|plains?)$/iu', $hit) === 1) {
                        $loc++;
                    }
                }
            }
        }

        return $total > 0 && $loc === $total;
    }

    /** @param list<string> $sents */
    private function contiguousPageExcerpt(array $sents, int $si, string $pageText, int $max): ?string
    {
        $cur = trim($sents[$si] ?? '');
        if ($cur === '' || !str_contains($pageText, $cur)) {
            return null;
        }
        for ($k = $si + 1; $k < min(count($sents), $si + 3); $k++) {
            $nx = trim($sents[$k]);
            if ($nx === '' || str_ends_with($nx, '?') || $this->isInstructionSentence($nx)) {
                break;
            }
            $joined = $cur . ' ' . $nx;
            if (mb_strlen($joined) <= $max && str_contains($pageText, $joined)) {
                $cur = $joined;
            } else {
                break;
            }
        }

        return mb_strlen($cur) <= $max ? $cur : P::clip($cur, $max);
    }

    /**
     * Removes redundant variants in the same topic: plural/singular pairs ("Ahom" / "Ahoms"), stem-subsumed
     * overlaps ("Jats" vs "Jat resistance"), and multi-word bigram overlaps ("Indian Ocean trading" vs "Ocean trading network").
     *
     * @param list<array<string,mixed>> $candidates @return list<array<string,mixed>>
     */
    private function pruneSubsumed(array $candidates): array
    {
        // Prefer definitions over plain mined explanations, then fuller multi-word names, then higher confidence.
        usort($candidates, static fn ($a, $b) => [$b['priority'], P::words($b['name']), $b['conf']] <=> [$a['priority'], P::words($a['name']), $a['conf']]);
        $stem = static fn (string $w): string => (strlen($w) >= 4 && str_ends_with($w, 's') && !str_ends_with($w, 'ss')) ? substr($w, 0, -1) : $w;
        $kept = [];
        foreach ($candidates as $c) {
            $k1 = P::key($c['name']);
            $w1 = array_map($stem, array_values(array_filter(explode(' ', $k1), static fn ($w) => $w !== '')));
            $dupIdx = null;
            foreach ($kept as $ki => $k) {
                $k2 = P::key($k['name']);
                $w2 = array_map($stem, array_values(array_filter(explode(' ', $k2), static fn ($w) => $w !== '')));
                if ($w1 === $w2
                    || (array_diff($w1, $w2) === [] && count($w2) > count($w1))
                    || (count($w1) >= 2 && count($w2) >= 2 && count(array_intersect($w1, $w2)) >= min(count($w1), count($w2)) - 1 && min(count($w1), count($w2)) >= 3)) {
                    $dupIdx = $ki;
                    break;
                }
            }
            if ($dupIdx !== null) {
                $kept[$dupIdx]['extra_paras'][] = $c['para_idx'];
                continue;
            }
            $kept[] = $c;
        }

        return $kept;
    }

    /** @param list<string> $tokens */
    private function mentionsConcept(string $sent, string $name, array $tokens): bool
    {
        if (mb_stripos($sent, $name) !== false) {
            return true;
        }
        $sTokens = P::tokens($sent);
        if ($tokens !== [] && count(array_intersect($tokens, $sTokens)) >= count($tokens)) {
            return true;
        }
        // Single-word plural/singular stem match (e.g. "Jat" / "Jats") inside the same topic.
        if (count($tokens) <= 2 && mb_strlen($tokens[0]) >= 3) {
            $stem0 = (strlen($tokens[0]) >= 4 && str_ends_with($tokens[0], 's')) ? substr($tokens[0], 0, -1) : $tokens[0];
            foreach ($sTokens as $st) {
                $sStem = (strlen($st) >= 4 && str_ends_with($st, 's')) ? substr($st, 0, -1) : $st;
                if ($stem0 === $sStem) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isTimelineRuler(string $s): bool
    {
        if (preg_match('/^\d{3,4}(?:[–\-]\d{2,4})?(?:\s*c\.)?\s*:/u', $s) === 1 && P::words($s) <= 28) {
            return true;
        }

        return preg_match_all('/\b\d{4}(?:[–\-]\d{2,4})?\s*:/u', $s) >= 2 && P::words($s) <= 45;
    }

    private function isInstructionSentence(string $s): bool
    {
        return preg_match('/^(?:explore|identify|locate|discuss|recall|find\s+out|compare|watch|imagine|write|draw|share|can\s+you|do\s+you|what\s+do\s+you)\b/iu', $s) === 1;
    }
}
