<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Context-aware, offline derivation for one concept (no model, no network, no per-subject data).
 *
 * The concept's own sentences are often too short to carry all 18 Concept Intelligence sections, so this class reads the
 * rest of the textbook context that is already in the review payload: the other concepts of the same topic, the other
 * concepts and topics of the chapter (and of earlier chapters), and every chapter sentence that names this concept.
 *  - related-concept mapping: a sentence of another concept that names this one, or an application sentence of its topic
 *    that shares its vocabulary. It stays that concept's own sentence (name and page kept) and is never copied as this
 *    concept's definition or evidence.
 *  - rule-based derivation: a fixed template filled with this concept's own name, its validated peers and its own stated
 *    cause or definition. A peer is used only if it has text of its own, so a stated difference can be checked.
 *
 * Every item carries `provenance` (related_mapped, rule_derived) and, where it is a hypothesis for the teacher,
 * `review => true`. Bloom's level and Depth of Knowledge are set per item, with the reason; a comparison of two stated
 * features is not rated like a table across three. English cue words are used only for Latin script text; structure based
 * rules (peers, joined names, earlier concepts) work for any script.
 */
final class TextbookContextDerivation
{
    private const STOP = ['the', 'and', 'are', 'was', 'were', 'for', 'with', 'that', 'this', 'from', 'have', 'has', 'had', 'but', 'not', 'can', 'its', 'their', 'they', 'them', 'these', 'those', 'which', 'when', 'where', 'while', 'into', 'than', 'then', 'also', 'such', 'some', 'most', 'more', 'many', 'often', 'other', 'between', 'over', 'under', 'about', 'because', 'been', 'being', 'will', 'would', 'could', 'should', 'may', 'might', 'each', 'every', 'any', 'all', 'one', 'two', 'our', 'your', 'you', 'who', 'what', 'how', 'why', 'does', 'did', 'done', 'chapter', 'called', 'known', 'form', 'forms', 'formed'];

    // A cause or process: "formed by", "to form", "caused", "due to"... A bare "form" ("form the world's richest") is not one.
    private const PROCESS = '/\b(?:formed\s+(?:by|from|when|as|due)|to\s+form|(?:is|are|was|were)\s+(?:caused|created|produced)|caused\s+by|results?\s+(?:from|in)|resulted\s+(?:from|in)|due\s+to|flattened\s+by|eroded|deposited\s+by|produced\s+by|originat\w+|arises?\s+(?:from|when)|leads?\s+to|turns?\s+into|changes?\s+(?:into|to))\b/iu';

    private const APPLICATION = '/\b(?:for\s+example|for\s+instance|e\.g\.|such\s+as|used\s+(?:in|to|for|by)|applications?\s+of|(?:is|are)\s+(?:found|located|seen)\s+in|source\s+of|provides?|supports?|helps?\s+(?:in|to)|important\s+for|essential\s+for|useful\s+for|depends?\s+on|livelihood|employment)\b/iu';

    // Stricter cues for a topic-level application (a sentence that does not name the concept).
    private const APPLICATION_STRICT = '/\b(?:for\s+example|for\s+instance|e\.g\.|such\s+as|used\s+(?:in|to|for|by)|(?:is|are)\s+(?:found|located)\s+in|source\s+of|important\s+for|essential\s+for|useful\s+for|livelihood|employment)\b/iu';

    private const LEVEL_NAMES = ['Beginning', 'Developing', 'Proficient', 'Advanced'];

    /** @return array<string,int> */
    public function stems(string $text): array
    {
        $out = [];
        if (preg_match_all('/\p{L}{3,}/u', mb_strtolower($text), $m) > 0) {
            foreach ($m[0] as $w) {
                if (in_array($w, self::STOP, true)) {
                    continue;
                }
                $out[$this->stem($w)] = 1;
            }
        }

        return $out;
    }

    /** @return array<string,string> stem => the word as written, for words of five letters or more */
    public function words(string $text): array
    {
        $out = [];
        if (preg_match_all('/\p{L}{5,}/u', mb_strtolower($text), $m) > 0) {
            foreach ($m[0] as $w) {
                // A word of 15+ letters is almost always words glued together by the PDF reader.
                if (!in_array($w, self::STOP, true) && mb_strlen($w) <= 14) {
                    $out[$this->stem($w)] ??= $w;
                }
            }
        }

        return $out;
    }

    public function stem(string $w): string
    {
        // English suffixes only; for other scripts a word is its own stem, which still matches an exact repeat.
        if (preg_match('/^[a-z]+$/', $w) !== 1) {
            return $w;
        }
        foreach ([['ies', 'y', 5], ['sses', 'ss', 6], ['es', '', 5], ['s', '', 4], ['ing', '', 6], ['ed', '', 5]] as [$suf, $rep, $min]) {
            if (strlen($w) >= $min && str_ends_with($w, $suf) && !str_ends_with($w, 'ss')) {
                return substr($w, 0, -strlen($suf)) . $rep;
            }
        }

        return $w;
    }

    public function isLatin(string $text): bool
    {
        $letters = preg_match_all('/\p{L}/u', $text);
        if (!$letters) {
            return true;
        }

        return preg_match_all('/\p{Latin}/u', $text) / $letters >= 0.6;
    }

    /** Figure and table labels the engine folded into a paragraph ("Direction of travel A B Wavelength Crest ...") are not statements. */
    public function isLabelText(string $s): bool
    {
        $w = preg_split('/\s+/u', trim($s)) ?: [];
        if (count($w) < 6) {
            return false;
        }
        $single = 0;
        $cap = 0;
        foreach ($w as $x) {
            $x = trim($x, ".,;:()[]\"'");
            if (preg_match('/^\p{Lu}$/u', $x) === 1) {
                $single++;
            }
            if (preg_match('/^\p{Lu}/u', $x) === 1) {
                $cap++;
            }
        }

        return $single >= 2 || ($cap / count($w) >= 0.5 && count($w) >= 8);
    }

    /**
     * Running page headers ("Understanding Society: India and Beyond") that the PDF reader folded into concept text: a four-word
     * run that opens many concepts of at least three topics. Returned as the repeated word runs, for stripHeaders().
     *
     * @param list<array<string,mixed>> $concepts
     * @return array<string,true> four-word runs (lower case, single spaced)
     */
    public function runningHeaders(array $concepts): array
    {
        $n = count($concepts);
        if ($n < 12) {
            return [];
        }
        $df = [];
        $topics = [];
        foreach ($concepts as $c) {
            $w = $this->wordList((string) ($c['content'] ?? ''));
            $seen = [];
            for ($i = 0; $i + 3 < count($w); $i++) {
                $g = implode(' ', array_slice($w, $i, 4));
                if (!isset($seen[$g])) {
                    $seen[$g] = true;
                    $df[$g] = ($df[$g] ?? 0) + 1;
                    $topics[$g][(string) ($c['topic'] ?? '')] = true;
                }
            }
        }
        $min = max(5, (int) ceil(0.08 * $n));
        $out = [];
        foreach ($df as $g => $c) {
            if ($c >= $min && count($topics[$g]) >= 3) {
                $out[$g] = true;
            }
        }

        return $out;
    }

    /** @return list<string> lower-case words and numbers of a text */
    private function wordList(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($text), $m);

        return $m[0];
    }

    /** @param array<string,true> $headers */
    public function stripHeaders(string $text, array $headers): string
    {
        if ($headers === [] || $text === '') {
            return $text;
        }
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m, PREG_OFFSET_CAPTURE);
        $words = $m[0];
        $low = array_map(static fn ($w) => mb_strtolower($w[0]), $words);
        $cover = [];
        for ($i = 0; $i + 3 < count($low); $i++) {
            if (isset($headers[implode(' ', array_slice($low, $i, 4))])) {
                for ($j = $i; $j < $i + 4; $j++) {
                    $cover[$j] = true;
                }
            }
        }
        if ($cover === []) {
            return $text;
        }
        // Remove each covered run of words (byte offsets) together with the colon or comma that tied it to its neighbours.
        $out = '';
        $pos = 0;
        $i = 0;
        $count = count($words);
        while ($i < $count) {
            if (!isset($cover[$i])) {
                $i++;
                continue;
            }
            $j = $i;
            while ($j + 1 < $count && isset($cover[$j + 1])) {
                $j++;
            }
            $out .= substr($text, $pos, $words[$i][1] - $pos);
            $pos = $words[$j][1] + strlen($words[$j][0]);
            $i = $j + 1;
        }
        $out .= substr($text, $pos);

        return trim((string) preg_replace(['/\s{2,}/u', '/\s+([.,;:!?])/u'], [' ', '$1'], $out));
    }

    /** @param list<array<string,mixed>> $concepts @return array<string,int> stem => number of concepts using it */
    public function documentFrequency(array $concepts): array
    {
        $df = [];
        foreach ($concepts as $c) {
            foreach (array_keys($this->stems((string) ($c['content'] ?? ''))) as $st) {
                $df[$st] = ($df[$st] ?? 0) + 1;
            }
        }

        return $df;
    }

    public function isQuestion(string $name): bool
    {
        return preg_match('/\?\s*$/u', $name) === 1 || preg_match('/^(?:why|what|how|when|where|who|which|is|are|do|does|can)\b/iu', $name) === 1 || str_word_count($name) > 7;
    }

    /**
     * Per-chapter sentence index, built once and shared by every concept of the chapter.
     *
     * @param list<array<string,mixed>> $concepts chapter concepts: name, topic, kind, content, pages, printed_pages
     * @return list<array<string,mixed>>
     */
    public function indexChapter(array $concepts, array $topicTexts = []): array
    {
        $index = [];
        // The prose a topic opens with (before its first sub heading) is evidence about every concept under that topic.
        foreach ($topicTexts as $topicName => $topicText) {
            $clean = (string) preg_replace('/\s+([.,;:!?])/u', '$1', (string) preg_replace('/[_^]\{([^}]*)\}/u', '$1', (string) $topicText));
            foreach (array_slice(P::sentences(P::norm($clean)), 0, 40) as $s) {
                $s = trim($s);
                if (mb_strlen($s) >= 12 && !$this->isLabelText($s)) {
                    $index[] = ['pos' => -1, 'from' => (string) $topicName, 'topic' => (string) $topicName, 'sentence' => $s, 'stems' => $this->stems($s), 'page' => null, 'printed_page' => null, 'topic_intro' => true];
                }
            }
        }
        foreach ($concepts as $pos => $c) {
            $text = (string) preg_replace('/\s+([.,;:!?])/u', '$1', (string) preg_replace('/[_^]\{([^}]*)\}/u', '$1', (string) ($c['content'] ?? '')));
            if ($text === '') {
                continue;
            }
            foreach (array_slice(P::sentences(P::norm($text)), 0, 40) as $s) {
                $s = trim($s);
                if (mb_strlen($s) >= 12 && !$this->isLabelText($s)) {
                    $index[] = ['pos' => $pos, 'from' => (string) $c['name'], 'topic' => (string) ($c['topic'] ?? ''), 'sentence' => $s, 'stems' => $this->stems($s),
                        'page' => ($c['pages'][0] ?? null), 'printed_page' => ($c['printed_pages'][0] ?? null)];
                }
            }
        }

        return $index;
    }

    /**
     * @param list<string> $sentences the concept's own sentences
     * @param array<string,mixed> $ctx topic, pos, kind, concepts (chapter), topics (name,pos), book_concepts (earlier chapters), index
     * @return array<string,mixed>
     */
    public function derive(string $name, array $sentences, ?string $definition, array $ctx): array
    {
        $text = implode(' ', $sentences);
        $latin = $this->isLatin($text !== '' ? $text : $name);
        $pos = (int) ($ctx['pos'] ?? -1);
        $topic = (string) ($ctx['topic'] ?? '');
        $key = P::key($name);
        $isQuestion = $this->isQuestion($name);
        $parts = $isQuestion ? [] : $this->parts($name);
        $selfStems = $this->stems($text);

        $peers = !$isQuestion && $text !== '' ? $this->peers($name, $key, $topic, $ctx, $selfStems, $text) : [];
        $process = $latin ? $this->process($sentences) : null;
        $earlier = $this->earlier($name, $key, $pos, $topic, $ctx, $selfStems);
        $mentions = $this->mentions($name, $key, $pos, $parts, $ctx);
        $ownTerms = $this->words($text);

        $abilities = [];
        if ($peers !== []) {
            $names = array_slice(array_column($peers, 'name'), 0, 3);
            $multi = count($names) >= 2;
            $abilities[] = ['ability' => 'Differentiate ' . $this->q($name) . ' from ' . $this->join($names), 'verb' => 'differentiate', 'description' => 'Derived from the peer concepts listed under "' . $topic . '"',
                'basis' => $this->peerBasis($peers), 'knowledge_refs' => [], 'provenance' => 'rule_derived',
                'bloom' => $multi ? 'Analyze' : 'Understand', 'dok' => '2',
                'level_basis' => $multi ? 'Organises ' . (count($names) + 1) . ' features by characteristics the textbook states separately for each' : 'Contrasts two features whose characteristics the textbook states separately'];
        } elseif (count($parts) === 2) {
            $abilities[] = ['ability' => 'Differentiate between ' . $parts[0] . ' and ' . $parts[1], 'verb' => 'differentiate', 'description' => 'Derived from the heading, which names two features',
                'basis' => 'The heading "' . $name . '" names two features', 'knowledge_refs' => [], 'provenance' => 'rule_derived',
                'bloom' => 'Understand', 'dok' => '2', 'level_basis' => 'Contrasts two features named in one heading'];
        }
        if ($process !== null) {
            $abilities[] = ['ability' => 'Explain the formation or change described for ' . $this->q($name), 'verb' => 'explain', 'description' => 'Derived from a cause or process stated in the text',
                'basis' => 'Textbook sentence: "' . P::clip($process['sentence'], 160) . '"', 'knowledge_refs' => [], 'provenance' => 'rule_derived',
                'bloom' => 'Understand', 'dok' => '2', 'level_basis' => 'Explains a cause or process the textbook states; nothing beyond the text is required'];
        }
        if ($definition !== null && $definition !== '') {
            $abilities[] = ['ability' => 'Describe ' . $this->q($name) . ' in own words using the textbook definition', 'verb' => 'describe', 'description' => 'Derived from the definition stated in the text',
                'basis' => 'Textbook sentence: "' . P::clip($definition, 160) . '"', 'knowledge_refs' => [], 'provenance' => 'rule_derived',
                'bloom' => 'Remember', 'dok' => '1', 'level_basis' => 'Restates a definition the textbook gives'];
        }
        if ($earlier !== []) {
            $e = $earlier[0];
            $abilities[] = ['ability' => 'Relate ' . $this->q($name) . ' to ' . $this->q((string) $e['name']), 'verb' => 'relate', 'description' => 'Derived from an earlier ' . $e['kind'] . ' that this text names',
                'basis' => $e['basis'], 'knowledge_refs' => [], 'provenance' => 'rule_derived',
                'bloom' => 'Understand', 'dok' => '2', 'level_basis' => 'Links this concept to one the textbook names in the same passage'];
        }
        $abilities = array_slice($abilities, 0, 4);

        $blueprint = $this->blueprint($name, $abilities, $peers, $parts, $process, $earlier, $definition);
        $objectives = $this->objectives($abilities);
        $confusions = $this->confusions($name, $peers, $parts, $topic, $text);

        return [
            'latin' => $latin, 'peers' => $peers, 'parts' => $parts, 'process' => $process, 'earlier' => $earlier, 'mentions' => $mentions,
            'abilities' => $abilities,
            'skills' => $this->skills($abilities),
            'objectives' => $objectives,
            'blooms' => $this->blooms($abilities),
            'blueprint' => $blueprint,
            'pedagogy' => $this->pedagogy($name, $peers, $parts, $process, $definition, $topic),
            'rubrics' => $this->rubrics($name, $blueprint, $objectives, $peers, $process, $definition, $ownTerms, $confusions),
            'misconceptions' => $confusions,
            'relationships' => $this->relationships($name, $peers, $earlier, $mentions, $pos),
            'applications' => $this->applications($name, $parts, $selfStems, $topic, $pos, $ctx, $mentions),
            'shared_earlier' => $this->sharedEarlier($name, $key, $pos, $topic, $ctx, $selfStems, $peers, $earlier),
        ];
    }

    // ---------------------------------------------------------------- context finders

    /** @return list<string> "Seamounts and Guyots" -> [Seamounts, Guyots] */
    public function parts(string $name): array
    {
        $p = preg_split('/\s+(?:and|&)\s+|\s*,\s*/iu', $name) ?: [];
        $p = array_values(array_filter(array_map('trim', $p), fn ($x) => mb_strlen($x) >= 3));

        return count($p) >= 2 ? array_slice($p, 0, 3) : [];
    }

    /**
     * Peers: other concepts of the same topic, with a statement of their own, that are term cards beside this one or share
     * vocabulary with it. Closest in vocabulary first.
     *
     * @param array<string,int> $selfStems
     * @return list<array<string,mixed>>
     */
    private function peers(string $name, string $key, string $topic, array $ctx, array $selfStems, string $selfText): array
    {
        $out = [];
        $selfKind = (string) ($ctx['kind'] ?? '');
        $pos = (int) ($ctx['pos'] ?? -1);
        $selfWords = $this->words($selfText);
        foreach ((array) ($ctx['concepts'] ?? []) as $p => $c) {
            if ((string) ($c['topic'] ?? '') !== $topic || $p === $pos || P::key((string) $c['name']) === $key) {
                continue;
            }
            $cn = (string) $c['name'];
            $content = trim((string) preg_replace('/[_^]\{([^}]*)\}/u', '$1', (string) ($c['content'] ?? '')));
            // A peer without a statement of its own cannot be contrasted with anything the textbook says.
            if ($this->isQuestion($cn) || mb_strlen($content) < 25 || $this->isLabelText($content)) {
                continue;
            }
            if (str_contains($key, P::key($cn)) || str_contains(P::key($cn), $key)) {
                continue; // the same thing under a longer or shorter heading, not a peer
            }
            $sents = array_values(array_filter(array_map('trim', P::sentences(P::norm($content))), fn ($x) => mb_strlen($x) >= 12));
            $first = $sents[0] ?? $content;
            $peerWords = $this->words($content);
            $shared = array_keys(array_intersect_key($selfStems, $this->stems($cn . ' ' . mb_substr($content, 0, 400))));
            $nameShared = array_intersect_key($this->stems($name), $this->stems($cn));
            $term = $selfKind === 'term' && ($c['kind'] ?? '') === 'term';
            $linked = $this->sameHeadWord($name, $cn);
            $vocab = count($shared) >= 3 && count($selfStems) >= 3 && $linked;
            if (!$term && !$vocab) {
                continue;
            }
            $out[] = ['name' => $cn, 'distance' => abs($p - $pos), 'shared' => count($shared), 'why' => $term ? 'term card under the same topic' : 'shared vocabulary (' . implode(', ', array_slice($shared, 0, 3)) . ')',
                'pages' => $c['pages'] ?? [], 'printed' => $c['printed_pages'] ?? null, 'first' => P::clip($first, 170),
                'term_pair' => $term, 'same_head' => $this->sameHeadWord($name, $cn), 'contrastive' => false,
                'own_distinct' => $this->distinct($selfWords, $peerWords, $ctx['df'] ?? [], count((array) ($ctx['concepts'] ?? []))), 'peer_distinct' => $this->distinct($peerWords, $selfWords, $ctx['df'] ?? [], count((array) ($ctx['concepts'] ?? [])))];
        }
        usort($out, static fn ($a, $b) => [$b['shared'], $a['distance']] <=> [$a['shared'], $b['distance']]);

        return array_slice($out, 0, 4);
    }

    private function mentionsName(string $text, string $name): bool
    {
        $st = array_keys($this->stems($name));
        if ($st === [] || (count($st) === 1 && mb_strlen($st[0]) < 5)) {
            return false;
        }

        return array_diff($st, array_keys($this->stems($text))) === [];
    }

    private function sameHeadWord(string $a, string $b): bool
    {
        $x = array_keys($this->stems($a));
        $y = array_keys($this->stems($b));

        return count($x) >= 2 && count($y) >= 2 && end($x) === end($y);
    }

    /**
     * Words of $a that $b lacks and that are not common across the chapter (a word used in many concepts, such as a running
     * header word, does not set anything apart).
     *
     * @param array<string,string> $a
     * @param array<string,string> $b
     * @param array<string,int> $df
     * @return list<string>
     */
    private function distinct(array $a, array $b, array $df = [], int $n = 0): array
    {
        $common = $n >= 12 ? max(4, (int) ceil(0.06 * $n)) : PHP_INT_MAX;
        $d = array_values(array_filter(array_diff_key($a, $b), fn ($w) => ($df[$this->stem($w)] ?? 0) < $common));
        usort($d, static fn ($x, $y) => mb_strlen($y) <=> mb_strlen($x));

        return array_slice($d, 0, 4);
    }

    /** @param list<array<string,mixed>> $peers */
    private function peerBasis(array $peers): string
    {
        return implode('; ', array_map(fn ($p) => $p['name'] . ' (' . $p['why'] . ')', array_slice($peers, 0, 3)));
    }

    /** @param list<string> $sentences @return array{sentence:string}|null */
    private function process(array $sentences): ?array
    {
        foreach ($sentences as $s) {
            // A complete sentence: it ends in a full stop or is long enough not to be a cut-off fragment.
            if (preg_match(self::PROCESS, $s) === 1 && !$this->isLabelText($s) && (mb_strlen($s) >= 60 || preg_match('/[.!?]$/u', $s) === 1)) {
                return ['sentence' => $s];
            }
        }

        return null;
    }

    /**
     * Earlier concepts and topics (this chapter, then earlier chapters of the book) that this text names: all their words are
     * in the text. A one-word adjective heading is not something to have learnt first.
     *
     * @param array<string,int> $selfStems
     * @return list<array<string,mixed>>
     */
    private function earlier(string $name, string $key, int $pos, string $topic, array $ctx, array $selfStems): array
    {
        $cands = [];
        foreach ((array) ($ctx['concepts'] ?? []) as $p => $c) {
            if ($p < $pos) {
                $cands[] = ['name' => (string) $c['name'], 'kind' => 'concept', 'pos' => $p, 'pages' => $c['pages'] ?? [], 'where' => 'earlier in this chapter'];
            }
        }
        foreach ((array) ($ctx['topics'] ?? []) as $t) {
            if ((int) $t['pos'] < $pos && (string) $t['name'] !== $topic) {
                $cands[] = ['name' => (string) $t['name'], 'kind' => 'topic', 'pos' => (int) $t['pos'], 'pages' => [], 'where' => 'earlier in this chapter'];
            }
        }
        foreach ((array) ($ctx['book_concepts'] ?? []) as $i => $b) {
            $cands[] = ['name' => (string) $b['name'], 'kind' => 'concept', 'pos' => -1000 + $i, 'pages' => $b['pages'] ?? [], 'where' => 'in the earlier chapter "' . ($b['chapter'] ?? '') . '"'];
        }
        $out = [];
        $seen = [];
        foreach ($cands as $c) {
            $ck = P::key($c['name']);
            if ($ck === $key || $ck === '' || isset($seen[$ck]) || str_contains($key, $ck) || str_contains($ck, $key)) {
                continue;
            }
            $st = array_keys($this->stems($c['name']));
            if ($st === [] || count($st) > 3 || (count($st) === 1 && (mb_strlen($st[0]) < 5 || preg_match('/(?:al|ic|ous|ive|ary|ful|ish)$/', $st[0]) === 1))) {
                continue;
            }
            if (array_diff($st, array_keys($selfStems)) === []) {
                $seen[$ck] = true;
                $out[] = $c + ['basis' => 'This text names the ' . $c['kind'] . ' "' . $c['name'] . '" (' . $c['where'] . ')'];
            }
        }
        usort($out, static fn ($a, $b) => $b['pos'] <=> $a['pos']); // the nearest earlier one first

        return array_slice($out, 0, 4);
    }

    /**
     * An earlier, non-peer concept of this chapter whose own defining sentence uses several of the same content words as this
     * one: a hypothesis that its idea is needed first. Offered for review only.
     *
     * @param array<string,int> $selfStems
     * @param list<array<string,mixed>> $peers
     * @param list<array<string,mixed>> $earlier
     * @return list<array<string,mixed>>
     */
    private function sharedEarlier(string $name, string $key, int $pos, string $topic, array $ctx, array $selfStems, array $peers, array $earlier): array
    {
        if (count($selfStems) < 3) {
            return [];
        }
        $skip = array_map(static fn ($n) => P::key((string) $n), array_merge(array_column($peers, 'name'), array_column($earlier, 'name')));
        $out = [];
        foreach ((array) ($ctx['concepts'] ?? []) as $p => $c) {
            if ($p >= $pos || P::key((string) $c['name']) === $key || in_array(P::key((string) $c['name']), $skip, true) || $this->isQuestion((string) $c['name'])) {
                continue;
            }
            $content = (string) ($c['content'] ?? '');
            if (mb_strlen($content) < 40 || $this->isLabelText($content)) {
                continue;
            }
            $shared = array_keys(array_intersect_key($selfStems, $this->stems(mb_substr($content, 0, 300))));
            if (count($shared) >= 3 && count($shared) / count($selfStems) >= 0.3) {
                $out[] = ['name' => (string) $c['name'], 'kind' => 'concept', 'pages' => $c['pages'] ?? [], 'shared' => array_slice($shared, 0, 5), 'score' => count($shared)];
            }
        }
        usort($out, static fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($out, 0, 2);
    }

    /**
     * Sentences of OTHER chapter concepts that name this one (validated by all words of the name or of a part of it).
     *
     * @param list<string> $parts
     * @return list<array<string,mixed>>
     */
    private function mentions(string $name, string $key, int $pos, array $parts, array $ctx): array
    {
        $needles = [];
        foreach (array_merge([$name], $parts) as $n) {
            $st = array_keys($this->stems($n));
            if ($st !== [] && (count($st) > 1 || mb_strlen($st[0]) >= 5)) {
                $needles[] = $st;
            }
        }
        if ($needles === []) {
            return [];
        }
        $out = [];
        foreach ((array) ($ctx['index'] ?? []) as $row) {
            if ($row['pos'] === $pos || P::key((string) $row['from']) === $key) {
                continue;
            }
            foreach ($needles as $st) {
                if (array_diff($st, array_keys($row['stems'])) === []) {
                    $out[] = ['from' => $row['from'], 'sentence' => $row['sentence'], 'page' => $row['page'], 'printed_page' => $row['printed_page'], 'pos' => $row['pos'], 'topic' => $row['topic'] ?? ''];
                    break;
                }
            }
            if (count($out) >= 10) {
                break;
            }
        }

        return $out;
    }

    /**
     * Application sentences from the concept's topic and chapter. One that names the concept is a related-concept item. One
     * that only shares several content words with the concept's own text, inside the same topic, is a topic-level item and
     * goes to the teacher to confirm.
     *
     * @param list<string> $parts
     * @param array<string,int> $selfStems
     * @param list<array<string,mixed>> $mentions
     * @return list<array<string,mixed>>
     */
    private function applications(string $name, array $parts, array $selfStems, string $topic, int $pos, array $ctx, array $mentions): array
    {
        $out = [];
        $seen = [];
        foreach ($mentions as $m) {
            if (preg_match(self::APPLICATION, $m['sentence']) === 1 && !$this->isLabelText($m['sentence'])) {
                $seen[$m['sentence']] = true;
                $out[] = ['application_type' => 'Textbook example elsewhere in the chapter', 'application' => $name, 'example' => P::clip($m['sentence'], 400), 'from_concept' => $m['from'], 'page' => $m['page'],
                    'printed_page' => $m['printed_page'], 'relevance' => 'Names this concept', 'basis' => 'Sentence of "' . $m['from'] . '" that names this concept', 'provenance' => 'related_mapped'];
            }
        }
        if (count($selfStems) >= 3) {
            foreach ((array) ($ctx['index'] ?? []) as $row) {
                if ($row['pos'] === $pos || ($row['topic'] ?? '') !== $topic || isset($seen[$row['sentence']]) || preg_match(self::APPLICATION_STRICT, $row['sentence']) !== 1) {
                    continue;
                }
                // Figure text (pyramid labels, "COLD 1 Tundra 6 Desert") is not a sentence a teacher can use as an example.
                if (preg_match_all('/\b\p{Lu}{3,}\b|\b\d{1,2}\s+\p{Lu}/u', $row['sentence']) >= 2) {
                    continue;
                }
                $shared = array_keys(array_intersect_key($selfStems, $row['stems']));
                // It must share three content words and at least one of them from the concept's own name; a sentence about a
                // neighbouring concept (tides, grasslands) is not an application of this one.
                $nameHit = array_intersect($shared, array_keys($this->stems(implode(' ', array_merge([$name], $parts)))));
                if (count($shared) >= 3 && $nameHit !== []) {
                    $seen[$row['sentence']] = true;
                    $out[] = ['application_type' => 'Textbook example in the same topic', 'application' => $name, 'example' => P::clip($row['sentence'], 400), 'from_concept' => $row['from'], 'page' => $row['page'],
                        'printed_page' => $row['printed_page'], 'relevance' => 'Shares words: ' . implode(', ', array_slice($shared, 0, 4)),
                        'basis' => 'Application sentence of "' . $row['from'] . '" in the same topic; it does not name this concept, so it is for the teacher to confirm', 'provenance' => 'related_mapped', 'review' => true];
                }
                if (count($out) >= 6) {
                    break;
                }
            }
        }

        return array_slice($out, 0, 6);
    }

    // ---------------------------------------------------------------- derived sections

    /** @param list<array<string,mixed>> $abilities @return list<array<string,mixed>> */
    private function skills(array $abilities): array
    {
        $map = ['differentiate' => 'Comparison and differentiation', 'explain' => 'Explaining', 'describe' => 'Explaining', 'relate' => 'Making connections between ideas'];
        $out = [];
        foreach ($abilities as $a) {
            $s = $map[$a['verb']] ?? null;
            if ($s !== null && !isset($out[$s])) {
                $out[$s] = ['skill' => $s, 'ability_refs' => [], 'basis' => 'Derived ability: ' . $a['ability'], 'provenance' => 'rule_derived'];
            }
        }

        return array_values($out);
    }

    /** @param list<array<string,mixed>> $abilities @return list<array<string,mixed>> */
    private function objectives(array $abilities): array
    {
        return array_map(static fn ($a) => ['objective' => 'Learners will be able to ' . lcfirst($a['ability']) . '.', 'code' => null,
            'basis' => 'Derived ability: ' . $a['ability'], 'provenance' => 'rule_derived'], $abilities);
    }

    /**
     * One Bloom's item per level actually supported, each naming the abilities that support it and why. The level of a
     * comparison depends on what it asks (two stated features, or three or more), so two comparisons can differ.
     *
     * @param list<array<string,mixed>> $abilities
     * @return list<array<string,mixed>>
     */
    private function blooms(array $abilities): array
    {
        $dokName = ['1' => 'Recall and reproduction', '2' => 'Skills and concepts', '3' => 'Strategic thinking', '4' => 'Extended thinking'];
        $out = [];
        foreach ($abilities as $a) {
            $l = (string) $a['bloom'];
            $out[$l] ??= ['level' => $l, 'dok_level' => (string) $a['dok'], 'dok_description' => $dokName[(string) $a['dok']], 'basis' => '', 'provenance' => 'rule_derived', '_n' => []];
            $out[$l]['_n'][] = $a['level_basis'] . ' (' . lcfirst((string) $a['ability']) . ')';
        }
        foreach ($out as &$o) {
            $o['basis'] = implode('; ', array_slice($o['_n'], 0, 2));
            unset($o['_n']);
        }
        unset($o);

        return array_values($out);
    }

    /**
     * @param list<array<string,mixed>> $abilities
     * @param list<array<string,mixed>> $peers
     * @param list<string> $parts
     * @param array{sentence:string}|null $process
     * @param list<array<string,mixed>> $earlier
     * @return list<array<string,mixed>>
     */
    private function blueprint(string $name, array $abilities, array $peers, array $parts, ?array $process, array $earlier, ?string $definition): array
    {
        $type = ['Remember' => 'Objective question (recall)', 'Understand' => 'Short answer (explain in own words)', 'Analyze' => 'Analytical question'];
        $diff = ['1' => 'Easy', '2' => 'Medium', '3' => 'Hard'];
        $q = [];
        $add = function (string $level, string $dok, string $question, string $basis, string $levelBasis, string $verb) use (&$q, $type, $diff): void {
            $q[] = ['assessment_type' => $type[$level], 'bloom_level' => $level, 'dok_level' => $dok, 'difficulty' => $diff[$dok], 'marks' => null, 'recommended_question' => $question,
                'answer_basis' => $basis, 'level_basis' => $levelBasis, 'verb' => $verb, 'provenance' => 'rule_derived'];
        };
        if ($definition !== null && $definition !== '') {
            $add('Remember', '1', 'Define ' . $this->q($name) . ' as the textbook does.', 'Textbook sentence: "' . P::clip($definition, 160) . '"', 'Restates a definition the textbook gives', 'describe');
        }
        if ($process !== null) {
            $add('Understand', '2', 'Explain the formation or change of ' . $this->q($name) . ' as described in the textbook.', 'Textbook sentence: "' . P::clip($process['sentence'], 160) . '"', 'Explains a cause the textbook states', 'explain');
        }
        if ($peers !== []) {
            $add('Understand', '2', 'Differentiate ' . $this->q($name) . ' from ' . $this->q((string) $peers[0]['name']) . '. Give one difference described in the textbook.', 'Both are covered under the same topic: ' . $this->peerBasis([$peers[0]]), 'Contrasts two features whose characteristics the textbook states separately', 'differentiate');
            if (count($peers) >= 2) {
                $add('Analyze', '2', 'Compare ' . $this->q($name) . ', ' . $this->q((string) $peers[0]['name']) . ' and ' . $this->q((string) $peers[1]['name']) . ' in a table of their features.', 'Peers: ' . $this->peerBasis(array_slice($peers, 0, 2)), 'Organises three features by characteristics the textbook states for each', 'compare');
            }
        } elseif (count($parts) === 2) {
            $add('Understand', '2', 'Differentiate between ' . $parts[0] . ' and ' . $parts[1] . '.', 'The heading names both features', 'Contrasts two features named in one heading', 'differentiate');
        }
        if ($earlier !== []) {
            $add('Understand', '2', 'How is ' . $this->q($name) . ' related to ' . $this->q((string) $earlier[0]['name']) . '?', $earlier[0]['basis'], 'Links this concept to one named in the same passage', 'relate');
        }

        return array_slice($q, 0, 6);
    }

    /** @param list<array<string,mixed>> $peers @param list<string> $parts @param array{sentence:string}|null $process @return list<array<string,mixed>> */
    private function pedagogy(string $name, array $peers, array $parts, ?array $process, ?string $definition, string $topic): array
    {
        $out = [];
        if ($peers !== []) {
            $out[] = ['strategy' => 'Comparison', 'activity' => 'Build a comparison table of ' . $this->q($name) . ' and ' . $this->join(array_slice(array_column($peers, 'name'), 0, 3)) . ' from the textbook definitions; add one feature of each.',
                'why_effective' => 'The textbook describes these features side by side under "' . $topic . '", and each has its own statement to compare.', 'basis' => 'Peer concepts under "' . $topic . '"', 'provenance' => 'rule_derived'];
        } elseif (count($parts) === 2) {
            $out[] = ['strategy' => 'Comparison', 'activity' => 'List what the textbook says about ' . $parts[0] . ' and about ' . $parts[1] . ' side by side and mark what differs.',
                'why_effective' => 'One heading joins two features, so a side-by-side list keeps them apart.', 'basis' => 'The heading names two features', 'provenance' => 'rule_derived'];
        }
        if ($process !== null) {
            $out[] = ['strategy' => 'Sequence', 'activity' => 'Sketch and label the stages described for the formation or change of ' . $this->q($name) . ', quoting the textbook sentence for each stage.',
                'why_effective' => 'The textbook states a cause or process, which a sequence diagram makes visible.', 'basis' => 'Textbook sentence: "' . P::clip($process['sentence'], 120) . '"', 'provenance' => 'rule_derived'];
        }
        if ($definition !== null && $definition !== '') {
            $out[] = ['strategy' => 'Concept card', 'activity' => 'Write the definition of ' . $this->q($name) . ' in own words and check it against the textbook sentence.',
                'why_effective' => 'The textbook gives a definition to check own wording against.', 'basis' => 'Textbook sentence: "' . P::clip($definition, 120) . '"', 'provenance' => 'rule_derived'];
        }

        return $out;
    }

    /**
     * One rubric per assessment question, built from that question's own data: the objective it tests, the textbook words an
     * answer should draw on, and what an answer looks like at four levels. It is a judgement about quality, so it is always
     * offered for the teacher to confirm.
     *
     * @param list<array<string,mixed>> $blueprint
     * @param list<array<string,mixed>> $objectives
     * @param list<array<string,mixed>> $peers
     * @param array{sentence:string}|null $process
     * @param array<string,string> $ownTerms
     * @param list<array<string,mixed>> $confusions
     * @return list<array<string,mixed>>
     */
    private function rubrics(string $name, array $blueprint, array $objectives, array $peers, ?array $process, ?string $definition, array $ownTerms, array $confusions): array
    {
        $out = [];
        $n = $this->q($name);
        $errors = array_values(array_map(static fn ($c) => (string) $c['misconception'], array_slice($confusions, 0, 2)));
        foreach (array_slice($blueprint, 0, 4) as $b) {
            $verb = (string) $b['verb'];
            $objective = '';
            foreach ($objectives as $o) {
                if (str_contains(mb_strtolower($o['objective']), $verb === 'compare' ? 'differentiate' : $verb)) {
                    $objective = (string) $o['objective'];
                    break;
                }
            }
            $terms = [];
            $levels = [];
            $peer = $peers[0] ?? null;
            if ($verb === 'describe') {
                $terms = array_values($this->words((string) $definition));
                $t = $this->termsText($terms);
                $levels = ["Does not say what $n is, or describes something else.", "States only part of the definition" . ($t !== '' ? " (for example one of: $t)." : '.'),
                    "States the definition using the textbook's terms" . ($t !== '' ? " ($t)." : '.'), "States the definition in own words and keeps every key term" . ($t !== '' ? " ($t)" : '') . ' correct.'];
            } elseif ($verb === 'explain' && $process !== null) {
                $terms = array_values($this->words($process['sentence']));
                $t = $this->termsText($terms);
                $levels = ["Repeats the heading only; gives no cause or process for $n.", 'Mentions part of the cause or process without linking it to the result.',
                    'Gives the cause or process as the textbook states it: "' . P::clip($process['sentence'], 110) . '"', 'Gives the cause or process correctly and links each step to its result' . ($t !== '' ? " ($t)." : '.')];
            } elseif ($verb === 'differentiate' && $peer !== null) {
                $terms = array_merge($peer['own_distinct'], $peer['peer_distinct']);
                $own = $this->termsText($peer['own_distinct']);
                $oth = $this->termsText($peer['peer_distinct']);
                $levels = ["Names $n and " . $this->q((string) $peer['name']) . ' but gives no difference.', 'Gives one difference without textbook support.',
                    'Gives at least one correct difference' . ($own !== '' && $oth !== '' ? " ($n: $own; " . $this->q((string) $peer['name']) . ": $oth)." : '.'),
                    'Gives correct differences and supports each with the textbook sentence.'];
            } elseif ($verb === 'compare') {
                $levels = ["Table lists the features without stating what each one is.", 'Table is correct for one of the features only.', 'Table has a correct, textbook-based feature for every item.', 'Table also states a correct difference between each pair of items.'];
            } elseif ($verb === 'differentiate') {
                $levels = ['Names the two features but gives no difference.', 'Gives one difference without textbook support.', 'Gives a correct difference using the textbook sentence.', 'Gives correct differences and says what each feature is.'];
            } elseif ($verb === 'relate') {
                $levels = ['Names the two ideas without a link.', 'States a link without a reason.', 'States a correct link using the textbook sentence.', 'States the link and explains why it holds, using textbook evidence.'];
            }
            if ($levels === []) {
                continue;
            }
            $out[] = ['question' => $b['recommended_question'], 'marks' => null, 'assessment_type' => $b['assessment_type'], 'difficulty' => $b['difficulty'], 'bloom_level' => $b['bloom_level'], 'dok_level' => $b['dok_level'],
                'assessment_objectives' => $objective !== '' ? [$objective] : [],
                'indicative_content' => array_values(array_filter([$terms !== [] ? 'Textbook words to look for: ' . $this->termsText($terms) : '', 'Answer basis: ' . $b['answer_basis']])),
                'level_descriptors' => array_map(static fn ($l, $d) => ['display_label' => $l, 'descriptors' => [$d]], self::LEVEL_NAMES, $levels),
                'common_errors' => $errors, 'basis' => 'Built from assessment question, its objective and the textbook words of this concept; marks are left to the teacher',
                'provenance' => 'rule_derived', 'review' => true];
        }

        return $out;
    }

    /** @param list<string> $terms */
    private function termsText(array $terms): string
    {
        return implode(', ', array_slice(array_values(array_unique($terms)), 0, 5));
    }

    /**
     * Confusion risks from genuine differences: a peer whose own statement differs from this one's. Each item quotes both
     * statements and the words that set them apart, so a teacher can check the difference is real. Hypotheses: review only.
     *
     * @param list<array<string,mixed>> $peers
     * @param list<string> $parts
     * @return list<array<string,mixed>>
     */
    private function confusions(string $name, array $peers, array $parts, string $topic, string $text): array
    {
        $out = [];
        $mine = P::clip((string) (array_values(array_filter(array_map('trim', P::sentences(P::norm($text))), fn ($x) => mb_strlen($x) >= 12))[0] ?? $text), 170);
        $bothDefinedSeparately = count($parts) === 2 && $text !== ''
            && preg_match('/\b' . preg_quote(explode(' ', $parts[0])[0], '/') . '\b.{0,120}\b(?:whereas|while|compared|differs?|opposite|instead|former|latter|called)\b.{0,120}\b' . preg_quote(explode(' ', $parts[1])[0], '/') . '\b/iu', $text) === 1;
        if ($bothDefinedSeparately) {
            $out[] = ['misconception' => 'Learners may treat ' . $parts[0] . ' and ' . $parts[1] . ' as one and the same feature.',
                'statement' => 'The textbook gives one statement for both: "' . $mine . '"',
                'root_cause' => 'The heading joins the two names.', 'correction' => 'Separate what the textbook says about ' . $parts[0] . ' from what it says about ' . $parts[1] . ' before treating them as one.',
                'basis' => 'The heading joins the two names', 'provenance' => 'rule_derived', 'review' => true];
        }
        foreach ($peers as $p) {
            $isTaxonomic = !empty($p['term_pair']) || !empty($p['same_head']);
            if (!$isTaxonomic || count($p['own_distinct']) < 2 || count($p['peer_distinct']) < 2 || count($out) >= 3) {
                continue; // only surface potential confusion between taxonomic/term-card peers
            }
            $out[] = ['misconception' => 'Learners may confuse ' . $this->q($name) . ' with ' . $this->q((string) $p['name']) . '.',
                'statement' => 'The textbook describes them differently: ' . $this->q($name) . ' - "' . $mine . '"; ' . $this->q((string) $p['name']) . ' - "' . $p['first'] . '"',
                'root_cause' => 'Both are presented under "' . $topic . '" (' . $p['why'] . ').',
                'correction' => 'Tell them apart by what the textbook says of each: ' . $this->q($name) . ' - ' . $this->termsText($p['own_distinct']) . '; ' . $this->q((string) $p['name']) . ' - ' . $this->termsText($p['peer_distinct']) . '.',
                'basis' => 'Peer with its own statement; distinguishing words come from the two texts', 'from_concept' => $p['name'], 'provenance' => 'rule_derived', 'review' => true];
        }

        return array_slice($out, 0, 3);
    }

    /** @param list<array<string,mixed>> $peers @param list<array<string,mixed>> $earlier @param list<array<string,mixed>> $mentions @return list<array<string,mixed>> */
    private function relationships(string $name, array $peers, array $earlier, array $mentions, int $pos): array
    {
        $out = [];
        foreach ($peers as $p) {
            $diff = $p['own_distinct'] !== [] && $p['peer_distinct'] !== [] ? ' They differ in what the textbook says of each: ' . $this->termsText($p['own_distinct']) . ' / ' . $this->termsText($p['peer_distinct']) . '.' : '';
            $out[] = ['source_concept' => $name, 'target_concept' => $p['name'], 'relation_type' => 'compared_with', 'description' => 'Peers under the same topic (' . $p['why'] . ').' . $diff, 'basis' => $p['why'], 'provenance' => 'related_mapped'];
        }
        foreach ($earlier as $e) {
            $out[] = ['source_concept' => $name, 'target_concept' => $e['name'], 'relation_type' => 'builds_on', 'description' => $e['basis'] . '.', 'basis' => $e['basis'], 'provenance' => 'related_mapped'];
        }
        $seen = [];
        foreach ($mentions as $m) {
            if (isset($seen[$m['from']])) {
                continue;
            }
            $seen[$m['from']] = true;
            if ($m['pos'] < 0) {
                $out[] = ['source_concept' => $name, 'target_concept' => $m['from'], 'relation_type' => 'introduced_in_topic',
                    'description' => 'The opening text of the topic "' . $m['from'] . '" names this concept: "' . P::clip($m['sentence'], 140) . '"',
                    'basis' => 'Named in the topic introduction', 'provenance' => 'related_mapped'];
                continue;
            }
            $later = $m['pos'] > $pos;
            $out[] = ['source_concept' => $name, 'target_concept' => $m['from'], 'relation_type' => $later ? 'used_in_later_concept' : 'named_in_earlier_concept',
                'description' => ($later ? 'A later concept names this one' : 'An earlier concept already names this one') . ' on p.' . ($m['page'] ?? '?') . ': "' . P::clip($m['sentence'], 140) . '"',
                'basis' => 'Named on p.' . ($m['page'] ?? '?'), 'provenance' => 'related_mapped'];
        }

        return $out;
    }

    /** @param list<string> $items */
    private function join(array $items): string
    {
        $items = array_map(fn ($i) => $this->q((string) $i), array_values($items));
        if (count($items) <= 1) {
            return (string) ($items[0] ?? '');
        }

        return implode(', ', array_slice($items, 0, -1)) . ' and ' . $items[count($items) - 1];
    }

    /** A name that itself contains "and" or a comma is quoted, so it cannot be read as two names. */
    private function q(string $name): string
    {
        return preg_match('/\s(?:and|&)\s|,/iu', $name) === 1 ? '"' . $name . '"' : $name;
    }
}
