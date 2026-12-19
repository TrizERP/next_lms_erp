<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Rule-based, fully offline textbook structure builder.
 *
 * Input: the pdf-engine result (schema scholar.pdf-extraction 1.2.0). Output: chapters, topics, subtopics and
 * concepts, every one carrying a page and a verbatim `evidence` quote. No database, no network, no AI.
 *
 * Page text (the thing evidence is verified against): the whitespace-normalised block texts of the page joined
 * with one space, followed by the table cell texts. See pageTexts(). Every emitted item is checked with
 * str_contains() against it; an item that fails is moved to the chapter's `flagged` list, never kept.
 *
 * Pipeline (all passes are linear in the number of blocks):
 *  1. ingest blocks, 2. strip page numbers and repeating headers/footers, 3. detect chapters (TOC, then
 *  "Chapter N" headings, then "N. Title" headings, else one chapter), 4. per chapter: headings -> topics /
 *  subtopics (numbering 1.1 / 1.1.1, then heading size, then order), paragraphs -> concepts.
 *
 * Concept confidence (rule based, 0..1; below 0.6 sets needs_review):
 *   definition by "defined as / refers to / is called / को ... कहते हैं / ને ... કહે છે"  0.85
 *   "we call ..." or "... कहलाता है" (term boundary guessed)                               0.55 / 0.60
 *   law / principle / theorem with "states"                                                  0.85
 *   labelled Definition / Theorem / Law                                                      0.85
 *   term with definition in a key-term list                                                  0.80
 *   term without definition                                                                  0.55
 *   example / activity (labelled)                                                            0.80
 *   table with a caption                                                                     0.75
 *   stand-alone formula 0.70 (+0.10 with an introducing sentence); formula inside a sentence 0.65
 *   numbered paragraph "2.3 text ..."                                                        0.60
 *   summary point                                                                            0.60 (0.50 when placed by position only)
 *   "X is a / the ..." explanation                                                           0.50
 *   modifiers: -0.15 evidence over 300 chars, -0.10 term over 5 words, -0.20 name not in evidence,
 *   -0.15 page marked for review by the engine, +0.10 reinforced by a summary / glossary entry (max 1.0).
 *
 * Output deviations from the contract: concepts and chapters carry a few extra keys (chapter `stats`,
 * `printed_number` is a string, document `source_sha256`); nothing is removed.
 */
final class TextbookStructureBuilder
{
    public const METHOD = 'textbook-rules-v1';
    public const METHOD_HEADINGS = 'textbook-headings-v1';

    private const SKIP_TYPES = ['page_number', 'pagenumber', 'header', 'footer'];
    private const OPAQUE_TYPES = ['table', 'figure', 'image', 'footnote', 'formula_image'];
    private const MAX_CONCEPTS_PER_BLOCK = 5;

    /** @var list<array<string,mixed>> */
    private array $items = [];
    /** @var array<int,string> */
    private array $pageText = [];
    /** @var array<int,bool> pages that have any kept content */
    private array $pageHasText = [];
    /** @var array<int,list<list<string>>> first rows of tables per page */
    private array $tableRows = [];
    /** @var array<int,bool> */
    private array $reviewPages = [];
    /** @var array<int,bool> pages whose text layer the engine rates reliable */
    private array $trustedTextPages = [];
    /** @var array<int,bool> pages where the engine selected OCR over the PDF text layer */
    private array $ocrSelectedPages = [];
    private int $pageCount = 0;
    /** @var array<int,int> page => first kept item index */
    private array $pageFirst = [];
    private float $reviewThreshold = 0.6;
    private int $maxFlagged = 150;
    /** @var array<string,bool> normalised running header / footer texts removed from the body */
    private array $furniture = [];
    /** @var array<string,mixed> */
    private array $layoutProfile = [];
    /** @var list<array{title:string,pg:int}> back matter named in the contents ("Image Credits 150") */
    private array $tocTail = [];
    /** @var list<int> item indexes where that back matter starts in the body */
    private array $tocEnds = [];
    /** Absolute page minus printed page, from the contents; null when no contents page was matched. */
    private ?int $printedOffset = null;

    /**
     * @param array<string,mixed> $engine decoded engine JSON
     * @param array<string,mixed> $options review_threshold (0.6), max_flagged (150), fallback_title
     * @return array<string,mixed>
     */
    public function build(array $engine, array $options = []): array
    {
        $this->reset();
        $this->reviewThreshold = (float) ($options['review_threshold'] ?? 0.6);
        $this->maxFlagged = (int) ($options['max_flagged'] ?? 150);
        // 'headings' (default): chapter -> topic -> concept straight from the textbook's headings.
        // 'mined': the older rule-based concept mining (definitions, terms ...), kept for comparison and old tests only.
        $headingsOnly = (string) ($options['hierarchy'] ?? 'headings') !== 'mined';

        $this->ingest($engine);
        $this->stripRunning();
        $this->mergeBroken();
        foreach ($this->items as $i => $it) {
            $this->pageFirst[$it['p']] ??= $i;
        }

        $phase = is_callable($options['on_phase'] ?? null) ? $options['on_phase'] : static function (string $p): void {
        };
        $phase('chapters');
        [$starts, $skip, $ends, $docWarnings] = $this->detectChapters();
        if (!empty($options['single_chapter_id'])) {
            $selected = (int) $options['single_chapter_id'];
            $chapterName = trim((string) ($options['single_chapter_name'] ?? ''));
            if (count($starts) > 1 && $chapterName !== '') {
                $bestIndex = null;
                $bestScore = 0.0;
                foreach ($starts as $candidateIndex => $candidate) {
                    $score = TextbookNames::similarity((string) ($candidate['name'] ?? ''), $chapterName);
                    if ($score > $bestScore) { $bestScore = $score; $bestIndex = $candidateIndex; }
                }
                if ($bestIndex !== null && $bestScore >= 0.65) {
                    $candidate = $starts[$bestIndex];
                    $next = $starts[$bestIndex + 1] ?? null;
                    $candidate['selected_chapter_id'] = $selected;
                    $candidate['scope_to_idx'] = $next['idx'] ?? count($this->items);
                    $candidate['scope_page_to'] = $next !== null
                        ? max((int) $candidate['page'], (int) $next['page'] - ((int) $next['page'] > (int) $candidate['page'] ? 1 : 0))
                        : $this->pageCount;
                    $starts = [$candidate];
                    $skip = [];
                    for ($k = 0; $k < (int) ($candidate['consume'] ?? 0); $k++) $skip[(int) $candidate['idx'] + $k] = true;
                    $ends = [];
                    $docWarnings = [];
                } else {
                    $starts = [[
                        'idx' => 0, 'page' => $this->items[0]['p'] ?? 1, 'number' => null, 'name' => $chapterName,
                        'source' => 'selected_chapter_mismatch', 'consume' => 0,
                        'warnings' => ['No detected chapter title matches the selected curriculum chapter; review before storing.'],
                        'selected_chapter_id' => $selected, 'scope_to_idx' => 0, 'scope_page_to' => $this->items[0]['p'] ?? 1,
                    ]];
                    $skip = [];
                    $ends = [];
                    $docWarnings = ['The PDF contains multiple detected chapters but none matches the selected curriculum chapter.'];
                }
            } elseif (count($starts) === 1 && $chapterName !== '') {
                $detectedName = trim((string) ($starts[0]['name'] ?? ''));
                if ($detectedName === '') {
                    $detectedName = (string) ($this->firstHeadingText((int) $starts[0]['idx'], count($this->items)) ?? '');
                }
                $score = $detectedName !== '' ? TextbookNames::similarity($detectedName, $chapterName) : 0.0;
                $starts[0]['selected_chapter_id'] = $selected;
                if ($score >= 0.65) {
                    $starts[0]['name'] = $chapterName;
                    $starts[0]['consume_opener'] = true;
                    if (($starts[0]['warnings'][0] ?? '') === 'No chapter headings were found; the whole document is treated as one chapter.') {
                        $starts[0]['warnings'] = [];
                        $docWarnings = [];
                    }
                } elseif ($detectedName === '') {
                    // Single unheaded chapter PDF without an explicit chapter title banner: keep the whole PDF under the selected chapter.
                    $starts[0]['name'] = $chapterName;
                } else {
                    // Single-chapter PDF: keep the full chapter content under the selected curriculum chapter,
                    // preserve the mismatch warning, and require human review before storing.
                    $starts[0]['warnings'][] = 'The detected chapter title does not match the selected curriculum chapter; review before storing.';
                    $docWarnings[] = 'The detected chapter title does not match the selected curriculum chapter.';
                }
            } elseif ($starts === [] && $this->items !== []) {
                $firstHeading = $this->firstHeadingText(0, count($this->items));
                $skip = [];
                if ($firstHeading !== null && $chapterName !== '' && TextbookNames::similarity($firstHeading, $chapterName) >= 0.65) {
                    foreach ($this->items as $itemIndex => $item) {
                        if ($item['x'] === $firstHeading) { $skip[$itemIndex] = true; break; }
                    }
                }
                $starts = [[
                    'idx' => 0, 'page' => $this->items[0]['p'], 'number' => null, 'name' => $chapterName,
                    'source' => 'selected_curriculum_chapter', 'consume' => 0, 'warnings' => [], 'selected_chapter_id' => $selected,
                ]];
            }
        }
        $phase('topics');
        $states = [];
        $nStarts = count($starts);
        $lastPage = $this->pageCount;
        for ($c = 0; $c < $nStarts; $c++) {
            $s = $starts[$c];
            $from = $s['idx'];
            $to = isset($s['scope_to_idx']) ? (int) $s['scope_to_idx'] : ($c + 1 < $nStarts ? $starts[$c + 1]['idx'] : count($this->items));
            $pageFrom = $s['page'];
            if ($c + 1 < $nStarts) {
                $pageTo = max($pageFrom, $starts[$c + 1]['page'] - ($starts[$c + 1]['page'] > $pageFrom ? 1 : 0));
            } else {
                $pageTo = isset($s['scope_page_to']) ? max($pageFrom, (int) $s['scope_page_to']) : $lastPage;
            }
            // Back matter (index, appendix ...) ends the chapter it follows.
            foreach ($ends as $e) {
                if ($e >= $from && $e < $to) {
                    $to = $e;
                    $pageTo = min($pageTo, max($pageFrom, $this->items[$e]['p'] - ($this->isFirstOnPage($e) ? 1 : 0)));
                    break;
                }
            }
            $states[] = $this->prepareChapter($c + 1, $s, $from, $to, $pageFrom, $pageTo, $skip);
            if (!empty($s['selected_chapter_id']) && isset($states[array_key_last($states)])) {
                $states[array_key_last($states)]['selected_chapter_id'] = (int) $s['selected_chapter_id'];
            }
        }
        $phase('concepts');
        $miner = new TextbookConceptMiner($this->reviewThreshold);
        $generic = $this->genericTermsFromItems($states, $miner);
        $chapters = [];
        if ($headingsOnly) {
            // Hybrid extraction: explicit headings + bounded callouts + margin/inline definitions + narrative mining on unheaded sections.
            foreach ($states as $st) {
                $chapters[] = $this->finishHeadingChapter($st, $skip, $miner, $generic);
            }
        } else {
            foreach ($states as $st) {
                $this->collectChapter($st, $skip);
            }
            $genericMined = $this->genericTerms($states, $miner);
            foreach ($states as $st) {
                $chapters[] = $this->finishChapter($st, $miner, $genericMined);
            }
        }

        if (!empty($options['single_chapter_id']) && isset($chapters[0])) {
            $chapters[0]['selected_chapter_id'] = (int) $options['single_chapter_id'];
            $selectedName = trim((string) ($options['single_chapter_name'] ?? ''));
            if ($selectedName !== '' && !empty($chapters[0]['selected_chapter_id'])) {
                $chapters[0]['name'] = $selectedName;
            }
        }

        $validation = $this->validate($chapters, $docWarnings, $headingsOnly);

        return [
            'document' => [
                'title' => $this->documentTitle($engine, (string) ($options['fallback_title'] ?? '')),
                'page_count' => $this->pageCount,
                'language' => $this->language($engine),
                'source_sha256' => $engine['source']['sha256'] ?? null,
            ],
            'chapters' => $chapters,
            'validation' => $validation,
            'method' => $headingsOnly ? self::METHOD_HEADINGS : self::METHOD,
        ];
    }

    /**
     * Page number => normalised text that evidence quotes are verified against.
     *
     * @param array<string,mixed> $engine
     * @return array<int,string>
     */
    public static function pageTexts(array $engine): array
    {
        $b = new self();
        $b->ingest($engine);

        return $b->pageText;
    }

    private function reset(): void
    {
        $this->items = [];
        $this->pageText = [];
        $this->pageHasText = [];
        $this->tableRows = [];
        $this->reviewPages = [];
        $this->trustedTextPages = [];
        $this->ocrSelectedPages = [];
        $this->pageCount = 0;
        $this->pageFirst = [];
        $this->furniture = [];
        $this->tocTail = [];
        $this->tocEnds = [];
        $this->printedOffset = null;
    }

    // ------------------------------------------------------------------ ingest

    /** @param array<string,mixed> $engine */
    private function ingest(array $engine): void
    {
        $in = [];
        foreach (array_values((array) ($engine['pages'] ?? [])) as $i => $p) {
            if (!is_array($p)) {
                continue;
            }
            $pn = (int) ($p['pageNumber'] ?? $p['page'] ?? $i + 1);
            $in[] = [$pn > 0 ? $pn : $i + 1, $i, $p];
        }
        usort($in, static fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        foreach ((array) ($engine['integrity']['pages']['review_required'] ?? []) as $rp) {
            $this->reviewPages[(int) $rp] = true;
        }
        // A page the engine flags because a picture region disagrees with OCR still has a born-digital text layer that the
        // engine itself rates reliable; concepts read from that layer are only lightly discounted (see add()).
        $this->trustedTextPages = [];
        $this->ocrSelectedPages = [];
        foreach ($in as [$pn, , $p]) {
            $tl = $p['quality']['textLayer']['reliability'] ?? null;
            if ($tl === 'reliable' && (float) ($p['quality']['score'] ?? 0) >= 0.9 && !in_array($p['pageStatus'] ?? '', ['failed', 'ocr_required'], true)) {
                $this->trustedTextPages[$pn] = true;
            }
            foreach ((array) ($p['warnings'] ?? []) as $w) {
                if (is_array($w) && ($w['code'] ?? '') === 'ocr_text_selected') {
                    $this->ocrSelectedPages[$pn] = true;
                    break;
                }
            }
        }

        $layout = new TextbookLayoutAnalyzer(array_map(static fn ($x) => $x[2], $in));
        $this->layoutProfile = $layout->profile();
        $max = 0;
        foreach ($in as [$pn, , $p]) {
            $max = max($max, $pn);
            $a = $layout->analyze($p);
            $parts = $a['text_parts'];
            $seq = 0;
            // A margin entry is placed where it sits on the page, so it belongs to the section it is printed beside.
            $pending = $a['margin'];
            usort($pending, static fn ($x, $y) => $x['y'] <=> $y['y']);
            $emitMargin = function (array $m) use (&$seq, $pn, &$parts): void {
                $parts[] = $m['evidence'];
                $this->items[] = ['p' => $pn, 't' => 'margin_term', 'x' => $m['evidence'], 'l' => null, 'h' => null, 'lv' => null, 'seq' => $seq++, 'term' => $m['term'], 'def' => $m['definition'], 'colon' => $m['colon'], 'bb' => [0.0, (float) ($m['y'] ?? 0), 0.0, (float) ($m['y'] ?? 0)]];
            };
            foreach ($a['blocks'] as $b) {
                while ($pending !== [] && is_array($b['bbox']) && $pending[0]["y"] < $b["bbox"][1]) {
                    $emitMargin(array_shift($pending));
                }
                $text = $b['text'];
                $type = $b['type'];
                $raw = (string) ($b['raw'] ?? $text);
                $lines = null;
                if (str_contains($raw, "\n") && !isset($b['joined']) && empty($b['from_table'])) {
                    $ls = array_values(array_filter(array_map([P::class, 'norm'], preg_split('/\R/u', $raw) ?: []), static fn ($l) => $l !== ''));
                    $lines = count($ls) > 1 ? $ls : null;
                }
                if ($text !== '') {
                    $parts[] = $text;
                }
                // Heading size is the font size the engine reports. A box height is not comparable between a one line heading and a
                // wrapped one, so a heading without a font size has no size.
                $h = ($b['fontSize'] ?? null) !== null && (float) $b['fontSize'] > 0 ? round((float) $b['fontSize'], 1) : null;
                $lv = isset($b['level']) && is_numeric($b['level']) ? (int) $b['level'] : null;
                $this->items[] = ['p' => $pn, 't' => $type, 'x' => $text, 'l' => $lines, 'h' => $h, 'lv' => $lv, 'seq' => $seq++, 'card' => !empty($b['card']), 'boxed' => !empty($b['boxed']), 'gt' => !empty($b['group_title']), 'bb' => is_array($b['bbox'] ?? null) ? $b['bbox'] : null];
            }
            foreach ($pending as $m) {
                $emitMargin($m);
            }
            $first = [];
            foreach ((array) ($p['tables'] ?? []) as $t) {
                if (!is_array($t)) {
                    continue;
                }
                $rows = [];
                foreach ((array) ($t['rows'] ?? []) as $r) {
                    $cells = [];
                    foreach ((array) $r as $cell) {
                        $cells[] = P::norm((string) $cell);
                    }
                    $rows[] = $cells;
                    foreach ($cells as $cell) {
                        if ($cell !== '') {
                            $parts[] = $cell;
                        }
                    }
                }
                $first[] = $rows;
            }
            $this->tableRows[$pn] = $first;
            $this->pageText[$pn] = implode(' ', $parts);
        }
        $this->pageCount = max($max, count($in), (int) ($engine['stats']['totalPages'] ?? 0));
    }

    // ------------------------------------------------------------------ headers, footers, page numbers

    private function stripRunning(): void
    {
        $n = count($this->items);
        $byPage = [];
        foreach ($this->items as $k => $it) {
            $byPage[$it['p']][] = $k;
        }
        $isPageNo = static fn (array $it): bool => in_array($it['t'], self::SKIP_TYPES, true)
            || preg_match('/^(?:[-–—]\s*)?(?:page\s*)?\d{1,4}(?:\s*(?:of|\/)\s*\d{1,4})?(?:\s*[-–—])?$|^(?-i:[ivxlc]{1,6})$/iu', $it['x']) === 1;

        $cnt = [];
        $edgeCnt = [];
        $counted = [];
        $edge = [];
        $sig = [];
        foreach ($byPage as $pn => $idxs) {
            $content = array_values(array_filter($idxs, fn ($k) => !$isPageNo($this->items[$k])));
            $m = count($content);
            foreach ($content as $pos => $k) {
                $s = mb_strlen($this->items[$k]['x']) <= 120 ? P::mask($this->items[$k]['x']) : null;
                $sig[$k] = $s;
                $e = $pos < 2 || $pos >= $m - 2;
                $edge[$k] = $e;
                if ($s === null) {
                    continue;
                }
                if (($counted[$s] ?? null) !== $pn) {
                    $counted[$s] = $pn;
                    $cnt[$s] = ($cnt[$s] ?? 0) + 1;
                    if ($e) {
                        $edgeCnt[$s] = ($edgeCnt[$s] ?? 0) + 1;
                    }
                }
            }
        }

        $big = $this->pageCount >= 4;
        $lastExact = [];
        $kept = [];
        foreach ($this->items as $k => $it) {
            if ($isPageNo($it)) {
                continue;
            }
            $drop = false;
            $s = $sig[$k] ?? null;
            $isHead = in_array($it['t'], ['heading', 'title'], true)
                || P::m('/^(?:' . P::CHAPTER_WORDS . ')\s*[-–.:]?\s*\d/iu', $it['x']) !== null;
            $exact = mb_strlen($it['x']) <= 120 ? mb_strtolower($it['x']) : null;
            if ($isHead) {
                // Repeated heading on the next page at the page edge = running header; the first one is kept.
                if ($exact !== null && ($edge[$k] ?? false) && isset($lastExact[$exact]) && $lastExact[$exact] >= $it['p'] - 1 && $lastExact[$exact] !== $it['p']) {
                    $drop = true;
                }
            } elseif ($big && $s !== null && !$this->looksLikeContent($it['x']) && ($cnt[$s] ?? 0) >= 3
                && ((($edge[$k] ?? false) && ($edgeCnt[$s] ?? 0) >= 3) || $cnt[$s] >= max(5, (int) ceil(0.35 * $this->pageCount)))) {
                $drop = true;
            }
            if ($exact !== null && ($edge[$k] ?? false)) {
                $lastExact[$exact] = $it['p'];
            }
            if (!$drop) {
                $kept[] = $it;
            } elseif ($exact !== null) {
                $this->furniture[P::key($it['x'])] = true;
            }
        }
        $this->items = $kept;
        foreach ($kept as $it) {
            $this->pageHasText[$it['p']] = true;
        }
        unset($n);
    }

    /** Joins a paragraph that was cut at a block or line boundary (same page, adjacent in the engine output). */
    private function mergeBroken(): void
    {
        $out = [];
        foreach ($this->items as $it) {
            $last = count($out) - 1;
            if ($last >= 0 && $it['t'] === 'paragraph' && $out[$last]['t'] === 'paragraph' && $out[$last]['p'] === $it['p']
                && $out[$last]['seq'] + 1 === $it['seq'] && $out[$last]['l'] === null && $it['l'] === null
                && preg_match('/[.!?:;।"”’)\]]$/u', $out[$last]['x']) !== 1
                && !$this->isBookRunningNoise($out[$last]['x']) && !$this->isBookRunningNoise($it['x'])
                && preg_match('/^\d{3,4}(?:[–\-]\d{2,4})?\s*:/u', $out[$last]['x']) !== 1
                && preg_match('/^\d{3,4}(?:[–\-]\d{2,4})?\s*:/u', $it['x']) !== 1) {
                $startsLower = preg_match('/^\p{Ll}/u', $it['x']) === 1;
                $b1 = is_array($out[$last]['bb'] ?? null) ? $out[$last]['bb'] : null;
                $b2 = is_array($it['bb'] ?? null) ? $it['bb'] : null;
                $sameColWrapped = $b1 !== null && $b2 !== null
                    && abs((float) $b1[0] - (float) $b2[0]) <= 20.0
                    && ((float) $b2[1] - (float) $b1[3]) >= -2.0
                    && ((float) $b2[1] - (float) $b1[3]) <= 6.5
                    && ((float) $b1[2] - (float) $b1[0]) >= 220.0
                    && P::words($out[$last]['x']) >= 8
                    && P::words($it['x']) >= 2
                    && !P::isFormulaLine($it['x'])
                    && preg_match('/\d{1,4}$/u', $out[$last]['x']) !== 1;
                if ($startsLower || $sameColWrapped) {
                    $out[$last]['x'] .= ' ' . $it['x'];
                    $out[$last]['seq'] = $it['seq'];
                    if ($b1 !== null && $b2 !== null) {
                        $out[$last]['bb'] = [min($b1[0], $b2[0]), min($b1[1], $b2[1]), max($b1[2], $b2[2]), max($b1[3], $b2[3])];
                    }
                    continue;
                }
            }
            $out[] = $it;
        }
        $this->items = $out;
    }

    /** Labelled blocks (Activity, Example, Table ...) and sentences are content even when they repeat. */
    private function looksLikeContent(string $x): bool
    {
        foreach ([P::LABEL_EXAMPLE, P::LABEL_ACTIVITY, P::LABEL_PRINCIPLE, P::LABEL_DEFINITION, P::LABEL_FIGURE] as $re) {
            if (preg_match($re, $x) === 1) {
                return true;
            }
        }

        return preg_match('/^(?:table|तालिका|સારણી|કોષ્ટક)\s*\d/iu', $x) === 1 || (preg_match('/[.!?।]$/u', $x) === 1 && P::words($x) > 6);
    }

    private function isFirstOnPage(int $idx): bool
    {
        return ($this->pageFirst[$this->items[$idx]['p']] ?? -1) === $idx;
    }

    // ------------------------------------------------------------------ chapters

    /**
     * @return array{0:list<array<string,mixed>>,1:array<int,bool>,2:list<int>,3:list<string>}
     */
    private function detectChapters(): array
    {
        $warnings = [];
        $skip = [];
        $ends = [];
        foreach ($this->items as $i => $it) {
            if (in_array($it['t'], ['heading', 'title', 'paragraph'], true) && mb_strlen($it['x']) <= 40 && preg_match(P::END_MATTER, $it['x']) === 1) {
                $ends[] = $i;
            }
        }

        $toc = $this->detectToc();
        $starts = [];
        $tocLast = 0;
        if ($toc !== null) {
            $tocLast = $toc['last'];
            [$starts, $w] = $this->resolveToc($toc);
            $warnings = array_merge($warnings, $w);
            $ends = array_merge($ends, $this->tocEnds);
            sort($ends);
            foreach ($toc['pages'] as $pg => $_) {
                $skip += $this->itemsOnPage($pg);
            }
        }
        if (count($starts) < 2) {
            $starts = $this->headingChapters($skip, $tocLast, $warnings);
        }
        if (count($starts) < 2) {
            $numbered = $this->numberedChapters($tocLast);
            if (count($numbered) >= 2) {
                $starts = $numbered;
            }
        }
        if (count($starts) < 2) {
            $titled = $this->titleChapters($tocLast);
            if (count($titled) >= 2) {
                $starts = $titled;
                $warnings[] = 'Chapters were found from large titles at the top of pages (the book has no "Chapter N" labels); check the names.';
            }
        }
        if ($starts === [] && $this->items !== []) {
            $first = $this->items[0];
            $starts = [[
                'idx' => 0, 'page' => $first['p'], 'number' => null, 'name' => '', 'source' => 'heading', 'consume' => 0,
                'evidence' => null, 'warnings' => ['No chapter headings were found; the whole document is treated as one chapter.'],
            ]];
            $warnings[] = 'No chapter headings detected; the whole document is treated as one chapter';
        }
        usort($starts, static fn ($a, $b) => $a['idx'] <=> $b['idx']);
        foreach ($starts as $s) {
            for ($k = 0; $k < ($s['consume'] ?? 0); $k++) {
                $skip[$s['idx'] + $k] = true;
            }
        }

        return [$starts, $skip, $ends, $warnings];
    }

    /** @return array<int,bool> */
    private function itemsOnPage(int $pg): array
    {
        $out = [];
        $i = $this->pageFirst[$pg] ?? null;
        while ($i !== null && isset($this->items[$i]) && $this->items[$i]['p'] === $pg) {
            $out[$i] = true;
            $i++;
        }

        return $out;
    }

    /** @return array{pages:array<int,bool>,last:int,entries:list<array{n:?int,title:string,pg:int}>}|null */
    private function detectToc(): ?array
    {
        $limit = min(40, max(10, (int) ceil(0.25 * $this->pageCount)));
        $entriesByPage = [];
        $headingPages = [];
        $lineRe = '/^(?:(?<w>' . P::CHAPTER_WORDS . ')\s*)?(?<n>\d{1,2})\s*[.):\-–—]*\s+(?<t>\p{L}.*?)\s*(?:[.·…_\-–—\s]{2,}|\s)(?<pg>\d{1,4})$/iu';
        $leaderRe = '/^(?<t>\p{L}.{2,}?)\s*[.·…]{3,}\s*(?<pg>\d{1,4})$/u';
        foreach ($this->items as $it) {
            if ($it['p'] > $limit) {
                break;
            }
            if (preg_match(P::TOC_HEADING, $it['x']) === 1) {
                $headingPages[$it['p']] = true;
            }
            foreach ($this->tocLineParts($it['l'] ?? [$it['x']]) as $line) {
                if (mb_strlen($line) > 160) {
                    continue;
                }
                if (($m = P::m($lineRe, $line))) {
                    $entriesByPage[$it['p']][] = ['n' => P::toInt($m['n']), 'title' => $this->tocTitle($m['t']), 'pg' => (int) P::digits($m['pg']), 'w' => strtolower($m['w'] ?? '')];
                } elseif (($m = P::m($leaderRe, $line))) {
                    $entriesByPage[$it['p']][] = ['n' => null, 'title' => $this->tocTitle($m['t']), 'pg' => (int) P::digits($m['pg']), 'w' => ''];
                } elseif (preg_match('/^(?<t>\p{L}[\p{L} \'’&-]{2,40}?)[ .·…]+(?<pg>\d{1,4})$/u', $line, $m) === 1 && preg_match(P::END_MATTER, trim($m['t'])) === 1) {
                    // "Image Credits 150", "Index 152": back matter listed in the contents marks where the last chapter ends.
                    $this->tocTail[] = ['title' => trim($m['t']), 'pg' => (int) $m['pg']];
                }
            }
        }
        for ($pn = 1; $pn <= $limit; $pn++) {
            foreach ($this->tableRows[$pn] ?? [] as $rows) {
                foreach ($rows as $cells) {
                    $cells = array_values(array_filter($cells, static fn ($c) => $c !== ''));
                    if (count($cells) >= 2 && preg_match('/^\d{1,4}$/u', P::digits(end($cells))) === 1) {
                        $first = P::digits($cells[0]);
                        $hasNo = preg_match('/^\d{1,2}\.?$/', $first) === 1;
                        $title = implode(' ', array_slice($cells, $hasNo ? 1 : 0, -1));
                        if ($title !== '' && preg_match('/\p{L}/u', $title) === 1) {
                            $entriesByPage[$pn][] = ['n' => $hasNo ? (int) $first : null, 'title' => $this->tocTitle($title), 'pg' => (int) P::digits(end($cells)), 'w' => ''];
                        }
                    }
                }
            }
        }
        $pages = [];
        foreach ($entriesByPage as $pn => $e) {
            if (count($e) >= 3 || (isset($headingPages[$pn]) && count($e) >= 1)) {
                $pages[$pn] = true;
            }
        }
        if ($pages === []) {
            return null;
        }
        ksort($pages);
        $start = array_key_first($pages);
        $run = [$start => true];
        for ($pn = $start + 1; $pn <= $limit; $pn++) {
            if (count($entriesByPage[$pn] ?? []) >= 2) {
                $run[$pn] = true;
            } else {
                break;
            }
        }
        $entries = [];
        $last = 0;
        $dominantUnit = false;
        foreach ($run as $pn => $_) {
            foreach ($entriesByPage[$pn] ?? [] as $e) {
                $entries[] = $e;
            }
        }
        $hasChapterWord = count(array_filter($entries, static fn ($e) => $e['w'] !== '' && preg_match('/^(?:' . P::UNIT_ONLY_WORDS . ')$/iu', $e['w']) !== 1)) > 0;
        $filtered = [];
        $prevN = 0;
        foreach ($entries as $e) {
            if ($hasChapterWord && $e['w'] !== '' && preg_match('/^(?:' . P::UNIT_ONLY_WORDS . ')$/iu', $e['w']) === 1) {
                continue;
            }
            if ($e['n'] === null) {
                $e['n'] = $prevN + 1;
            }
            if ($e['n'] > $prevN && $e['n'] - $prevN <= 3) {
                $filtered[] = $e;
                $prevN = $e['n'];
            }
        }
        unset($dominantUnit);
        if (count($filtered) < 2 || !$this->looksLikeToc($filtered)) {
            return null;
        }
        foreach ($run as $pn => $_) {
            $last = max($last, $pn);
        }

        return ['pages' => $run, 'last' => $last, 'entries' => $filtered];
    }

    /**
     * A contents list names its entries and lists them in page order; a chart axis ("A 0, B 25, C 50 ...") or a
     * numbered question list does neither.
     *
     * @param list<array{n:?int,title:string,pg:int}> $entries
     */
    private function looksLikeToc(array $entries): bool
    {
        $named = 0;
        $ordered = 0;
        $prev = null;
        foreach ($entries as $e) {
            if (preg_match_all('/[\p{L}\p{M}]/u', (string) $e['title']) >= 4) {
                $named++;
            }
            if ($prev !== null && $e['pg'] >= $prev) {
                $ordered++;
            }
            $prev = $e['pg'];
        }
        $n = count($entries);

        return $named * 2 >= $n && ($n < 2 || $ordered >= 0.7 * ($n - 1));
    }

    /**
     * The layout reader can join consecutive contents lines into one paragraph ("Chapter 1 Oceans 1 Chapter 2
     * Life on Earth 21", or "... 81 Economics Chapter 5 ... 107"). Cut such a line before every further
     * "Chapter N" marker and drop a section label that trails the last page number, so each entry is one line again.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private function tocLineParts(array $lines): array
    {
        $marker = '(?:' . P::CHAPTER_WORDS . ')\s*\d{1,2}\b';
        $out = [];
        foreach ($lines as $line) {
            if (preg_match_all('/(?<![\p{L}\d])' . $marker . '/iu', $line) < 2) {
                $out[] = $line;
                continue;
            }
            $parts = preg_split('/\s+(?=' . $marker . ')/iu', $line) ?: [$line];
            foreach ($parts as $part) {
                // "... 81 Economics": a section label after the page number is not part of the entry.
                $trimmed = preg_replace('/^(.*?\s\d{1,4})\s+\p{Lu}[\p{L}\' &,\-]{2,40}$/u', '$1', $part);
                $out[] = trim($trimmed ?? $part);
            }
        }

        return $out;
    }

    private function tocTitle(string $t): string
    {
        $t = (string) preg_replace('/[.·…_]{2,}.*$/u', '', $t);

        return P::trimSet($t, " \t.-–—:");
    }

    /**
     * @param array{pages:array<int,bool>,last:int,entries:list<array{n:?int,title:string,pg:int}>} $toc
     * @return array{0:list<array<string,mixed>>,1:list<string>}
     */
    private function resolveToc(array $toc): array
    {
        $warnings = [];
        $cands = [];
        $ord = [];
        foreach ($this->items as $i => $it) {
            if ($it['p'] <= $toc['last']) {
                continue;
            }
            $ord[$it['p']] = ($ord[$it['p']] ?? -1) + 1;
            if (in_array($it['t'], ['heading', 'title'], true) || $ord[$it['p']] <= 2) {
                if (mb_strlen($it['x']) <= 200) {
                    $cands[] = ['i' => $i, 'k' => P::key($this->stripChapterWord($it['x']))];
                }
            }
        }
        $nc = count($cands);
        $ptr = 0;
        $found = [];
        $offsets = [];
        foreach ($toc['entries'] as $ei => $e) {
            $ek = P::key($e['title']);
            $hit = null;
            if ($ek !== '') {
                for ($j = $ptr; $j < $nc; $j++) {
                    $ck = $cands[$j]['k'];
                    if ($ck === '') {
                        continue;
                    }
                    if ($ck === $ek || (mb_strlen($ek) >= 6 && (str_starts_with($ck, $ek) || (mb_strlen($ck) >= 6 && str_starts_with($ek, $ck) && mb_strlen($ck) >= 0.7 * mb_strlen($ek))))) {
                        $hit = $j;
                        break;
                    }
                }
            }
            if ($hit !== null) {
                $ptr = $hit + 1;
                $idx = $cands[$hit]['i'];
                $found[$ei] = $idx;
                $offsets[] = $this->items[$idx]['p'] - $e['pg'];
            }
        }
        $offset = null;
        if ($offsets !== []) {
            $c = array_count_values($offsets);
            arsort($c);
            $offset = (int) array_key_first($c);
            $this->printedOffset = $offset;
        }
        $this->tocEnds = [];
        foreach ($this->tocTail as $tl) {
            $at = $offset !== null ? ($this->pageFirst[$tl['pg'] + $offset] ?? null) : null;
            if ($at !== null) {
                $this->tocEnds[] = $at;
            }
        }
        $starts = [];
        $prev = -1;
        foreach ($toc['entries'] as $ei => $e) {
            $idx = $found[$ei] ?? null;
            $w = [];
            if ($idx === null && $offset !== null) {
                $pg = $e['pg'] + $offset;
                $idx = $this->pageFirst[$pg] ?? null;
                if ($idx !== null) {
                    $w[] = 'Chapter start taken from the printed page number in the contents (heading not found).';
                }
            }
            if ($idx === null || $idx <= $prev) {
                $warnings[] = sprintf('Contents entry "%s" could not be located in the body and was skipped', $e['title']);
                continue;
            }
            $consume = 0;
            if (isset($found[$ei]) && $idx > 0 && $this->items[$idx - 1]['p'] === $this->items[$idx]['p']
                && P::m('/^(?:' . P::CHAPTER_WORDS . ')\s*[-–.:]?\s*(?:\d{1,3}|(?-i:[IVXLC]{1,6}))\s*[:.\-–—]?$/iu', $this->items[$idx - 1]['x']) !== null && $idx - 1 > $prev) {
                $idx--;
                $consume = 2;
            } elseif (isset($found[$ei])) {
                $consume = 1;
            }
            $starts[] = [
                'idx' => $idx, 'page' => $this->items[$idx]['p'], 'number' => $e['n'] !== null ? (string) $e['n'] : null,
                'name' => $e['title'], 'source' => 'toc', 'consume' => $consume,
                'evidence' => $this->items[$idx]['x'], 'warnings' => $w,
            ];
            $prev = $idx;
        }

        return [$starts, $warnings];
    }

    private function stripChapterWord(string $t): string
    {
        $t = (string) preg_replace('/^(?:' . P::CHAPTER_WORDS . ')\s*[-–.:]?\s*(?:\d{1,3}|(?-i:[IVXLC]{1,6})|' . P::NUMBER_WORDS . ')\s*[:.\-–—)]?\s*/iu', '', $t);

        return (string) preg_replace('/^\d{1,2}\s*[.):\-–—]\s*/u', '', $t);
    }

    /**
     * @param array<int,bool> $skip
     * @param list<string> $warnings
     * @return list<array<string,mixed>>
     */
    private function headingChapters(array &$skip, int $tocLast, array &$warnings): array
    {
        $re = '/^(?<w>' . P::CHAPTER_WORDS . ')\s*[-–.:]?\s*(?<n>\d{1,3}|(?-i:[IVXLC]{1,6})|' . P::NUMBER_WORDS . ')(?![\p{L}\p{N}])\s*(?:[:.\-–—)]\s*|\s+)?(?<rest>.*)$/iu';
        $found = [];
        $ord = [];
        $nItems = count($this->items);
        $bodyH = $this->bodyFontSize();
        for ($i = 0; $i < $nItems; $i++) {
            $it = $this->items[$i];
            if ($it['p'] <= $tocLast) {
                continue;
            }
            $ord[$it['p']] = ($ord[$it['p']] ?? -1) + 1;
            $isHead = in_array($it['t'], ['heading', 'title'], true);
            // The engine sometimes types a large chapter label as a paragraph (after a figure or a running header); size decides.
            $big = $bodyH !== null && $it['h'] !== null && (float) $it['h'] >= $bodyH + 3.0;
            if (mb_strlen($it['x']) > 140 || (!$isHead && !$big && $ord[$it['p']] > 1)) {
                continue;
            }
            $cand = $this->chapterCandidateText($it);
            if (!($m = P::m($re, $cand))) {
                continue;
            }
            $rest = trim($m['rest']);
            if (P::words($rest) > 12 || (!$isHead && preg_match('/[.!?]$/u', $rest) === 1)) {
                continue;
            }
            $unit = preg_match('/^(?:' . P::UNIT_ONLY_WORDS . ')$/iu', $m['w']) === 1;
            $name = $rest;
            $consume = 1;
            if ($name === '' && isset($this->items[$i + 1]) && $this->items[$i + 1]['p'] === $it['p']) {
                $nx = $this->items[$i + 1];
                if (in_array($nx['t'], ['heading', 'title', 'paragraph'], true) && P::words($nx['x']) <= 14 && preg_match('/[.!?]$/u', $nx['x']) !== 1) {
                    $name = $nx['x'];
                    $consume = 2;
                    // A title wrapped over two lines of the same large size.
                    $n2 = $this->items[$i + 2] ?? null;
                    if ($n2 !== null && $n2['p'] === $it['p'] && $nx['h'] !== null && $n2['h'] !== null && abs((float) $n2['h'] - (float) $nx['h']) < 0.6
                        && in_array($n2['t'], ['heading', 'title', 'paragraph'], true) && P::words($n2['x']) <= 8 && preg_match('/[.!?]$/u', $n2['x']) !== 1) {
                        $name = rtrim($name) . ' ' . $n2['x'];
                        $consume = 3;
                    }
                }
            }
            $found[] = ['idx' => $i, 'page' => $it['p'], 'number' => (string) P::toInt($m['n']), 'name' => P::cleanHeading($name), 'source' => 'heading', 'consume' => $consume,
                'evidence' => $it['x'], 'warnings' => $name === '' ? ['The chapter heading has no title text.'] : [], 'unit' => $unit];
            $i += $consume - 1;
        }
        // Same number twice in a row = a running header that survived; keep the first.
        $dedup = [];
        foreach ($found as $f) {
            $l = count($dedup) - 1;
            if ($l >= 0 && $dedup[$l]['number'] === $f['number'] && $dedup[$l]['unit'] === $f['unit']) {
                continue;
            }
            $dedup[] = $f;
        }
        $chapterKind = array_values(array_filter($dedup, static fn ($f) => !$f['unit']));
        $use = count($chapterKind) >= 2 ? $chapterKind : $dedup;
        if (count($chapterKind) >= 2 && count($dedup) > count($chapterKind)) {
            foreach ($dedup as $f) {
                if ($f['unit']) {
                    for ($k = 0; $k < $f['consume']; $k++) {
                        $skip[$f['idx'] + $k] = true;
                    }
                }
            }
            $warnings[] = 'Unit headings were ignored because chapter headings are the finer level';
        }
        foreach ($use as &$u) {
            unset($u['unit']);
        }
        unset($u);

        return $use;
    }

    /**
     * The text of an item as a chapter heading would read. A heading set in a table ("| Chapter 3 | Tissues in Action |",
     * sometimes with an OCR'd decoration in the first cell) is read from its cells: the label cell and the title cell after it.
     *
     * @param array<string,mixed> $it
     */
    private function chapterCandidateText(array $it): string
    {
        $x = (string) $it['x'];
        if (($it['t'] ?? '') !== 'table' || !str_contains($x, '|') || mb_strlen($x) > 160) {
            return $x;
        }
        $cells = array_values(array_filter(array_map('trim', explode('|', $x)), static fn ($c) => $c !== ''));
        foreach ($cells as $i => $c) {
            if (preg_match('/^(?:' . P::CHAPTER_WORDS . ')\s*[-–.:]?\s*(?:\d{1,3}|(?-i:[IVXLC]{1,6})|' . P::NUMBER_WORDS . ')[:.)]?$/iu', $c) === 1) {
                return $c . (isset($cells[$i + 1]) ? ' ' . $cells[$i + 1] : '');
            }
        }

        return $x;
    }

    /**
     * Whether the text under a heading is a passage that belongs to it: a few words, not starting in the middle of a sentence
     * (the first words of its sentence lost to a page break or a neighbouring column), under a heading that is not split by
     * OCR ("P rotection").
     */
    private function hasOwnText(string $name, string $body): bool
    {
        $body = trim($body);
        if ($body === '' || P::words($body) < 3) {
            return false;
        }
        if (preg_match('/^[\p{L}]/u', $body) === 1 && preg_match('/^\p{Ll}/u', $body) === 1) {
            return false;
        }
        if (preg_match('/(?<![\p{L}\p{N}])(?![AI]\s)\p{Lu}\s\p{Ll}{3,}/u', $name) === 1) {
            return false;
        }

        return true;
    }

    /** Most common font size of body paragraphs, rounded to half a point; null when the engine gave none. */
    private function bodyFontSize(): ?float
    {
        $profileSize = $this->layoutProfile['body_font_size'] ?? null;
        if ($profileSize !== null && (float) $profileSize > 0) {
            return (float) $profileSize;
        }
        $count = [];
        foreach ($this->items as $it) {
            if ($it['t'] === 'paragraph' && $it['h'] !== null && P::words($it['x']) >= 12) {
                $k = (string) (round((float) $it['h'] * 2) / 2);
                $count[$k] = ($count[$k] ?? 0) + 1;
            }
        }
        if ($count === []) {
            return null;
        }
        arsort($count);

        return (float) array_key_first($count);
    }

    /**
     * Chapters of a book whose chapter openers carry no "Chapter N" label and no numbering: a title set clearly larger than the body
     * text at the top of a page. Nothing here knows a subject or a publisher; it relies on how a chapter opener looks:
     * the same large size every time, one per several pages, near the top, short, and not a running header.
     *
     * @return list<array<string,mixed>>
     */
    private function titleChapters(int $tocLast): array
    {
        $body = $this->bodyFontSize();
        if ($body === null) {
            return [];
        }
        $cand = [];
        $ord = [];
        $seen = [];
        foreach ($this->items as $i => $it) {
            $ord[$it['p']] = ($ord[$it['p']] ?? -1) + 1;
            if ($it['p'] <= $tocLast || $ord[$it['p']] > 1 || $it['h'] === null || !in_array($it['t'], ['heading', 'title', 'paragraph'], true)) {
                continue;
            }
            $x = trim((string) $it['x']);
            if ((float) $it['h'] < $body * 1.7 || P::words($x) < 1 || P::words($x) > 14 || mb_strlen($x) > 110 || preg_match('/[.!?:;,]$/u', $x) === 1
                || preg_match(P::END_MATTER, $x) === 1 || preg_match('/^(table|fig(ure)?|chart|map|box|activity|exercise|contents?|index|preface|foreword)\b/iu', $x) === 1
                || preg_match('/^[\d\s.,%()+\-=]+$/u', $x) === 1) {
                continue;
            }
            $cand[] = ['i' => $i, 'p' => $it['p'], 'h' => round((float) $it['h'] * 2) / 2, 'x' => $x];
            $key = mb_strtolower($x);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
        }
        // A running header repeats; a chapter title does not.
        $cand = array_values(array_filter($cand, static fn ($c) => $seen[mb_strtolower($c['x'])] <= 1));
        if (count($cand) < 2) {
            return [];
        }
        // Chapter openers share one size: take the size most of the candidates have.
        $bySize = [];
        foreach ($cand as $c) {
            $bySize[(string) $c['h']][] = $c;
        }
        uasort($bySize, static fn ($a, $b) => count($b) <=> count($a));
        $group = array_values(reset($bySize));
        if (count($group) < 2) {
            return [];
        }
        // Openers are several pages apart; titles on nearly every page are section headings, not chapters.
        $pages = array_column($group, 'p');
        sort($pages);
        $gaps = [];
        for ($k = 1; $k < count($pages); $k++) {
            $gaps[] = $pages[$k] - $pages[$k - 1];
        }
        if ($gaps === [] || min($gaps) < 3) {
            return [];
        }
        $out = [];
        foreach ($group as $c) {
            $out[] = ['idx' => $c['i'], 'page' => $c['p'], 'number' => null, 'name' => P::cleanHeading($c['x']), 'source' => 'title', 'consume' => 1, 'evidence' => $c['x'], 'warnings' => []];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> "1. Title", "2. Title" headings that start pages, with 1,2,3 numbering */
    private function numberedChapters(int $tocLast): array
    {
        $expected = 1;
        $out = [];
        $ord = [];
        foreach ($this->items as $i => $it) {
            $ord[$it['p']] = ($ord[$it['p']] ?? -1) + 1;
            if ($it['p'] <= $tocLast || !in_array($it['t'], ['heading', 'title'], true) || $ord[$it['p']] > 2) {
                continue;
            }
            if (($m = P::m('/^(?<n>\d{1,2})\s*[.)]?\s+(?<t>\p{Lu}[^\n]{1,100})$/u', $it['x'])) && (int) P::digits($m['n']) === $expected
                && preg_match('/[.!?]$/u', $m['t']) !== 1) {
                $out[] = ['idx' => $i, 'page' => $it['p'], 'number' => (string) $expected, 'name' => P::cleanHeading($m['t']), 'source' => 'numbered', 'consume' => 1, 'evidence' => $it['x'], 'warnings' => []];
                $expected++;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ per chapter

    /**
     * @param array<string,mixed> $s chapter start
     * @param array<int,bool> $skip
     * @return array<string,mixed>
     */
    private function prepareChapter(int $no, array $s, int $from, int $to, int $pageFrom, int $pageTo, array &$skip): array
    {
        $ck = 'c' . $no;
        $name = (string) $s['name'];
        $warnings = (array) ($s['warnings'] ?? []);
        $openerIdx = null;
        if ($name === '' || !empty($s['consume_opener'])) {
            $detected = $this->firstHeadingText($from, $to, $openerIdx);
            if ($name === '') {
                $name = $detected ?? ('Chapter ' . (($s['number'] ?? null) !== null && $s['number'] !== '' ? $s['number'] : $no));
            }
            if ($detected !== null && $openerIdx !== null && ($s['consume'] ?? 0) === 0
                && TextbookNames::similarity($detected, $name) >= 0.55) {
                $firstPage = (int) ($this->items[$from]['p'] ?? $pageFrom);
                for ($k = $from; $k <= $openerIdx; $k++) {
                    if ($this->items[$k]['p'] === $firstPage) {
                        $skip[$k] = true;
                    }
                }
            }
        }
        // OCR noise around a decorative title ("Lo₌ [=][3", "RO काव्य खंड =") is not a chapter name.
        if (preg_match('/[=_{}\[\]|₌<>~^]/u', $name) === 1) {
            $name = 'Chapter ' . (($s['number'] ?? null) !== null && $s['number'] !== '' ? $s['number'] : $no);
            $warnings[] = 'The chapter title could not be read reliably; it was named by its number.';
        }
        $ctx = new class() {
            public array $topics = [];
            public array $flagged = [];
            public array $dedup = [];
            public array $termIdx = [];
            public array $tokIdx = [];
            public int $cur = -1;
            public int $sub = -1;
            public string $mode = 'body';
            public int $skippedBlocks = 0;
            public int $reinforced = 0;
            public int $flaggedExtra = 0;
            public array $consumed = [];
            /** @var list<array<string,mixed>> every prose sentence, for paragraph level mining */
            public array $prose = [];
            public array $mined = [];
        };

        // Phase 1: classify headings (and collect sizes for sub-heading detection).
        $cls = [];
        $heights = [];
        $heightPages = [];
        $numbered = 0;
        $headCount = 0;
        for ($i = $from; $i < $to; $i++) {
            if (isset($skip[$i])) {
                continue;
            }
            $h = $this->classifyHeading($i);
            if ($h !== null) {
                $cls[$i] = $h;
                if ($h['kind'] === 'topic') {
                    $headCount++;
                    $hv = $h['h'];
                    if ($hv !== null) {
                        $heights[] = $hv;
                        $heightPages[(string) (round($hv * 2) / 2)][$this->items[$i]['p']] = true;
                    }
                    if ($h['depth'] > 1) {
                        $numbered++;
                    }
                }
            }
        }
        $topHeight = $this->topHeight($heights, $heightPages);
        // Decorative text set far larger than the chapter's main heading size (diagram labels, banners) or boxed diagram labels at body size are not headings.
        $chapLatin = $this->isMostlyLatin($name);
        $bodyH0 = $this->bodyFontSize();
        if ($topHeight !== null) {
            foreach ($cls as $i => $h) {
                if ($h['kind'] === 'topic') {
                    if ($h['h'] !== null && $h['h'] > $topHeight + 3.0) {
                        unset($cls[$i]);
                        $headCount--;
                        continue;
                    }
                    if (!empty($this->items[$i]['boxed']) && ($h['h'] === null || ($bodyH0 !== null && $h['h'] <= $bodyH0 + 0.6))) {
                        unset($cls[$i]);
                        $headCount--;
                        continue;
                    }
                    // A non-Latin epigraph/shloka quote inside a Latin-script chapter is body quotation, not a concept heading.
                    if ($chapLatin && !$this->isMostlyLatin((string) ($h['name'] ?? ''))) {
                        unset($cls[$i]);
                        $headCount--;
                    }
                }
            }
        }

        if ($headCount === 0) {
            $this->openTopic($ctx, $ck, $name, $this->items[$from]['p'], (string) ($s['evidence'] ?? $this->items[$from]['x']), ['no_topic_headings_chapter_name_used'], true);
            $warnings[] = 'No topic headings were found; the chapter name is used as the single topic.';
        }

        $pos = [];
        $exerciseAt = [];
        $exerciseSection = false;
        $afterExercises = false;
        $box = null; // bounded callout state: ['page', 'minX0', 'maxX1', 'blocks', 'sawPrompt', 'lastSentEnded']
        $majorTopicIdx = -1; // active top-tier topic; promoted lettered-group topics return peer sub-headings here
        $currentConceptFs = null; // font size of the active concept-level sub-heading for folding smaller nested sub-sections
        $currentConceptHasProse = false; // only fold smaller nested sub-headings when the parent concept has its own prose
        $groupTopicsByRunStart = $this->detectLetteredGroupTopics($from, $to, $skip, $cls, $topHeight, 1.2);
        $promotedGroupTopicIdx = []; // topic idx that is a promoted lettered-group topic
        for ($i = $from; $i < $to; $i++) {
            if (!isset($skip[$i])) {
                $h = $cls[$i] ?? null;
                $it = $this->items[$i];
                if ($h !== null && $h['kind'] === 'mode') {
                    $ctx->mode = $h['mode'];
                    $exerciseSection = !empty($h['exercise']);
                    $box = in_array($h['mode'], ['box', 'info_box'], true)
                        ? ['page' => $it['p'], 'minX0' => is_array($it['bb'] ?? null) ? (float) $it['bb'][0] : null, 'maxX1' => null, 'blocks' => 0, 'sawPrompt' => false, 'lastSentEnded' => false]
                        : null;
                } elseif ($h !== null && $h['kind'] === 'label') {
                    // Formal Example / Theorem / Principle / Definition / Activity labels start outside any prompt/callout box.
                    if ($box !== null && $ctx->mode !== 'skip') {
                        $ctx->mode = 'body';
                        $box = null;
                    }
                } elseif ($h !== null && $h['kind'] === 'topic') {
                    $hv = $h['h'];
                    $tol = isset($this->ocrSelectedPages[(int) $it['p']]) ? 0.8 : 1.2;
                    $inBox = in_array($ctx->mode, ['box', 'info_box'], true);
                    $boxEndedByNewPage = $box !== null && $it['p'] > $box['page'] && empty($it['boxed']);
                    $isSmallBoxLabel = $inBox && !$boxEndedByNewPage && $topHeight !== null && ($hv === null || ($bodyH0 !== null ? $hv <= $bodyH0 + 0.6 : $hv < $topHeight - $tol));
                    if ($isSmallBoxLabel) {
                        // Only body-sized labels/titles inside an open callout/sidebar stay inside that box; real larger subheadings close it.
                        $pos[$i] = [$ctx->cur, $ctx->sub, $ctx->mode];

                        continue;
                    }
                    $afterExercises = $exerciseSection && $ctx->mode === 'skip';
                    $ctx->mode = 'body';
                    $box = null;

                    // If this heading is the title of an upcoming lettered sub-item group, defer opening it until the run starts.
                    if (isset($groupTopicsByRunStart['skip_heading'][$i])) {
                        $pos[$i] = [$ctx->cur, $ctx->sub, 'body'];
                        continue;
                    }

                    // A run of 2+ lettered sub-items (e.g. a) ..., b) ..., c) ...) with a group title opens an independent Topic.
                    if (isset($groupTopicsByRunStart['runs'][$i])) {
                        $gt = $groupTopicsByRunStart['runs'][$i];
                        $exerciseSection = false;
                        $this->openTopic($ctx, $ck, $gt['name'], $gt['page'], $gt['evidence'], [], false, false);
                        $promotedGroupTopicIdx[$ctx->cur] = true;
                        $currentConceptFs = null;
                        $currentConceptHasProse = false;
                    }

                    $isLettered = self::isLetteredHeading($h['name']);
                    if ($h['depth'] >= 3) {
                        $level = 'sub';
                    } elseif ($h['depth'] === 2) {
                        $level = 'topic';
                    } elseif ($topHeight !== null && $hv !== null) {
                        $level = $hv >= $topHeight - $tol ? 'topic' : 'sub';
                    } elseif ($numbered >= 2 && $ctx->cur >= 0 && ($ctx->topics[$ctx->cur]['numbered'] ?? false)) {
                        $level = 'sub';
                    } else {
                        $level = 'topic';
                    }
                    $flags = [];
                    $review = false;
                    // In a book whose headings differ in size, a "heading" no larger than the body text is often a table
                    // cell or a box label; keep it but ask for a look.
                    if ($level === 'sub' && $topHeight !== null && $hv !== null && $bodyH0 !== null && $hv <= $bodyH0 + 0.6) {
                        $flags[] = 'heading_at_body_size';
                        $review = true;
                    }
                    // A heading that is one short question ("Why are rules important?") is a normal heading; a full stop, several
                    // sentences or a long line is running text.
                    if (P::words($h['name']) > 14 || preg_match('/[.!]$/u', $h['name']) === 1 || preg_match_all('/[.!?](?:\s|$)/u', $h['name']) >= 2) {
                        $flags[] = 'heading_looks_like_a_sentence';
                        $review = true;
                    }
                    if ($level === 'sub' && $ctx->cur < 0) {
                        // Small/diagram headings before the chapter's first topic belong to chapter intro, not as a fake topic.
                        if (!empty($it['boxed']) || ($bodyH0 !== null && $hv !== null && $hv < $bodyH0 + 1.8 && ($topHeight === null || $hv < $topHeight - 2.5))) {
                            $pos[$i] = [-1, -1, 'body'];

                            continue;
                        }
                        $level = 'topic';
                        $flags[] = 'subheading_without_parent_topic';
                        $review = true;
                    }
                    if ($afterExercises && $level === 'sub') {
                        // A numbered item after "Questions and activities" is an exercise, not a sub heading.
                        $ctx->mode = 'skip';
                    } elseif ($level === 'topic') {
                        $exerciseSection = false;
                        $this->openTopic($ctx, $ck, $h['name'], $it['p'], $it['x'], $flags, $review, $h['depth'] > 1);
                        $majorTopicIdx = $ctx->cur;
                        $currentConceptFs = null;
                        $currentConceptHasProse = false;
                    } else {
                        $exerciseSection = false;
                        // If we are inside a promoted lettered-group Topic and encounter a non-lettered peer heading,
                        // close the promoted group and return to the enclosing major Topic (preserving parent-child mapping).
                        if (!$isLettered && isset($promotedGroupTopicIdx[$ctx->cur]) && $majorTopicIdx >= 0) {
                            $ctx->cur = $majorTopicIdx;
                            $ctx->sub = count($ctx->topics[$majorTopicIdx]['subs']) - 1;
                            $currentConceptFs = $ctx->sub >= 0 ? ($ctx->topics[$majorTopicIdx]['subs'][$ctx->sub]['h'] ?? null) : null;
                            $currentConceptHasProse = true;
                        }
                        // Fold smaller nested procedural/supporting sub-headings (non-lettered) into their parent concept's content.
                        if (!$isLettered && $ctx->sub >= 0 && $currentConceptHasProse && $currentConceptFs !== null && $hv !== null && $hv <= $currentConceptFs - 0.8 && !isset($promotedGroupTopicIdx[$ctx->cur])) {
                            $pos[$i] = [$ctx->cur, $ctx->sub, 'body'];

                            continue;
                        }
                        $this->openSub($ctx, $ck, $h['name'], $it['p'], $it['x'], $flags, $review, $hv);
                        if (!$isLettered && $hv !== null) {
                            $currentConceptFs = $hv;
                            $currentConceptHasProse = false;
                        }
                    }
                } elseif ($box !== null) {
                    $t = $it['t'];
                    $txt = trim((string) $it['x']);
                    $words = P::words($txt);
                    $isProse = in_array($t, ['paragraph', 'list'], true) && !$this->isBookRunningNoise($txt) && P::m(P::LABEL_FIGURE, $txt) === null;
                    if ($it['p'] > $box['page'] && empty($it['boxed']) && $t !== 'caption' && !$this->isBookRunningNoise($txt) && $ctx->mode === 'box') {
                        // A prompt box ("Think and Reflect", "Hint") never spills across a page break onto unboxed body prose.
                        $ctx->mode = 'body';
                        $box = null;
                    } elseif ($isProse && $box['blocks'] >= 1 && $words >= 12) {
                        $bb = is_array($it['bb'] ?? null) ? $it['bb'] : null;
                        $outerLeft = $bb !== null && $box['minX0'] !== null && $bb[0] <= $box['minX0'] - 5.0;
                        $outerRight = $bb !== null && $box['maxX1'] !== null && $bb[2] >= $box['maxX1'] + 8.0;
                        $cleanPageTurn = $it['p'] > $box['page'] && $box['lastSentEnded'] && preg_match('/^\p{Lu}/u', $txt) === 1 && $words >= 15 && !$this->looksLikeBoxPrompt($txt);
                        $promptDone = $ctx->mode === 'box' && $box['sawPrompt'] && $t === 'paragraph' && $words >= 18 && !str_ends_with($txt, '?') && !$this->looksLikeBoxPrompt($txt);
                        if ($outerLeft || $outerRight || $cleanPageTurn || $promptDone) {
                            $ctx->mode = 'body';
                            $box = null;
                        }
                    }
                    if ($box !== null && in_array($t, ['paragraph', 'list', 'caption'], true) && !$this->isBookRunningNoise($txt)) {
                        $box['blocks']++;
                        $box['page'] = $it['p'];
                        if ($isProse && $words >= 6) {
                            $bb = is_array($it['bb'] ?? null) ? $it['bb'] : null;
                            if ($bb !== null) {
                                $box['minX0'] = $box['minX0'] === null ? (float) $bb[0] : min($box['minX0'], (float) $bb[0]);
                                $box['maxX1'] = $box['maxX1'] === null ? (float) $bb[2] : max($box['maxX1'], (float) $bb[2]);
                            }
                            if ($t === 'list' || str_ends_with($txt, '?') || $this->looksLikeBoxPrompt($txt)) {
                                $box['sawPrompt'] = true;
                            }
                            $box['lastSentEnded'] = preg_match('/[.!?।]["”’)]?$/u', $txt) === 1;
                        }
                    }
                }
            }
            if ($ctx->mode === 'skip' && $exerciseSection && !isset($skip[$i])) {
                $exerciseAt[$i] = true;
            }
            if (!isset($skip[$i]) && !isset($cls[$i]) && $ctx->sub >= 0 && $ctx->mode === 'body' && in_array($this->items[$i]['t'], ['paragraph', 'list', 'table'], true) && P::words((string) $this->items[$i]['x']) >= 5) {
                $currentConceptHasProse = true;
            }
            $pos[$i] = [$ctx->cur, $ctx->sub, $ctx->mode];
        }

        return ['ck' => $ck, 'name' => $name, 'warnings' => $warnings, 'ctx' => $ctx, 'cls' => $cls, 'pos' => $pos, 'exerciseAt' => $exerciseAt, 'headCount' => $headCount, 'from' => $from, 'to' => $to, 'pageFrom' => $pageFrom, 'pageTo' => $pageTo, 's' => $s];
    }

    /**
     * Book wide share of chapters that use a term. Words every chapter uses ("government", "people") are not what a
     * chapter is about, so the miner damps them. Only meaningful for a book of at least three chapters.
     *
     * @param list<array<string,mixed>> $states
     * @return array<string,float>
     */
    /** @return array<string,float> */
    private function genericTermsFromItems(array $states, TextbookConceptMiner $miner): array
    {
        $n = count($states);
        if ($n < 3) {
            return [];
        }
        $df = [];
        foreach ($states as $st) {
            $set = [];
            for ($i = $st['from']; $i < $st['to']; $i++) {
                $it = $this->items[$i];
                if (!in_array($it['t'], ['paragraph', 'list'], true) || $this->isBookRunningNoise($it['x'])) {
                    continue;
                }
                $mode = $st['pos'][$i][2] ?? 'body';
                if (!in_array($mode, ['body', 'info_box'], true)) {
                    continue;
                }
                foreach ($miner->termSet($it['x']) as $k => $_) {
                    $set[$k] = true;
                }
            }
            foreach ($set as $k => $_) {
                $df[$k] = ($df[$k] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($df as $k => $c) {
            if ($c / $n >= 0.5) {
                $out[$k] = round($c / $n, 2);
            }
        }

        return $out;
    }

    /** Short broken running-header / OCR scrap printed at page edges or glued into body order. */
    private function isBookRunningNoise(string $x): bool
    {
        $t = P::norm($x);
        if ($t === '') {
            return true;
        }
        $w = P::words($t);
        if ($w <= 12 && mb_strlen($t) <= 85) {
            $k = P::key($t);
            if ($k !== '' && isset($this->furniture[$k])) {
                return true;
            }
            // Spaced-out OCR running header/footer fragment ("India a n d B e y o n d", "adGer 9 Part 2", "ade9Part2Gr").
            if (preg_match('/(?:\b\p{L}\s+){3,}\p{L}\b/u', $t) === 1 && !preg_match('/[.!?]$/u', $t)) {
                return true;
            }
            if (preg_match('/^(?:understanding\s*society|india\s+and\s+beyond|grade\s*\d+\s*part|adger\s*\d|ade\d+part)/iu', str_replace(' ', '', $t)) === 1
                || (preg_match('/^(?:understanding\s+society\s*:?|india\s+a\s*n\s*d\s+b\s*e\s*y\s*o\s*n\s*d|grade\s+\d+\s+part\s+\d+|\d{1,3}\s*[–\-]\s+)/iu', $t) === 1 && $w <= 10 && !preg_match('/[.!?]$/u', $t))) {
                return true;
            }
        }

        return false;
    }

    private function isMostlyLatin(string $s): bool
    {
        $letters = preg_match_all('/\p{L}/u', $s);
        if (!$letters) {
            return true;
        }

        return preg_match_all('/\p{Latin}/u', $s) / $letters >= 0.5;
    }

    /** Whether a paragraph reads like a student prompt/question inside a reader box. */
    private function looksLikeBoxPrompt(string $x): bool
    {
        $t = trim($x);
        if (str_ends_with($t, '?')) {
            return true;
        }

        return preg_match('/^(?:explore|identify|locate|discuss|recall|do\s+you\s+remember|you\s+may\s+recall|in\s+(?:class|grade)\s+\w+.*?\byou\s+(?:have|may)|think\s+back|find\s+out|compare|watch|imagine|write|draw|share|on\s+a\s+map\s+of|consider\s+the\s+following)\b/iu', $t) === 1;
    }

    private function genericTerms(array $states, TextbookConceptMiner $miner): array
    {
        $n = count($states);
        if ($n < 3) {
            return [];
        }
        $df = [];
        foreach ($states as $st) {
            $set = [];
            foreach ($st['ctx']->prose as $pr) {
                foreach ($miner->termSet($pr['text']) as $k => $_) {
                    $set[$k] = true;
                }
            }
            foreach ($set as $k => $_) {
                $df[$k] = ($df[$k] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($df as $k => $c) {
            if ($c / $n >= 0.5) {
                $out[$k] = round($c / $n, 2);
            }
        }

        return $out;
    }

    /**
     * Pass 1 over a chapter: patterns (definitions, principles, labelled blocks, tables) and the prose sentences that
     * the patterns did not use.
     *
     * @param array<string,mixed> $st
     * @param array<int,bool> $skip
     */
    private function collectChapter(array $st, array $skip): void
    {
        ['ck' => $ck, 'ctx' => $ctx, 'cls' => $cls, 'pos' => $pos, 'from' => $from, 'to' => $to, 'pageFrom' => $pageFrom, 'pageTo' => $pageTo] = $st;
        for ($i = $from; $i < $to; $i++) {
            if (isset($skip[$i]) || isset($ctx->consumed[$i])) {
                continue;
            }
            $it = $this->items[$i];
            $h = $cls[$i] ?? null;
            if ($h !== null && in_array($h['kind'], ['mode', 'topic'], true)) {
                continue;
            }
            [$ctx->cur, $ctx->sub, $ctx->mode] = $pos[$i];
            if ($it['t'] === 'margin_term') {
                if (!in_array($ctx->mode, ['skip', 'box'], true)) {
                    $this->marginTerm($ctx, $it);
                }
                continue;
            }
            if ($h !== null && $h['kind'] === 'label') {
                if (in_array($ctx->mode, ['skip', 'box'], true)) {
                    $ctx->skippedBlocks++;
                    continue;
                }
                $this->labelBlock($ctx, $ck, $i, $to, $it, true);
                continue;
            }

            if (in_array($ctx->mode, ['skip', 'box'], true)) {
                $ctx->skippedBlocks++;
                continue;
            }
            if (in_array($it['t'], self::OPAQUE_TYPES, true)) {
                continue;
            }
            if (P::m(P::LABEL_FIGURE, $it['x']) !== null) {
                continue;
            }
            if (($m = P::m(P::LABEL_TABLE, $it['x'])) && P::words($it['x']) <= 40) {
                if ($ctx->cur < 0) {
                    $this->flag($ctx, $it['p'], $it['x'], 'Table caption before the first topic');
                } else {
                    $this->tableConcept($ctx, $ck, $it);
                }
                continue;
            }
            if ($ctx->cur < 0) {
                $this->flag($ctx, $it['p'], $it['x'], 'Text before the first topic');
                continue;
            }
            if ($ctx->mode === 'summary') {
                $this->summaryBlock($ctx, $ck, $it);
                continue;
            }
            if ($ctx->mode === 'terms') {
                $this->termsBlock($ctx, $ck, $it);
                continue;
            }
            if ($this->labelKind($it['x'], false) !== null) {
                $this->labelBlock($ctx, $ck, $i, $to, $it, false);
                continue;
            }
            $this->bodyBlock($ctx, $ck, $i, $it);
        }

        $this->flagUncaptionedTables($ctx, $pageFrom, $pageTo);
    }

    /**
     * Pass 2: paragraph level mining, then keys, review flags and counts.
     *
     * @param array<string,mixed> $st
     * @param array<string,float> $generic
     * @return array<string,mixed>
     */
    private function finishChapter(array $st, TextbookConceptMiner $miner, array $generic): array
    {
        ['ck' => $ck, 'name' => $name, 'warnings' => $warnings, 'ctx' => $ctx, 'from' => $from, 'to' => $to, 'pageFrom' => $pageFrom, 'pageTo' => $pageTo, 's' => $s] = $st;
        $this->mineChapter($ctx, $miner, $generic);

        // Finalise keys, review flags and counts.
        $topicsOut = [];
        $nt = 0;
        $ns = 0;
        $nc = 0;
        foreach ($ctx->topics as $ti => $t) {
            $tk = $ck . '-t' . ($ti + 1);
            $subs = [];
            foreach ($t['subs'] as $si => $sub) {
                $sk = $tk . '-s' . ($si + 1);
                $subs[] = [
                    'key' => $sk, 'name' => $sub['name'], 'page' => $sub['page'], 'evidence' => $sub['evidence'],
                    'flags' => $sub['flags'], 'needs_review' => $sub['needs_review'] || $sub['concepts'] === [],
                    'concepts' => $this->finishConcepts($sk, $sub['concepts']),
                ];
                $ns++;
                $nc += count($sub['concepts']);
            }
            $empty = $t['concepts'] === [] && $subs === [];
            $flags = $t['flags'];
            if ($empty) {
                $flags[] = 'no_concepts_found';
            }
            $topicsOut[] = [
                'key' => $tk, 'name' => $t['name'], 'page' => $t['page'], 'evidence' => $t['evidence'],
                'flags' => array_values(array_unique($flags)), 'needs_review' => $t['needs_review'] || $empty,
                'concepts' => $this->finishConcepts($tk, $t['concepts']),
                'subtopics' => $subs,
            ];
            $nt++;
            $nc += count($t['concepts']);
        }
        foreach ($topicsOut as &$to2) {
            foreach ($to2['subtopics'] as &$sb) {
                $sb['flags'] = array_values(array_unique($sb['flags'] + ($sb['concepts'] === [] ? [] : [])));
            }
            unset($sb);
        }
        unset($to2);

        $noText = [];
        for ($p = $pageFrom; $p <= $pageTo; $p++) {
            if (!isset($this->pageHasText[$p])) {
                $noText[] = $p;
            }
        }
        if ($noText !== []) {
            $warnings[] = (count($noText) === 1 ? 'Page ' : 'Pages ') . $this->ranges($noText) . (count($noText) === 1 ? ' has' : ' have') . ' no extracted text';
        }
        $rp = array_values(array_filter(range($pageFrom, max($pageFrom, $pageTo)), fn ($p) => isset($this->reviewPages[$p])));
        if ($rp !== []) {
            $warnings[] = 'Pages ' . $this->ranges($rp) . ': the engine marked the text for review';
        }
        if ($ctx->skippedBlocks > 0) {
            $warnings[] = sprintf('%d block(s) in exercise / objective sections were skipped on purpose', $ctx->skippedBlocks);
        }
        if (count($ctx->flagged) > $this->maxFlagged) {
            $extra = count($ctx->flagged) - $this->maxFlagged;
            $ctx->flagged = array_slice($ctx->flagged, 0, $this->maxFlagged);
            $warnings[] = sprintf('%d more unplaced block(s) were not listed', $extra);
        }

        return [
            'key' => $ck,
            'printed_number' => $s['number'],
            'name' => $name,
            'page_from' => $pageFrom,
            'page_to' => $pageTo,
            'source' => $s['source'],
            'warnings' => $warnings,
            'topics' => $topicsOut,
            'flagged' => $ctx->flagged,
            'pages_without_text' => $noText,
            'stats' => ['topics' => $nt, 'subtopics' => $ns, 'concepts' => $nc, 'reinforced_by_summary' => $ctx->reinforced],
            'coverage' => $this->coverageDetail($ctx, $miner, $pageFrom, $pageTo, $topicsOut),
        ];
    }

    /**
     * Heading mode: topics are the main headings of the chapter, concepts are the explicit sub headings under a topic
     * (nested sub headings are mapped flat under their topic, a repeated heading under one topic is one concept).
     * A concept's description is the textbook text under its heading; a topic without sub headings has no concepts.
     *
     * @param array<string,mixed> $st
     * @param array<int,bool> $skip
     * @return array<string,mixed>
     */
    /**
     * Printed page labels for absolute page numbers, or null when the contents page gave no offset.
     *
     * @param list<int> $pages
     * @return list<int>|null
     */
    private function printedPages(array $pages): ?array
    {
        if ($this->printedOffset === null) {
            return null;
        }
        $out = [];
        foreach ($pages as $p) {
            $n = $p - $this->printedOffset;
            if ($n >= 1) {
                $out[] = $n;
            }
        }

        return $out === [] ? null : $out;
    }

    /** A sentence of the text that defines the concept ("X is ...", "... is called X", "X refers to ..."), verbatim; null when none does. */
    private function definitionIn(string $name, string $body): ?string
    {
        $key = preg_quote($name, '/');
        foreach (array_slice(P::sentences(P::norm($body)), 0, 10) as $sent) {
            $sent = trim((string) preg_replace('/\s+([.,;:!?])/u', '$1', $sent));
            if ($sent === '' || mb_strlen($sent) > 420) {
                continue;
            }
            if (P::definition($sent) !== null || preg_match('/^' . $key . '\s+(?:is|are|means|refers?\s+to)\b/iu', $sent) === 1) {
                return P::clip($sent, 420);
            }
        }

        return null;
    }

    private function finishHeadingChapter(array $st, array $skip, ?TextbookConceptMiner $miner = null, array $generic = []): array
    {
        ['ck' => $ck, 'name' => $name, 'warnings' => $warnings, 'ctx' => $ctx, 'cls' => $cls, 'pos' => $pos, 'from' => $from, 'to' => $to, 'pageFrom' => $pageFrom, 'pageTo' => $pageTo, 's' => $s] = $st;
        $exerciseAt = $st['exerciseAt'] ?? [];
        $headCount = $st['headCount'] ?? 1;
        $miner ??= new TextbookConceptMiner($this->reviewThreshold);
        $hybrid = new TextbookHybridExtractor($miner, $this->reviewThreshold);

        // Body text per (topic, sub heading), plus uncovered prose, margin glossaries, labels, formulas, summary, exercises, and terms.
        $text = [];
        $isCard = [];
        $secPages = [];
        $intro = [];
        $introBlocks = [];
        $exerciseItems = [];
        $tableUnder = [];
        $topicText = [];
        $topicBlocks = [];
        $topicPages = [];
        $topicMargins = [];
        $topicLabels = [];
        $topicFormulas = [];
        $summaryItems = [];
        $termItems = [];
        $proseWords = 0;

        for ($i = $from; $i < $to; $i++) {
            if (isset($skip[$i])) {
                continue;
            }
            $it = $this->items[$i];
            [$ti, $si, $mode] = $pos[$i];

            if (isset($cls[$i])) {
                $h = $cls[$i];
                if ($h['kind'] === 'label' && $ti >= 0 && !in_array($mode, ['skip', 'box'], true)) {
                    $topicLabels[$ti][] = $i;
                }
                continue;
            }

            if ($it['t'] === 'margin_term') {
                if ($ti >= 0 && !in_array($mode, ['skip', 'box'], true)) {
                    $topicMargins[$ti][] = $it;
                }
                continue;
            }

            if ($mode === 'skip' && isset($exerciseAt[$i]) && in_array($it['t'], ['paragraph', 'list', 'table'], true) && !$this->isBookRunningNoise($it['x'])) {
                $exerciseItems[] = ['page' => (int) $it['p'], 'text' => P::norm($it['x'])];
                continue;
            }
            if ($mode === 'summary' && in_array($it['t'], ['paragraph', 'list', 'table'], true) && !$this->isBookRunningNoise($it['x'])) {
                $summaryItems[] = $it;
                continue;
            }
            if ($mode === 'terms' && in_array($it['t'], ['paragraph', 'list'], true) && !$this->isBookRunningNoise($it['x'])) {
                $termItems[] = $it;
                continue;
            }

            if ($mode === 'body' && $it['t'] === 'table' && $ti >= 0 && $si >= 0 && P::words($it['x']) >= 3) {
                $tableUnder["$ti:$si"][] = $it['x'];
                $secPages["$ti:$si"][$it['p']] = true;
                continue;
            }

            if (!in_array($mode, ['body', 'info_box'], true) || !in_array($it['t'], ['paragraph', 'list'], true) || P::m(P::LABEL_FIGURE, $it['x']) !== null) {
                continue;
            }
            if ($this->isBookRunningNoise($it['x']) || preg_match('/^(?:legend|major\s+centres|\*\s*names?\s+marked)/iu', trim($it['x'])) === 1) {
                continue;
            }

            if ($ti < 0) {
                if (in_array($mode, ['body', 'info_box'], true)) {
                    $intro[] = $it['x'];
                    $introBlocks[] = ['page' => (int) $it['p'], 'text' => $it['x'], 'source' => $mode];
                }
                continue;
            }

            if (P::isFormulaLine($it['x'])) {
                $topicFormulas[$ti][] = ['i' => $i, 'it' => $it, 'si' => $si];
            }

            if ($si < 0 || $mode === 'info_box') {
                $w = P::words($it['x']);
                $isTimeline = preg_match('/^\d{3,4}(?:[–\-]\d{2,4})?(?:\s*c\.)?\s*:/u', $it['x']) === 1 && $w <= 28;
                if (!$isTimeline) {
                    $topicBlocks[$ti][] = ['page' => (int) $it['p'], 'text' => $it['x'], 'source' => $mode];
                    $proseWords += $w;
                    if ($mode === 'body' && $si < 0) {
                        $topicText[$ti][] = $it['x'];
                        $topicPages[$ti][$it['p']] = true;
                    }
                }
                continue;
            }

            if ($mode === 'body') {
                $w = P::words($it['x']);
                $isTimeline = preg_match('/^\d{3,4}(?:[–\-]\d{2,4})?(?:\s*c\.)?\s*:/u', $it['x']) === 1 && $w <= 28;
                if ($isTimeline) {
                    continue;
                }
                $text["$ti:$si"][] = $it['x'];
                $proseWords += $w;
                if (!empty($it['card'])) {
                    $isCard["$ti:$si"] = true;
                }
                $secPages["$ti:$si"][$it['p']] = true;
            }
        }

        $topicsOut = [];
        $nt = 0;
        $nc = 0;
        $narrativeDone = false;
        if ($headCount === 0 && count($ctx->topics) === 1 && ($topicBlocks[0] ?? []) !== []) {
            $narrativeOut = $this->organizeNarrativeChapterTopics(
                $ck,
                $name,
                $ctx->topics[0],
                $topicBlocks[0],
                $topicFormulas[0] ?? [],
                $topicMargins[0] ?? [],
                $hybrid,
                $generic,
                $ctx
            );
            if ($narrativeOut !== null) {
                $topicsOut = $narrativeOut['topics'];
                $nt = count($topicsOut);
                foreach ($topicsOut as $tRow) {
                    $nc += count($tRow['concepts']);
                }
                $warnings = array_values(array_diff($warnings, ['No topic headings were found; the chapter name is used as the single topic.']));
                $narrativeDone = true;
            }
        }
        if (!$narrativeDone && $headCount === 0 && $introBlocks !== []) {
            $introTopic = $this->maybeBuildIntroTopic($ck, $name, $introBlocks, $hybrid, $generic);
            if ($introTopic !== null) {
                $topicsOut[] = $introTopic;
                $nt++;
                $nc += count($introTopic['concepts']);
                $intro = []; // consumed by structured opening topic
            }
        }
        if (!$narrativeDone) {
        foreach ($ctx->topics as $ti => $t) {
            $tk = $ck . '-t' . ($nt + 1);
            $concepts = [];
            $seen = [];
            foreach ($t['subs'] as $si => $sub) {
                // A leading single lower case letter is an icon glyph the PDF printed in front of a box heading.
                $sub['name'] = trim((string) preg_replace('/^\p{Ll}\s+(?=\p{Lu})/u', '', $sub['name']));
                // Strip structural numbering prefixes ("a) ", "b) ", "(a) ", "1) ") from display concept names while preserving verbatim evidence.
                $sub['name'] = self::cleanConceptName($sub['name']);
                $key = P::key($sub['name']);
                if ($key !== '' && $key === P::key((string) $t['name'])) {
                    // Never duplicate the parent topic's own name as a child concept.
                    continue;
                }
                $page = (int) $sub['page'];
                $reason = null;
                $replaceIdx = null;
                $baseKey = P::key((string) preg_replace('/\s*\([^)]+\)\s*/u', ' ', $sub['name']));
                $matchKey = isset($seen[$key]) ? $key : ($baseKey !== '' && isset($seen[$baseKey]) && ($concepts[$seen[$baseKey]]['kind'] ?? '') === 'term' ? $baseKey : null);
                if ($key === '' || isset($this->furniture[$key])) {
                    $reason = 'Sub heading is a running header or footer; dropped';
                } elseif (P::m(P::LABEL_FIGURE, $sub['name']) !== null || P::m(P::LABEL_TABLE, $sub['name']) !== null) {
                    $reason = 'Sub heading is a figure or table caption; dropped';
                } elseif ($matchKey !== null) {
                    $ref = &$concepts[$seen[$matchKey]];
                    if (($ref['kind'] ?? '') === 'term' && !isset($isCard["$ti:$si"]) && !empty($text["$ti:$si"])) {
                        // A full prose subtopic replaces an earlier diagram/card blurb with the same name (e.g., Fig 5.2 summary cards).
                        $replaceIdx = $seen[$matchKey];
                        unset($ref);
                    } else {
                        // The same heading again under one topic: one concept, with the further pages added.
                        $ref['pages'] = array_values(array_unique(array_merge($ref['pages'], array_keys($secPages["$ti:$si"] ?? []), [$page])));
                        sort($ref['pages']);
                        unset($ref);
                        continue;
                    }
                }
                if ($reason !== null) {
                    $this->flag($ctx, $page, $sub['evidence'], $reason);
                    continue;
                }
                if (preg_match('/^(?:proof|solution|answer|worked\s+example|discussion|note|hint|exercise|question|problem)(?:\s+\d+(?:\.\d+)*)?$/iu', trim($sub['name'])) === 1) {
                    $this->flag($ctx, $page, $sub['evidence'], 'Generic pedagogical or proof label; not accepted as an educational concept');
                    continue;
                }
                $ev = P::norm((string) $sub['evidence']);
                if (!str_contains($this->pageText[$page] ?? '', $ev)) {
                    $ev = P::norm($sub['name']);
                }
                $flags = $sub['flags'];
                $verified = str_contains($this->pageText[$page] ?? '', $ev);
                if (!$verified) {
                    $flags[] = 'Heading could not be verified against the page text';
                }
                $body0 = trim((string) preg_replace('/^\p{Ll}\s+(?=\p{Lu})/u', '', trim(implode(' ', array_map('trim', $text["$ti:$si"] ?? [])))));
                if ($body0 === '' && isset($tableUnder["$ti:$si"])) {
                    $body0 = trim(implode(' ', $tableUnder["$ti:$si"]));
                    $flags[] = 'text_is_table';
                }
                // Keep description verbatim on the concept's primary page (for provenance invariant) while content carries full multi-page text.
                $pageBodyParts = [];
                for ($pi = $from; $pi < $to; $pi++) {
                    if (isset($skip[$pi]) || isset($cls[$pi])) {
                        continue;
                    }
                    [$pti, $psi, $pmode] = $pos[$pi];
                    $pit = $this->items[$pi];
                    if ($pti === $ti && $psi === $si && $pmode === 'body' && (int) $pit['p'] === $page
                        && in_array($pit['t'], ['paragraph', 'list'], true) && !$this->isBookRunningNoise($pit['x'])) {
                        $pageBodyParts[] = trim($pit['x']);
                    }
                }
                $descSource = $pageBodyParts !== [] ? implode(' ', $pageBodyParts) : $body0;
                if ($descSource !== '' && !str_contains($this->pageText[$page] ?? '', $descSource)) {
                    $descSource = $pageBodyParts[0] ?? $body0;
                }
                if ($body0 === '' && isset($t['subs'][$si + 1])) {
                    // A heading that only introduces the sub headings after it carries no teachable text of its own.
                    $this->flag($ctx, $page, $sub['evidence'], 'Heading only groups the headings below it and has no text of its own; it is not a concept');
                    continue;
                }
                if (isset($isCard["$ti:$si"]) && $body0 !== '') {
                    // Drop diagram/map bullet-name cards ("• Saint A • Saint B...") or broken lowercase fragments ("and promotive...") without finite verbs.
                    $hasFiniteVerb = preg_match('/\b(?:is|are|was|were|has|have|had|refers|means|includes|extends|formed|divided|built|created|used|located|helps|involves|deciding|keeping)\b|[\p{Devanagari}]+(?:है|हैं)|[\p{Gujarati}]+(?:છે)/iu', $body0) === 1;
                    $isBulletNameList = substr_count($body0, '•') >= 3 && !$hasFiniteVerb && substr_count($body0, '.') <= 1;
                    $isBrokenLowerFrag = preg_match('/^\p{Ll}/u', $body0) === 1 && !$hasFiniteVerb && P::words($body0) < 12;
                    if ($isBulletNameList || $isBrokenLowerFrag) {
                        $this->flag($ctx, $page, $sub['evidence'], 'Diagram label or map list with no explanatory sentence; skipped as a standalone concept');
                        continue;
                    }
                }
                // A heading with no text under it (a diagram caption, a box label) is kept for the reviewer to judge.
                $subReview = $sub['needs_review'];
                if ($subReview && in_array('heading_at_body_size', $flags, true) && $verified && $this->hasOwnText($sub['name'], $body0)) {
                    // Equal heading and body size is only a typographic hint (term cards and bold run-in headings look like this).
                    // The heading is confirmed on the page and the text under it is a real passage, so the hint alone decides nothing.
                    $other = array_diff($flags, ['heading_at_body_size']);
                    if (array_intersect($other, ['heading_looks_like_a_sentence', 'subheading_without_parent_topic']) === []) {
                        $subReview = false;
                        $flags = array_values($other);
                    }
                }
                if (!$subReview && $body0 !== '' && !$this->hasOwnText($sub['name'], $body0)) {
                    $flags[] = 'text_under_heading_unclear';
                    $subReview = true;
                }
                $conf = $subReview || !$verified || $body0 === '' ? 0.5 : 0.9;
                if (isset($this->reviewPages[$page])) {
                    $conf -= isset($this->trustedTextPages[$page]) ? 0.05 : 0.15;
                    $flags[] = 'engine_marked_page_for_review';
                }
                $conf = max(0.0, round($conf, 2));
                $body = $body0;
                $pages = array_keys($secPages["$ti:$si"] ?? []);
                $pages[] = $page;
                $pages = array_values(array_unique($pages));
                sort($pages);
                $descExcerpt = $descSource;
                if ($descSource !== '') {
                    $dSents = P::sentences($descSource);
                    $shortDesc = trim((string) ($dSents[0] ?? $descSource));
                    if (isset($dSents[1]) && mb_strlen($shortDesc . ' ' . $dSents[1]) <= 360) {
                        $shortDesc .= ' ' . $dSents[1];
                    }
                    $descExcerpt = mb_strlen($shortDesc) <= 380 ? $shortDesc : P::clip($shortDesc, 360);
                    if (!str_contains($this->pageText[$page] ?? '', $descExcerpt)) {
                        $descExcerpt = P::clip($descSource, 360);
                    }
                }
                $newConcept = [
                    'name' => $sub['name'], 'description' => $descExcerpt === '' ? null : $descExcerpt,
                    // A term card is a term with its definition printed under it, so that text is the definition.
                    'definition' => $body === '' ? null : (isset($isCard["$ti:$si"]) ? P::clip($descExcerpt, 360) : $this->definitionIn($sub['name'], $body)),
                    // The whole text under the heading (the description is only its opening), for the intelligence step.
                    'content' => $body === '' ? null : P::clip($body, 12000),
                    'printed_pages' => $this->printedPages($pages),
                    'kind' => isset($isCard["$ti:$si"]) ? 'term' : 'heading', 'page' => $page, 'pages' => $pages, 'evidence' => $ev,
                    'confidence' => $conf, 'needs_review' => $conf < $this->reviewThreshold,
                    'flags' => array_values(array_unique($body === '' ? array_merge($flags, ['no_text_under_heading']) : $flags)),
                    'key_terms' => [],
                ];
                if ($replaceIdx !== null) {
                    $prevStub = $concepts[$replaceIdx];
                    if (!empty($prevStub['definition']) && mb_strtolower((string) $prevStub['name']) !== mb_strtolower($newConcept['name'])) {
                        $newConcept['key_terms'][] = ['term' => $prevStub['name'], 'definition' => $prevStub['definition'], 'page' => $prevStub['page']];
                    }
                    $concepts[$replaceIdx] = $newConcept;
                    $seen[$key] = $replaceIdx;
                } else {
                    $concepts[] = $newConcept;
                    $seen[$key] = count($concepts) - 1;
                }
            }

            // Labelled Definitions/Principles/Examples and standalone formulas under this topic.
            foreach ($topicLabels[$ti] ?? [] as $li) {
                $lConcept = $this->buildHeadingLabelConcept($li, $to, $seen);
                if ($lConcept !== null) {
                    $seen[P::key($lConcept['name'])] = count($concepts);
                    $concepts[] = $lConcept;
                }
            }
            foreach ($topicFormulas[$ti] ?? [] as $fm) {
                $fk = P::key($fm['it']['x']);
                if ($fk !== '' && !isset($seen[$fk]) && str_contains($this->pageText[$fm['it']['p']] ?? '', P::norm($fm['it']['x']))) {
                    $fConf = isset($this->reviewPages[$fm['it']['p']]) ? 0.6 : 0.7;
                    $seen[$fk] = count($concepts);
                    $concepts[] = [
                        'name' => P::norm($fm['it']['x']),
                        'description' => P::norm($fm['it']['x']),
                        'definition' => null,
                        'content' => P::norm($fm['it']['x']),
                        'printed_pages' => $this->printedPages([$fm['it']['p']]),
                        'kind' => 'formula',
                        'page' => (int) $fm['it']['p'],
                        'pages' => [(int) $fm['it']['p']],
                        'evidence' => P::norm($fm['it']['x']),
                        'confidence' => $fConf,
                        'needs_review' => $fConf < $this->reviewThreshold,
                        'flags' => [],
                    ];
                }
            }

            $tBody = trim(implode(' ', array_map('trim', $topicText[$ti] ?? [])));
            $tPages = array_keys($topicPages[$ti] ?? []);
            $tPages[] = (int) $t['page'];
            $tPages = array_values(array_unique($tPages));
            sort($tPages);

            $blocks = $topicBlocks[$ti] ?? [];
            $hasExplicitSubs = $t['subs'] !== [];
            $uncoveredWords = array_reduce($blocks, static fn (int $acc, array $b) => $acc + P::words($b['text']), 0);
            $hasSubstantialInfoBox = array_reduce($blocks, static fn (int $acc, array $b) => $acc + ($b['source'] === 'info_box' ? P::words($b['text']) : 0), 0) >= 75;

            if (!$hasExplicitSubs && $uncoveredWords >= 20) {
                $hasFormalCue = false;
                if ($uncoveredWords < 65) {
                    foreach ($blocks as $blk) {
                        if (P::principle($blk['text']) !== null || (($d = P::definition($blk['text'])) !== null && !$d['uncertain']) || P::inlineDefinition($blk['text']) !== null || P::subjectIs($blk['text']) !== null) {
                            $hasFormalCue = true;
                            break;
                        }
                    }
                }
                if ($uncoveredWords >= 65 || count($blocks) >= 2 || $hasFormalCue) {
                    // Narrative topic without subheadings: extract explicit inline definitions (>= 20 words) & thematic idea units.
                    $extracted = $hybrid->extract(
                        $t['name'],
                        $blocks,
                        $this->pageText,
                        $this->reviewPages,
                        $this->trustedTextPages,
                        $generic,
                        $seen,
                        fn (string $nm, string $kd = 'explanation') => $this->badConceptName($nm, $kd),
                        20,
                        false
                    );
                    foreach ($extracted as $ec) {
                        $ec['printed_pages'] = $this->printedPages($ec['pages']);
                        $seen[P::key($ec['name'])] = count($concepts);
                        $concepts[] = $ec;
                    }
                }
            } elseif ($hasExplicitSubs && ($uncoveredWords >= 100 || $hasSubstantialInfoBox)) {
                // Even when subheadings exist, recover distinct concepts from substantial uncovered narrative/sidebars.
                $supplemental = $hybrid->extract(
                    $t['name'],
                    $blocks,
                    $this->pageText,
                    $this->reviewPages,
                    $this->trustedTextPages,
                    $generic,
                    $seen,
                    fn (string $nm, string $kd = 'explanation') => $this->badConceptName($nm, $kd),
                    75,
                    true
                );
                foreach ($supplemental as $ec) {
                    $ec['printed_pages'] = $this->printedPages($ec['pages']);
                    $seen[P::key($ec['name'])] = count($concepts);
                    $concepts[] = $ec;
                }
            }

            // Bind margin vocabulary entries into the concepts that teach them; in headings mode never mint standalone glossary concepts.
            $this->bindMarginTermsToConcepts($concepts, $topicMargins[$ti] ?? [], $seen, false);

            // Deduplicate: a topic must never contain a concept matching its own normalized name.
            $tNormKey = P::key((string) $t['name']);
            if ($tNormKey !== '') {
                $concepts = array_values(array_filter($concepts, static fn (array $c): bool => P::key((string) ($c['name'] ?? '')) !== $tNormKey));
            }
            $topicsOut[] = [
                'key' => $tk, 'name' => $t['name'], 'page' => $t['page'], 'evidence' => $t['evidence'],
                'flags' => array_values(array_unique($t['flags'])), 'needs_review' => $t['needs_review'],
                // Text between the topic heading and its first sub heading: context for the topic's concepts.
                'content' => $tBody === '' ? null : P::clip($tBody, 6000),
                'concepts' => $this->finishConcepts($tk, $concepts),
                'subtopics' => [],
            ];
            $nt++;
            $nc += count($concepts);
        }
        }

        // Glossary / Key terms section placed on best-matching topic when present.
        $nc += $this->attachHybridGlossary($topicsOut, $termItems);

        // Chapter summary takeaways ("Before we move on...", "Chapter Summary") reinforce matching concepts and validate coverage.
        [$reinforced, $summaryValidation] = $this->reinforceHeadingFromSummaryDetailed($topicsOut, $summaryItems);

        $repWords = 0;
        foreach ($topicsOut as $tOut) {
            foreach ($tOut['concepts'] as $cOut) {
                $repWords += P::words((string) ($cOut['content'] ?? $cOut['description'] ?? ''));
            }
        }
        $repWords = min($proseWords, $repWords);

        $noText = [];
        for ($p = $pageFrom; $p <= $pageTo; $p++) {
            if (!isset($this->pageHasText[$p])) {
                $noText[] = $p;
            }
        }
        if ($noText !== []) {
            $warnings[] = (count($noText) === 1 ? 'Page ' : 'Pages ') . $this->ranges($noText) . (count($noText) === 1 ? ' has' : ' have') . ' no extracted text';
        }
        $rp = array_values(array_filter(range($pageFrom, max($pageFrom, $pageTo)), fn ($p) => isset($this->reviewPages[$p])));
        if (count($ctx->flagged) > $this->maxFlagged) {
            $ctx->flagged = array_slice($ctx->flagged, 0, $this->maxFlagged);
        }

        return [
            'key' => $ck,
            'printed_number' => $s['number'],
            'name' => $name,
            'page_from' => $pageFrom,
            'page_to' => $pageTo,
            'source' => $s['source'],
            'warnings' => $warnings,
            'topics' => $topicsOut,
            'exercises' => $exerciseItems,
            'intro' => ($ib = trim(implode(' ', array_map('trim', $intro)))) === '' ? null : P::clip($ib, 6000),
            'flagged' => $ctx->flagged,
            'pages_without_text' => $noText,
            'stats' => ['topics' => $nt, 'subtopics' => 0, 'concepts' => $nc, 'reinforced_by_summary' => $reinforced, 'exercises' => count($exerciseItems)],
            'coverage' => [
                'hierarchy' => 'headings', 'status' => $rp !== [] ? 'review' : 'text_covered', 'prose_words' => $proseWords, 'represented_words' => $repWords,
                'unprocessed_sections' => [], 'unprocessed_section_count' => 0, 'unprocessed_words' => max(0, $proseWords - $repWords), 'thin_sections' => [],
                'untouched_pages' => [], 'ocr_review_pages' => $rp, 'mapping_issues' => 0, 'unverified_dropped' => 0,
                'summary_validation' => $summaryValidation,
            ],
        ];
    }

    /**
     * Binds short margin glossary definitions into covering concepts as structured key_terms
     * instead of turning supporting vocabulary (e.g. "Bāchārī", "Mansab") into standalone fragment concepts.
     *
     * @param list<array<string,mixed>> $concepts
     * @param list<array<string,mixed>> $margins
     * @param array<string,int> $seen
     */
    private function bindMarginTermsToConcepts(array &$concepts, array $margins, array &$seen, bool $allowStandalone = true): void
    {
        foreach ($margins as $mt) {
            $term = P::trimSet((string) ($mt['term'] ?? ''), " \t:：-–—");
            $def = P::norm((string) ($mt['def'] ?? ''));
            $ev = P::norm((string) ($mt['x'] ?? ''));
            $page = (int) ($mt['p'] ?? 0);
            $pt = $this->pageText[$page] ?? '';
            if ($term === '' || P::words($def) < 3 || $ev === '' || !str_contains($pt, $ev)) {
                continue;
            }
            $tk = P::key($term);
            if ($tk === '' || $this->badConceptName($term, 'definition') !== null) {
                continue;
            }

            if (isset($seen[$tk])) {
                $ci = $seen[$tk];
                if (isset($concepts[$ci])) {
                    $concepts[$ci]['key_terms'][] = ['term' => $term, 'definition' => $def, 'page' => $page];
                    if (!in_array('in_glossary', $concepts[$ci]['flags'], true)) {
                        $concepts[$ci]['flags'][] = 'in_glossary';
                    }
                    $concepts[$ci]['confidence'] = min(1.0, round((float) $concepts[$ci]['confidence'] + 0.05, 2));
                }
                continue;
            }

            // If a concise margin gloss (< 35 words) explains a term already taught in a concept on this topic, attach as key_terms.
            if (P::words($def) < 35 && $concepts !== []) {
                $bestIdx = null;
                $bestScore = 0;
                $termTokens = P::tokens($term);
                foreach ($concepts as $ci => $c) {
                    $hay = (string) ($c['name'] ?? '') . ' ' . (string) ($c['content'] ?? '') . ' ' . (string) ($c['description'] ?? '');
                    $score = 0;
                    if (mb_stripos($hay, $term) !== false) {
                        $score += 5;
                    }
                    foreach ($termTokens as $tt) {
                        if (mb_stripos($hay, $tt) !== false) {
                            $score += 2;
                        }
                    }
                    if (in_array($page, (array) ($c['pages'] ?? []), true)) {
                        $score += 1;
                    }
                    if ($score > $bestScore && $score >= 2) {
                        $bestScore = $score;
                        $bestIdx = $ci;
                    }
                }
                if ($bestIdx !== null) {
                    $concepts[$bestIdx]['key_terms'][] = ['term' => $term, 'definition' => $def, 'page' => $page];
                    if (!in_array('has_margin_vocabulary', $concepts[$bestIdx]['flags'], true)) {
                        $concepts[$bestIdx]['flags'][] = 'has_margin_vocabulary';
                    }
                    continue;
                }
            }

            if (!$allowStandalone) {
                // Attach supporting glossary/margin terms to the nearest concept on the same page instead of minting standalone concepts.
                if ($concepts !== []) {
                    $targetIdx = count($concepts) - 1;
                    foreach ($concepts as $ci => $c) {
                        if (in_array($page, (array) ($c['pages'] ?? []), true)) {
                            $targetIdx = $ci;
                        }
                    }
                    $concepts[$targetIdx]['key_terms'][] = ['term' => $term, 'definition' => $def, 'page' => $page];
                    if (!in_array('has_margin_vocabulary', $concepts[$targetIdx]['flags'], true)) {
                        $concepts[$targetIdx]['flags'][] = 'has_margin_vocabulary';
                    }
                }
                continue;
            }

            $mConcept = $this->buildMarginConcept($mt, $seen);
            if ($mConcept !== null) {
                $seen[$tk] = count($concepts);
                $concepts[] = $mConcept;
            }
        }
    }

    /** Builds a concept row from a verified margin glossary entry, or null when malformed. */
    private function buildMarginConcept(array $it, array $seen): ?array
    {
        $term = P::trimSet((string) ($it['term'] ?? ''), " \t:：-–—");
        $def = P::norm((string) ($it['def'] ?? ''));
        $ev = P::norm((string) ($it['x'] ?? ''));
        $page = (int) $it['p'];
        $pt = $this->pageText[$page] ?? '';
        if ($term === '' || P::words($def) < 3 || $ev === '' || !str_contains($pt, $ev)) {
            return null;
        }
        if ($this->badConceptName($term, 'definition') !== null || isset($seen[P::key($term)])) {
            return null;
        }
        // Clip any stray trailing timeline year or diagram ticks merged into the margin definition if it still verifies cleanly.
        $cleanDef = preg_replace('/(?:\s+\d+\.)+$|\s+\d{3,4}$/u', '', $def) ?? $def;
        if (!str_contains($pt, $cleanDef)) {
            $cleanDef = $def;
        }
        $flags = ['margin_reconstructed'];
        $conf = !empty($it['colon']) ? 0.85 : 0.5;
        if (empty($it['colon'])) {
            $flags[] = 'margin_term_uncertain';
        }
        if (isset($this->reviewPages[$page])) {
            $conf -= isset($this->trustedTextPages[$page]) ? 0.05 : 0.15;
            $flags[] = 'engine_marked_page_for_review';
        }
        $conf = max(0.0, round($conf, 2));

        return [
            'name' => $term,
            'description' => P::clip($cleanDef, 1500),
            'definition' => P::clip($cleanDef, 1500),
            'content' => P::clip($cleanDef, 3500),
            'printed_pages' => $this->printedPages([$page]),
            'kind' => 'definition',
            'page' => $page,
            'pages' => [$page],
            'evidence' => P::clip($ev, 300),
            'confidence' => $conf,
            'needs_review' => $conf < $this->reviewThreshold,
            'flags' => $flags,
        ];
    }

    /** Builds a concept from a labelled Definition / Principle / Theorem / Example heading when not already covered. */
    private function buildHeadingLabelConcept(int $idx, int $to, array $seen): ?array
    {
        $it = $this->items[$idx];
        $kind = $this->labelKind($it['x'], true);
        if (!in_array($kind, ['definition', 'principle', 'example'], true)) {
            return null;
        }
        if ($kind === 'example') {
            $afterEx = trim((string) preg_replace(P::LABEL_EXAMPLE, '', $it['x']));
            $afterEx = trim((string) preg_replace('/^\s*(?:\d+(?:\.\d+)*)?\s*[:.\-–—]?\s*/u', '', $afterEx));
            // Bare "Example 1:" headings without a descriptive concept subtitle belong to body narrative flow, not standalone concepts.
            if ($afterEx === '' || P::words($afterEx) < 2) {
                return null;
            }
        }
        $name = P::clip(P::trimSet($it['x'], " \t:–—-"), 100);
        if ($kind === 'definition') {
            $after = trim((string) preg_replace(P::LABEL_DEFINITION, '', $it['x']));
            $d = P::definition(P::trimSet($after, " \t:.-–—"));
            if ($d !== null) {
                $name = $d['term'];
            }
        }
        $nk = P::key($name);
        if ($nk === '' || isset($seen[$nk]) || $this->badConceptName($name, $kind) !== null) {
            return null;
        }
        $page = (int) $it['p'];
        $pt = $this->pageText[$page] ?? '';
        $ev = P::clip(P::norm($it['x']), 300);
        if (!str_contains($pt, $ev)) {
            return null;
        }
        $desc = null;
        $nx = $this->items[$idx + 1] ?? null;
        if ($idx + 1 < $to && $nx !== null && $nx['p'] === $page && in_array($nx['t'], ['paragraph', 'list'], true)) {
            $candidate = P::clip(P::norm($nx['x']), 1500);
            if ($candidate !== '' && str_contains($pt, $candidate)) {
                $desc = $candidate;
            }
        }
        $conf = in_array($kind, ['definition', 'principle'], true) ? 0.85 : 0.8;
        if ($desc === null) {
            $conf -= 0.1;
        }
        if (isset($this->reviewPages[$page])) {
            $conf -= isset($this->trustedTextPages[$page]) ? 0.05 : 0.15;
        }
        $conf = max(0.0, round($conf, 2));

        return [
            'name' => $name,
            'description' => $desc ?? $ev,
            'definition' => in_array($kind, ['definition', 'principle'], true) ? $desc : null,
            'content' => $desc ?? $ev,
            'printed_pages' => $this->printedPages([$page]),
            'kind' => $kind,
            'page' => $page,
            'pages' => [$page],
            'evidence' => $ev,
            'confidence' => $conf,
            'needs_review' => $conf < $this->reviewThreshold,
            'flags' => ['labelled_' . $kind],
        ];
    }

    /** @param list<array<string,mixed>> $topicsOut @param list<array<string,mixed>> $termItems */
    private function attachHybridGlossary(array &$topicsOut, array $termItems): int
    {
        if ($topicsOut === [] || $termItems === []) {
            return 0;
        }
        $added = 0;
        $existing = [];
        $tokIdx = [];
        foreach ($topicsOut as $ti => $t) {
            foreach (P::tokens($t['name']) as $tk) {
                $tokIdx[$tk][$ti] = true;
            }
            foreach ($t['concepts'] as $ci => $c) {
                $existing[P::key($c['name'])] = [$ti, $ci];
                foreach (P::tokens($c['name']) as $tk) {
                    $tokIdx[$tk][$ti] = true;
                }
            }
        }
        foreach ($termItems as $it) {
            $lines = $it['l'] ?? [$it['x']];
            $page = (int) $it['p'];
            $pt = $this->pageText[$page] ?? '';
            foreach ($lines as $line) {
                $line = trim((string) preg_replace('/^(?:[•▪●○◦·\-–*]|\d+[.)])\s*/u', '', $line));
                if (!($m = P::m('/^(?<t>[^:–—]{2,60}?)\s*(?::|\s[–—-]\s|—)\s*(?<d>\S.{6,})$/u', $line)) || P::words($m['t']) > 6) {
                    continue;
                }
                $term = trim($m['t']);
                $tk = P::key($term);
                if ($tk === '' || $this->badConceptName($term, 'term') !== null || !str_contains($pt, P::norm($line))) {
                    continue;
                }
                if (isset($existing[$tk])) {
                    [$ti, $ci] = $existing[$tk];
                    $ref = &$topicsOut[$ti]['concepts'][$ci];
                    if (!in_array('in_glossary', $ref['flags'], true)) {
                        $ref['flags'][] = 'in_glossary';
                        $ref['confidence'] = min(1.0, round($ref['confidence'] + 0.1, 2));
                        $ref['needs_review'] = $ref['confidence'] < $this->reviewThreshold;
                    }
                    unset($ref);
                    continue;
                }
                $score = [];
                foreach (P::tokens($line) as $tok) {
                    foreach ($tokIdx[$tok] ?? [] as $ti => $_) {
                        $score[$ti] = ($score[$ti] ?? 0) + 1;
                    }
                }
                $targetTi = $score !== [] ? (int) array_key_first(array_filter($score, static fn ($v) => $v === max($score))) : 0;
                $topicsOut[$targetTi]['concepts'][] = [
                    'key' => $topicsOut[$targetTi]['key'] . '-k' . (count($topicsOut[$targetTi]['concepts']) + 1),
                    'name' => $term,
                    'description' => P::clip(P::norm($line), 1500),
                    'definition' => P::clip(P::norm($line), 1500),
                    'content' => P::clip(P::norm($line), 3500),
                    'printed_pages' => $this->printedPages([$page]),
                    'kind' => 'term',
                    'page' => $page,
                    'pages' => [$page],
                    'evidence' => P::clip(P::norm($line), 300),
                    'confidence' => 0.8,
                    'needs_review' => false,
                    'flags' => ['from_key_terms'],
                ];
                $existing[$tk] = [$targetTi, count($topicsOut[$targetTi]['concepts']) - 1];
                $added++;
            }
        }

        return $added;
    }

    /** @param list<array<string,mixed>> $topicsOut @param list<array<string,mixed>> $summaryItems */
    private function reinforceHeadingFromSummary(array &$topicsOut, array $summaryItems): int
    {
        return $this->reinforceHeadingFromSummaryDetailed($topicsOut, $summaryItems)[0];
    }

    /**
     * Reinforces matching concepts with `in_summary` provenance and validates summary coverage against extracted concepts.
     *
     * @param list<array<string,mixed>> $topicsOut
     * @param list<array<string,mixed>> $summaryItems
     * @return array{0:int,1:array<string,mixed>}
     */
    private function reinforceHeadingFromSummaryDetailed(array &$topicsOut, array $summaryItems): array
    {
        $emptyReport = ['total_points' => 0, 'covered_points' => 0, 'uncovered_points' => []];
        if ($topicsOut === [] || $summaryItems === []) {
            return [0, $emptyReport];
        }
        $points = [];
        foreach ($summaryItems as $it) {
            if (!empty($it['l']) && is_array($it['l'])) {
                foreach ($it['l'] as $li) {
                    $part = trim((string) preg_replace('/^[•▪●○◦·\-–—*]\s*/u', '', trim((string) $li)));
                    if (P::words($part) >= 4) {
                        $points[] = ['page' => (int) $it['p'], 'text' => $part];
                    }
                }
                continue;
            }
            $raw = str_replace('|', ' ', (string) ($it['x'] ?? ''));
            $parts = preg_split('/\r?\n|\s*[Æ•▪●○◦]\s+/u', ' ' . $raw) ?: [$raw];
            foreach ($parts as $part) {
                $part = trim((string) preg_replace('/^[•▪●○◦·\-–—*]\s*/u', '', trim($part)));
                if (P::words($part) >= 5) {
                    $points[] = ['page' => (int) $it['p'], 'text' => $part];
                }
            }
        }
        if ($points === []) {
            return [0, $emptyReport];
        }
        $reinforced = 0;
        $coveredCount = 0;
        $uncovered = [];
        $done = [];
        foreach ($points as $pt) {
            $pKey = P::key($pt['text']);
            $pTok = P::tokens($pt['text']);
            $pointCovered = false;
            foreach ($topicsOut as $ti => &$t) {
                foreach ($t['concepts'] as $ci => &$c) {
                    $cId = "$ti:$ci";
                    $ck = P::key($c['name']);
                    $cTok = P::tokens($c['name']);
                    $bodyTok = P::tokens((string) ($c['definition'] ?? $c['description'] ?? ''));
                    $nameMatch = ($ck !== '' && str_contains($pKey, $ck))
                        || (count($cTok) >= 2 && count(array_intersect($cTok, $pTok)) >= min(2, count($cTok)))
                        || (count($cTok) === 1 && mb_strlen($cTok[0]) >= 6 && in_array($cTok[0], $pTok, true));
                    $bodyMatch = count(array_intersect(array_merge($cTok, $bodyTok), $pTok)) >= 3;
                    if ($nameMatch || $bodyMatch) {
                        $pointCovered = true;
                        if (!isset($done[$cId])) {
                            $done[$cId] = true;
                            if (!in_array($pt['page'], $c['pages'], true)) {
                                $c['pages'][] = $pt['page'];
                                sort($c['pages']);
                                $c['printed_pages'] = $this->printedPages($c['pages']);
                            }
                            if (!in_array('in_summary', $c['flags'], true)) {
                                $c['flags'][] = 'in_summary';
                                $c['confidence'] = min(1.0, round($c['confidence'] + 0.1, 2));
                                $c['needs_review'] = $c['confidence'] < $this->reviewThreshold;
                            }
                            $reinforced++;
                        }
                    }
                }
                unset($c);
            }
            unset($t);
            if ($pointCovered) {
                $coveredCount++;
            } else {
                $uncovered[] = ['page' => $pt['page'], 'text' => P::clip($pt['text'], 220)];
            }
        }

        return [$reinforced, [
            'total_points' => count($points),
            'covered_points' => $coveredCount,
            'uncovered_points' => $uncovered,
        ]];
    }

    /**
     * Synthesizes a grounded opening topic when a chapter with explicit later headings opens with rich formal definitions.
     *
     * @param list<array{page:int,text:string,source:string}> $introBlocks
     * @param array<string,float> $generic
     * @return ?array<string,mixed>
     */
    private function maybeBuildIntroTopic(string $ck, string $chapterName, array $introBlocks, TextbookHybridExtractor $hybrid, array $generic): ?array
    {
        $words = array_reduce($introBlocks, static fn (int $acc, array $b) => $acc + P::words($b['text']), 0);
        $pages = array_values(array_unique(array_column($introBlocks, 'page')));
        $hasFormal = false;
        foreach ($introBlocks as $b) {
            if ($this->containsFormalConceptCue($b['text'])) {
                $hasFormal = true;
                break;
            }
        }
        if ($words < 70 || (!$hasFormal && (count($pages) < 2 || $words < 140))) {
            return null;
        }
        $concepts = $hybrid->extract($chapterName, $introBlocks, $this->pageText, $this->reviewPages, $this->trustedTextPages, $generic, [], fn (string $nm, string $kd = 'explanation') => $this->badConceptName($nm, $kd), 20, false);
        if ($concepts === []) {
            return null;
        }
        foreach ($concepts as &$ec) {
            $ec['printed_pages'] = $this->printedPages($ec['pages']);
        }
        unset($ec);
        $tk = $ck . '-t1';
        $usedNames = [];
        $title = $this->deriveNarrativeTopicTitle($concepts, $introBlocks, $usedNames, $chapterName);
        $p0 = (int) $introBlocks[0]['page'];
        $body = trim(implode(' ', array_column($introBlocks, 'text')));

        return [
            'key' => $tk,
            'name' => $title,
            'page' => $p0,
            'evidence' => P::clip(P::norm($introBlocks[0]['text']), 220),
            'flags' => ['synthesized_from_intro_definitions'],
            'needs_review' => false,
            'content' => P::clip($body, 6000),
            'concepts' => $this->finishConcepts($tk, $concepts),
            'subtopics' => [],
        ];
    }

    /**
     * Groups an unheaded narrative chapter (without explicit topic headings) into coherent pedagogical topics
     * using formal concept introductions, bounded info-box transitions, and lexical cohesion shifts.
     *
     * @param array<string,mixed> $baseTopic
     * @param list<array{page:int,text:string,source:string}> $blocks
     * @param list<array<string,mixed>> $formulas
     * @param list<array<string,mixed>> $margins
     * @param array<string,float> $generic
     * @return ?array{topics:list<array<string,mixed>>}
     */
    private function organizeNarrativeChapterTopics(
        string $ck,
        string $chapterName,
        array $baseTopic,
        array $blocks,
        array $formulas,
        array $margins,
        TextbookHybridExtractor $hybrid,
        array $generic,
        object $ctx
    ): ?array {
        $totalWords = array_reduce($blocks, static fn (int $acc, array $b) => $acc + P::words($b['text']), 0);
        $totalPages = count(array_unique(array_column($blocks, 'page')));
        if ($totalWords < 240 && $totalPages < 3) {
            return null;
        }

        $n = count($blocks);
        $remWords = array_fill(0, $n + 1, 0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $remWords[$i] = $remWords[$i + 1] + P::words($blocks[$i]['text']);
        }

        $chunks = [];
        $cur = ['blocks' => [], 'words' => 0, 'tokens' => [], 'recent' => [], 'principles' => [], 'hasDef' => false, 'hasExample' => false, 'lastSource' => 'body'];
        foreach ($blocks as $i => $b) {
            $bw = P::words($b['text']);
            $bTok = P::tokens($b['text']);
            $isFormal = $this->containsFormalConceptCue($b['text']);
            $bPrinciple = $this->namedPrincipleInText($b['text']);
            $bPrincKey = $bPrinciple !== null ? P::key((string) preg_replace('/^(?:the\s+|converse\s+of\s+(?:the\s+)?)+/iu', '', $bPrinciple)) : '';
            $isNewPrinciple = $bPrinciple !== null && $bPrincKey !== '' && !isset($cur['principles'][$bPrincKey]);
            $isExample = preg_match('/\bexample\b|\bconsider\b|\bimagine\b|\blet\s+[a-z]\b/iu', $b['text']) === 1;
            $isInfoTurn = $b['source'] === 'info_box' && $cur['lastSource'] !== 'info_box';

            // Compare against a sliding window of recent blocks so early vocabulary does not mask genuine later topic shifts.
            $recentToks = [];
            foreach ($cur['recent'] as $rList) {
                foreach ($rList as $rt) {
                    $recentToks[$rt] = true;
                }
            }
            $recentKeys = array_keys($recentToks);
            $sim = ($recentKeys === [] || $bTok === []) ? 1.0 : count(array_intersect($bTok, $recentKeys)) / max(1, min(count($bTok), 16));

            $shouldSplit = $cur['blocks'] !== [] && $remWords[$i] >= 45 && (
                ($isInfoTurn && $cur['words'] >= 110 && $bw >= 25 && $sim <= 0.25)
                || ($isNewPrinciple && $cur['words'] >= 110)
                || ($isFormal && $cur['words'] >= 135 && $sim <= 0.16 && ($cur['hasExample'] || $cur['lastSource'] === 'info_box' || $cur['hasDef']))
                || ($cur['words'] >= 180 && $sim <= 0.10)
            );
            if ($shouldSplit) {
                $chunks[] = $cur;
                $cur = ['blocks' => [], 'words' => 0, 'tokens' => [], 'recent' => [], 'principles' => [], 'hasDef' => false, 'hasExample' => false, 'lastSource' => $b['source']];
            }
            $cur['blocks'][] = $b;
            $cur['words'] += $bw;
            foreach ($bTok as $t) {
                $cur['tokens'][$t] = true;
            }
            $cur['recent'][] = $bTok;
            if (count($cur['recent']) > 3) {
                array_shift($cur['recent']);
            }
            if ($bPrinciple !== null && $bPrincKey !== '') {
                $cur['principles'][$bPrincKey] = true;
            }
            $cur['hasDef'] = $cur['hasDef'] || $isFormal;
            $cur['hasExample'] = $cur['hasExample'] || $isExample;
            $cur['lastSource'] = $b['source'];
        }
        if ($cur['blocks'] !== []) {
            $chunks[] = $cur;
        }
        if (count($chunks) < 2) {
            return null;
        }

        // First pass per chunk: extract concepts; merge any concept-less transitional chunk into its neighbor so no empty/artificial topic is emitted.
        $resolved = [];
        foreach ($chunks as $idx => $ch) {
            $cBlocks = $ch['blocks'];
            $testConcepts = $hybrid->extract(
                'Section ' . ($idx + 1),
                $cBlocks,
                $this->pageText,
                $this->reviewPages,
                $this->trustedTextPages,
                $generic,
                [],
                fn (string $nm, string $kd = 'explanation') => $this->badConceptName($nm, $kd),
                20,
                false
            );
            $cPageSet0 = array_flip(array_column($cBlocks, 'page'));
            $hasFormula = false;
            foreach ($formulas as $fm) {
                if (isset($cPageSet0[(int) $fm['it']['p']])) {
                    $hasFormula = true;
                    break;
                }
            }
            if ($testConcepts === [] && !$hasFormula && $resolved !== []) {
                $prevIdx = count($resolved) - 1;
                $resolved[$prevIdx]['blocks'] = array_merge($resolved[$prevIdx]['blocks'], $cBlocks);
                $resolved[$prevIdx]['words'] += $ch['words'];
                continue;
            }
            $resolved[] = $ch;
        }
        if (count($resolved) >= 2) {
            // Also check if the very first chunk ended up empty: merge forward into chunk 1.
            $firstTest = $hybrid->extract('Section 1', $resolved[0]['blocks'], $this->pageText, $this->reviewPages, $this->trustedTextPages, $generic, [], fn (string $nm, string $kd = 'explanation') => $this->badConceptName($nm, $kd), 20, false);
            if ($firstTest === []) {
                $resolved[1]['blocks'] = array_merge($resolved[0]['blocks'], $resolved[1]['blocks']);
                $resolved[1]['words'] += $resolved[0]['words'];
                array_shift($resolved);
            }
        }
        if (count($resolved) < 2) {
            return null;
        }

        $topicsOut = [];
        $usedTopicNames = [];
        $seenAll = [];
        foreach ($resolved as $idx => $ch) {
            $tk = $ck . '-t' . (count($topicsOut) + 1);
            $cBlocks = $ch['blocks'];
            $cPages = array_values(array_unique(array_column($cBlocks, 'page')));
            sort($cPages);
            $cPageSet = array_flip($cPages);

            $concepts = $hybrid->extract(
                'Section ' . ($idx + 1),
                $cBlocks,
                $this->pageText,
                $this->reviewPages,
                $this->trustedTextPages,
                $generic,
                $seenAll,
                fn (string $nm, string $kd = 'explanation') => $this->badConceptName($nm, $kd),
                20,
                false
            );
            foreach ($formulas as $fm) {
                if (!isset($cPageSet[(int) $fm['it']['p']])) {
                    continue;
                }
                $fk = P::key($fm['it']['x']);
                if ($fk !== '' && !isset($seenAll[$fk]) && str_contains($this->pageText[$fm['it']['p']] ?? '', P::norm($fm['it']['x']))) {
                    $fConf = isset($this->reviewPages[$fm['it']['p']]) ? 0.6 : 0.7;
                    $concepts[] = [
                        'name' => P::norm($fm['it']['x']),
                        'description' => P::norm($fm['it']['x']),
                        'definition' => null,
                        'content' => P::norm($fm['it']['x']),
                        'kind' => 'formula',
                        'page' => (int) $fm['it']['p'],
                        'pages' => [(int) $fm['it']['p']],
                        'evidence' => P::norm($fm['it']['x']),
                        'confidence' => $fConf,
                        'needs_review' => $fConf < $this->reviewThreshold,
                        'flags' => [],
                    ];
                }
            }
            $chunkMargins = array_values(array_filter($margins, static fn ($m) => isset($cPageSet[(int) $m['p']])));
            $localSeen = [];
            foreach ($concepts as $ci => $cc) {
                $k = P::key($cc['name']);
                $localSeen[$k] = $ci;
                $seenAll[$k] = count($seenAll);
            }
            $this->bindMarginTermsToConcepts($concepts, $chunkMargins, $localSeen);
            foreach ($concepts as &$ec) {
                $ec['printed_pages'] = $this->printedPages($ec['pages']);
            }
            unset($ec);

            $topicTitle = $this->deriveNarrativeTopicTitle($concepts, $cBlocks, $usedTopicNames, $chapterName . ' (Part ' . ($idx + 1) . ')');
            $usedTopicNames[P::key($topicTitle)] = true;
            $p0 = (int) $cPages[0];
            $firstTxt = P::norm((string) $cBlocks[0]['text']);
            $body = trim(implode(' ', array_column($cBlocks, 'text')));
            $ev = P::clip($firstTxt, 220);

            $topicsOut[] = [
                'key' => $tk,
                'name' => $topicTitle,
                'page' => $p0,
                'evidence' => $ev,
                'flags' => ['synthesized_narrative_topic'],
                'needs_review' => $concepts === [],
                'content' => P::clip($body, 6000),
                'concepts' => $this->finishConcepts($tk, $concepts),
                'subtopics' => [],
            ];
        }

        return ['topics' => $topicsOut];
    }

    private function namedPrincipleInText(string $text): ?string
    {
        foreach (P::sentences($text) as $s) {
            if (preg_match('/^\(?\s*hint\s*:/iu', ltrim($s)) === 1 || preg_match('/\b(?:Use|Recall|Apply|See)\s+the\s+[^.]*?(?:Theorem|Law|Principle)\b/u', $s) === 1) {
                continue;
            }
            if (($pn = P::principle($s)) !== null) {
                return $pn;
            }
            if (preg_match('/(?<thName>[\p{Lu}][\p{L}\p{M}\'’–\-]+(?:\s+(?:of|and|the|for)\s+[\p{Lu}][\p{L}\p{M}\'’–\-]+|\s+[\p{Lu}][\p{L}\p{M}\'’–\-]+){0,3}\s+(?:[Tt]heorem|[Ll]aw|[Pp]rinciple|[Aa]xiom|[Pp]ostulate|[Ll]emma))\b/u', $s, $m) === 1) {
                return trim($m['thName']);
            }
        }

        return null;
    }

    private function containsFormalConceptCue(string $text): bool
    {
        foreach (P::sentences($text) as $s) {
            if (P::principle($s) !== null || P::inlineDefinition($s) !== null) {
                return true;
            }
            if (($d = P::definition($s)) !== null && !$d['uncertain']) {
                return true;
            }
            if (preg_match('/(?:[Tt]heorem|[Ll]aw|[Pp]rinciple|[Aa]xiom)\b/u', $s) === 1 && preg_match('/^\(?\s*hint\s*:/iu', ltrim($s)) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Derives a non-boilerplate, textbook-grounded topic title from the chunk's own verified concepts/definitions.
     *
     * @param list<array<string,mixed>> $concepts
     * @param list<array{page:int,text:string,source:string}> $blocks
     * @param array<string,bool> $usedNames
     */
    private function deriveNarrativeTopicTitle(array $concepts, array $blocks, array $usedNames, string $fallback): string
    {
        $ranked = $concepts;
        usort($ranked, static function ($a, $b) {
            $pri = ['principle' => 4, 'definition' => 3, 'explanation' => 1, 'formula' => 0];
            $ka = $pri[$a['kind'] ?? 'explanation'] ?? 1;
            $kb = $pri[$b['kind'] ?? 'explanation'] ?? 1;
            // Prioritize canonical core definitions (defined_as / is_called) ahead of phrasing rules when naming a topic.
            if (in_array('phrasing_definition', (array) ($a['flags'] ?? []), true)) {
                $ka = 2;
            }
            if (in_array('phrasing_definition', (array) ($b['flags'] ?? []), true)) {
                $kb = 2;
            }

            return [$kb, (float) ($b['confidence'] ?? 0)] <=> [$ka, (float) ($a['confidence'] ?? 0)];
        });
        $capTitle = static function (string $s): string {
            return preg_match('/^\p{Ll}/u', $s) === 1 && preg_match('/[\p{Devanagari}\p{Gujarati}]/u', $s) !== 1
                ? mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1)
                : $s;
        };
        $names = [];
        $usedTitleToks = [];
        foreach ($ranked as $c) {
            $nm = $capTitle(trim((string) ($c['name'] ?? '')));
            if ($nm === '' || ($c['kind'] ?? '') === 'formula') {
                continue;
            }
            $nToks = P::tokens($nm);
            // Avoid redundant pairs like "Converse of a Proposition and Proposition" when one is already a subset of the other.
            if ($names !== [] && $nToks !== [] && array_diff($nToks, $usedTitleToks) === []) {
                continue;
            }
            if ($names !== [] && $usedTitleToks !== [] && array_diff($usedTitleToks, $nToks) === []) {
                $names[count($names) - 1] = $nm;
                $usedTitleToks = array_values(array_unique(array_merge($usedTitleToks, $nToks)));
                continue;
            }
            $names[] = $nm;
            $usedTitleToks = array_values(array_unique(array_merge($usedTitleToks, $nToks)));
            if (count($names) >= 2) {
                break;
            }
        }
        $candidate = $fallback;
        if (count($names) >= 2 && !preg_match('/\band\b/iu', $names[0]) && !preg_match('/\band\b/iu', $names[1])
            && P::words($names[0] . ' and ' . $names[1]) <= 8) {
            $candidate = $names[0] . ' and ' . $names[1];
        } elseif ($names !== []) {
            $candidate = $names[0];
        } else {
            // Synthesize directly from the most frequent grounded 2-word content phrase in the chunk's prose.
            $body = implode(' ', array_column($blocks, 'text'));
            $toks = array_slice(P::tokens($body), 0, 4);
            if (count($toks) >= 2) {
                $candidate = mb_convert_case(implode(' ', array_slice($toks, 0, 3)), MB_CASE_TITLE, 'UTF-8');
            }
        }
        if (isset($usedNames[P::key($candidate)]) && count($ranked) >= 3) {
            $candidate .= ': ' . $ranked[2]['name'];
        }

        return P::clip($candidate, 95);
    }

    /**
     * Measured coverage of one chapter against its own text. A section is judged by how much of its complete sentences
     * ended up behind a concept, never by a number of concepts. The status never says "covered" while a section with
     * real prose has no concept.
     *
     * @param list<array<string,mixed>> $topicsOut
     * @return array<string,mixed>
     */
    private function coverageDetail(object $ctx, TextbookConceptMiner $miner, int $pageFrom, int $pageTo, array $topicsOut): array
    {
        $sec = [];
        $pageWords = [];
        foreach ($ctx->prose as $pr) {
            if ($pr['skip'] || !$miner->substantive($pr['text'])) {
                continue;
            }
            $k = $pr['topic'] . ':' . $pr['sub'];
            $w = P::words($pr['text']);
            $sec[$k]['sub'] = ($sec[$k]['sub'] ?? 0) + $w;
            $sec[$k]['rep'] = ($sec[$k]['rep'] ?? 0) + ($pr['used'] ? $w : 0);
            $pageWords[$pr['page']] = ($pageWords[$pr['page']] ?? 0) + $w;
        }
        $conceptPages = [];
        $mappingIssues = 0;
        $rows = [];
        foreach ($topicsOut as $ti => $t) {
            $own = count($t['concepts']);
            foreach ($t['concepts'] as $c) {
                foreach ($c['pages'] as $p) {
                    $conceptPages[$p] = true;
                }
                $mappingIssues += $c['page'] < $t['page'] ? 1 : 0;
            }
            $rows[] = ['key' => $ti . ':-1', 'name' => $t['name'], 'page' => $t['page'], 'concepts' => $own];
            foreach ($t['subtopics'] as $si => $sb) {
                foreach ($sb['concepts'] as $c) {
                    foreach ($c['pages'] as $p) {
                        $conceptPages[$p] = true;
                    }
                    $mappingIssues += $c['page'] < $sb['page'] ? 1 : 0;
                }
                $rows[] = ['key' => $ti . ':' . $si, 'name' => $t['name'] . ' › ' . $sb['name'], 'page' => $sb['page'], 'concepts' => count($sb['concepts'])];
            }
        }
        $none = [];
        $thin = [];
        $subTotal = 0;
        $repTotal = 0;
        $noneWords = 0;
        foreach ($rows as $r) {
            $sub = (int) ($sec[$r['key']]['sub'] ?? 0);
            $rep = (int) ($sec[$r['key']]['rep'] ?? 0);
            $subTotal += $sub;
            $repTotal += $rep;
            // Concepts attached to a topic cover the prose of its sub sections as well when the topic has none of its own.
            if ($r['concepts'] === 0 && $sub >= 40) {
                $none[] = ['section' => $r['name'], 'page' => $r['page'], 'prose_words' => $sub];
                $noneWords += $sub;
            } elseif ($r['concepts'] > 0 && $sub >= 150 && $rep / max(1, $sub) < 0.12) {
                $thin[] = ['section' => $r['name'], 'page' => $r['page'], 'prose_words' => $sub, 'represented_words' => $rep];
            }
        }
        // Prose before the first topic is not in any section.
        $loose = 0;
        foreach ($ctx->prose as $pr) {
            if ($pr['topic'] < 0 && !$pr['skip'] && $miner->substantive($pr['text'])) {
                $loose += P::words($pr['text']);
            }
        }
        $untouched = [];
        foreach ($pageWords as $p => $w) {
            if ($w >= 60 && !isset($conceptPages[$p])) {
                $untouched[] = (int) $p;
            }
        }
        sort($untouched);
        $ocr = array_values(array_filter(range($pageFrom, max($pageFrom, $pageTo)), fn ($p) => isset($this->reviewPages[$p])));
        $unverified = 0;
        foreach ($ctx->flagged as $fl) {
            $unverified += str_contains($fl['reason'], 'Evidence could not be verified') ? 1 : 0;
        }
        $status = ($none !== [] || $thin !== [] || $loose >= 60) ? 'partial' : (($ocr !== [] || $untouched !== []) ? 'review' : 'text_covered');
        if ($subTotal === 0) {
            $status = 'no_prose_found';
        }

        return [
            'status' => $status,
            'prose_words' => $subTotal + $loose,
            'represented_words' => $repTotal,
            'unprocessed_sections' => array_slice($none, 0, 25),
            'unprocessed_section_count' => count($none),
            'unprocessed_words' => $noneWords + $loose,
            'thin_sections' => array_slice($thin, 0, 15),
            'untouched_pages' => $untouched,
            'ocr_review_pages' => $ocr,
            'mapping_issues' => $mappingIssues,
            'unverified_dropped' => $unverified,
        ];
    }

    private function mineChapter(object $ctx, TextbookConceptMiner $miner, array $generic): void
    {
        if ($ctx->prose === []) {
            return;
        }
        $seed = [];
        foreach ($ctx->topics as $t) {
            $seed[$miner->normTerm($t['name'])] = P::trimSet($t['name'], " \t:：-–—");
            foreach ($t['subs'] as $sb) {
                $seed[$miner->normTerm($sb['name'])] = P::trimSet($sb['name'], " \t:：-–—");
            }
            foreach ($t['concepts'] as $c) {
                $seed[$miner->normTerm($c['name'])] = $c['name'];
            }
        }
        unset($seed['']);
        $input = array_map(static fn ($p) => $p['used'] || $p['skip'] ? array_merge($p, ['used' => true]) : $p, $ctx->prose);
        $res = $miner->mine($input, $seed, $generic);
        foreach ($res['concepts'] as $c) {
            if ($c['topic'] < 0) {
                continue;
            }
            $target = ['t' => $c['topic'], 's' => $c['sub']];
            if (isset($ctx->prose[$c['sid']])) {
                $ctx->prose[$c['sid']]['used'] = true;
            }
            $this->add($ctx, ['name' => $c['name'], 'kind' => $c['kind'], 'description' => $c['description'], 'definition' => $c['definition'], 'evidence' => $c['evidence'], 'page' => $c['page'], 'conf' => $c['conf'], 'flags' => $c['flags']], $target);
        }
        $ctx->mined = $res['sections'];
    }

    private function firstHeadingText(int $from, int $to, ?int &$matchedIdx = null): ?string
    {
        $matchedIdx = null;
        $p0 = $this->items[$from]['p'] ?? null;
        $cleanOpener = static function (string $s): string {
            $s = (string) preg_replace('/[_^]\{[^}]*\}/u', '', $s);
            $s = (string) preg_replace('/\b\d{3,}[A-Z]{2,}\d*\b/i', '', $s);

            return trim((string) preg_replace('/\s+/u', ' ', $s));
        };
        // Prefer a large display-size opener block (including paragraph-typed titles like "Propositions and" /
        // "9 their Converses_{0905CH09}") if one appears at the top of the first page before body text or section headings.
        $bodyH = $this->bodyFontSize();
        $minDisplayH = $bodyH !== null ? $bodyH + 3.0 : 14.5;
        $displayParts = [];
        for ($i = $from; $i < min($to, $from + 12); $i++) {
            $it = $this->items[$i];
            if ($it['p'] !== $p0) {
                break;
            }
            if (!in_array($it['t'], ['heading', 'title', 'paragraph'], true)) {
                continue;
            }
            $rawText = trim((string) $it['x']);
            if ($it['t'] === 'paragraph' && P::words($rawText) >= 18) {
                break;
            }
            $h = $it['h'] !== null ? (float) $it['h'] : null;
            if ($h === null || $h < $minDisplayH) {
                continue;
            }
            $cleaned = $cleanOpener($rawText);
            $cleaned = trim((string) preg_replace('/^\d{1,2}\s+(?=\p{L})/u', '', $cleaned));
            $cleaned = trim((string) preg_replace('/\s+\d{1,2}$/u', '', $cleaned));
            if ($cleaned === '' || preg_match('/^\d+\.\d+\b/u', $cleaned) === 1 || P::words($cleaned) > 14
                || preg_match('/[.!?]$/u', $cleaned) === 1 || preg_match(P::END_MATTER, $cleaned) === 1) {
                continue;
            }
            if (preg_match_all('/[\p{L}\p{M}]/u', $cleaned) >= 3) {
                $displayParts[] = ['i' => $i, 'h' => $h, 't' => $cleaned];
            }
        }
        if ($displayParts !== [] && max(array_column($displayParts, 'h')) >= $minDisplayH) {
            $joined = implode(' ', array_column($displayParts, 't'));
            $stripped = P::cleanHeading($this->stripChapterWord($joined));
            $final = $stripped !== '' ? $stripped : P::cleanHeading($joined);
            if ($final !== '' && P::words($final) <= 18) {
                $matchedIdx = $displayParts[count($displayParts) - 1]['i'];

                return $final;
            }
        }

        for ($i = $from; $i < min($to, $from + 8); $i++) {
            $it = $this->items[$i];
            if ($p0 !== null && $it['p'] !== $p0) {
                break;
            }
            if (!in_array($it['t'], ['heading', 'title'], true)) {
                continue;
            }
            $raw = $cleanOpener((string) $it['x']);
            if ($raw === '' || preg_match('/^\d{1,3}$/u', $raw) === 1 || preg_match('/^\d{2,}[A-Z]{2,}\d*$/i', $raw) === 1
                || preg_match('/^\d+\.\d+\b/u', $raw) === 1 || preg_match(P::END_MATTER, $raw) === 1) {
                continue;
            }
            $clean = P::cleanHeading($this->stripChapterWord($raw));
            if ($clean === '') {
                $clean = P::cleanHeading($raw);
            }
            if (preg_match_all('/[\p{L}\p{M}]/u', $clean) < 3) {
                continue;
            }
            $matchedIdx = $i;

            return $clean;
        }

        return null;
    }

    /**
     * The font size that marks a top level heading of the chapter: the largest size used by at least two headings. A
     * single oversized heading is a chapter title or a banner, not the level the chapter is divided by. Null when the
     * headings do not differ in size (every heading is then a topic).
     *
     * @param list<float> $heights
     */
    private function topHeight(array $heights, array $pagesBySize = []): ?float
    {
        if (count($heights) < 2) {
            return null;
        }
        $clusters = [];
        foreach ($heights as $h) {
            $k = (string) (round($h * 2) / 2);
            $clusters[$k] = ($clusters[$k] ?? 0) + 1;
        }
        // A size used on a single page only (a diagram, a banner) does not make a heading level: count pages, not blocks.
        if ($pagesBySize !== []) {
            foreach ($clusters as $k => $n) {
                $clusters[$k] = count($pagesBySize[$k] ?? []);
            }
        }
        if (count($clusters) < 2) {
            return null;
        }
        $sizes = array_map('floatval', array_keys($clusters));
        rsort($sizes);
        $top = null;
        foreach ($sizes as $sz) {
            if ($clusters[(string) $sz] >= 2) {
                $top = $sz;
                break;
            }
        }
        if ($top === null) {
            $top = $sizes[0];
        }
        $smallest = end($sizes);

        return $top - $smallest < 1.0 ? null : (float) $top;
    }

    /**
     * Heading-ness of one block. Returns kind topic | mode | label, or null for body text.
     *
     * @return array<string,mixed>|null
     */
    private function classifyHeading(int $i): ?array
    {
        $it = $this->items[$i];
        $x = $it['x'];
        $isHead = in_array($it['t'], ['heading', 'title'], true);
        $len = mb_strlen($x);
        if ($isHead && ($len > 160 || (P::words($x) > 14 && preg_match('/[.!?।]$/u', $x) === 1))) {
            $isHead = false;
        }
        $short = P::words($x) <= 5 && $len <= 50;
        // "LET'S EXPLORE 8": a reader box numbered by the layout is still the box label.
        $bare = trim((string) preg_replace('/^\d{1,3}\s+|\s+\d{1,3}$/u', '', trim($x, " :.")), " :.");
        $bare = (string) preg_replace('/^a\s+(?=notes?\b)/iu', '', $bare);
        // Reader prompts and exercise headings are frequently emitted as paragraph blocks with line metadata.
        // Their semantic label is sufficient for exclusion; requiring a specific block type let these through.
        if (($isHead || $short) && $it['l'] === null) {
            if (preg_match(P::SECTION_SUMMARY, $bare) === 1) {
                return ['kind' => 'mode', 'mode' => 'summary'];
            }
            if (preg_match(P::SECTION_TERMS, $bare) === 1) {
                return ['kind' => 'mode', 'mode' => 'terms'];
            }
            if (preg_match(P::SECTION_SKIP, $bare) === 1 || preg_match(P::SECTION_NUMBERED_EXERCISE, $bare) === 1) {
                return ['kind' => 'mode', 'mode' => 'skip', 'exercise' => true];
            }
            if (preg_match(P::SECTION_INFO_BOX, $bare) === 1) {
                return ['kind' => 'mode', 'mode' => 'info_box', 'box' => true];
            }
            if (preg_match(P::SECTION_BOX, $bare) === 1) {
                $isEx = preg_match('/questions?\s+and\s+activities|intext\s+questions?|quick\s+check|check\s+your/iu', $bare) === 1;

                return ['kind' => 'mode', 'mode' => $isEx ? 'skip' : 'box', 'exercise' => $isEx];
            }
        }
        if ($short && (preg_match(P::SECTION_SKIP, $bare) === 1 || preg_match(P::SECTION_NUMBERED_EXERCISE, $bare) === 1)) {
            return ['kind' => 'mode', 'mode' => 'skip', 'exercise' => true];
        }
        if ($isHead) {
            if ($this->labelKind($x, true) !== null) {
                return ['kind' => 'label'];
            }
            // A fragment, a bullet, a stray letter, or an item of a numbered question list is not a topic title.
            $plain = $this->headingName($x);
            if ($plain === null
                || preg_match('/^(?:[•·▪◦\-–—*]|(?:and|or|of|the|in|on|to|for|with|by|a|an|as|at|but|from)\b(?![.)]))/u', trim($x)) === 1
                || preg_match('/^\d{1,2}[.)]\s+\p{L}.*\?$/u', P::digits(trim($x))) === 1) {
                return null;
            }
            $depth = 1;
            if (($m = P::m('/^(?<num>\d+(?:\.\d+)+)[.)]?\s+\S/u', P::digits($x)))) {
                $depth = substr_count($m['num'], '.') + 1;
            }

            return ['kind' => 'topic', 'name' => $plain, 'depth' => $depth, 'h' => $it['h'], 'lv' => $it['lv']];
        }
        // Numbered section line typed as a paragraph: short, no sentence punctuation.
        if (in_array($it['t'], ['paragraph', 'list'], true) && $it['l'] === null && $len <= 90
            && ($m = P::m('/^(?<num>\d+(?:\.\d+)+)[.)]?\s+\p{Lu}/u', P::digits($x))) && preg_match('/[.!?:;,]$/u', $x) !== 1) {
            return ['kind' => 'topic', 'name' => P::cleanHeading($x), 'depth' => substr_count($m['num'], '.') + 1, 'h' => $it['h'], 'lv' => $it['lv']];
        }

        return null;
    }

    /**
     * The title of a heading block, or null when the block is diagram text, a list item or OCR noise rather than a heading:
     * sub/superscript markup is dropped (a heading that loses most of its text to it was a diagram label), a lower case
     * fragment, an "a)" enumerator, brackets and repeated-letter noise ("mmm eee") are not titles.
     */
    private function headingName(string $x): ?string
    {
        $t = trim($x);
        if (preg_match('/[_^]\{/u', $t) === 1) {
            $stripped = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[_^]\{[^}]*\}?/u', ' ', $t)));
            if (mb_strlen($stripped) < 0.6 * mb_strlen($t) || preg_match('/[:;,(]$/u', $stripped) === 1) {
                return null;
            }
            $t = $stripped;
        }
        // A superscript label glued to the end of a title ("...GovernanceCENTRAL GOVERNMENT") is not part of it.
        $t = trim((string) preg_replace('/(?<=\p{Ll})\p{Lu}{2,}(?:\s+\p{Lu}{2,})*$/u', '', $t));
        // A leading symbol or a lone lower case icon letter ("= Budgeting", "i Marketing") is layout, not title.
        $t = trim((string) preg_replace('/^(?:[=+~>»›■□▪●○]+|\p{Ll})\s+(?=\p{L})/u', '', $t));
        $name = P::cleanHeading($t);
        if (preg_match_all('/\p{L}/u', $name) < 3
            || preg_match('/^\p{Ll}{3,}\b/u', $name) === 1
            || preg_match('/^\(?\p{L}\)\s+(?!\p{Lu})/u', $name) === 1
            || preg_match('/[\[\]{}|<>~]/u', $name) === 1
            || preg_match('/(?<![\p{L}])(\p{L})\1{2,}(?![\p{L}])/u', $name) === 1
            || preg_match('/\p{Ll}\.\s+\p{Ll}/u', $name) === 1) {
            return null;
        }

        return $name;
    }

    /** @return string|null example | activity | principle | definition */
    private function labelKind(string $x, bool $isHead): ?string
    {
        $tests = ['example' => P::LABEL_EXAMPLE, 'activity' => P::LABEL_ACTIVITY, 'principle' => P::LABEL_PRINCIPLE, 'definition' => P::LABEL_DEFINITION];
        foreach ($tests as $kind => $re) {
            if (($m = P::m($re, $x))) {
                $rest = ltrim(mb_substr($x, mb_strlen($m[0])));
                $ok = $isHead || $rest === '' || preg_match('/^(?:\d+(?:\.\d+)*\s*)?[:.\-–—]/u', P::digits($rest)) === 1
                    || ($kind !== 'principle' && preg_match('/^\d+(?:\.\d+)*(?:\s|$)/u', P::digits($rest)) === 1);
                if ($ok && !($kind === 'principle' && !$isHead && preg_match('/^(?:\d+(?:\.\d+)*\s*)?[:.\-–—]|^\d/u', P::digits($rest)) !== 1)) {
                    return $kind;
                }
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ containers

    private function openTopic(object $ctx, string $ck, string $name, int $page, string $evidence, array $flags, bool $review, bool $numbered = false): void
    {
        [$review, $flags] = $this->vetHeadingName($name, $review, $flags);
        $ctx->topics[] = ['name' => $name, 'page' => $page, 'evidence' => $evidence, 'flags' => $flags, 'needs_review' => $review, 'concepts' => [], 'subs' => [], 'numbered' => $numbered];
        $ctx->cur = count($ctx->topics) - 1;
        $ctx->sub = -1;
        foreach (P::tokens($name) as $t) {
            $ctx->tokIdx[$t][$ctx->cur] = ($ctx->tokIdx[$t][$ctx->cur] ?? 0) + 1;
        }
    }

    /**
     * A heading that reads like a broken line, a chart label or OCR markup is kept but never treated as validated.
     *
     * @param list<string> $flags @return array{0:bool,1:list<string>}
     */
    private function vetHeadingName(string $name, bool $review, array $flags): array
    {
        $reason = null;
        if (preg_match('/^\p{Ll}/u', $name) === 1) {
            $reason = 'Starts in lower case; may be the middle of a sentence';
        } elseif (preg_match('/[\^_]\{/u', $name) === 1) {
            $reason = 'Contains sub/superscript markup from the PDF';
        } elseif (preg_match_all('/\d/u', $name) >= 0.4 * max(1, mb_strlen(preg_replace('/\s+/u', '', $name)))) {
            $reason = 'Mostly digits; may be a chart or table label';
        }
        if ($reason !== null && !in_array($reason, $flags, true)) {
            $flags[] = $reason;
        }

        return [$review || $reason !== null, $flags];
    }

    private function openSub(object $ctx, string $ck, string $name, int $page, string $evidence, array $flags, bool $review, ?float $fontSize = null): void
    {
        [$review, $flags] = $this->vetHeadingName($name, $review, $flags);
        $ctx->topics[$ctx->cur]['subs'][] = ['name' => $name, 'page' => $page, 'evidence' => $evidence, 'flags' => $flags, 'needs_review' => $review, 'concepts' => [], 'h' => $fontSize];
        $ctx->sub = count($ctx->topics[$ctx->cur]['subs']) - 1;
        foreach (P::tokens($name) as $t) {
            $ctx->tokIdx[$t][$ctx->cur] = ($ctx->tokIdx[$t][$ctx->cur] ?? 0) + 1;
        }
    }

    private static function isLetteredHeading(string $name): bool
    {
        return preg_match('/^\(?[a-zA-Z][.)]\s+\p{Lu}/u', trim($name)) === 1;
    }

    private static function cleanConceptName(string $name): string
    {
        $clean = trim((string) preg_replace('/^\(?[a-zA-Z0-9]{1,3}[.)]\s+(?=\p{Lu}|\p{L})/u', '', trim($name)));

        return $clean !== '' ? $clean : trim($name);
    }

    /**
     * Detects runs of 2+ consecutive lettered sub-headings (e.g. a) ..., b) ..., c) ...) and pairs each run
     * with its immediately preceding group heading or bold diagram/section title on the same page so the group
     * becomes an independent Topic rather than flattening into the previous major Topic.
     *
     * @param array<int,bool> $skip
     * @param array<int,array<string,mixed>> $cls
     * @return array{runs:array<int,array{name:string,page:int,evidence:string}>,skip_heading:array<int,bool>}
     */
    private function detectLetteredGroupTopics(int $from, int $to, array $skip, array $cls, ?float $topHeight, float $tol): array
    {
        $runs = [];
        $skipHeading = [];
        $topicIndices = [];
        foreach ($cls as $i => $h) {
            if ($i < $from || $i >= $to || isset($skip[$i]) || ($h['kind'] ?? '') !== 'topic') {
                continue;
            }
            $topicIndices[] = $i;
        }
        $n = count($topicIndices);
        $k = 0;
        while ($k < $n) {
            $idx = $topicIndices[$k];
            $h = $cls[$idx];
            if (!self::isLetteredHeading((string) ($h['name'] ?? ''))) {
                $k++;
                continue;
            }
            $runEnd = $k;
            while ($runEnd + 1 < $n) {
                $nextIdx = $topicIndices[$runEnd + 1];
                $nh = $cls[$nextIdx];
                if (!self::isLetteredHeading((string) ($nh['name'] ?? ''))) {
                    break;
                }
                if ($h['h'] !== null && $nh['h'] !== null && abs((float) $nh['h'] - (float) $h['h']) > 1.2) {
                    break;
                }
                $runEnd++;
            }
            if (($runEnd - $k + 1) >= 2) {
                $firstPage = (int) $this->items[$idx]['p'];
                $prevHeadingIdx = $k > 0 ? $topicIndices[$k - 1] : -1;
                $found = null;
                // 1) Immediately preceding bold group title (e.g. a diagram/section title) on the same page.
                for ($j = $idx - 1; $j > max($from - 1, $prevHeadingIdx); $j--) {
                    if (isset($skip[$j]) || (int) $this->items[$j]['p'] !== $firstPage) {
                        break;
                    }
                    if (!empty($this->items[$j]['gt']) && !isset($cls[$j])) {
                        $cand = P::norm((string) $this->items[$j]['x']);
                        if ($cand !== '' && P::words($cand) <= 8) {
                            $found = ['name' => $cand, 'page' => $firstPage, 'evidence' => $cand];
                            break;
                        }
                    }
                }
                // 2) Immediately preceding smaller grouping heading on the same page.
                if ($found === null && $prevHeadingIdx >= 0) {
                    $ph = $cls[$prevHeadingIdx];
                    $phPage = (int) $this->items[$prevHeadingIdx]['p'];
                    $phFs = $ph['h'] ?? null;
                    $isTop = $topHeight !== null && $phFs !== null && $phFs >= $topHeight - $tol;
                    if (!$isTop && !self::isLetteredHeading((string) ($ph['name'] ?? '')) && $phPage === $firstPage) {
                        $cand = P::norm((string) ($ph['name'] ?? ''));
                        if ($cand !== '' && P::words($cand) <= 10) {
                            $found = ['name' => $cand, 'page' => $phPage, 'evidence' => (string) $this->items[$prevHeadingIdx]['x']];
                            $skipHeading[$prevHeadingIdx] = true;
                        }
                    }
                }
                if ($found !== null) {
                    $runs[$idx] = $found;
                }
            }
            $k = $runEnd + 1;
        }

        return ['runs' => $runs, 'skip_heading' => $skipHeading];
    }

    private function flag(object $ctx, int $page, string $text, string $reason): void
    {
        $ctx->flagged[] = ['page' => $page, 'text' => P::clip($text, 300), 'reason' => $reason];
    }

    // ------------------------------------------------------------------ concept helpers

    /**
     * Names that cannot be a concept: page furniture, labels, fragments of OCR noise. Null when the name is acceptable.
     */
    private ?TextbookConceptMiner $nameMiner = null;

    private function miner(): TextbookConceptMiner
    {
        return $this->nameMiner ??= new TextbookConceptMiner($this->reviewThreshold);
    }

    private function badConceptName(string $name, string $kind): ?string
    {
        if (in_array($kind, ['formula', 'table', 'summary_point', 'example', 'activity'], true)) {
            return null;
        }
        $len = mb_strlen($name);
        $letters = preg_match_all('/[\p{L}\p{M}]/u', $name);
        $digits = preg_match_all('/\p{N}/u', $name);
        if ($len < 2 || $len > 110 || $letters < 0.4 * $len || $digits > 0.5 * $len) {
            return 'Concept name is too short, too long or mostly symbols; item dropped';
        }
        if (isset($this->furniture[P::key($name)])) {
            return 'Concept name is a running header or footer; item dropped';
        }
        if (preg_match(P::LABEL_FIGURE, $name) === 1 || preg_match('/^(?:page|contents?|index|chapter|unit|lesson)\b/iu', $name) === 1 || preg_match('/[\^_]\{/u', $name) === 1) {
            return 'Concept name is a label or markup; item dropped';
        }
        if (preg_match('/^(?:if\s+\p{L}|seen\s+written\b|consider\s+the\s+following\b|discussion\s+|hint\s+|exercise\s+set\b|think\s+and\s+reflect\b)/iu', $name) === 1) {
            return 'Concept name is a prompt, condition or structural label; item dropped';
        }
        // "7.5. Despite these differences ...", "Table 3.1. Wind speeds", "Earth’s": numbering, captions and bare possessives are not concepts.
        if (preg_match('/^\d+(?:\.\d+)*[.)]?\s/u', $name) === 1 || preg_match('/^(?:table|fig(?:ure)?\.?|chart|map|box|activity)\s*\d/iu', $name) === 1
            || preg_match('/^(?:example|activity|exercise|question|problem|solution)\s*\d/iu', $name) === 1
            || preg_match('/^[\p{L}\p{M}]+[’\x27]s?$/u', $name) === 1
            || preg_match('/[=×÷+<>]/u', $name) === 1) {
            return 'Concept name is a numbered item or caption; item dropped';
        }
        $one = 0;
        $tokens = preg_split('/\s+/u', trim($name)) ?: [];
        // A name that stops on a function word ("... of a point is") is the start of a sentence, not a term.
        if (count($tokens) >= 3 && preg_match('/^\p{Ll}+$/u', (string) end($tokens)) === 1 && $this->miner()->isFunctionWord((string) end($tokens))) {
            return 'Concept name is a cut sentence; item dropped';
        }
        // A name that ends on a capitalised pronoun or starts with a function word is a cut sentence, not a term.
        if (count($tokens) >= 2 && (preg_match('/^(?:It|This|They|He|She|We|You|That|These|Those)$/u', (string) end($tokens)) === 1
            || (preg_match('/^\p{Ll}/u', (string) $tokens[0]) === 1 && $this->miner()->isFunctionWord((string) $tokens[0])))) {
            return 'Concept name is a cut sentence; item dropped';
        }
        foreach ($tokens as $t) {
            if (mb_strlen($t) === 1) {
                $one++;
            }
        }
        if (count($tokens) >= 3 && $one > 0.4 * count($tokens)) {
            return 'Concept name looks like OCR noise; item dropped';
        }

        return null;
    }

    /**
     * Creates a verified concept and attaches it. Returns false if it was dropped (and flagged).
     *
     * @param array<string,mixed> $c name, kind, description, definition, evidence, page, conf, flags
     */
    private function add(object $ctx, array $c, ?array $target = null): bool
    {
        $page = (int) $c['page'];
        $ev = P::norm((string) $c['evidence']);
        $pt = $this->pageText[$page] ?? '';
        $name = P::norm((string) $c['name']);
        if ($name === '' || $ev === '' || !str_contains($pt, $ev)) {
            $this->flag($ctx, $page, $ev !== '' ? $ev : $name, 'Evidence could not be verified against the page text; item dropped');

            return false;
        }
        if (($bad = $this->badConceptName($name, (string) $c['kind'])) !== null) {
            $this->flag($ctx, $page, $ev, $bad);

            return false;
        }
        $desc = $c['description'] !== null ? P::norm((string) $c['description']) : null;
        $def = $c['definition'] !== null ? P::norm((string) $c['definition']) : null;
        $flags = (array) ($c['flags'] ?? []);
        if ($c['kind'] !== 'table') {
            if ($desc !== null && !str_contains($pt, $desc)) {
                $desc = null;
                $flags[] = 'description_not_verbatim_dropped';
            }
            if ($def !== null && !str_contains($pt, $def)) {
                $def = null;
                $flags[] = 'description_not_verbatim_dropped';
            }
        }
        $conf = (float) $c['conf'];
        if (mb_strlen($ev) > 300) {
            $conf -= 0.15;
        }
        if (P::words($name) > 5) {
            $conf -= 0.10;
        }
        if (mb_stripos($ev, $name) === false && !in_array($c['kind'], ['table', 'summary_point'], true)) {
            $conf -= 0.20;
            $flags[] = 'name_not_in_evidence';
        }
        if (isset($this->reviewPages[$page])) {
            $conf -= isset($this->trustedTextPages[$page]) ? 0.05 : 0.15;
            $flags[] = 'engine_marked_page_for_review';
        }
        $conf = max(0.0, min(1.0, round($conf, 2)));

        $dk = in_array($c['kind'], ['example', 'activity', 'summary_point'], true) ? $c['kind'] . '|' . $page . '|' . P::key($ev)
            : (in_array($c['kind'], ['definition', 'explanation'], true) ? 'concept|' . P::key($name) : $c['kind'] . '|' . P::key($name));
        if (isset($ctx->dedup[$dk])) {
            [$ti, $si, $ci] = $ctx->dedup[$dk];
            $ref = &$this->conceptRef($ctx, $ti, $si, $ci);
            if ($ref['kind'] === 'explanation' && in_array($c['kind'], ['definition', 'principle'], true) && $conf > $ref['confidence']) {
                // A stronger definition of the same term replaces the weak "X is ..." explanation.
                $ref = ['name' => $name, 'description' => $desc, 'definition' => $def, 'kind' => $c['kind'], 'page' => $page, 'pages' => array_values(array_unique(array_merge($ref['pages'], [$page]))), 'evidence' => $ev, 'confidence' => $conf, 'needs_review' => $conf < $this->reviewThreshold, 'flags' => array_values(array_unique($flags))];
                sort($ref['pages']);
                unset($ref);

                return true;
            }
            if (!in_array($page, $ref['pages'], true)) {
                $ref['pages'][] = $page;
                sort($ref['pages']);
            }
            unset($ref);

            return true;
        }
        $row = [
            'name' => $name, 'description' => $desc, 'definition' => $def, 'kind' => $c['kind'], 'page' => $page, 'pages' => [$page],
            'evidence' => $ev, 'confidence' => $conf, 'needs_review' => $conf < $this->reviewThreshold, 'flags' => array_values(array_unique($flags)),
        ];
        $ti = $target['t'] ?? $ctx->cur;
        $si = $target['s'] ?? $ctx->sub;
        if ($si >= 0) {
            $ctx->topics[$ti]['subs'][$si]['concepts'][] = $row;
            $ci = count($ctx->topics[$ti]['subs'][$si]['concepts']) - 1;
        } else {
            $ctx->topics[$ti]['concepts'][] = $row;
            $ci = count($ctx->topics[$ti]['concepts']) - 1;
        }
        $ctx->dedup[$dk] = [$ti, $si, $ci];
        if (in_array($c['kind'], ['definition', 'term', 'principle', 'formula', 'table', 'explanation'], true)) {
            $ctx->termIdx[P::key($name)] ??= [$ti, $si, $ci];
        }

        return true;
    }

    /** @return array<string,mixed> */
    private function &conceptRef(object $ctx, int $ti, int $si, int $ci): array
    {
        if ($si >= 0) {
            return $ctx->topics[$ti]['subs'][$si]['concepts'][$ci];
        }

        return $ctx->topics[$ti]['concepts'][$ci];
    }

    /** @param list<array<string,mixed>> $concepts */
    private function finishConcepts(string $parent, array $concepts): array
    {
        $out = [];
        foreach ($concepts as $n => $c) {
            $out[] = ['key' => $parent . '-k' . ($n + 1)] + $c;
        }

        return $out;
    }

    // ------------------------------------------------------------------ block analysis

    private function bodyBlock(object $ctx, string $ck, int $i, array $it): void
    {
        $units = $it['l'] ?? [$it['x']];
        $made = 0;
        foreach ($units as $unit) {
            $unit = (string) preg_replace('/^[•▪●○◦·\-–*]\s+/u', '', $unit);
            if ($unit === '') {
                continue;
            }
            if (P::isFormulaLine($unit)) {
                $desc = null;
                $prev = $this->items[$i - 1] ?? null;
                if ($prev && $prev['p'] === $it['p'] && $prev['l'] === null && in_array($prev['t'], ['paragraph', 'list'], true)) {
                    $ss = P::sentences($prev['x']);
                    $last = (string) end($ss);
                    if (preg_match('/[:]$|\b(?:formula|equation|given by|expressed|relation|law|states)\b/iu', $last) === 1 && mb_strlen($last) <= 260) {
                        $desc = $last;
                    }
                }
                $this->add($ctx, ['name' => $unit, 'kind' => 'formula', 'description' => $desc, 'definition' => null, 'evidence' => $unit, 'page' => $it['p'], 'conf' => $desc ? 0.8 : 0.7, 'flags' => []]);
                $made++;
                continue;
            }
            if (($m = P::m('/^(?<num>\d+\.\d+(?:\.\d+)*)[.)]?\s+(?<body>\p{Lu}.{40,})$/u', P::digits($unit))) && P::words($unit) > 6) {
                $ss = P::sentences($unit);
                $this->add($ctx, ['name' => P::clip($unit, 90), 'kind' => 'explanation', 'description' => P::clip(implode(' ', array_slice($ss, 0, 2)), 400), 'definition' => null, 'evidence' => P::clip($ss[0], 300), 'page' => $it['p'], 'conf' => 0.6, 'flags' => ['numbered_paragraph']]);
                $made++;
                continue;
            }
            $sents = P::sentences($unit);
            $n = count($sents);
            $base = count($ctx->prose);
            foreach ($sents as $k => $sx) {
                // One entry per sentence (questions and over-long runs are not mined) so that indices line up with $k.
                $ctx->prose[$base + $k] = ['page' => $it['p'], 'text' => $sx, 'next' => $sents[$k + 1] ?? null, 'topic' => $ctx->cur, 'sub' => $ctx->sub, 'used' => false, 'skip' => str_ends_with($sx, '?') || mb_strlen($sx) > 500];
            }
            for ($k = 0; $k < $n && $made < self::MAX_CONCEPTS_PER_BLOCK; $k++) {
                $s = $sents[$k];
                if (mb_strlen($s) > 500 || str_ends_with($s, '?')) {
                    continue;
                }
                $next = $sents[$k + 1] ?? null;
                $extend = static fn (string $d): string => ($next !== null && mb_strlen($d . ' ' . $next) <= 320 && !str_ends_with($next, '?')) ? $d . ' ' . $next : $d;
                if (($pn = P::principle($s)) !== null) {
                    $ctx->prose[$base + $k]['used'] = true;
                    $made += $this->add($ctx, ['name' => $pn, 'kind' => 'principle', 'description' => $extend($s), 'definition' => $s, 'evidence' => $s, 'page' => $it['p'], 'conf' => 0.85, 'flags' => []]) ? 1 : 0;
                    continue;
                }
                if (($d = P::definition($s)) !== null) {
                    $ctx->prose[$base + $k]['used'] = true;
                    $flags = $d['uncertain'] ? ['term_boundary_uncertain'] : [];
                    $made += $this->add($ctx, ['name' => $d['term'], 'kind' => 'definition', 'description' => $extend($s), 'definition' => $s, 'evidence' => $s, 'page' => $it['p'], 'conf' => $d['conf'], 'flags' => $flags]) ? 1 : 0;
                    continue;
                }
                if (($fm = P::m('/(?:(?:formula|equation|relation(?:ship)?)\s+(?:is\s+)?(?:given\s+by\s+|expressed\s+as\s+|written\s+as\s+)?|given\s+by\s+|expressed\s+as\s+|written\s+as\s+|:\s*)(?<f>[^.;=]{1,40}=[^.;=]{1,60}?)(?=\s*[.;,]|\s*$)/iu', $s)) && P::isFormulaLine(trim($fm['f']))) {
                    $ctx->prose[$base + $k]['used'] = true;
                    $made += $this->add($ctx, ['name' => trim($fm['f']), 'kind' => 'formula', 'description' => $s, 'definition' => null, 'evidence' => trim($fm['f']), 'page' => $it['p'], 'conf' => 0.65, 'flags' => []]) ? 1 : 0;
                    continue;
                }
                if (($sv = P::subjectIs($s)) !== null) {
                    $ctx->prose[$base + $k]['used'] = true;
                    $made += $this->add($ctx, ['name' => $sv['term'], 'kind' => $sv['kind'], 'description' => $extend($s), 'definition' => $s, 'evidence' => $s, 'page' => $it['p'], 'conf' => $sv['conf'], 'flags' => $sv['flags']]) ? 1 : 0;
                }
            }
        }
        // An unclassified short line that may be a heading the engine missed.
        $nextIt = $this->items[$i + 1] ?? null;
        if ($made === 0 && !($nextIt && $nextIt['p'] === $it['p'] && P::isFormulaLine($nextIt['x'])) && $it['t'] === 'paragraph' && $it['l'] === null && P::words($it['x']) <= 6 && P::words($it['x']) >= 2
            && preg_match('/^\p{Lu}[^.!?:;,]*$/u', $it['x']) === 1 && P::m('/^(?:note|remember|hint|tip)\b/iu', $it['x']) === null) {
            $this->flag($ctx, $it['p'], $it['x'], 'Short line that may be a heading; not placed');
        }
    }

    /** Example / activity / principle / definition labelled block. */
    private function labelBlock(object $ctx, string $ck, int $i, int $to, array $it, bool $isHead): void
    {
        if ($ctx->cur < 0) {
            $this->flag($ctx, $it['p'], $it['x'], 'Labelled block before the first topic');

            return;
        }
        $x = $it['x'];
        $kind = $this->labelKind($x, $isHead);
        if ($kind === null) {
            $this->bodyBlock($ctx, $ck, $i, $it);

            return;
        }
        $labelRe = ['example' => P::LABEL_EXAMPLE, 'activity' => P::LABEL_ACTIVITY, 'principle' => P::LABEL_PRINCIPLE, 'definition' => P::LABEL_DEFINITION][$kind];
        $wm = P::m($labelRe, $x);
        $labelLen = mb_strlen($wm[0] ?? '');
        $after = mb_substr($x, $labelLen);
        if (preg_match('/^\s*\d+(?:\.\d+)*/u', P::digits($after), $nm) === 1) {
            $labelLen += mb_strlen($nm[0]);
        }
        $label = trim(mb_substr($x, 0, $labelLen));
        $rest = P::trimSet(mb_substr($x, $labelLen), " \t:.-–—");
        $desc = null;
        $evidence = $x;
        $name = $label;
        if ($isHead && $it['t'] !== 'paragraph') {
            $name = P::clip(P::trimSet($x, " \t:–—-"), 100);
            $nx = $this->items[$i + 1] ?? null;
            if ($i + 1 < $to && $nx && $nx['p'] === $it['p'] && in_array($nx['t'], ['paragraph', 'list'], true) && $nx['l'] === null) {
                $desc = P::clip(implode(' ', array_slice(P::sentences($nx['x']), 0, 2)), 400);
                $ctx->consumed[$i + 1] = true;
            }
        } else {
            $ss = P::sentences($x);
            $evidence = mb_strlen($ss[0]) <= 220 ? $ss[0] : P::clip($x, 220);
            if ($kind === 'principle' || $kind === 'definition') {
                $desc = $rest !== '' ? P::clip($rest, 400) : null;
            } else {
                $desc = mb_strlen($x) > mb_strlen($label) + 8 ? P::clip(implode(' ', array_slice($ss, 0, 2)), 400) : null;
            }
        }
        if ($kind === 'definition' && $rest !== '') {
            $d = P::definition($rest) ?? null;
            if ($d !== null) {
                $name = $d['term'];
            }
        }
        $mapKind = $kind;
        $conf = in_array($kind, ['principle', 'definition'], true) ? 0.85 : 0.8;
        $flags = [];
        if ($desc === null) {
            $conf -= 0.1;
            $flags[] = 'no_description_text';
        }
        $this->add($ctx, ['name' => $name, 'kind' => $mapKind, 'description' => $desc, 'definition' => in_array($kind, ['definition', 'principle'], true) ? $desc : null, 'evidence' => $evidence, 'page' => $it['p'], 'conf' => $conf, 'flags' => $flags]);
    }

    /** A margin glossary entry that the layout analysis re-assembled from the margin column. */
    private function marginTerm(object $ctx, array $it): void
    {
        $term = P::trimSet((string) ($it['term'] ?? ''), " \t:：-–—");
        $def = (string) ($it['def'] ?? '');
        if ($ctx->cur < 0) {
            $this->flag($ctx, $it['p'], $it['x'], 'Margin note before the first topic');

            return;
        }
        if ($term === '' || P::words($def) < 3) {
            $this->flag($ctx, $it['p'], $it['x'], 'Margin note without a clear term and definition; not turned into a concept');

            return;
        }
        $flags = ['margin_reconstructed'];
        $conf = 0.85;
        if (empty($it['colon'])) {
            $flags[] = 'margin_term_uncertain';
            $conf = 0.5;
        }
        $this->add($ctx, ['name' => $term, 'kind' => 'definition', 'description' => $def, 'definition' => $def, 'evidence' => $it['x'], 'page' => $it['p'], 'conf' => $conf, 'flags' => $flags]);
    }

    private function tableConcept(object $ctx, string $ck, array $it): void
    {
        $caption = P::clip($it['x'], 160);
        $desc = null;
        $rows = $this->tableRows[$it['p']][0] ?? null;
        if ($rows) {
            foreach ($rows as $r) {
                $cells = array_values(array_filter($r, static fn ($c) => $c !== ''));
                if (count($cells) >= 2) {
                    $desc = implode(' | ', $cells);
                    break;
                }
            }
        }
        $this->add($ctx, ['name' => $caption, 'kind' => 'table', 'description' => $desc, 'definition' => null, 'evidence' => $caption, 'page' => $it['p'], 'conf' => 0.75, 'flags' => []]);
    }

    private function flagUncaptionedTables(object $ctx, int $pageFrom, int $pageTo): void
    {
        for ($p = $pageFrom; $p <= $pageTo; $p++) {
            $tables = $this->tableRows[$p] ?? [];
            if ($tables === []) {
                continue;
            }
            $captions = 0;
            foreach ($ctx->topics as $t) {
                $lists = [$t['concepts']];
                foreach ($t['subs'] as $sb) {
                    $lists[] = $sb['concepts'];
                }
                foreach ($lists as $cl) {
                    foreach ($cl as $c) {
                        if ($c['kind'] === 'table' && $c['page'] === $p) {
                            $captions++;
                        }
                    }
                }
            }
            if ($captions < count($realTables = array_values(array_filter($tables, static function (array $rows): bool {
                $flat = [];
                foreach ($rows as $r) {
                    $line = trim(implode(' ', array_filter($r, static fn ($c) => $c !== '')));
                    if ($line !== '') {
                        $flat[] = $line;
                    }
                }
                if ($flat === []) {
                    return false;
                }
                $first = $flat[0];
                $digits = preg_match_all('/\d/', $first);
                $letters = preg_match_all('/\p{L}/u', $first);
                // Ignore timeline rulers, coordinate grids, unpacked prose boxes, or Fig captions misdetected as tables.
                if (preg_match('/^(?:Fig\.?|Æ|=|64°E|N\s+Hindu|\d{3,4}(?:\s+\d{3,4}){2,})/u', $first) === 1) {
                    return false;
                }
                if (P::words($first) >= 18 || ($digits > 8 && $letters <= 4)) {
                    return false;
                }

                return count($flat) >= 2;
            })))) {
                $head = '';
                foreach ($realTables[0] as $r) {
                    $head = implode(' | ', array_filter($r, static fn ($c) => $c !== ''));
                    if ($head !== '') {
                        break;
                    }
                }
                $this->flag($ctx, $p, $head, 'Table without a caption; not turned into a concept');
            }
        }
    }

    private function summaryBlock(object $ctx, string $ck, array $it): void
    {
        $points = [];
        if ($it['l'] !== null || $it['t'] === 'list') {
            foreach ($it['l'] ?? [$it['x']] as $line) {
                $points[] = (string) preg_replace('/^(?:[•▪●○◦·\-–*]|\d+[.)])\s*/u', '', $line);
            }
        } else {
            $parts = preg_split('/\s+[•▪●○◦]\s+/u', $it['x']) ?: [$it['x']];
            foreach ($parts as $part) {
                foreach (P::sentences(P::trimSet($part, '•▪●○◦ ')) as $s) {
                    $points[] = $s;
                }
            }
        }
        foreach ($points as $pt) {
            $pt = trim($pt);
            if (P::words($pt) < 3 || mb_strlen($pt) > 400) {
                continue;
            }
            $hit = $this->findKnownTerm($ctx, $pt);
            if ($hit !== null) {
                $ref = &$this->conceptRef($ctx, ...$hit);
                if (!in_array($it['p'], $ref['pages'], true)) {
                    $ref['pages'][] = $it['p'];
                    sort($ref['pages']);
                }
                if (!in_array('in_summary', $ref['flags'], true)) {
                    $ref['flags'][] = 'in_summary';
                    $ref['confidence'] = min(1.0, round($ref['confidence'] + 0.1, 2));
                    $ref['needs_review'] = $ref['confidence'] < $this->reviewThreshold;
                }
                unset($ref);
                $ctx->reinforced++;
                continue;
            }
            [$ti, $by] = $this->placeByTokens($ctx, $pt);
            $this->add($ctx, [
                'name' => P::clip($pt, 100), 'kind' => 'summary_point', 'description' => $pt, 'definition' => null, 'evidence' => $pt, 'page' => $it['p'],
                'conf' => $by ? 0.6 : 0.5, 'flags' => $by ? ['from_summary'] : ['from_summary', 'placed_by_position'],
            ], ['t' => $ti, 's' => -1]);
        }
    }

    private function termsBlock(object $ctx, string $ck, array $it): void
    {
        $lines = $it['l'] ?? [$it['x']];
        foreach ($lines as $line) {
            $line = trim((string) preg_replace('/^(?:[•▪●○◦·\-–*]|\d+[.)])\s*/u', '', $line));
            if ($line === '') {
                continue;
            }
            $items = [];
            if (($m = P::m('/^(?<t>[^:–—]{2,60}?)\s*(?::|\s[–—-]\s|—)\s*(?<d>\S.{6,})$/u', $line)) && P::words($m['t']) <= 6) {
                $items[] = [trim($m['t']), $line, 0.8, true];
            } elseif (preg_match('/[.!?।]$/u', $line) !== 1 && substr_count($line, ',') >= 1 && P::words($line) <= 40) {
                foreach (explode(',', (string) preg_replace('/^[^:]{2,30}:\s*/u', '', $line)) as $part) {
                    $part = trim($part);
                    if ($part !== '' && P::words($part) <= 5) {
                        $items[] = [$part, $part, 0.55, false];
                    }
                }
            } elseif (P::words($line) <= 5 && preg_match('/[.!?।]$/u', $line) !== 1) {
                $items[] = [$line, $line, 0.55, false];
            } else {
                $this->flag($ctx, $it['p'], $line, 'Line in a key-term list that is not a term or term: definition');
            }
            foreach ($items as [$term, $ev, $conf, $hasDef]) {
                $known = $ctx->termIdx[P::key($term)] ?? null;
                if ($known !== null) {
                    $ref = &$this->conceptRef($ctx, ...$known);
                    if (!in_array($it['p'], $ref['pages'], true)) {
                        $ref['pages'][] = $it['p'];
                        sort($ref['pages']);
                    }
                    $ref['flags'][] = 'in_glossary';
                    $ref['flags'] = array_values(array_unique($ref['flags']));
                    $ref['confidence'] = min(1.0, round($ref['confidence'] + 0.1, 2));
                    $ref['needs_review'] = $ref['confidence'] < $this->reviewThreshold;
                    unset($ref);
                    $ctx->reinforced++;
                    continue;
                }
                [$ti] = $this->placeByTokens($ctx, $term . ' ' . $ev);
                $this->add($ctx, [
                    'name' => $term, 'kind' => 'term', 'description' => $hasDef ? $ev : null, 'definition' => $hasDef ? $ev : null,
                    'evidence' => $ev, 'page' => $it['p'], 'conf' => $conf, 'flags' => $hasDef ? ['from_key_terms'] : ['from_key_terms', 'no_definition_text'],
                ], ['t' => $ti, 's' => -1]);
            }
        }
    }

    /** @return array{0:int,1:int,2:int}|null position of a known concept whose name occurs in the text */
    private function findKnownTerm(object $ctx, string $text): ?array
    {
        if ($ctx->termIdx === []) {
            return null;
        }
        $w = explode(' ', P::key($text));
        $n = count($w);
        for ($a = 0; $a < $n; $a++) {
            $s = '';
            for ($len = 1; $len <= 5 && $a + $len <= $n; $len++) {
                $s = $len === 1 ? $w[$a] : $s . ' ' . $w[$a + $len - 1];
                if (isset($ctx->termIdx[$s])) {
                    return $ctx->termIdx[$s];
                }
            }
        }

        return null;
    }

    /** @return array{0:int,1:bool} topic index and whether it was chosen by word overlap */
    private function placeByTokens(object $ctx, string $text): array
    {
        $score = [];
        foreach (P::tokens($text) as $t) {
            foreach ($ctx->tokIdx[$t] ?? [] as $ti => $c) {
                $score[$ti] = ($score[$ti] ?? 0) + 1;
            }
        }
        if ($score !== []) {
            arsort($score);
            $best = max($score);
            $ti = (int) min(array_keys(array_filter($score, static fn ($v) => $v === $best)));

            return [$ti, true];
        }

        return [max(0, $ctx->cur), false];
    }

    // ------------------------------------------------------------------ validation and document

    /**
     * @param list<array<string,mixed>> $chapters
     * @param list<string> $docWarnings
     * @return array<string,mixed>
     */
    private function validate(array $chapters, array $docWarnings, bool $headingsOnly = false): array
    {
        $gaps = [];
        $warnings = $docWarnings;
        if ($chapters === []) {
            $gaps[] = 'No chapters were detected';
        }
        $nums = [];
        $prevTo = null;
        foreach ($chapters as $c) {
            if ($c['printed_number'] !== null && ctype_digit((string) $c['printed_number'])) {
                $nums[] = (int) $c['printed_number'];
            }
            if ($c['stats']['topics'] === 0) {
                $gaps[] = sprintf('Chapter %s has no topics', $c['printed_number'] ?? $c['name']);
            } elseif ($c['stats']['concepts'] === 0 && !$headingsOnly) {
                // In heading mode a chapter whose topics have no sub headings legitimately has no concepts.
                $warnings[] = sprintf('Chapter %s has topics but no concepts', $c['printed_number'] ?? $c['name']);
            }
            if ($prevTo !== null && $c['page_from'] <= $prevTo && $c['page_from'] !== $c['page_to']) {
                $gaps[] = sprintf('Page ranges overlap at chapter %s', $c['printed_number'] ?? $c['name']);
            }
            if ($prevTo !== null && $c['page_from'] > $prevTo + 1) {
                $warnings[] = sprintf('Pages %d-%d are not part of any chapter', $prevTo + 1, $c['page_from'] - 1);
            }
            $prevTo = $c['page_to'];
            if ($c['pages_without_text'] !== []) {
                $warnings[] = sprintf('Chapter %s: page(s) %s have no extracted text', $c['printed_number'] ?? $c['name'], $this->ranges($c['pages_without_text']));
            }
        }
        if (count($nums) >= 2) {
            $missing = array_diff(range(min($nums), max($nums)), $nums);
            if ($missing !== []) {
                $gaps[] = 'Chapter number(s) missing in sequence: ' . implode(', ', $missing);
            }
        }
        if ($chapters !== [] && ($chapters[0]['page_from'] > 1)) {
            $warnings[] = sprintf('Pages 1-%d precede the first chapter (front matter)', $chapters[0]['page_from'] - 1);
        }

        return ['ok' => $gaps === [], 'gaps' => $gaps, 'warnings' => array_values(array_unique($warnings))];
    }

    /** @param array<string,mixed> $engine */
    private function documentTitle(array $engine, string $fallback): string
    {
        $meta = $engine['source']['metadata']['Title'] ?? $engine['source']['metadata']['title'] ?? null;
        if (is_string($meta) && trim($meta) !== '') {
            return P::clip(P::norm($meta), 200);
        }
        foreach ($this->items as $it) {
            if ($it['p'] > 3) {
                break;
            }
            if ($it['t'] === 'title') {
                return P::clip($it['x'], 200);
            }
        }
        foreach ($this->items as $it) {
            if ($it['p'] > 2) {
                break;
            }
            if ($it['t'] === 'heading' && P::m('/^(?:' . P::CHAPTER_WORDS . ')\s*\d/iu', $it['x']) === null && preg_match(P::TOC_HEADING, $it['x']) !== 1) {
                return P::clip($it['x'], 200);
            }
        }
        $f = $fallback !== '' ? $fallback : (string) ($engine['source']['fileName'] ?? '');

        return $f !== '' ? preg_replace('/\.pdf$/i', '', $f) : '';
    }

    /** @param array<string,mixed> $engine */
    private function language(array $engine): string
    {
        $dev = 0;
        $guj = 0;
        $lat = 0;
        $seen = 0;
        foreach ($this->items as $it) {
            $t = $it['x'];
            $dev += (int) preg_match_all('/\p{Devanagari}/u', $t);
            $guj += (int) preg_match_all('/\p{Gujarati}/u', $t);
            $lat += (int) preg_match_all('/\p{Latin}/u', $t);
            if (++$seen >= 300) {
                break;
            }
        }
        $tot = $dev + $guj + $lat;
        if ($tot === 0) {
            return (string) ($engine['quality']['languageGuess'] ?? 'unknown');
        }
        foreach (['hi' => $dev, 'gu' => $guj, 'en' => $lat] as $code => $n) {
            if ($n / $tot >= 0.8) {
                return $code;
            }
        }

        return 'mixed';
    }

    /** @param list<int> $pages */
    private function ranges(array $pages): string
    {
        sort($pages);
        $out = [];
        $start = $prev = null;
        foreach ($pages as $p) {
            if ($start === null) {
                $start = $prev = $p;
            } elseif ($p === $prev + 1) {
                $prev = $p;
            } else {
                $out[] = $start === $prev ? (string) $start : "$start-$prev";
                $start = $prev = $p;
            }
        }
        if ($start !== null) {
            $out[] = $start === $prev ? (string) $start : "$start-$prev";
        }

        return implode(', ', $out);
    }
}
