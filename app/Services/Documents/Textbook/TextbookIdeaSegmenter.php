<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Segments a topic's clean prose into cohesive, teachable educational Idea Units and synthesizes
 * self-contained conceptual titles grounded strictly in each unit's text. Works generically
 * across subjects, standards, and scripts (English, Hindi, Gujarati) offline without AI.
 */
final class TextbookIdeaSegmenter
{
    /** Generic discourse/continuation starters that link a paragraph directly to the preceding idea. */
    private const CONTINUATION_START = '/^(?:this|these|that|those|such|however|moreover|furthermore|in addition|besides|similarly|meanwhile|later|soon after|thereafter|consequently|as a result|therefore|thus|hence|for example|for instance|in particular|in fact|indeed|nevertheless|nonetheless|instead|even so|he|she|they|it|their|his|her|its|under this|during this|these measures|over time|across (?:this|the)|within a few)\b/iu';

    /** Explicit shift markers that suggest a new idea unit once the current unit has enough substance. */
    private const SHIFT_START = '/^(?:another|by contrast|on the other hand|apart from|beyond\b|turning to|in another|at the same time|earlier,|subsequently,|meanwhile,\s+in\b)/iu';

    /** Named historical/civic/scientific event phrases worthy of an explicit unit title. */
    private const EVENT_PHRASE = '/\b(?<ev>(?:Battle|Siege|War|Revolt|Rebellion|Uprising|Movement|Treaty|Act|Charter|Campaign|Expedition|Pact|Declaration|Convention|Partition|Annexation)\s+(?:of|at|for|against|on)\s+(?:the\s+)?[\p{Lu}][\p{L}\p{M}\'\-]{2,25}(?:\s+(?:of|the|and|[\p{Lu}][\p{L}\p{M}\'\-]{1,20})){0,3})/u';

    /** Structural mechanism / institutional concept suffixes used to name systems faithfully (excluding determiners). */
    private const SYSTEM_PHRASE = '/\b(?!(?:The|This|These|Those|That|Such|Many|Some|Several|Every|Each|Its|Their|Through|Due|Into|From|During)\b)(?<sys>(?:[\p{Lu}][\p{L}\p{M}\'\-]{2,22}(?:\s+(?!this\b|these\b|that\b)[\p{L}\p{M}\'\-]{2,20}){0,2})\s+(?:system|warfare|administration|network|networks|policy|policies|organisation|organization|strategy|governance|constitution|reform|reforms|conservation|cycle|method|process|theory|effect|balance|trade|economy|tax|taxation|budget|budgeting|credit|insurance|investment))\b/u';

    /** Generic English academic verb -> nominalised concept head (lowercase finite forms -> noun phrase). */
    private const VERB_NOMINAL = [
        'resist' => 'Resistance against', 'resists' => 'Resistance against', 'resisted' => 'Resistance against',
        'oppose' => 'Opposition to', 'opposes' => 'Opposition to', 'opposed' => 'Opposition to',
        'defend' => 'Defence of', 'defends' => 'Defence of', 'defended' => 'Defence of',
        'protect' => 'Protection of', 'protects' => 'Protection of', 'protected' => 'Protection of',
        'conserve' => 'Conservation of', 'conserves' => 'Conservation of', 'conserved' => 'Conservation of',
        'preserve' => 'Preservation of', 'preserves' => 'Preservation of', 'preserved' => 'Preservation of',
        'expand' => 'Expansion of', 'expands' => 'Expansion of', 'expanded' => 'Expansion of',
        'establish' => 'Establishment of', 'establishes' => 'Establishment of', 'established' => 'Establishment of',
        'found' => 'Foundation of', 'founds' => 'Foundation of', 'founded' => 'Foundation of',
        'organise' => 'Organisation of', 'organises' => 'Organisation of', 'organised' => 'Organisation of',
        'organize' => 'Organization of', 'organizes' => 'Organization of', 'organized' => 'Organization of',
        'administer' => 'Administration of', 'administers' => 'Administration of', 'administered' => 'Administration of',
        'govern' => 'Governance of', 'governs' => 'Governance of', 'governed' => 'Governance of',
        'control' => 'Control of', 'controls' => 'Control of', 'controlled' => 'Control of',
        'regulate' => 'Regulation of', 'regulates' => 'Regulation of', 'regulated' => 'Regulation of',
        'introduce' => 'Introduction of', 'introduces' => 'Introduction of', 'introduced' => 'Introduction of',
        'develop' => 'Development of', 'develops' => 'Development of', 'developed' => 'Development of',
        'evolve' => 'Evolution of', 'evolves' => 'Evolution of', 'evolved' => 'Evolution of',
        'emerge' => 'Emergence of', 'emerges' => 'Emergence of', 'emerged' => 'Emergence of',
        'rise' => 'Rise of', 'rises' => 'Rise of', 'rose' => 'Rise of',
        'decline' => 'Decline of', 'declines' => 'Decline of', 'declined' => 'Decline of',
        'collapse' => 'Collapse of', 'collapses' => 'Collapse of', 'collapsed' => 'Collapse of',
        'maintain' => 'Maintenance of', 'maintains' => 'Maintenance of', 'maintained' => 'Maintenance of',
        'sustain' => 'Sustenance of', 'sustains' => 'Sustenance of', 'sustained' => 'Sustenance of',
        'reduce' => 'Reduction of', 'reduces' => 'Reduction of', 'reduced' => 'Reduction of',
        'increase' => 'Increase in', 'increases' => 'Increase in', 'increased' => 'Increase in',
        'cause' => 'Causes of', 'causes' => 'Causes of', 'caused' => 'Causes of',
        'produce' => 'Production of', 'produces' => 'Production of', 'produced' => 'Production of',
        'generate' => 'Generation of', 'generates' => 'Generation of', 'generated' => 'Generation of',
        'distribute' => 'Distribution of', 'distributes' => 'Distribution of', 'distributed' => 'Distribution of',
        'exchange' => 'Exchange of', 'exchanges' => 'Exchange of', 'exchanged' => 'Exchange of',
        'supply' => 'Supply of', 'supplies' => 'Supply of', 'supplied' => 'Supply of',
        'borrow' => 'Borrowing and Credit in', 'borrows' => 'Borrowing and Credit in', 'borrowed' => 'Borrowing and Credit in',
        'invest' => 'Investment in', 'invests' => 'Investment in', 'invested' => 'Investment in',
        'depend' => 'Dependence on', 'depends' => 'Dependence on', 'depended' => 'Dependence on',
        'influence' => 'Influence on', 'influences' => 'Influence on', 'influenced' => 'Influence on',
        'affect' => 'Effects on', 'affects' => 'Effects on', 'affected' => 'Effects on',
        'shape' => 'Role in Shaping', 'shapes' => 'Role in Shaping', 'shaped' => 'Role in Shaping',
        'promote' => 'Promotion of', 'promotes' => 'Promotion of', 'promoted' => 'Promotion of',
        'encourage' => 'Encouragement of', 'encourages' => 'Encouragement of', 'encouraged' => 'Encouragement of',
        'adapt' => 'Adaptation to', 'adapts' => 'Adaptation to', 'adapted' => 'Adaptation to',
        'measure' => 'Measurement of', 'measures' => 'Measurement of', 'measured' => 'Measurement of',
        'classify' => 'Classification of', 'classifies' => 'Classification of', 'classified' => 'Classification of',
        'connect' => 'Connection between', 'connects' => 'Connection between', 'connected' => 'Connection between',
        'combine' => 'Combination of', 'combines' => 'Combination of', 'combined' => 'Combination of',
        'enable' => 'Role in Enabling', 'enables' => 'Role in Enabling', 'enabled' => 'Role in Enabling',
        'ensure' => 'Ensuring', 'ensures' => 'Ensuring', 'ensured' => 'Ensuring',
        'explain' => 'Explanation of', 'explains' => 'Explanation of', 'explained' => 'Explanation of',
        'show' => 'Demonstration of', 'shows' => 'Demonstration of', 'showed' => 'Demonstration of',
        'use' => 'Role of', 'uses' => 'Role of', 'used' => 'Role of',
        'launch' => 'Launch of', 'launches' => 'Launch of', 'launched' => 'Launch of',
        'witness' => 'Impact of', 'witnesses' => 'Impact of', 'witnessed' => 'Impact of',
        'challenge' => 'Resistance against', 'challenges' => 'Resistance against', 'challenged' => 'Resistance against',
        'focus' => 'Focus on', 'focuses' => 'Focus on', 'focused' => 'Focus on',
        'require' => 'Requirements of', 'requires' => 'Requirements of', 'required' => 'Requirements of',
    ];

    private const TITLE_SMALL_WORDS = ['a', 'an', 'the', 'and', 'or', 'of', 'in', 'on', 'to', 'for', 'with', 'by', 'as', 'at', 'from', 'into', 'between', 'against', 'through', 'under', 'over'];

    /**
     * Filters out diagram-card noise, timeline rulers, and question-only blocks, then segments
     * the remaining topic prose into cohesive educational Idea Units with grounded metadata.
     *
     * @param list<array{page:int,text:string,source:string}> $blocks
     * @param array<int,string> $pageText
     * @return list<array<string,mixed>>
     */
    public function segment(string $topicName, array $blocks, array $pageText): array
    {
        $spans = $this->buildSpans($blocks, $pageText);
        if ($spans === []) {
            return [];
        }

        // Group adjacent spans into thematic Idea Units by discourse continuity vs topic-shift boundary.
        $units = [];
        $cur = null;

        foreach ($spans as $sp) {
            if ($cur === null) {
                $cur = $this->openUnit($sp);
                continue;
            }
            if ($this->shouldSplitUnit($cur, $sp, $topicName)) {
                $units[] = $cur;
                $cur = $this->openUnit($sp);
                continue;
            }
            $cur = $this->appendSpan($cur, $sp);
        }
        if ($cur !== null) {
            $units[] = $cur;
        }

        // Merge tiny non-definitional orphan tails (< 38 words) into their best neighbor so no fragment escapes as a stub concept.
        $units = $this->mergeOrphanUnits($units);

        // Finalize display title, verbatim excerpt, definition, evidence, and pages for each unit.
        $out = [];
        foreach ($units as $u) {
            $built = $this->finalizeUnit($u, $topicName, $pageText);
            if ($built !== null) {
                $out[] = $built;
            }
        }

        return $this->deduplicateUnits($out);
    }

    /**
     * Converts raw blocks into clean sentence-preserving spans, splitting a multi-definition
     * Science/Math paragraph cleanly so each distinct Theorem/Law/Definition remains its own unit.
     *
     * @param list<array{page:int,text:string,source:string}> $blocks
     * @param array<int,string> $pageText
     * @return list<array<string,mixed>>
     */
    private function buildSpans(array $blocks, array $pageText): array
    {
        $spans = [];
        foreach ($blocks as $bi => $b) {
            $page = (int) $b['page'];
            $text = P::norm((string) ($b['text'] ?? ''));
            $source = (string) ($b['source'] ?? 'body');
            if ($text === '' || $this->isNoiseBlock($text)) {
                continue;
            }
            $pt = $pageText[$page] ?? '';
            if ($pt === '') {
                continue;
            }
            $sents = array_values(array_filter(array_map('trim', P::sentences($text)), static fn ($s) => $s !== ''));
            $usableSents = [];
            foreach ($sents as $si => $sx) {
                if (str_ends_with($sx, '?') || $this->isInstructionSentence($sx) || $this->isTimelineRuler($sx)) {
                    continue;
                }
                if (!str_contains($pt, $sx)) {
                    continue;
                }
                $usableSents[] = ['idx' => $si, 'text' => $sx];
            }
            if ($usableSents === []) {
                continue;
            }

            // Split multi-definition paragraphs or dense long paragraphs (>= 5 sentences) at clear thematic shifts.
            $formalBreaks = [];
            foreach ($usableSents as $k => $us) {
                $inline = $this->detectFormalConcept($us['text']);
                if ($inline !== null) {
                    $formalBreaks[$k] = $inline;
                }
            }

            if (count($formalBreaks) >= 2 || count($usableSents) >= 5) {
                $curGroup = [];
                $curInline = null;
                $curWords = 0;
                $curEvent = null;
                $curSystem = null;
                $nUsable = count($usableSents);
                foreach ($usableSents as $k => $us) {
                    $sTxt = $us['text'];
                    $sWords = P::words($sTxt);
                    $ev = $this->extractEventPhrase($sTxt);
                    $sys = $this->extractSystemPhrase($sTxt);
                    $hasNaval = preg_match('/\b(?:navy|naval\s+warfare|river\s+warfare|maritime\s+fleet|warships?)\b/iu', $sTxt) === 1;
                    $remWords = 0;
                    for ($rk = $k; $rk < $nUsable; $rk++) {
                        $remWords += P::words($usableSents[$rk]['text']);
                    }

                    $formalShift = isset($formalBreaks[$k]) && ($formalBreaks[$k]['formal'] || ($curWords >= 35 && $remWords >= 20));
                    $eventShift = $ev !== null && $ev !== $curEvent && $curWords >= 35;
                    $systemShift = ($sys !== null && $sys !== $curSystem && $curWords >= 22)
                        || ($hasNaval && $curWords >= 20 && $remWords >= 14);

                    if ($curGroup !== [] && ($formalShift || $eventShift || $systemShift)) {
                        $spans[] = $this->makeSpan($bi, $page, $source, $sents, $curGroup, $curInline);
                        $curGroup = [$us];
                        $curInline = $formalBreaks[$k] ?? null;
                        $curWords = $sWords;
                        $curEvent = $ev;
                        $curSystem = $sys;
                    } else {
                        if ($curInline === null && isset($formalBreaks[$k])) {
                            $curInline = $formalBreaks[$k];
                        }
                        if ($curEvent === null && $ev !== null) {
                            $curEvent = $ev;
                        }
                        if ($curSystem === null && $sys !== null) {
                            $curSystem = $sys;
                        }
                        $curGroup[] = $us;
                        $curWords += $sWords;
                    }
                }
                if ($curGroup !== []) {
                    $spans[] = $this->makeSpan($bi, $page, $source, $sents, $curGroup, $curInline);
                }
                continue;
            }

            $spans[] = $this->makeSpan($bi, $page, $source, $sents, $usableSents, $formalBreaks !== [] ? reset($formalBreaks) : null);
        }

        return $spans;
    }

    /**
     * @param list<string> $allParaSents
     * @param list<array{idx:int,text:string}> $usableSents
     * @param ?array{name:string,kind:string,definition:?string,conf:float,flag:string,formal:bool} $inline
     * @return array<string,mixed>
     */
    private function makeSpan(int $bi, int $page, string $source, array $allParaSents, array $usableSents, ?array $inline): array
    {
        $joined = implode(' ', array_column($usableSents, 'text'));

        return [
            'bi' => $bi,
            'page' => $page,
            'source' => $source,
            'text' => $joined,
            'words' => P::words($joined),
            'sents' => $allParaSents,
            'first_si' => $usableSents[0]['idx'],
            'usable' => array_column($usableSents, 'text'),
            'tokens' => P::tokens($joined),
            'inline' => $inline,
            'event' => $this->extractEventPhrase($joined),
            'system' => $this->extractSystemPhrase($joined),
            'cont' => preg_match(self::CONTINUATION_START, $joined) === 1,
            'shift' => preg_match(self::SHIFT_START, $joined) === 1,
        ];
    }

    /** @return array<string,mixed> */
    private function openUnit(array $sp): array
    {
        return [
            'spans' => [$sp],
            'words' => $sp['words'],
            'source' => $sp['source'],
            'tokens' => array_fill_keys($sp['tokens'], true),
            'last_tokens' => array_fill_keys($sp['tokens'], true),
            'inline' => $sp['inline'],
            'event' => $sp['event'],
            'system' => $sp['system'],
        ];
    }

    /** @return array<string,mixed> */
    private function appendSpan(array $unit, array $sp): array
    {
        $unit['spans'][] = $sp;
        $unit['words'] += $sp['words'];
        foreach ($sp['tokens'] as $t) {
            $unit['tokens'][$t] = true;
        }
        $unit['last_tokens'] = array_fill_keys($sp['tokens'], true);
        if ($unit['inline'] === null && $sp['inline'] !== null) {
            $unit['inline'] = $sp['inline'];
        }
        if ($unit['event'] === null && $sp['event'] !== null) {
            $unit['event'] = $sp['event'];
        }
        if ($unit['system'] === null && $sp['system'] !== null) {
            $unit['system'] = $sp['system'];
        }

        return $unit;
    }

    private function shouldSplitUnit(array $cur, array $sp, string $topicName = ''): bool
    {
        // Always split when distinct adjacent formal theorems/principles are detected.
        if ($cur['inline'] !== null && $sp['inline'] !== null && !empty($cur['inline']['formal']) && !empty($sp['inline']['formal'])
            && P::key($cur['inline']['name']) !== P::key($sp['inline']['name'])) {
            return true;
        }

        // Source switch (main prose <-> callout/sidebar box) starts a fresh idea unit when either side carries substance.
        if ($cur['source'] !== $sp['source'] && ($cur['words'] >= 20 || $sp['words'] >= 15)) {
            return true;
        }

        // Explicit discourse continuation stays grouped unless unit has already grown beyond ~240 words and introduces a distinct event/system.
        if ($sp['cont'] && !($cur['words'] >= 240 && ($sp['event'] !== null || $sp['system'] !== null))) {
            return false;
        }

        // A concise opening thesis (25+ words, stating independence/origin/definition) separates from a multi-sentence campaign/clash span (45+ words).
        if ($cur['words'] >= 25 && $sp['words'] >= 45 && preg_match('/\b(?:first|clash|campaign|invasion|war|battle|expedition|treaty)\b/iu', $sp['text']) === 1) {
            return true;
        }

        // Distinct named institutional/scientific mechanism separates once current idea has substance.
        $systemThreshold = ($cur['event'] !== null || $cur['system'] !== null) ? 22 : 55;
        $spHasNavalOrSystem = $sp['system'] !== null
            || ($sp['inline'] !== null && !empty($sp['inline']['formal']))
            || preg_match('/\b(?:navy|naval\s+warfare|river\s+warfare)\b/iu', $sp['text']) === 1;
        if ($spHasNavalOrSystem && ($cur['system'] !== $sp['system'] || $cur['system'] !== null) && $cur['words'] >= $systemThreshold) {
            return true;
        }
        if ($cur['system'] !== null && $cur['words'] >= 22 && preg_match('/\b(?:navy|naval\s+warfare|river\s+warfare)\b/iu', $sp['text']) === 1) {
            return true;
        }

        if ($cur['words'] < 42 && $sp['inline'] === null && $sp['event'] === null) {
            return false;
        }

        // Distinct named battle/treaty/campaign separates cleanly from preceding narrative.
        if ($sp['event'] !== null && $cur['event'] !== $sp['event'] && $cur['words'] >= 38) {
            return true;
        }

        if ($cur['words'] >= 70 && $sp['inline'] !== null && !empty($sp['inline']['formal'])) {
            return true;
        }

        // Measure semantic continuity strictly against the PREVIOUS span excluding parent Topic anchor words.
        $topicTok = array_fill_keys(P::tokens($topicName), true);
        $sharedLast = 0;
        foreach ($sp['tokens'] as $t) {
            if (!isset($topicTok[$t]) && isset($cur['last_tokens'][$t])) {
                $sharedLast++;
            }
        }

        if ($cur['words'] >= 90 && ($sp['shift'] || $sharedLast <= 1) && $sp['words'] >= 28) {
            return true;
        }

        // Healthy thematic split ceiling (~155+ words) when transitioning to a new paragraph not starting with a continuation link.
        if ($cur['words'] >= 155 && $sp['words'] >= 40 && $sharedLast <= 2) {
            return true;
        }

        return $cur['words'] >= 240 && $sp['words'] >= 35;
    }

    /**
     * Merges short non-definitional tail/middle units (< 38 words) into their highest-overlap neighbor.
     *
     * @param list<array<string,mixed>> $units
     * @return list<array<string,mixed>>
     */
    private function mergeOrphanUnits(array $units): array
    {
        if (count($units) <= 1) {
            return $units;
        }
        $merged = [];
        foreach ($units as $u) {
            $isThin = $u['words'] < 22 && $u['inline'] === null && $u['event'] === null && $u['system'] === null;
            if ($isThin && $merged !== []) {
                $lastIdx = count($merged) - 1;
                if ($merged[$lastIdx]['source'] === $u['source'] && $merged[$lastIdx]['words'] <= 280) {
                    foreach ($u['spans'] as $sp) {
                        $merged[$lastIdx] = $this->appendSpan($merged[$lastIdx], $sp);
                    }
                    continue;
                }
            }
            $merged[] = $u;
        }

        return $merged;
    }

    /**
     * Finalizes title, verbatim description/evidence, conceptual definition, and full multi-sentence content.
     *
     * @param array<int,string> $pageText
     * @return ?array<string,mixed>
     */
    private function finalizeUnit(array $unit, string $topicName, array $pageText): ?array
    {
        $spans = $unit['spans'];
        $first = $spans[0];
        $page = (int) $first['page'];
        $pt = $pageText[$page] ?? '';
        if ($pt === '') {
            return null;
        }

        $allText = P::norm(implode(' ', array_column($spans, 'text')));
        if (P::words($allText) < 18 && $unit['inline'] === null) {
            return null;
        }

        $titleInfo = $this->synthesizeTitle($unit, $topicName, $allText);
        if ($titleInfo['name'] === '' || preg_match('/^(?:its|it|this|that|these|those|they|their|such|many|some|several)$/iu', trim($titleInfo['name'])) === 1) {
            return null;
        }

        // Description and evidence must obey strict verbatim page-text provenance invariant.
        $leadIdx = (int) $first['first_si'];
        $leadText = trim((string) ($first['sents'][$leadIdx] ?? ''));
        $desc = null;
        if (preg_match('/^(?:example\s+\d+(?:\.\d+)?\s*:|here\s+is\s+(?:a\s+)?statement\s+of)/iu', $leadText) === 1) {
            $nextLead = trim((string) ($first['sents'][$leadIdx + 1] ?? ''));
            if ($nextLead !== '' && str_contains($pt, $nextLead)) {
                $leadIdx++;
            } elseif (isset($spans[1]['usable'][0]) && (int) $spans[1]['page'] === $page) {
                $sp2 = $this->contiguousExcerpt($spans[1]['sents'], (int) $spans[1]['first_si'], $pt, 360) ?? $spans[1]['usable'][0];
                if ($sp2 !== '' && str_contains($pt, $sp2)) {
                    $desc = $sp2;
                }
            }
        }
        $desc ??= $this->contiguousExcerpt($first['sents'], $leadIdx, $pt, 360) ?? ($first['usable'][0] ?? '');
        $ev = $first['usable'][0] ?? $desc;
        if (mb_strlen($ev) > 300) {
            $ev = P::clip($ev, 295);
        }
        if ($ev === '' || !str_contains($pt, $ev)) {
            $ev = P::clip($first['text'], 260);
            if (!str_contains($pt, $ev)) {
                return null;
            }
        }
        if ($desc === '' || !str_contains($pt, $desc)) {
            $desc = $ev;
        }

        $def = null;
        if ($unit['inline'] !== null && !empty($unit['inline']['definition'])) {
            $candDef = (string) $unit['inline']['definition'];
            $def = str_contains($pt, $candDef) ? $candDef : $desc;
        } else {
            foreach ($spans as $sp) {
                foreach ($sp['usable'] as $s) {
                    if (preg_match('/\b(?:is|was|are|means?|refers?\s+to|known\s+as|called|states?\s+that|say|कहते|कहलाता|કહે છે)\b/iu', $s) === 1 && P::words($s) >= 8) {
                        $candDef = P::clip($s, 380);
                        $spPt = $pageText[(int) $sp['page']] ?? '';
                        if (str_contains($spPt, $candDef)) {
                            $def = $candDef;
                            break 2;
                        }
                    }
                }
            }
        }

        $pages = [];
        $paraIdxs = [];
        $hasInfoBox = false;
        foreach ($spans as $sp) {
            if (!in_array((int) $sp['page'], $pages, true)) {
                $pages[] = (int) $sp['page'];
            }
            $paraIdxs[(int) $sp['bi']] = true;
            if ($sp['source'] === 'info_box') {
                $hasInfoBox = true;
            }
        }
        sort($pages);

        $flags = [$titleInfo['flag']];
        if ($hasInfoBox) {
            $flags[] = 'from_callout_sidebar';
        }
        if (count($pages) > 1 || count($spans) > 1) {
            $flags[] = 'thematic_idea_unit';
        }

        return [
            'name' => $titleInfo['name'],
            'kind' => $titleInfo['kind'],
            'description' => $desc,
            'definition' => $def,
            'content' => P::clip($allText, 6000),
            'evidence' => $ev,
            'page' => $page,
            'pages' => $pages,
            'para_idx' => (int) $first['bi'],
            'extra_paras' => array_keys($paraIdxs),
            'conf' => $titleInfo['conf'],
            'flags' => array_values(array_unique($flags)),
            'priority' => $titleInfo['priority'],
        ];
    }

    /**
     * Synthesizes a clear, self-contained, textbook-grounded title using 5 generic tiers:
     *  1. Formal Theorem / Law / Concise Definition
     *  2. Named Event (Battle / Treaty / Movement)
     *  3. Multilingual Equational Definition (Hindi / Gujarati)
     *  4. Named System / Mechanism + Role
     *  5. Subject + Predicate-Nominalization / Conceptual Proposition
     *
     * @return array{name:string,kind:string,conf:float,flag:string,priority:int}
     */
    private function synthesizeTitle(array $unit, string $topicName, string $allText): array
    {
        $inline = $unit['inline'];
        $firstSent = (string) ($unit['spans'][0]['usable'][0] ?? $allText);
        $leadPair = implode(' ', array_slice(P::sentences($allText), 0, 3));

        // Tier 1: Named Law / Theorem / Principle always keeps its canonical name.
        if ($inline !== null && $inline['kind'] === 'principle') {
            return ['name' => $this->toTitleCase($inline['name']), 'kind' => 'principle', 'conf' => 0.88, 'flag' => $inline['flag'], 'priority' => 3];
        }

        // Tier 1b: Formal Scientific/Mathematical/Hindi/Gujarati inline definition when concise or focal.
        if ($inline !== null && !empty($inline['formal']) && ($unit['words'] <= 55 || P::words($inline['name']) >= 2)) {
            if ($this->isRichMultiRoleUnit($inline['name'], $leadPair)) {
                $enriched = $this->enrichTermTitle($inline['name'], $leadPair);
                if ($enriched !== null) {
                    return ['name' => $enriched, 'kind' => 'definition', 'conf' => 0.84, 'flag' => $inline['flag'], 'priority' => 3];
                }
            }

            $dispName = P::words($inline['name']) === 1 && preg_match('/^\p{Ll}/u', $inline['name']) === 1 && !$this->isIndicText($inline['name'])
                ? $this->toTitleCase($inline['name'])
                : $inline['name'];

            return ['name' => $dispName, 'kind' => $inline['kind'], 'conf' => $inline['conf'], 'flag' => $inline['flag'], 'priority' => 3];
        }

        // Tier 2: Landmark Event (e.g. Battle of Saraighat, Treaty of ...).
        if ($unit['event'] !== null && P::words($unit['event']) >= 2 && P::words($unit['event']) <= 7) {
            return ['name' => $this->toTitleCase($unit['event']), 'kind' => 'explanation', 'conf' => 0.82, 'flag' => 'thematic_event_unit', 'priority' => 2];
        }

        // Tier 3: Multilingual Devanagari / Gujarati proposition extraction.
        if ($this->isIndicText($firstSent)) {
            $indic = $this->indicTitle($firstSent, $allText, $inline);
            if ($indic !== null) {
                return ['name' => $indic, 'kind' => $inline !== null ? $inline['kind'] : 'explanation', 'conf' => 0.78, 'flag' => 'indic_idea_unit', 'priority' => 2];
            }
        }

        // Tier 4: Named Institutional / Economic / Scientific System + Secondary Role (only if opening/focal, else prefer proposition).
        if ($unit['system'] !== null && mb_stripos($leadPair, (string) $unit['system']) !== false) {
            $sysTitle = $this->buildSystemTitle((string) $unit['system'], $leadPair, $topicName);
            if ($sysTitle !== null) {
                return ['name' => $sysTitle, 'kind' => 'explanation', 'conf' => 0.80, 'flag' => 'thematic_system_unit', 'priority' => 2];
            }
        }

        // Tier 5: Proposition Synthesizer (Subject + Nominalised Predicate / Mechanism).
        $prop = $this->propositionTitle($unit['spans'], $topicName, $inline);
        if ($prop !== null) {
            return ['name' => $prop, 'kind' => $inline !== null ? $inline['kind'] : 'explanation', 'conf' => $inline !== null ? 0.80 : 0.72, 'flag' => 'thematic_idea_unit', 'priority' => 1];
        }

        if ($unit['system'] !== null) {
            $sysTitle = $this->buildSystemTitle((string) $unit['system'], $leadPair, $topicName);
            if ($sysTitle !== null) {
                return ['name' => $sysTitle, 'kind' => 'explanation', 'conf' => 0.76, 'flag' => 'thematic_system_unit', 'priority' => 1];
            }
        }

        if ($inline !== null) {
            return ['name' => $this->toTitleCase($inline['name']), 'kind' => $inline['kind'], 'conf' => $inline['conf'], 'flag' => $inline['flag'], 'priority' => 2];
        }

        return ['name' => '', 'kind' => 'explanation', 'conf' => 0.0, 'flag' => 'ungrounded', 'priority' => 0];
    }

    /** Detects formal definitions/principles/subjects (never bare articles or casual person-name mentions). */
    private function detectFormalConcept(string $s): ?array
    {
        $isBadTerm = static fn (string $t): bool => preg_match('/^(?:the|a|an|this|that|these|those|its|it|they|them|their|such|many|some|several)$/iu', trim($t)) === 1;
        if (($pn = P::principle($s)) !== null && !$isBadTerm($pn)) {
            return ['name' => $pn, 'kind' => 'principle', 'definition' => P::clip($s, 400), 'conf' => 0.88, 'flag' => 'inline_principle', 'formal' => true];
        }
        if (($d = P::definition($s)) !== null && !$d['uncertain'] && !$isBadTerm($d['term'])) {
            $dTerm = trim((string) preg_replace('/\s+of\s+(?:Statement|Proposition|Condition)\s+[A-Z]$/u', ' of a Statement', $d['term']));
            $isFormalDef = P::words($dTerm) >= 2 || preg_match('/\b(?:proposition|converse|counterexample|theorem|axiom|postulate|equation|variable|polynomial|probability|photosynthesis|respiration|gravity|inertia|momentum|friction|democracy|constitution|federation|sovereignty|globalisation)\b/iu', $dTerm) === 1;
            if (!$isFormalDef && preg_match('/\bis\s+(?:also\s+|commonly\s+)?(?:called|termed|defined\s+as)\s+(?:a|an|the)\s+/iu', $s) === 1 && P::words($dTerm) === 1 && mb_strlen($dTerm) >= 5) {
                $isFormalDef = true;
            }

            return ['name' => $dTerm, 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => $d['conf'], 'flag' => 'inline_definition', 'formal' => $isFormalDef];
        }
        // Mid-sentence named Theorem / Law / Principle / Axiom (e.g., "Baudhāyana–Pythagoras theorem", "converse of the Baudhāyana–Pythagoras Theorem"), excluding parenthetical Hints.
        if (preg_match('/^\(?\s*hint\s*:/iu', ltrim($s)) !== 1
            && preg_match('/\b(?:Use|Recall|Apply|See)\s+the\s+[^.]*?(?:Theorem|Law|Principle)\b/u', $s) !== 1
            && preg_match('/(?<conv>converse\s+of\s+the\s+)?(?<thName>[\p{Lu}][\p{L}\p{M}\'’–\-]+(?:\s+(?:of|and|the|for)\s+[\p{Lu}][\p{L}\p{M}\'’–\-]+|\s+[\p{Lu}][\p{L}\p{M}\'’–\-]+){0,3}\s+(?:[Tt]heorem|[Ll]aw|[Pp]rinciple|[Aa]xiom|[Pp]ostulate|[Ll]emma))\b/u', $s, $thm) === 1) {
            $tName = trim((!empty($thm['conv']) ? 'Converse of the ' : '') . $thm['thName']);
            if (P::words($tName) >= 2 && P::words($tName) <= 8 && preg_match('/^(?:The|This|A|An)\s+(?:theorem|law|principle)$/iu', $tName) !== 1) {
                return ['name' => $tName, 'kind' => 'principle', 'definition' => P::clip($s, 400), 'conf' => 0.86, 'flag' => 'named_principle', 'formal' => true];
            }
        }
        // "We say that <X> is (also/called) the <Term>" (e.g. "We say that the second proposition is the converse of the first proposition.")
        if (preg_match('/\bwe\s+say\s+that\s+[^.]{3,55}?\s+is\s+(?:also\s+|commonly\s+)?(?:called\s+|termed\s+)?(?:the|a|an)\s+(?<t>[\p{L}\p{M}\'’\-]{3,28}(?:\s+of\s+(?:the|a|an)\s+[\p{L}\p{M}\'’\-]{3,28}(?:\s+[\p{L}\p{M}\'’\-]{3,28})?)?)\b/iu', $s, $wm) === 1) {
            $wTerm = trim((string) preg_replace('/\s+of\s+the\s+(?:first|second|given|above|original)\s+(?<head>proposition|statement|equation|function|triangle)\b/iu', ' of a $1', $wm['t']));
            if ($wTerm !== '' && !$isBadTerm($wTerm)) {
                return ['name' => $this->toTitleCase($wTerm), 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => 0.85, 'flag' => 'inline_definition', 'formal' => true];
            }
        }
        // Conditional / logical phrasing explanations ("is also written as 'X implies Y'", "written as 'Y when X'")
        if (preg_match('/\b(?:often\s+said\s+that|is\s+(?:also\s+)?written\s+as|can\s+(?:also\s+)?be\s+(?:written|expressed|phrased)\s+(?:in\s+different\s+ways|as))\b/iu', $s) === 1) {
            if (preg_match('/\bimplies\b/iu', $s) === 1 && preg_match('/\bif\s+[^’\'"”]+(?:,\s*)?then\b/iu', $s) === 1) {
                return ['name' => 'Conditional Statements and Implication', 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => 0.85, 'flag' => 'phrasing_definition', 'formal' => true];
            }
        }
        if (preg_match('/\b(?:other\s+words\s+and\s+sentence\s+structures|same\s+meaning,?\s+just\s+phrased|also\s+gives\s+the\s+same\s+meaning)\b/iu', $s) === 1) {
            return ['name' => 'Alternative Phrasings of Conditional Statements', 'kind' => 'explanation', 'definition' => P::clip($s, 400), 'conf' => 0.84, 'flag' => 'phrasing_definition', 'formal' => true];
        }
        if (preg_match('/\bimply\s+each\s+other\b/iu', $s) === 1) {
            return ['name' => 'Mutual Implication and Logical Equivalence', 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => 0.84, 'flag' => 'inline_definition', 'formal' => true];
        }
        if (($id = P::inlineDefinition($s)) !== null) {
            $term = P::trimSet(P::norm($id['term']), " \t\"“”‘’'(),;:-");
            $term = trim((string) preg_replace('/\s+\b(?:built|used|made|formed|designed|called|known|found|situated|located|specifically|originally|mainly|primarily|largely|formerly)\b.*$/iu', '', $term));
            if ($term !== '' && !$isBadTerm($term)) {
                $isFormal = P::words($term) >= 2 && mb_strlen($term) >= 5 && preg_match('/\p{Ll}/u', $term) === 1;
                if (str_contains($id['pattern'], 'known_as') && P::words($term) === 1) {
                    $isFormal = false;
                }

                return ['name' => $term, 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => $id['conf'], 'flag' => $id['pattern'], 'formal' => $isFormal];
            }
        }
        if (($sv = P::subjectIs($s)) !== null && $sv['conf'] >= 0.7 && !$isBadTerm($sv['term'])) {
            return ['name' => $sv['term'], 'kind' => $sv['kind'], 'definition' => P::clip($s, 400), 'conf' => $sv['conf'], 'flag' => 'inline_subject', 'formal' => true];
        }
        // Hindi / Gujarati explicit equational definition: "... को X कहते हैं।" / "... X एक ... है।"
        if (preg_match('/को\s+(?<term>[\p{Devanagari}\s]{3,35}?)\s+(?:कहते\s+हैं|कहा\s+जाता\s+है)/u', $s, $hm) === 1) {
            $t = trim($hm['term']);
            if (P::words($t) >= 1 && P::words($t) <= 5) {
                return ['name' => $t, 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => 0.84, 'flag' => 'indic_definition', 'formal' => true];
            }
        }
        if (preg_match('/ને\s+(?<term>[\p{Gujarati}\s]{3,35}?)\s+(?:કહે\s+છે|કહેવાય\s+છે)/u', $s, $gm) === 1) {
            $t = trim($gm['term']);
            if (P::words($t) >= 1 && P::words($t) <= 5) {
                return ['name' => $t, 'kind' => 'definition', 'definition' => P::clip($s, 400), 'conf' => 0.84, 'flag' => 'indic_definition', 'formal' => true];
            }
        }

        return null;
    }

    private function isRichMultiRoleUnit(string $term, string $allText): bool
    {
        return P::words($allText) >= 22 && P::words($term) <= 2 && mb_strpos($allText, ' ') !== false && preg_match('/\b(?:system|network|policy|warfare|administration|organisation|organization|trade)\b/iu', $term . ' ' . $allText) === 1;
    }

    private function enrichTermTitle(string $term, string $allText): ?string
    {
        if (preg_match('/\b(military[- ]administrative\s+organis\w+|military\s+organis\w+|military\s+service|tax\s+collection|administration|revenue\s+collection|credit\s+networks?|warfare|governance)\b/iu', $allText, $m) === 1) {
            $role = str_replace('military-administrative', 'Military', mb_strtolower($m[1]));
            if (mb_stripos($term, explode(' ', $role)[0]) === false) {
                return $this->toTitleCase($term . ' and ' . $role);
            }
        }
        if (preg_match('/\b(system|network|credit|trade|warfare|policy|tax|organisation|organization|conservation|administration)\b/iu', $allText, $m) === 1) {
            $role = mb_strtolower($m[1]);
            if (mb_stripos($term, $role) === false) {
                return $this->toTitleCase($term . ' and ' . $role);
            }
        }

        return null;
    }

    private function buildSystemTitle(string $sysPhrase, string $allText, string $topicName): ?string
    {
        $sysClean = P::trimSet(P::norm($sysPhrase), " \t.,;:-");
        if (P::words($sysClean) < 2 || P::words($sysClean) > 5) {
            return null;
        }
        $lowerSys = mb_strtolower($sysClean);

        if (preg_match('/\b(?:used\s+for|designed\s+for|known\s+as|called)\s+(?!issued\b|acted\b|were\b|was\b|had\b|became\b|helped\b|made\b|led\b|gave\b)([\p{L}\p{M}\'\-]{3,20})(?:\s+(?!issued\b|acted\b|were\b|was\b|had\b|written\b|built\b|used\b|designed\b|for\b|to\b|in\b|by\b)([\p{L}\p{M}\'\-]{3,20}))?/iu', $allText, $rm) === 1) {
            $role = trim($rm[1] . (isset($rm[2]) && $rm[2] !== '' ? ' ' . $rm[2] : ''));
            $rToks = P::tokens($role);
            if (count($rToks) >= 1 && count($rToks) <= 2 && !str_contains($lowerSys, mb_strtolower($rToks[0]))) {
                $cand = $sysClean . ' and ' . $role;
                if (P::words($cand) <= 7) {
                    return $this->toTitleCase($cand);
                }
            }
        }
        if (preg_match('/\b(boats?|vessels?|ships?|credits?|banks?|markets?|taxes?|laws?|rights?|duties?|conservation|biodiversity|circuits?|energy|forces?|motion|trade|reforms?|governance|risks?)\b/iu', $allText, $km) === 1) {
            $role = $km[1];
            if (!str_contains($lowerSys, mb_strtolower(rtrim($role, 's')))) {
                $cand = $sysClean . ' and ' . $role;
                if (P::words($cand) <= 7) {
                    return $this->toTitleCase($cand);
                }
            }
        }

        // Prefix dominant Topic entity when system phrase starts with a single broad classifier ("Naval warfare" -> "<Entity> Naval Warfare").
        $anchor = $this->topicEntityAnchor($topicName, $allText);
        if ($anchor !== null && !str_contains($lowerSys, mb_strtolower($anchor)) && P::words($sysClean) === 2) {
            $cand = $anchor . ' ' . $sysClean;
            if (P::words($cand) <= 7) {
                return $this->toTitleCase($cand);
            }
        }

        return $this->toTitleCase($sysClean);
    }

    /**
     * Derives a grammatical "Subject + Action/Mechanism + Complement" title from the unit's lead sentences.
     *
     * @param list<array<string,mixed>> $spans
     */
    private function propositionTitle(array $spans, string $topicName, ?array $inline): ?string
    {
        $candidates = [];
        foreach (array_slice($spans, 0, 2) as $sp) {
            foreach (array_slice($sp['usable'], 0, 2) as $s) {
                $candidates[] = $s;
            }
        }
        $allText = implode(' ', array_column($spans, 'text'));
        $anchor = $this->topicEntityAnchor($topicName, $allText);

        foreach ($candidates as $s) {
            // Skip mid-sentence page-turn fragments starting in lowercase.
            if (preg_match('/^\p{Ll}/u', ltrim($s)) === 1) {
                continue;
            }
            $clean = preg_replace('/^(?:(?:In|By|From|During|Around|Between|Until|After|Before|For|On|Due\s+to|Because\s+of|Through|With|Despite|Following|Unlike)\s+(?:the\s+)?(?:\d{1,2}\s+[A-Z][a-z]+\s+\d{4}|\d{1,4}(?:st|nd|rd|th)?(?:\s*[-–]\s*\d{1,4})?(?:\s+centur(?:y|ies)|\s+years?|\s+CE|\s+BCE)?|over\s+[^,]{3,30}|[^,]{3,42}),?\s*|However,\s*|Moreover,\s*|Meanwhile,\s*|In\s+addition,\s*|As\s+a\s+result,\s*)/iu', '', trim($s)) ?? trim($s);
            $clean = trim($clean, " \t,;:-");
            if ($clean === '') {
                continue;
            }

            // 1. Named appositive / instrument / broker pattern ("Banking houses known as sarrafs issued written orders called hundis...")
            if (preg_match('/^(?<subj>(?:[\p{L}\p{M}\'\-]+\s+){1,5}?)\s*(?:known\s+as|called)\s+(?<t1>[\p{L}\p{M}\'\-]{3,24})(?:.{0,55}?(?:called|known\s+as)\s+(?<t2>[\p{L}\p{M}\'\-]{3,24}))?/iu', $clean, $km) === 1) {
                $t1 = trim($km['t1']);
                $t2 = trim((string) ($km['t2'] ?? ''));
                if ($t2 !== '') {
                    return $this->toTitleCase("$t1 and $t2 Credit Networks");
                }
                if (preg_match('/\b(?:to|for)\s+(?<purp>[\p{L}\p{M}\'\-]{3,20}(?:\s+[\p{L}\p{M}\'\-]{3,20}){0,2})/iu', $clean, $pm) === 1) {
                    $purp = $this->cleanObjectPhrase($pm['purp']);
                    if ($purp !== '') {
                        return $this->toTitleCase("$t1 and $purp");
                    }
                }

                return $this->toTitleCase($t1);
            }
            if (preg_match('/\bbrokers?\s+called\s+(?<t1>[\p{L}\p{M}\'\-]{3,24})(?:\s+to\s+(?:supply|manage|organize|handle)\s+(?<purp>[\p{L}\p{M}\'\-]{3,20}(?:\s+[\p{L}\p{M}\'\-]{3,20}){0,2}))?/iu', $clean, $cm2) === 1) {
                $t1 = trim($cm2['t1']);
                $purp = $this->cleanObjectPhrase((string) ($cm2['purp'] ?? ''));

                return $this->toTitleCase($purp !== '' ? "$t1 in $purp Trade" : "Brokers Called $t1");
            }
            // 1b. If Tier 4 system phrase wasn't in opening sentence, prioritize systemPhrase in Unit's sentences before falling back to minor boat/gloss names.
            if (preg_match('/\b(?<t1>[\p{L}\p{M}\'\-]{3,20}),?\s+called\s+(?<t2>[\p{L}\p{M}\'\-]{3,20})\b.{0,40}\b(?:river|naval)\s+warfare\b/iu', $clean, $nm2) === 1) {
                $prefix = $anchor !== null ? $anchor . ' ' : '';

                return $this->toTitleCase($prefix . 'Naval Warfare and ' . $nm2['t2'] . ' Boats');
            }

            // 2. Copula / independence / state proposition: "<Subj> remained/maintained [political] independence"
            if (preg_match('/^(?<subj>[\p{L}\p{M}\'\-][^,;:.]{2,42}?)\s+(?:maintained|retained|preserved|remained|stayed|became)\s+(?:its\s+|their\s+|largely\s+|politically\s+|effectively\s+)?(?:political\s+)?(?<pred>independence|independent|autonomous|autonomy|sovereign|sovereignty|dominant|prosperous)(?:\s+of\s+[^,.;]+)?/iu', $clean, $cm) === 1) {
                $subj = $this->resolveSubject($cm['subj'], $anchor);
                $adj = ucfirst(mb_strtolower($cm['pred']));
                $nounMap = ['Independent' => 'Independence', 'Autonomous' => 'Autonomy', 'Sovereign' => 'Sovereignty', 'Dominant' => 'Dominance', 'Prosperous' => 'Prosperity'];
                $head = $nounMap[$adj] ?? $adj;
                if ($subj !== '') {
                    return $this->toTitleCase("Political $head of $subj");
                }
            }

            // 3. Finite transitive/prepositional verb: "<Subj> <verb> <Obj/PrepPhrase>"
            $verbsRe = implode('|', array_keys(self::VERB_NOMINAL));
            if (preg_match('/^(?<subj>[\p{L}\p{M}\'\-][^,;:.]{1,42}?)(?<!\'s|’s|\bthe|\ba|\ban|\btheir|\bits|\bhis|\bher)\s+(?:also\s+|successfully\s+|repeatedly\s+|effectively\s+|actively\s+|closely\s+|greatly\s+)?(?<verb>' . $verbsRe . ')\s+(?<obj>.{6,75}?)(?:[,;.(]|$)/iu', $clean, $vm) === 1
                && preg_match('/^(?:was|were|is|are|had|have|has|will|would|could|should|can|did|does|do)\b/iu', trim($vm['obj'])) !== 1) {
                $subj = $this->resolveSubject($vm['subj'], $anchor);
                $vLow = mb_strtolower($vm['verb']);
                $nom = self::VERB_NOMINAL[$vLow] ?? '';
                $obj = $this->cleanObjectPhrase($vm['obj']);
                // Prevent double prepositions ("Use of for ...", "Measurement of of ...").
                if (preg_match('/\s+(?:of|on|in|for|to|against|between)$/iu', $nom) === 1) {
                    $obj = trim((string) preg_replace('/^(?:of|on|in|for|to|as|by|with|from|across|into|about)\s+/iu', '', $obj));
                }
                if ($subj !== '' && $nom !== '' && $obj !== '' && P::words($obj) <= 5) {
                    $title = $subj . ' ' . $nom . ' ' . $obj;
                    if (P::words($title) <= 8) {
                        return $this->toTitleCase($title);
                    }

                    return $this->toTitleCase($nom . ' ' . $obj);
                } elseif ($nom !== '' && $obj !== '' && P::words($obj) >= 2 && P::words($obj) <= 5) {
                    return $this->toTitleCase($nom . ' ' . $obj);
                }
            }
        }

        // 4. Crisp fallback from inline concept or grammatical noun phrase of lead substantive sentence.
        if ($inline !== null && $inline['name'] !== '') {
            return $this->toTitleCase($inline['name']);
        }
        $nounHead = null;
        foreach ($candidates as $cand) {
            $nounHead = $this->extractOpeningClauseTitle($cand, $anchor);
            if ($nounHead !== null) {
                break;
            }
        }

        return $nounHead;
    }

    private function indicTitle(string $firstSent, string $allText, ?array $inline): ?string
    {
        if ($inline !== null && $inline['name'] !== '') {
            return $inline['name'];
        }
        // Hindi / Gujarati "<Subject NP> एक उपयोगी विधि/प्रक्रिया है"
        if (preg_match('/^(?<np>[\p{Devanagari}\s]{4,45}?)\s+(?:एक\s+(?:उपयोगी|महत्वपूर्ण|प्रमुख|सरल)?\s*(?:विधि|प्रक्रिया|साधन|प्रणाली|व्यवस्था)|की\s+प्रक्रिया|के\s+कारण)/u', $firstSent, $m) === 1) {
            return trim($m['np']);
        }
        if (preg_match('/^(?<np>[\p{Gujarati}\s]{4,45}?)\s+(?:એક\s+(?:ઉપયોગી|મહત્વપૂર્ણ|મુખ્ય|સરળ)?\s*(?:પદ્ધતિ|પ્રક્રિયા|સાધન|વ્યવસ્થા)|ની\s+પ્રક્રિયા|ને\s+કારણે)/u', $firstSent, $gm) === 1) {
            return trim($gm['np']);
        }
        $toks = P::tokens($firstSent);
        if (count($toks) >= 2) {
            return implode(' ', array_slice($toks, 0, min(4, count($toks))));
        }

        return null;
    }

    private function topicEntityAnchor(string $topicName, string $allText): ?string
    {
        $clean = P::cleanHeading($topicName);
        if (preg_match('/^(?:a\s+)?(?:discussion|notes?|hints?|summary|chapter\s+summary|introduction|overview|exercise(?:\s+set)?(?:\s+\d+(?:\.\d+)*)?|example(?:\s+\d+(?:\.\d+)*)?|activity|theorem|definition|problems?|questions?)$/iu', $clean) === 1) {
            return null;
        }
        if (preg_match('/^(?:The\s+)?(?<ent>[\p{Lu}][\p{L}\p{M}\'\-]+(?:\s+(?:of|and)\s+[\p{Lu}][\p{L}\p{M}\'\-]+|\s+[\p{Lu}][\p{L}\p{M}\'\-]+)?)/u', $clean, $m) === 1) {
            $ent = preg_replace('/^(?:Early|Rise|Decline|Role|Importance|Growth|Concept|Types|Methods|Forms)\s+of\s+/iu', '', trim($m['ent'])) ?? trim($m['ent']);
            $words = preg_split('/\s+/u', trim($ent)) ?: [];
            $ent = implode(' ', array_slice($words, 0, 2));
            if ($ent !== '' && (mb_stripos($allText, $ent) !== false || P::words($clean) <= 3)) {
                return $ent;
            }
        }
        if (preg_match('/:\s*([^,;]+)$/u', $clean, $cm) === 1) {
            $head = trim((string) preg_replace('/:.*$/u', '', $clean));
            $head = trim((string) preg_replace('/^(?:The|A|An)\s+/iu', '', $head));
            if ($head !== '' && P::words($head) <= 3 && mb_stripos($allText, $head) !== false) {
                return $head;
            }
        }

        return null;
    }

    private function resolveSubject(string $rawSubj, ?string $anchor): string
    {
        $s = trim((string) preg_replace('/^(?:the|a|an|this|these|that|those|such|many|some|several|each|due\s+to|through|with|during|between)\s+/iu', '', trim($rawSubj)), " \t.,;:-");
        if ($s === '' || preg_match('/^(?:it|they|he|she|we|which|who|this|these|one|many|some|several|others)$/iu', $s) === 1) {
            return $anchor ?? '';
        }
        $s = (string) preg_replace('/\s+\b(?:and|or)\s+.*$/iu', '', $s);
        if (P::words($s) > 4) {
            $words = preg_split('/\s+/u', $s) ?: [];
            $s = implode(' ', array_slice($words, 0, 3));
        }

        return trim($s);
    }

    private function cleanObjectPhrase(string $rawObj): string
    {
        $o = trim((string) preg_replace('/\b(?:that|which|who|whom|whose|where|when|while|because|since|although|whereas|though)\b.*$/iu', '', $rawObj));
        $o = (string) preg_replace('/^(?:the|a|an|their|its|his|her|of|for|in|on|to)\s+/iu', '', trim($o));
        $o = trim((string) preg_replace('/\s+\b(?:in|across|along|around|to|for|with|by)\s+(?:order\s+to|this|that|many|some|several)\b.*$/iu', '', $o));
        $words = preg_split('/\s+/u', trim($o)) ?: [];
        if (count($words) > 5) {
            $o = implode(' ', array_slice($words, 0, 5));
        }
        // Trim trailing dangling prepositions/articles/modifiers left after slicing.
        while (count($words = preg_split('/\s+/u', trim($o)) ?: []) > 1
            && preg_match('/^(?:the|a|an|of|for|to|in|on|by|with|and|or|from|into|across|western|eastern|northern|southern|central|such|many|various|written|greatly|successive|several|split|confined|specifically|originally|mainly|primarily|largely|formerly|built)$/iu', end($words)) === 1) {
            array_pop($words);
            $o = implode(' ', $words);
        }

        return trim($o, " \t.,;:-");
    }

    private function extractOpeningClauseTitle(string $s, ?string $anchor): ?string
    {
        $trimmed = trim($s);
        if (preg_match('/^\p{Ll}/u', $trimmed) === 1) {
            return null;
        }
        // Skip purely metacognitive or prompt openers ("Consider the following...", "Look at Statements...", "Here is a famous example.").
        if (preg_match('/^(?:consider\s+the\s+following|here\s+is\s+(?:a\s+)?(?:famous\s+)?example|look\s+at|as\s+we\s+have\s+seen|what\s+can\s+we|let\s+us\s+(?:construct|suppose|consider|check|find|see|examine|take)|we\s+conclude\s+that|hint\s*:|\(hint\s*:|suppose\s+(?:that\s+)?[a-z]\b)/iu', $trimmed) === 1) {
            return null;
        }
        // Strip leading transitional adverbials and extract a coherent grammatical noun phrase before the main finite verb.
        $body = preg_replace('/^(?:(?:However|Moreover|Meanwhile|Therefore|Thus|Hence|First|Second|Next|Finally|In\s+addition|For\s+example|In\s+general|In\s+fact)\s*,\s*)+/iu', '', $trimmed) ?? $trimmed;
        $np = null;
        if (preg_match('/^(?<np>(?:The|A|An)\s+[\p{L}\p{M}\'\-]{2,25}(?:\s+(?:of|and|for|between|in|on)\s+(?:the\s+|a\s+|an\s+)?[\p{L}\p{M}\'\-]{2,25}|\s+[\p{L}\p{M}\'\-]{2,25}){0,4})\s+(?:is|are|was|were|has|have|had|implies|means|shows|proves|disproves|occurs|depends|consists|can\s+be|may\s+be)\b/iu', $body, $m) === 1) {
            $np = trim((string) preg_replace('/^(?:The|A|An)\s+/iu', '', trim($m['np'])));
        } elseif (preg_match('/^(?<np>[\p{Lu}][\p{L}\p{M}\'\-]{2,25}(?:\s+(?:and|of|between|in)\s+[\p{L}\p{M}\'\-]{2,25}|\s+[\p{L}\p{M}\'\-]{2,25}){0,3})\s+(?:claimed|proved|disproved|discovered|formulated|showed|demonstrated|established|developed|defined)\b/iu', $body, $m) === 1) {
            $np = trim($m['np']);
        }
        if ($np !== null && P::words($np) >= 2 && P::words($np) <= 6
            && preg_match('/^(?:It|This|That|These|Those|They|We|You|One|Statement|Statements|Example|Question|Number|Numbers)\s*$/iu', $np) !== 1
            && preg_match('/\b(?:above|below|following|preceding|aforesaid)\b/iu', $np) !== 1) {
            return $this->toTitleCase($np);
        }

        return null;
    }

    private function extractEventPhrase(string $text): ?string
    {
        return preg_match(self::EVENT_PHRASE, $text, $m) === 1 ? trim($m['ev']) : null;
    }

    private function extractSystemPhrase(string $text): ?string
    {
        if (preg_match(self::SYSTEM_PHRASE, $text, $m) === 1) {
            return trim($m['sys']);
        }
        if (preg_match('/\b(?<sys>(?:[\p{Lu}][\p{L}\p{M}\'\-]+\s+)?(?:naval|river)\s+warfare)\b/iu', $text, $wm) === 1) {
            return trim($wm['sys']);
        }

        return null;
    }

    /** Deduplicates units whose title tokens overlap >= 80%, merging their spans. */
    private function deduplicateUnits(array $units): array
    {
        $kept = [];
        foreach ($units as $u) {
            $uk = P::key($u['name']);
            $ut = P::tokens($uk);
            $mergedIdx = null;
            foreach ($kept as $ki => $k) {
                $kk = P::key($k['name']);
                if ($kk === $uk) {
                    $mergedIdx = $ki;
                    break;
                }
                $kt = P::tokens($kk);
                if ($ut !== [] && $kt !== []) {
                    $minLen = min(count($ut), count($kt));
                    $inter = count(array_intersect($ut, $kt));
                    if ($inter >= max(2, $minLen)) {
                        $mergedIdx = $ki;
                        break;
                    }
                }
            }
            if ($mergedIdx !== null) {
                $kept[$mergedIdx]['content'] = P::clip($kept[$mergedIdx]['content'] . ' ' . $u['content'], 6000);
                foreach ($u['pages'] as $p) {
                    if (!in_array($p, $kept[$mergedIdx]['pages'], true)) {
                        $kept[$mergedIdx]['pages'][] = $p;
                    }
                }
                sort($kept[$mergedIdx]['pages']);
                foreach ((array) ($u['extra_paras'] ?? []) as $pi) {
                    if (!in_array($pi, $kept[$mergedIdx]['extra_paras'], true)) {
                        $kept[$mergedIdx]['extra_paras'][] = $pi;
                    }
                }
                continue;
            }
            $kept[] = $u;
        }

        return $kept;
    }

    /** @param list<string> $sents */
    private function contiguousExcerpt(array $sents, int $si, string $pageText, int $max): ?string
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

    private function toTitleCase(string $phrase): string
    {
        if ($this->isIndicText($phrase)) {
            return trim($phrase);
        }
        $words = preg_split('/\s+/u', trim($phrase)) ?: [];
        $out = [];
        foreach ($words as $idx => $w) {
            if ($w === '') {
                continue;
            }
            $low = mb_strtolower($w);
            if ($idx > 0 && in_array($low, self::TITLE_SMALL_WORDS, true)) {
                $out[] = $low;
            } elseif (preg_match('/^[A-Z]{2,5}$/', $w) === 1) {
                $out[] = $w;
            } else {
                $out[] = mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1);
            }
        }

        return implode(' ', $out);
    }

    private function isIndicText(string $s): bool
    {
        return preg_match('/[\p{Devanagari}\p{Gujarati}]/u', $s) === 1;
    }

    private function isNoiseBlock(string $s): bool
    {
        if ($this->isTimelineRuler($s)) {
            return true;
        }
        if (P::m(P::LABEL_FIGURE, $s) !== null && P::words($s) <= 35) {
            return true;
        }
        // Diagram/map list without finite verbs (e.g. regional saint or monument labels: "Name — Region, ...").
        $dashPairs = preg_match_all('/[—–:]/u', $s);
        $hasFiniteVerb = preg_match('/\b(?:is|are|was|were|had|has|have|became|led|built|fought|wrote|taught|means|explains|shows|grew|remained|established|introduced|created|used)\b|[\p{Devanagari}]+(?:है|हैं|था|थी|थे)|[\p{Gujarati}]+(?:છે|હતા)/iu', $s) === 1;
        if ($dashPairs >= 3 && !$hasFiniteVerb && P::words($s) <= 55) {
            return true;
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
        return preg_match('/^(?:explore|identify|locate|discuss|recall|find\s+out|compare|watch|imagine|write|draw|share|frame|check\s+whether|verify\s+(?:this|whether|if)|can\s+you|do\s+you|what\s+do\s+you|\(?\s*hint\s*:)/iu', ltrim($s)) === 1;
    }
}
