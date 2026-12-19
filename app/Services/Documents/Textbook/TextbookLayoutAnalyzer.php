<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Page layout analysis for textbook structure building (phase 1 of the textbook extraction improvements).
 *
 * The pdf-engine returns blocks in its own reading order and does not know that a textbook page is a body column plus
 * a narrow margin column, nor which "headings" are really chart labels. This class works only from the geometry and
 * font data the engine already reports (bbox, fontSize, bold, type) and from document-wide statistics, so it carries
 * no subject, language or book specific rules:
 *
 *  - margin column: found per document from the x position where narrow blocks recur on several pages. Margin
 *    fragments (blocks and table cells) are pulled out of the body flow and re-assembled in reading order into
 *    glossary entries (term + definition);
 *  - layout tables: the engine turns a body column that sits next to a margin note into a "table". A table with
 *    margin cells, or whose cells are prose lines, is returned to the body as paragraphs. Real data tables stay tables;
 *  - chart text: short or digit-heavy fragments (axis ticks, point labels) are removed from the body flow;
 *  - headings: a "heading" that is really a broken line of running text is demoted, and a heading split over two
 *    lines is joined.
 *
 * Nothing is dropped from the page text used for evidence checks: every original block and table cell text is still
 * present, plus the re-assembled margin entries (flagged `margin_reconstructed` so a reviewer knows they were joined).
 */
final class TextbookLayoutAnalyzer
{
    /** Share of the page height below which text is running content; the rest is footer area. */
    private const FOOTER_FROM = 0.87;
    private const MARGIN_MAX_WIDTH = 0.26;
    private const BODY_TYPES = ['paragraph', 'list', 'heading', 'title', 'caption', 'equation', 'raw', 'text'];

    private ?float $marginX = null;
    /** Per page: items entirely left of this x are a left margin column (books that mirror the margin on facing pages). */
    private ?float $leftEdge = null;
    private ?float $rightEdge = null;
    /** Most common (by characters) regular-weight font size of the document: the body text size. */
    private ?float $bodyFs = null;
    /** @var array<string,mixed> */
    private array $profile = [];

    /**
     * @param list<array<string,mixed>> $pages engine pages
     */
    public function __construct(array $pages)
    {
        $this->detectMargin($pages);
    }

    /** @return array<string,mixed> */
    public function profile(): array
    {
        return $this->profile;
    }

    public function marginX(): ?float
    {
        return $this->marginX;
    }

    /**
     * @param array<string,mixed> $page
     * @return array{blocks:list<array<string,mixed>>,margin:list<array<string,mixed>>,chart:list<string>,text_parts:list<string>,margin_text:list<string>}
     */
    public function analyze(array $page): array
    {
        $W = (float) ($page['width'] ?? 0);
        $H = (float) ($page['height'] ?? 0);
        $pageNo = (int) ($page['pageNumber'] ?? $page['page'] ?? 0);
        $footerY = $H > 0 ? $H * self::FOOTER_FROM : INF;
        $this->pageSides($page, $W);

        $body = [];
        $frags = [];
        $chart = [];
        $order = 0;
        $cellsById = [];
        foreach ((array) ($page['tables'] ?? []) as $t) {
            if (is_array($t) && isset($t['id'])) {
                $cellsById[(string) $t['id']] = (array) ($t['cells'] ?? []);
            }
        }

        // Term cards (a row of bold terms, each with its definition under it) are read from the positioned text lines.
        $grids = TextbookCardGrids::find($page, fn (array $bb) => $this->isMargin($bb, $W), $footerY);
        $gridDone = [];
        // Side by side columns of text that the engine read line by line across the page (cards, three column boxes).
        $colRuns = $this->columnRuns($page, $footerY);
        $runOf = [];
        foreach ($colRuns as $ri => $run) {
            foreach ($run['blocks'] as $bi) {
                $runOf[$bi] = $ri;
            }
        }
        if ($colRuns !== [] && $grids !== []) {
            // A card grid read from the same area would repeat the columns with their sentences mixed again.
            $grids = array_values(array_filter($grids, function (array $g) use ($colRuns): bool {
                foreach ($colRuns as $run) {
                    foreach ($run['columns'] as $col) {
                        $a = $g['bbox'];
                        $c = $col['bbox'];
                        if ($a[0] < $c[2] && $a[2] > $c[0] && $a[1] < $c[3] && $a[3] > $c[1]) {
                            return false;
                        }
                    }
                }

                return true;
            }));
        }

        foreach ((array) ($page['blocks'] ?? []) as $bIdx => $b) {
            if (!is_array($b)) {
                continue;
            }
            if (isset($runOf[$bIdx])) {
                $ri = $runOf[$bIdx];
                if ($colRuns[$ri] !== null) {
                    foreach ($colRuns[$ri]['columns'] as $col) {
                        if ($col['lead'] !== null) {
                            $body[] = ['type' => 'heading', 'text' => $col['lead'], 'bbox' => $col['bbox'], 'fontSize' => $col['lead_fs'], 'bold' => true, 'level' => null, 'raw' => $col['lead'], 'order' => $order++, 'column_split' => true];
                        }
                        $body[] = ['type' => 'paragraph', 'text' => $col['text'], 'bbox' => $col['bbox'], 'fontSize' => null, 'bold' => false, 'level' => null, 'raw' => $col['text'], 'order' => $order++, 'column_split' => true];
                    }
                    $colRuns[$ri] = null;
                }

                continue;
            }
            $type = strtolower((string) ($b['type'] ?? 'paragraph'));
            $text = P::norm((string) ($b['text'] ?? ''));
            $bb = $this->bbox($b['bbox'] ?? null);
            if ($grids !== [] && $bb !== null && $type !== 'table' && $type !== 'figure' && ($gi = $this->gridOf($grids, $bb, $type)) !== null) {
                if (!isset($gridDone[$gi])) {
                    $gridDone[$gi] = true;
                    $this->emitGrid($grids[$gi], $body, $chart, $order);
                }

                continue;
            }
            if ($type === 'table') {
                $b['_cells'] = $cellsById[(string) ($b['tableId'] ?? '')] ?? [];
                $this->tableBlock($b, $bb, $W, $footerY, $body, $frags, $order, $page);

                continue;
            }
            if ($text === '') {
                continue;
            }
            $inFooter = $bb !== null && $bb[1] >= $footerY;
            if (!$inFooter && $bb !== null && in_array($type, self::BODY_TYPES, true) && ($this->leftEdge !== null || $this->rightEdge !== null)) {
                if ($bb[2] <= ($this->leftEdge ?? -1.0) + 2.0) {
                    $frags[] = $this->frag($text, $bb, in_array($type, ['heading', 'title'], true) || !empty($b['bold']), (float) ($b['fontSize'] ?? 0), $order++);

                    continue;
                }
                [$text, $sideFrags] = $this->splitSides($page, $bb, $text, $order);
                foreach ($sideFrags as $sf) {
                    $frags[] = $sf;
                }
                if ($text === '') {
                    continue;
                }
            }
            if (!$inFooter && $bb !== null && $this->isMargin($bb, $W) && in_array($type, self::BODY_TYPES, true)) {
                $frags[] = $this->frag($text, $bb, in_array($type, ['heading', 'title'], true) || !empty($b['bold']), (float) ($b['fontSize'] ?? 0), $order++);

                continue;
            }
            if (!$inFooter && in_array($type, self::BODY_TYPES, true)) {
                [$text, $dropped] = $this->cleanMarkup($text, $type);
                foreach ($dropped as $d) {
                    $chart[] = $d;
                }
                if ($text === '') {
                    continue;
                }
            }
            if (!$inFooter && in_array($type, self::BODY_TYPES, true) && $this->isChartLabel($text, $type, $bb, $W)) {
                $chart[] = $text;

                continue;
            }
            if (!$inFooter && in_array($type, ['heading', 'title'], true) && $bb !== null && !empty($page['textItems']) && preg_match('/[\^_]\{|[⁼₌]/u', $text) === 1) {
                $recovered = $this->recoverFromTextItems($page, $bb);
                if ($recovered !== null) {
                    foreach ($recovered as $sg) {
                        $body[] = ['type' => $sg['heading'] ? 'heading' : 'paragraph', 'text' => $sg['text'], 'bbox' => $sg['bbox'], 'fontSize' => $sg['fs'], 'bold' => $sg['heading'], 'level' => null, 'raw' => $sg['text'], 'order' => $order++, 'boxed' => !empty($b['boxed'])];
                    }

                    continue;
                }
            }
            if (!$inFooter && in_array($type, ['list', 'paragraph'], true) && $bb !== null && !str_contains($text, "\n") && preg_match('/^\(?[a-zA-Z][.)]\s+\p{Lu}/u', $text) === 1 && P::words($text) <= 10 && !preg_match('/[.!?]$/u', $text)) {
                if (($lh = $this->letteredSubheading($page, $bb)) !== null) {
                    $body[] = ['type' => 'heading', 'text' => $text, 'bbox' => $bb, 'fontSize' => $lh, 'bold' => true, 'level' => null, 'raw' => (string) ($b['text'] ?? ''), 'order' => $order++, 'boxed' => !empty($b['boxed'])];

                    continue;
                }
            }
            if (!$inFooter && $type === 'paragraph' && $bb !== null && !str_contains($text, "\n") && P::words($text) >= 1 && P::words($text) <= 14 && preg_match('/[.!?।]$/u', $text) !== 1 && preg_match('/^(?:fig(?:ure)?|table|chart|map)\b/iu', $text) !== 1) {
                $bh = $this->boldHeadingSize($page, $bb, $b);
                if ($bh !== null) {
                    $body[] = ['type' => 'heading', 'text' => $text, 'bbox' => $bb, 'fontSize' => $bh, 'bold' => true, 'level' => null, 'raw' => (string) ($b['text'] ?? ''), 'order' => $order++, 'boxed' => !empty($b['boxed'])];

                    continue;
                }
                if (P::words($text) <= 8 && $this->isBoldGroupTitle($page, $bb, $b)) {
                    $body[] = ['type' => 'paragraph', 'text' => $text, 'bbox' => $bb, 'fontSize' => isset($b['fontSize']) ? (float) $b['fontSize'] : null, 'bold' => true, 'group_title' => true, 'level' => null, 'raw' => (string) ($b['text'] ?? ''), 'order' => $order++, 'boxed' => !empty($b['boxed'])];

                    continue;
                }
            }
            if ($type === 'paragraph' && $bb !== null && P::words($text) >= 12 && ($segs = $this->segment($page, $bb, $text)) !== null) {
                foreach ($segs as $sg) {
                    $body[] = ['type' => $sg['heading'] ? 'heading' : 'paragraph', 'text' => $sg['text'], 'bbox' => $bb, 'fontSize' => $sg['fs'], 'bold' => $sg['heading'], 'level' => null, 'raw' => $sg['text'], 'order' => $order++];
                }

                continue;
            }
            $body[] = ['type' => $type, 'text' => $text, 'bbox' => $bb, 'fontSize' => isset($b['fontSize']) ? (float) $b['fontSize'] : null, 'bold' => !empty($b['bold']), 'level' => $b['level'] ?? null, 'raw' => (string) ($b['text'] ?? ''), 'order' => $order++, 'boxed' => !empty($b['boxed'])];
        }

        foreach ($grids as $gi => $g) {
            if (!isset($gridDone[$gi])) {
                $this->emitGrid($g, $body, $chart, $order);
            }
        }

        // When margin+body table unpacking emitted blocks out of vertical reading order on single-column pages, restore y-order locally.
        if ($colRuns === [] && $this->marginX !== null && count($body) > 1) {
            $hasFromTable = false;
            foreach ($body as $it) {
                if (!empty($it['from_table']) && is_array($it['bbox'] ?? null)) {
                    $hasFromTable = true;
                    break;
                }
            }
            if ($hasFromTable) {
                $body = $this->restoreTableBlockYOrder($body);
            }
        }

        $body = $this->repairHeadings($body);
        [$entries, $marginText] = $this->assembleMargin($frags, $pageNo);

        $parts = [];
        foreach ($body as $it) {
            $parts[] = $it['text'];
        }
        foreach ($chart as $c) {
            $parts[] = $c;
        }
        foreach ($frags as $f) {
            $parts[] = $f['raw'];
        }

        return ['blocks' => $body, 'margin' => $entries, 'chart' => $chart, 'text_parts' => $parts, 'margin_text' => $marginText];
    }

    /**
     * Runs of neighbouring paragraph blocks whose text items sit in two or more side by side columns. The engine reads such
     * a box line by line across the columns, which interleaves their sentences; each column is rebuilt top to bottom from
     * the positioned text items. Only the order of the engine's own words changes, nothing is added.
     *
     * @param array<string,mixed> $page
     * @return list<array{blocks:list<int>,columns:list<array{text:string,bbox:array<int,float>,lead:?string,lead_fs:?float}>}>
     */
    private function columnRuns(array $page, float $footerY): array
    {
        $items = [];
        foreach ((array) ($page['textItems'] ?? []) as $ti) {
            $tb = is_array($ti) ? $this->bbox($ti['bbox'] ?? null) : null;
            $t = is_array($ti) ? P::norm((string) ($ti['text'] ?? '')) : '';
            if ($tb !== null && $t !== '') {
                $items[] = [$tb, $t, (string) ($ti['font'] ?? ''), (float) ($ti['fontSize'] ?? 0)];
            }
        }
        if (count($items) < 6) {
            return [];
        }
        $cand = [];
        foreach ((array) ($page['blocks'] ?? []) as $bi => $b) {
            $bb = is_array($b) ? $this->bbox($b['bbox'] ?? null) : null;
            if ($bb === null || strtolower((string) ($b['type'] ?? 'paragraph')) !== 'paragraph' || $bb[1] >= $footerY) {
                continue;
            }
            // Blocks that touch a margin column are left to the margin logic.
            if (($this->leftEdge !== null && $bb[0] < $this->leftEdge + 1.0) || ($this->rightEdge !== null && $bb[2] > $this->rightEdge - 1.0)) {
                continue;
            }
            $in = [];
            foreach ($items as $k => $it) {
                $cx = ($it[0][0] + $it[0][2]) / 2;
                $cy = ($it[0][1] + $it[0][3]) / 2;
                if ($cx >= $bb[0] - 1 && $cx <= $bb[2] + 1 && $cy >= $bb[1] - 1 && $cy <= $bb[3] + 1) {
                    $in[$k] = $it;
                }
            }
            if ($in !== []) {
                $cand[$bi] = ['bb' => $bb, 'items' => $in, 'bands' => $this->xBands($in)];
            }
        }
        uasort($cand, static fn ($a, $z) => $a['bb'][1] <=> $z['bb'][1]);

        $runs = [];
        $cur = null;
        $flush = function () use (&$cur, &$runs): void {
            if ($cur !== null && ($r = $this->finishRun($cur)) !== null) {
                $runs[] = $r;
            }
            $cur = null;
        };
        foreach ($cand as $bi => $c) {
            $multi = count(array_filter($c['bands'], static fn ($x) => $x[2] >= 2)) >= 2;
            $any = count($c['bands']) >= 2;
            $near = $cur !== null && $c['bb'][1] - $cur['bottom'] <= 14.0;
            if ($near && ($any || $this->fitsOneBand($c, $cur))) {
                $cur['blocks'][] = $bi;
                $cur['items'] += $c['items'];
                $cur['bottom'] = max($cur['bottom'], $c['bb'][3]);
                $cur['strong'] = $cur['strong'] || $multi;
            } elseif ($any) {
                $flush();
                $cur = ['blocks' => [$bi], 'items' => $c['items'], 'bottom' => $c['bb'][3], 'strong' => $multi];
            } else {
                $flush();
            }
        }
        $flush();

        return $runs;
    }

    /**
     * @param array<int,array{0:array{0:float,1:float,2:float,3:float},1:string}> $items
     * @return list<array{0:float,1:float,2:int}> x ranges (from, to, item count) separated by a gap of at least 8 points
     */
    private function xBands(array $items): array
    {
        $sorted = array_values($items);
        usort($sorted, static fn ($a, $z) => $a[0][0] <=> $z[0][0]);
        $bands = [];
        foreach ($sorted as $it) {
            $n = count($bands) - 1;
            if ($n >= 0 && $it[0][0] <= $bands[$n][1] + 8.0) {
                $bands[$n][1] = max($bands[$n][1], $it[0][2]);
                $bands[$n][2]++;
            } else {
                $bands[] = [$it[0][0], $it[0][2], 1];
            }
        }

        return $bands;
    }

    /**
     * @param array<string,mixed> $c
     * @param array<string,mixed> $run
     */
    private function fitsOneBand(array $c, array $run): bool
    {
        $bands = $this->xBands($run['items']);
        if (count($bands) < 2) {
            return false;
        }
        foreach ($bands as $b) {
            if ($c['bb'][0] >= $b[0] - 3.0 && $c['bb'][2] <= $b[1] + 3.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $run
     * @return array{blocks:list<int>,columns:list<array{text:string,bbox:array<int,float>,lead:?string,lead_fs:?float}>}|null
     */
    private function finishRun(array $run): ?array
    {
        if (!$run['strong']) {
            return null;
        }
        $bands = $this->xBands($run['items']);
        if (count($bands) < 2) {
            return null;
        }
        $cols = [];
        foreach ($bands as $b) {
            $mine = array_values(array_filter($run['items'], static fn ($it) => $it[0][0] >= $b[0] - 0.5 && $it[0][2] <= $b[1] + 0.5));
            // A real column is several lines of running text; captions, labels and timeline rows are left as the engine read them.
            $rows = count(array_unique(array_map(static fn ($it) => (int) round($it[0][1] / 4), $mine)));
            if ($rows < 3) {
                return null;
            }
            usort($mine, static fn ($a, $z) => [(int) round($a[0][1] / 3), $a[0][0]] <=> [(int) round($z[0][1] / 3), $z[0][0]]);
            // Pieces of one word that the PDF split without any gap ("P" + "rotection") are joined again.
            $text = '';
            $prev = null;
            foreach ($mine as $it) {
                $glued = $prev !== null && abs($it[0][1] - $prev[0][1]) < 2.0 && $it[0][0] - $prev[0][2] < 0.8 && $it[0][0] >= $prev[0][2] - 0.5;
                $text .= ($text === '' || $glued ? '' : ' ') . $it[1];
                $prev = $it;
            }
            $text = P::norm($text);
            if (P::words($text) < 20) {
                return null;
            }
            $text = preg_replace('/(?<=\p{L})- (?=\p{Ll})/u', '-', $text) ?? $text;
            // A column that opens with a bold "Term:" is a card: the term is its heading, the rest its text.
            $lead = null;
            $leadFs = null;
            if (self::isBoldFont($mine[0][2]) && preg_match('/^([^:]{2,70}):\s+(.{20,})$/us', $text, $m) === 1 && P::words($m[1]) <= 8) {
                $lead = P::norm($m[1]);
                $leadFs = $mine[0][3] > 0 ? $mine[0][3] : null;
                $text = P::norm($m[2]);
            }
            $cols[] = ['text' => $text, 'lead' => $lead, 'lead_fs' => $leadFs, 'bbox' => [$b[0], min(array_map(static fn ($x) => $x[0][1], $mine)), $b[1], max(array_map(static fn ($x) => $x[0][3], $mine))]];
        }
        // The columns must stand side by side: each spans most of the height of the tallest one.
        $tall = max(array_map(static fn ($c) => $c['bbox'][3] - $c['bbox'][1], $cols));
        foreach ($cols as $c) {
            if (($c['bbox'][3] - $c['bbox'][1]) < 0.6 * $tall) {
                return null;
            }
        }

        return ['blocks' => $run['blocks'], 'columns' => $cols];
    }

    /**
     * @param list<array<string,mixed>> $grids
     * @param array<int,float> $bb
     */
    private function gridOf(array $grids, array $bb, string $type): ?int
    {
        foreach ($grids as $gi => $g) {
            $t = $g['title'];
            if ($t !== null && abs($t['bbox'][0] - $bb[0]) < 0.6 && abs($t['bbox'][1] - $bb[1]) < 0.6 && abs($t['bbox'][2] - $bb[2]) < 0.6) {
                return $gi;
            }
            $b = $g['bbox'];
            // The engine's block box can reach a few points past the text lines, so "inside" means mostly inside.
            $w = max(0.0, min($bb[2], $b[2]) - max($bb[0], $b[0]));
            $h = max(0.0, min($bb[3], $b[3]) - max($bb[1], $b[1]));
            $area = max(1.0, ($bb[2] - $bb[0]) * ($bb[3] - $bb[1]));
            if (in_array($type, self::BODY_TYPES, true) && ($w * $h) / $area >= 0.8) {
                return $gi;
            }
        }

        return null;
    }

    /**
     * Each card becomes a heading (the term) and a paragraph (its definition). The grid's own title is kept in the page text
     * but is not a concept: the terms are, at the title's heading size.
     *
     * @param array<string,mixed> $grid
     * @param list<array<string,mixed>> $body
     * @param list<string> $chart
     */
    private function emitGrid(array $grid, array &$body, array &$chart, int &$order): void
    {
        $fs = $grid['title']['fs'] ?? 0.0;
        $fs = $fs > 0 ? $fs : 12.5;
        if ($grid['title'] !== null) {
            $chart[] = $grid['title']['text'];
        }
        foreach ($grid['cards'] as $c) {
            $body[] = ['type' => 'heading', 'text' => $c['term'], 'bbox' => $c['bbox'], 'fontSize' => $fs, 'bold' => true, 'level' => null, 'raw' => $c['term'], 'order' => $order++, 'card' => true];
            $body[] = ['type' => 'paragraph', 'text' => $c['text'], 'bbox' => $c['bbox'], 'fontSize' => null, 'bold' => false, 'level' => null, 'raw' => $c['text'], 'order' => $order++, 'card' => true];
        }
    }

    // ------------------------------------------------------------------ document level

    /** @param list<array<string,mixed>> $pages */
    private function detectMargin(array $pages): void
    {
        $buckets = [];
        $pagesSeen = [];
        $widths = [];
        $fsChars = [];
        foreach ($pages as $i => $p) {
            if (!is_array($p)) {
                continue;
            }
            $W = (float) ($p['width'] ?? 0);
            $H = (float) ($p['height'] ?? 0);
            if ($W <= 0 || $H <= 0) {
                continue;
            }
            $widths[] = $W;
            foreach ((array) ($p['textItems'] ?? []) as $ti) {
                if (is_array($ti) && isset($ti['fontSize']) && is_numeric($ti['fontSize']) && !self::isBoldFont((string) ($ti['font'] ?? ''))) {
                    $k = (string) round((float) $ti['fontSize'], 1);
                    $fsChars[$k] = ($fsChars[$k] ?? 0) + mb_strlen((string) ($ti['text'] ?? ''));
                }
            }
            foreach ((array) ($p['blocks'] ?? []) as $b) {
                if (!is_array($b)) {
                    continue;
                }
                $type = strtolower((string) ($b['type'] ?? ''));
                $bb = $this->bbox($b['bbox'] ?? null);
                if ($bb === null) {
                    continue;
                }
                if ($type === 'table') {
                    continue; // cells are counted from the page table list below
                }
                if (!in_array($type, self::BODY_TYPES, true) || $bb[1] >= $H * self::FOOTER_FROM || trim((string) ($b['text'] ?? '')) === '') {
                    continue;
                }
                $this->countNarrow($bb, $W, $i, $buckets, $pagesSeen);
            }
            foreach ((array) ($p['tables'] ?? []) as $t) {
                foreach ((array) ($t['cells'] ?? []) as $c) {
                    $bb = $this->bbox($c['bbox'] ?? null);
                    if ($bb !== null && trim((string) ($c['text'] ?? '')) !== '' && $bb[1] < $H * self::FOOTER_FROM) {
                        $this->countNarrow($bb, $W, $i, $buckets, $pagesSeen);
                    }
                }
            }
        }
        if ($fsChars !== []) {
            arsort($fsChars);
            $this->bodyFs = (float) array_key_first($fsChars);
        }
        $n = count($pages);
        $best = null;
        $bestPages = 0;
        foreach ($buckets as $key => $_) {
            $pg = count($pagesSeen[$key] ?? []);
            if ($pg > $bestPages) {
                $bestPages = $pg;
                $best = $key;
            }
        }
        $need = max(4, (int) ceil(0.03 * $n));
        if ($best !== null && $bestPages >= $need) {
            $xs = $buckets[$best];
            sort($xs);
            // The left edge of the column (lower quartile) minus a small tolerance.
            $this->marginX = round($xs[(int) floor(count($xs) * 0.25)] - 6.0, 1);
        }
        sort($widths);
        $this->profile = ['body_font_size' => $this->bodyFs, 'margin_x' => $this->marginX, 'margin_pages' => $bestPages, 'page_width' => $widths[(int) (count($widths) / 2)] ?? null];
    }

    /**
     * @param array{0:float,1:float,2:float,3:float} $bb
     * @param array<int|string,list<float>> $buckets
     * @param array<int|string,array<int,bool>> $pagesSeen
     */
    private function countNarrow(array $bb, float $W, int $page, array &$buckets, array &$pagesSeen): void
    {
        $w = $bb[2] - $bb[0];
        if ($w <= 0 || $w > self::MARGIN_MAX_WIDTH * $W || $bb[0] < 0.6 * $W) {
            return;
        }
        $key = (int) round($bb[0] / 6.0);
        $buckets[$key][] = $bb[0];
        $pagesSeen[$key][$page] = true;
    }

    // ------------------------------------------------------------------ margin columns on either side

    /**
     * Finds the body column of a page from its long text lines; narrow words left of it (or right of it) are a margin column.
     * Some books put the margin glossary on the outer edge, so it flips sides on facing pages.
     *
     * @param array<string,mixed> $page
     */
    private function pageSides(array $page, float $W): void
    {
        $this->leftEdge = null;
        $this->rightEdge = null;
        $H = (float) ($page['height'] ?? 0);
        if ($W <= 0) {
            return;
        }
        $minX = INF;
        $maxX = -INF;
        $items = [];
        foreach ((array) ($page['textItems'] ?? []) as $ti) {
            $bb = is_array($ti) ? $this->bbox($ti['bbox'] ?? null) : null;
            if ($bb === null || trim((string) ($ti['text'] ?? '')) === '' || ($H > 0 && $bb[1] >= $H * self::FOOTER_FROM)) {
                continue;
            }
            $items[] = $bb;
            if ($bb[2] - $bb[0] >= 0.3 * $W) {
                $minX = min($minX, $bb[0]);
                $maxX = max($maxX, $bb[2]);
            }
        }
        if (!is_finite($minX)) {
            return;
        }
        $left = 0;
        $right = 0;
        foreach ($items as $bb) {
            if ($bb[2] <= $minX - 6.0 && $bb[2] - $bb[0] <= self::MARGIN_MAX_WIDTH * $W && $bb[0] >= 0.02 * $W) {
                $left++;
            } elseif ($bb[0] >= $maxX + 6.0 && $bb[2] - $bb[0] <= self::MARGIN_MAX_WIDTH * $W) {
                $right++;
            }
        }
        if ($left >= 3) {
            $this->leftEdge = $minX - 6.0;
        }
        if ($right >= 3 && $this->marginX === null) {
            $this->rightEdge = $maxX + 6.0;
        }
    }

    /**
     * A block the engine merged across body and margin columns is rebuilt from its text items: body words stay in the
     * block, margin words become margin fragments.
     *
     * @param array<string,mixed> $page
     * @param array{0:float,1:float,2:float,3:float} $bb
     * @return array{0:string,1:list<array<string,mixed>>}
     */
    private function splitSides(array $page, array $bb, string $text, int &$order): array
    {
        $l = $this->leftEdge;
        $r = $this->rightEdge;
        if (($l === null || $bb[0] > $l) && ($r === null || $bb[2] < $r)) {
            return [$text, []];
        }
        $inside = [];
        foreach ((array) ($page['textItems'] ?? []) as $ti) {
            $ib = is_array($ti) ? $this->bbox($ti['bbox'] ?? null) : null;
            if ($ib === null) {
                continue;
            }
            $cx = ($ib[0] + $ib[2]) / 2;
            $cy = ($ib[1] + $ib[3]) / 2;
            if ($cx >= $bb[0] - 1 && $cx <= $bb[2] + 1 && $cy >= $bb[1] - 1 && $cy <= $bb[3] + 1 && trim((string) ($ti['text'] ?? '')) !== '') {
                $inside[] = [$ib, P::norm((string) $ti['text'])];
            }
        }
        $bodyItems = [];
        $sideItems = [];
        foreach ($inside as [$ib, $t]) {
            if (($l !== null && $ib[2] <= $l + 1.0) || ($r !== null && $ib[0] >= $r - 1.0)) {
                $sideItems[] = [$ib, $t];
            } else {
                $bodyItems[] = [$ib, $t];
            }
        }
        if ($sideItems === [] || $bodyItems === []) {
            return [$text, []];
        }
        usort($bodyItems, static fn ($a, $z) => [round($a[0][1] / 3), $a[0][0]] <=> [round($z[0][1] / 3), $z[0][0]]);
        usort($sideItems, static fn ($a, $z) => [$a[0][0] < 200 ? 0 : 1, $a[0][1]] <=> [$z[0][0] < 200 ? 0 : 1, $z[0][1]]);
        $bodyText = P::norm(implode(' ', array_map(static fn ($x) => $x[1], $bodyItems)));
        $frags = [];
        $cur = null;
        foreach ($sideItems as [$ib, $t]) {
            if ($cur !== null && $ib[1] - $cur['bb'][3] <= 6.0 && abs($ib[0] - $cur['bb'][0]) <= 40.0) {
                $cur['t'] .= ' ' . $t;
                $cur['bb'] = [min($cur['bb'][0], $ib[0]), $cur['bb'][1], max($cur['bb'][2], $ib[2]), max($cur['bb'][3], $ib[3])];
            } else {
                if ($cur !== null) {
                    $frags[] = $this->frag($cur['t'], $cur['bb'], false, 0.0, $order++);
                }
                $cur = ['t' => $t, 'bb' => $ib];
            }
        }
        if ($cur !== null) {
            $frags[] = $this->frag($cur['t'], $cur['bb'], false, 0.0, $order++);
        }

        return [$bodyText, $frags];
    }

    // ------------------------------------------------------------------ geometry helpers

    /** @return array{0:float,1:float,2:float,3:float}|null */
    private function bbox(mixed $bb): ?array
    {
        if (!is_array($bb) || count($bb) < 4 || !is_numeric($bb[0]) || !is_numeric($bb[1]) || !is_numeric($bb[2]) || !is_numeric($bb[3])) {
            return null;
        }

        return [(float) $bb[0], (float) $bb[1], (float) $bb[2], (float) $bb[3]];
    }

    /** @param array{0:float,1:float,2:float,3:float} $bb */
    private function isMargin(array $bb, float $W): bool
    {
        return $this->marginX !== null && $W > 0 && $bb[0] >= $this->marginX && ($bb[2] - $bb[0]) <= self::MARGIN_MAX_WIDTH * $W;
    }

    /**
     * Chart text: tiny, digit-heavy or single-letter fragments (axis ticks, point labels).
     *
     * @param array{0:float,1:float,2:float,3:float}|null $bb
     */
    private function isChartLabel(string $text, string $type, ?array $bb, float $W): bool
    {
        $words = P::words($text);
        if ($words === 0 || $words > 4) {
            return false;
        }
        $compact = preg_replace('/\s+/u', '', $text) ?? $text;
        $len = mb_strlen($compact);
        $digits = preg_match_all('/[\p{N}\x{2080}-\x{2089}\x{2070}-\x{2079}]/u', $compact);
        $letters = preg_match_all('/\p{L}/u', $compact);
        if ($len > 0 && $digits >= 0.4 * $len) {
            return true;
        }
        if ($letters > 0 && $letters <= 2 && $words === 1) {
            return true;
        }
        // Axis captions such as "x-axis120" or "y-axis".
        return preg_match('/^[a-z]-axis/iu', $text) === 1;
    }

    /**
     * @param array{0:float,1:float,2:float,3:float} $bb
     * @return array<string,mixed>
     */
    private function frag(string $text, array $bb, bool $head, float $fs, int $order): array
    {
        return ['raw' => $text, 'text' => self::unwrap($text), 'y' => $bb[1], 'x' => $bb[0], 'head' => $head, 'fs' => $fs, 'order' => $order];
    }

    /**
     * The engine wraps runs set above or below the baseline as "_{..}" / "^{..}". In running text those runs are
     * margin words that were merged into the line ("farmer^{produced}"), so a short run is moved out of the sentence.
     * A heading or a line that starts with a run keeps its words (unwrapped).
     *
     * @return array{0:string,1:list<string>}
     */
    private function cleanMarkup(string $text, string $type): array
    {
        if (preg_match('/[\^_]\{/u', $text) !== 1) {
            return [$text, []];
        }
        if (in_array($type, ['heading', 'title'], true) || preg_match('/^\s*[\^_]\{/u', $text) === 1) {
            // If a heading starts with a margin/badge script prefix ("_{BSE SENSEX:} c) Stocks...") strip only the prefix into dropped.
            if (in_array($type, ['heading', 'title'], true) && preg_match('/^\s*([\^_]\{[^}]+\})\s+(\(?[a-zA-Z][.)]\s+\p{Lu}.*|\p{Lu}\p{L}.*)$/us', $text, $pm) === 1 && P::words($pm[2]) >= 2) {
                return [self::unwrap(P::norm($pm[2])), [$pm[1]]];
            }

            return [self::unwrap($text), []];
        }
        $dropped = [];
        $clean = preg_replace_callback('/[\^_]\{([^{}]*)\}/u', static function ($m) use (&$dropped) {
            if (P::words($m[1]) <= 4) {
                $dropped[] = $m[0];

                return '';
            }

            return $m[1];
        }, $text) ?? $text;
        $clean = P::norm($clean);
        if (P::words($clean) < 3) {
            return [self::unwrap($text), []];
        }

        return [$clean, $dropped];
    }

    /** Removes the "_{ }" / "^{ }" wrappers the engine uses for sub- and superscript runs. */
    public static function unwrap(string $s): string
    {
        return P::norm(preg_replace('/[\^_]\{([^{}]*)\}/u', '$1', $s) ?? $s);
    }

    // ------------------------------------------------------------------ tables

    /**
     * @param array<string,mixed> $b
     * @param array{0:float,1:float,2:float,3:float}|null $bb
     * @param list<array<string,mixed>> $body
     * @param list<array<string,mixed>> $frags
     */
    private function tableBlock(array $b, ?array $bb, float $W, float $footerY, array &$body, array &$frags, int &$order, array $page): void
    {
        $cells = (array) ($b['cells'] ?? []);
        $text = P::norm((string) ($b['text'] ?? ''));
        // Block level tables carry only text and bbox; the cells are on the page's table list, matched by id below.
        if ($cells === [] && isset($b['_cells'])) {
            $cells = (array) $b['_cells'];
        }
        if ($cells === []) {
            if ($text !== '') {
                $body[] = ['type' => 'table', 'text' => $text, 'bbox' => $bb, 'fontSize' => null, 'bold' => false, 'level' => null, 'raw' => (string) ($b['text'] ?? ''), 'order' => $order++];
            }

            return;
        }
        $marginCells = [];
        $bodyCells = [];
        foreach ($cells as $c) {
            $ct = P::norm((string) ($c['text'] ?? ''));
            if ($ct === '') {
                continue;
            }
            $cb = $this->bbox($c['bbox'] ?? null);
            if ($cb !== null && $cb[1] < $footerY && $this->leftEdge !== null && $cb[2] <= $this->leftEdge + 2.0) {
                $marginCells[] = [$c, $cb, $ct];
            } elseif ($cb !== null && $cb[1] < $footerY && $this->marginX !== null && $cb[0] >= $this->marginX && ($cb[2] - $cb[0]) <= self::MARGIN_MAX_WIDTH * $W + 40) {
                $marginCells[] = [$c, $cb, $ct];
            } else {
                $bodyCells[] = [$c, $cb, $ct];
            }
        }
        $layout = $marginCells !== [] || $this->looksLikeProse($bodyCells) || $this->hasLongCell($bodyCells) || $this->hasHeadingCell($bodyCells, $page);
        if (!$layout) {
            $body[] = ['type' => 'table', 'text' => $text, 'bbox' => $bb, 'fontSize' => null, 'bold' => false, 'level' => null, 'raw' => (string) ($b['text'] ?? ''), 'order' => $order++, 'cells' => $cells];

            return;
        }
        foreach ($marginCells as [$c, $cb, $ct]) {
            $frags[] = $this->frag($ct, $cb, false, 0.0, $order++);
        }
        usort($bodyCells, static fn ($a, $z) => [(int) ($a[0]['row'] ?? 0), (int) ($a[0]['col'] ?? 0)] <=> [(int) ($z[0]['row'] ?? 0), (int) ($z[0]['col'] ?? 0)]);
        $row0BodyCount = count(array_filter($bodyCells, static fn ($cell) => (int) ($cell[0]['row'] ?? 0) === 0));
        $first = true;
        foreach ($bodyCells as [$c, $cb, $ct]) {
            $segs = $cb !== null ? $this->segment($page, $cb, $ct, true) : null;
            if ($segs !== null) {
                foreach ($segs as $sg) {
                    $body[] = ['type' => $sg['heading'] ? 'heading' : 'paragraph', 'text' => $sg['text'], 'bbox' => $cb, 'fontSize' => $sg['fs'], 'bold' => $sg['heading'], 'level' => null, 'raw' => $sg['text'], 'order' => $order++, 'from_table' => true];
                }
                $first = false;

                continue;
            }
            // A short, unpunctuated first cell above prose (single body column only) when textItems are absent is the block title.
            $hasItems = !empty($page['textItems']);
            $isTitle = !$hasItems && $first && $row0BodyCount === 1 && (int) ($c['row'] ?? 0) === 0
                && P::words($ct) <= 5 && preg_match('/[.!?:।,;]$/u', $ct) !== 1 && preg_match('/^\p{Lu}/u', $ct) === 1
                && preg_match('/^(?:fig(?:ure)?|table|chart|map)\b/iu', $ct) !== 1 && count($bodyCells) > 2;
            $first = false;
            if ($isTitle) {
                $h = $cb !== null ? min(15.0, round($cb[3] - $cb[1], 1)) : null;
                $body[] = ['type' => 'heading', 'text' => $ct, 'bbox' => $cb, 'fontSize' => $h, 'bold' => true, 'level' => null, 'raw' => $ct, 'order' => $order++, 'from_table' => true];

                continue;
            }
            if ($cb !== null && !str_contains($ct, "\n") && preg_match('/^\(?[a-zA-Z][.)]\s+\p{Lu}/u', $ct) === 1 && P::words($ct) <= 10 && !preg_match('/[.!?]$/u', $ct) && ($lh = $this->letteredSubheading($page, $cb)) !== null) {
                $body[] = ['type' => 'heading', 'text' => $ct, 'bbox' => $cb, 'fontSize' => $lh, 'bold' => true, 'level' => null, 'raw' => $ct, 'order' => $order++, 'from_table' => true];

                continue;
            }
            if ($cb !== null && !str_contains($ct, "\n") && P::words($ct) >= 1 && P::words($ct) <= 14 && preg_match('/[.!?।]$/u', $ct) !== 1 && preg_match('/^(?:fig(?:ure)?|table|chart|map)\b/iu', $ct) !== 1 && ($bh = $this->boldHeadingSize($page, $cb)) !== null) {
                $body[] = ['type' => 'heading', 'text' => $ct, 'bbox' => $cb, 'fontSize' => $bh, 'bold' => true, 'level' => null, 'raw' => $ct, 'order' => $order++, 'from_table' => true];

                continue;
            }
            $body[] = ['type' => 'paragraph', 'text' => $ct, 'bbox' => $cb, 'fontSize' => null, 'bold' => false, 'level' => null, 'raw' => $ct, 'order' => $order++, 'from_table' => true];
        }
    }

    /** Font size if a single-line list-typed block is actually a bold lettered subheading larger than body text. */
    private function letteredSubheading(array $page, array $bb): ?float
    {
        if ($this->bodyFs === null || empty($page['textItems'])) {
            return null;
        }
        $sizes = [];
        $boldChars = 0;
        $totalChars = 0;
        foreach ((array) ($page['textItems'] ?? []) as $ti) {
            if (!is_array($ti) || !isset($ti['bbox'], $ti['fontSize'])) {
                continue;
            }
            $tb = $this->bbox($ti['bbox']);
            $t = trim((string) ($ti['text'] ?? ''));
            if ($tb === null || $t === '' || $tb[0] < $bb[0] - 2 || $tb[2] > $bb[2] + 2 || $tb[1] < $bb[1] - 2 || $tb[3] > $bb[3] + 2) {
                continue;
            }
            $len = mb_strlen($t);
            $totalChars += $len;
            if (self::isBoldFont((string) ($ti['font'] ?? ''))) {
                $boldChars += $len;
            }
            $sizes[] = (float) $ti['fontSize'];
        }
        if ($totalChars === 0 || $sizes === [] || ($boldChars / $totalChars) < 0.85) {
            return null;
        }
        $fs = max($sizes);

        return $fs >= $this->bodyFs - 0.1 ? round($fs, 1) : null;
    }

    /** Font size if a single-line block or table cell is predominantly bold and clearly larger than body text. */
    private function boldHeadingSize(array $page, array $bb, array $block = []): ?float
    {
        if ($this->bodyFs === null) {
            return null;
        }
        $items = (array) ($page['textItems'] ?? []);
        if ($items === []) {
            $fs = isset($block['fontSize']) ? (float) $block['fontSize'] : 0.0;

            return !empty($block['bold']) && $fs >= $this->bodyFs + 0.9 ? round($fs, 1) : null;
        }
        $sizes = [];
        $boldChars = 0;
        $totalChars = 0;
        $matchedItems = [];
        foreach ($items as $ti) {
            if (!is_array($ti) || !isset($ti['bbox'], $ti['fontSize'])) {
                continue;
            }
            $tb = $this->bbox($ti['bbox']);
            $t = trim((string) ($ti['text'] ?? ''));
            if ($tb === null || $t === '' || $tb[0] < $bb[0] - 2 || $tb[2] > $bb[2] + 2 || $tb[1] < $bb[1] - 2 || $tb[3] > $bb[3] + 2) {
                continue;
            }
            $len = mb_strlen($t);
            $totalChars += $len;
            if (self::isBoldFont((string) ($ti['font'] ?? ''))) {
                $boldChars += $len;
            }
            $sizes[] = (float) $ti['fontSize'];
            $matchedItems[] = ['bbox' => $tb, 'text' => $t];
        }
        if ($totalChars === 0 || $sizes === [] || ($boldChars / $totalChars) < 0.85) {
            return null;
        }
        // A row of 3+ spread-out column headers (e.g. a diagram legend row) is not a single heading.
        if ($this->isMultiColumnRow($matchedItems)) {
            return null;
        }
        $fs = max($sizes);

        return $fs >= $this->bodyFs + 0.9 ? round($fs, 1) : null;
    }

    /** True when a single-line block is predominantly bold/semibold text that can label a figure or sub-item group. */
    private function isBoldGroupTitle(array $page, array $bb, array $block = []): bool
    {
        $items = (array) ($page['textItems'] ?? []);
        if ($items === []) {
            return !empty($block['bold']);
        }
        $boldChars = 0;
        $totalChars = 0;
        $matched = [];
        foreach ($items as $ti) {
            if (!is_array($ti) || !isset($ti['bbox'], $ti['fontSize'])) {
                continue;
            }
            $tb = $this->bbox($ti['bbox']);
            $t = trim((string) ($ti['text'] ?? ''));
            if ($tb === null || $t === '' || $tb[0] < $bb[0] - 2 || $tb[2] > $bb[2] + 2 || $tb[1] < $bb[1] - 2 || $tb[3] > $bb[3] + 2) {
                continue;
            }
            $len = mb_strlen($t);
            $totalChars += $len;
            if (self::isBoldFont((string) ($ti['font'] ?? ''))) {
                $boldChars += $len;
            }
            $matched[] = ['bbox' => $tb, 'text' => $t];
        }

        return $totalChars > 0 && ($boldChars / $totalChars) >= 0.85 && !$this->isMultiColumnRow($matched);
    }

    /** @param list<array{bbox:array{0:float,1:float,2:float,3:float},text:string}> $items */
    private function isMultiColumnRow(array $items): bool
    {
        if (count($items) < 3) {
            return false;
        }
        $sorted = $items;
        usort($sorted, static fn ($a, $b) => $a['bbox'][0] <=> $b['bbox'][0]);
        $wideGaps = 0;
        $prev = null;
        foreach ($sorted as $it) {
            if ($prev !== null && abs($it['bbox'][1] - $prev['bbox'][1]) < 6.0 && ($it['bbox'][0] - $prev['bbox'][2]) > 25.0) {
                $wideGaps++;
            }
            $prev = $it;
        }

        return $wideGaps >= 2;
    }

    /**
     * Reconstruct clean heading and prose lines from positioned born-digital textItems when an OCR heading block
     * contains superscript/markup corruption.
     *
     * @param array<string,mixed> $page
     * @param array{0:float,1:float,2:float,3:float} $bb
     * @return list<array{heading:bool,text:string,fs:?float,bbox:array{0:float,1:float,2:float,3:float}}>|null
     */
    private function recoverFromTextItems(array $page, array $bb): ?array
    {
        if ($this->bodyFs === null) {
            return null;
        }
        $hits = [];
        foreach ((array) ($page['textItems'] ?? []) as $ti) {
            if (!is_array($ti) || !isset($ti['bbox'], $ti['fontSize'])) {
                continue;
            }
            $tb = $this->bbox($ti['bbox']);
            $t = P::norm((string) ($ti['text'] ?? ''));
            if ($tb === null || $t === '') {
                continue;
            }
            $cy = ($tb[1] + $tb[3]) / 2;
            $cx = ($tb[0] + $tb[2]) / 2;
            if ($cx < $bb[0] - 2 || $cx > $bb[2] + 2 || $cy < $bb[1] - 4 || $cy > $bb[3] + 4) {
                continue;
            }
            $hits[] = [
                'text' => $t,
                'bbox' => $tb,
                'fs' => (float) $ti['fontSize'],
                'bold' => self::isBoldFont((string) ($ti['font'] ?? '')),
            ];
        }
        if ($hits === []) {
            return null;
        }
        usort($hits, static fn ($a, $b) => [round($a['bbox'][1] / 4), $a['bbox'][0]] <=> [round($b['bbox'][1] / 4), $b['bbox'][0]]);
        $out = [];
        $hasHeading = false;
        foreach ($hits as $h) {
            $isHead = $h['bold'] && $h['fs'] >= $this->bodyFs + 0.9;
            $hasHeading = $hasHeading || $isHead;
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['heading'] === $isHead && (!$isHead || abs((float) $out[$last]['fs'] - $h['fs']) < 0.6)) {
                $out[$last]['text'] = P::norm($out[$last]['text'] . ' ' . $h['text']);
                $out[$last]['bbox'] = [
                    min($out[$last]['bbox'][0], $h['bbox'][0]),
                    min($out[$last]['bbox'][1], $h['bbox'][1]),
                    max($out[$last]['bbox'][2], $h['bbox'][2]),
                    max($out[$last]['bbox'][3], $h['bbox'][3]),
                ];
            } else {
                $out[] = ['heading' => $isHead, 'text' => $h['text'], 'fs' => $isHead ? round($h['fs'], 1) : null, 'bbox' => $h['bbox']];
            }
        }
        if (!$hasHeading) {
            return null;
        }
        foreach ($out as $sg) {
            if ($sg['heading'] && (P::words($sg['text']) < 1 || P::words($sg['text']) > 14)) {
                return null;
            }
        }

        return $out;
    }

    /** @param list<array{0:array<string,mixed>,1:mixed,2:string}> $cells */
    private function hasHeadingCell(array $cells, array $page): bool
    {
        if ($this->bodyFs === null || empty($page['textItems'])) {
            return false;
        }
        foreach ($cells as [, $cb, $ct]) {
            if ($cb === null || str_contains($ct, "\n") || P::words($ct) < 1 || P::words($ct) > 10 || preg_match('/[.!?।]$/u', $ct) === 1) {
                continue;
            }
            if ($this->boldHeadingSize($page, $cb) !== null) {
                return true;
            }
            if (preg_match('/^\(?[a-zA-Z][.)]\s+\p{Lu}/u', $ct) === 1 && $this->letteredSubheading($page, $cb) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{0:array<string,mixed>,1:mixed,2:string}> $cells */
    private function hasLongCell(array $cells): bool
    {
        foreach ($cells as [, , $t]) {
            if (P::words($t) >= 30) {
                return true;
            }
        }

        return false;
    }

    private static function isBoldFont(string $font): bool
    {
        return preg_match('/bold|black|heavy|semibold|demi/i', $font) === 1;
    }

    /**
     * Splits a block of text into heading and prose runs using the font of the text items inside its box: a run set in
     * a bold face clearly larger than the body size is a heading. Returns null (no split) when there is no such run or
     * when the runs cannot be matched one to one against the block text, so a split never changes the words.
     *
     * @param array<string,mixed> $page
     * @param array{0:float,1:float,2:float,3:float} $bb
     * @return list<array{heading:bool,text:string,fs:?float}>|null
     */
    private function segment(array $page, array $bb, string $text, bool $allowSingleRun = false): ?array
    {
        if ($this->bodyFs === null) {
            return null;
        }
        $runs = [];
        foreach ((array) ($page['textItems'] ?? []) as $ti) {
            if (!is_array($ti) || !isset($ti['bbox'], $ti['fontSize'])) {
                continue;
            }
            $tb = $this->bbox($ti['bbox']);
            $t = P::norm((string) ($ti['text'] ?? ''));
            if ($tb === null || $t === '' || $tb[0] < $bb[0] - 2 || $tb[2] > $bb[2] + 2 || $tb[1] < $bb[1] - 2 || $tb[3] > $bb[3] + 2) {
                continue;
            }
            $isBold = self::isBoldFont((string) ($ti['font'] ?? ''));
            $fs = (float) $ti['fontSize'];
            $isLetteredPart = $isBold && $fs >= $this->bodyFs - 0.1 && preg_match('/^\(?[a-zA-Z][.)]$/u', $t) === 1;
            $head = $isBold && $fs >= $this->bodyFs + 0.9;
            if (!$head && $isBold && $fs >= $this->bodyFs - 0.1) {
                // Keep bold lettered subheading tokens ("b)", "Life Insurance") grouped so they can be promoted below.
                $last = count($runs) - 1;
                if ($isLetteredPart || ($last >= 0 && !empty($runs[$last]['lettered']) && P::words($runs[$last]['text'] . ' ' . $t) <= 8 && !preg_match('/[.!?।]$/u', $t))) {
                    if ($last >= 0 && !empty($runs[$last]['lettered']) && abs($runs[$last]['y'] - $tb[1]) < 4.0) {
                        $runs[$last]['text'] .= ' ' . $t;
                        $runs[$last]['fs'] = max($runs[$last]['fs'], $fs);
                        continue;
                    }
                    $runs[] = ['heading' => false, 'lettered' => true, 'text' => $t, 'fs' => $fs, 'y' => $tb[1]];
                    continue;
                }
            }
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last]['heading'] === $head && empty($runs[$last]['lettered']) && (!$head || abs($runs[$last]['fs'] - $fs) < 0.6)) {
                $runs[$last]['text'] .= ' ' . $t;
            } else {
                $runs[] = ['heading' => $head, 'lettered' => false, 'text' => $t, 'fs' => $fs, 'y' => $tb[1]];
            }
        }
        foreach ($runs as &$r) {
            if (!empty($r['lettered']) && preg_match('/^\(?[a-zA-Z][.)]\s+\p{Lu}[^.!?।]{1,60}$/u', P::norm($r['text'])) === 1 && P::words($r['text']) <= 8) {
                $r['heading'] = true;
            }
        }
        unset($r);
        $hasHead = false;
        foreach ($runs as $r) {
            $hasHead = $hasHead || $r['heading'];
        }
        if (!$hasHead || (!$allowSingleRun && count($runs) < 2)) {
            return null;
        }
        $out = [];
        $pos = 0;
        $norm = P::norm($text);
        foreach ($runs as $r) {
            if (!$r['heading']) {
                continue; // prose runs are whatever lies between two headings, so their spacing never has to match
            }
            $t = P::norm($r['text']);
            $at = mb_strpos($norm, $t, $pos);
            if ($at === false) {
                return null;
            }
            $between = P::norm(mb_substr($norm, $pos, $at - $pos));
            if ($between !== '') {
                $out[] = ['heading' => false, 'text' => $between, 'fs' => null];
            }
            $out[] = ['heading' => true, 'text' => $t, 'fs' => $r['fs']];
            $pos = $at + mb_strlen($t);
        }
        $tail = P::norm(mb_substr($norm, $pos));
        if ($tail !== '') {
            $out[] = ['heading' => false, 'text' => $tail, 'fs' => null];
        }
        // Prose runs must be real text, and a heading run must be a plausible heading.
        foreach ($out as $o) {
            if ($o['heading'] && (P::words($o['text']) > 14 || P::words($o['text']) < 1)) {
                return null;
            }
        }

        return $out;
    }

    /** @param list<array{0:array<string,mixed>,1:mixed,2:string}> $cells */
    private function looksLikeProse(array $cells): bool
    {
        if (count($cells) < 3) {
            return false;
        }
        $long = 0;
        $numeric = 0;
        foreach ($cells as [, , $t]) {
            if (P::words($t) >= 7) {
                $long++;
            }
            if (preg_match('/^[\p{N}\s.,%₹$€£°\-–]+$/u', $t) === 1) {
                $numeric++;
            }
        }

        return $long >= 0.6 * count($cells) && $numeric < 0.2 * count($cells);
    }

    // ------------------------------------------------------------------ headings

    /**
     * Re-positions `from_table` unpacked cells by vertical bbox when they were placed before a column-aligned heading below them.
     *
     * @param list<array<string,mixed>> $body
     * @return list<array<string,mixed>>
     */
    private function restoreTableBlockYOrder(array $body): array
    {
        $tableBlocks = [];
        $other = [];
        foreach ($body as $it) {
            if (!empty($it['from_table']) && is_array($it['bbox'] ?? null)) {
                $tableBlocks[] = $it;
            } else {
                $other[] = $it;
            }
        }
        if ($tableBlocks === [] || $other === []) {
            return $body;
        }
        usort($tableBlocks, static fn ($a, $b) => $a['bbox'][1] <=> $b['bbox'][1]);
        foreach ($tableBlocks as $tb) {
            $ty = (float) $tb['bbox'][1];
            $tx0 = (float) $tb['bbox'][0];
            $tx1 = (float) $tb['bbox'][2];
            $insertAt = count($other);
            foreach ($other as $idx => $ob) {
                $obb = $ob['bbox'] ?? null;
                if (!is_array($obb)) {
                    continue;
                }
                $overlapX = min($tx1, (float) $obb[2]) - max($tx0, (float) $obb[0]);
                if ($overlapX > 20.0 && (float) $obb[1] > $ty + 2.0) {
                    $insertAt = $idx;
                    break;
                }
            }
            array_splice($other, $insertAt, 0, [$tb]);
        }

        return $other;
    }

    /**
     * @param list<array<string,mixed>> $body
     * @return list<array<string,mixed>>
     */
    private function repairHeadings(array $body): array
    {
        $n = count($body);
        // Demote a "heading" that is really a broken line of running text, equation, wrapped caption tail, or example step.
        for ($i = 0; $i < $n; $i++) {
            $it = $body[$i];
            if (!in_array($it['type'], ['heading', 'title'], true)) {
                continue;
            }
            $prev = $i > 0 ? $body[$i - 1] : null;
            $next = $body[$i + 1] ?? null;
            $x = $it['text'];
            $fs = $it['fontSize'] ?? null;
            $atBody = $fs === null || $this->bodyFs === null || $fs <= $this->bodyFs + 0.6;
            $prevWrappedBold = $prev !== null && $prev['type'] === 'paragraph' && !empty($prev['bold']) && str_ends_with(trim($prev['text']), ',');
            // A real title can run to 14 words ("Case Study of Water Tanks Built by the Gond Kings"); a longer one, or a
            // 10+ word line ending like a sentence, is running text.
            $demote = P::words($x) > 14
                || (P::words($x) > 9 && preg_match('/[.!?।]$/u', $x) === 1)
                || preg_match('/^[\^_]\{/u', $x) === 1
                || (str_contains($x, '=') && $atBody)
                || ($atBody && preg_match('/^Step\s+\d+\s*:/iu', $x) === 1)
                || ($atBody && $prevWrappedBold)
                || (preg_match('/[.!?:।]$/u', $x) !== 1 && $next !== null && in_array($next['type'], ['paragraph', 'list'], true) && preg_match('/^\p{Ll}/u', $next['text']) === 1 && P::words($x) >= 5);
            if ($demote) {
                $body[$i]['type'] = 'paragraph';
                $body[$i]['demoted'] = true;
            }
        }
        // Join a heading split over two lines.
        $out = [];
        foreach ($body as $it) {
            $last = count($out) - 1;
            if ($last >= 0 && in_array($it['type'], ['heading', 'title'], true) && in_array($out[$last]['type'], ['heading', 'title'], true)
                && $out[$last]['bbox'] !== null && $it['bbox'] !== null && $out[$last]['fontSize'] !== null && $it['fontSize'] !== null
                && abs($out[$last]['fontSize'] - $it['fontSize']) < 0.6
                && $it['bbox'][1] - $out[$last]['bbox'][3] <= 0.9 * max(1.0, $it['fontSize'])
                && $it['bbox'][1] >= $out[$last]['bbox'][1]
                && preg_match('/[.!?:।]$/u', $out[$last]['text']) !== 1
                && abs($it['bbox'][0] - $out[$last]['bbox'][0]) < 40) {
                $out[$last]['text'] = P::norm($out[$last]['text'] . ' ' . $it['text']);
                $out[$last]['bbox'] = [min($out[$last]['bbox'][0], $it['bbox'][0]), $out[$last]['bbox'][1], max($out[$last]['bbox'][2], $it['bbox'][2]), $it['bbox'][3]];
                $out[$last]['joined'] = ($out[$last]['joined'] ?? 1) + 1;

                continue;
            }
            $out[] = $it;
        }

        return $out;
    }

    // ------------------------------------------------------------------ margin glossary

    /**
     * Joins the margin fragments of one page (top to bottom) into entries. A term is the run of short fragments up to
     * the first one that ends with a colon; everything after it, until the next term starts, is the definition.
     *
     * @param list<array<string,mixed>> $frags
     * @return array{0:list<array<string,mixed>>,1:list<string>}
     */
    private function assembleMargin(array $frags, int $page): array
    {
        if ($frags === []) {
            return [[], []];
        }
        usort($frags, static fn ($a, $b) => [round($a['y'], 0), $a['x']] <=> [round($b['y'], 0), $b['x']]);
        $n = count($frags);
        $entries = [];
        $cur = null;
        $i = 0;
        while ($i < $n) {
            $termEnd = $this->termEndAt($frags, $i);
            if ($termEnd !== null && ($cur === null || $cur['def'] !== [])) {
                if ($cur !== null) {
                    $entries[] = $cur;
                }
                $term = [];
                for ($k = $i; $k <= $termEnd; $k++) {
                    $term[] = $frags[$k]['text'];
                }
                $cur = ['term' => P::trimSet(implode(' ', $term), " \t:：-–—"), 'def' => [], 'raw' => array_map(static fn ($k) => $frags[$k]['raw'], range($i, $termEnd)), 'colon' => true, 'y' => $frags[$i]['y']];
                $i = $termEnd + 1;

                continue;
            }
            // A single merged fragment starting with "Term: Definition..." splits on the colon when the lead looks like a term.
            if (($cur === null || $cur['def'] !== [])
                && preg_match('/^([^\n:：]{2,60}?)\s*[:：]\s+(\S.{3,})$/us', $frags[$i]['text'], $inlineColon) === 1
                && P::words($inlineColon[1]) <= 5
                && preg_match('/\p{L}/u', $inlineColon[1]) === 1
                && preg_match('/^(?:fig(?:ure)?|table|chart|map|note|understanding)\b|^\d+(?:\.\d+)*$/iu', trim($inlineColon[1])) !== 1) {
                if ($cur !== null) {
                    $entries[] = $cur;
                }
                $cur = [
                    'term' => P::trimSet($inlineColon[1], " \t:：-–—"),
                    'def' => [trim($inlineColon[2])],
                    'raw' => [$frags[$i]['raw']],
                    'colon' => true,
                    'y' => $frags[$i]['y'],
                ];
                $i++;

                continue;
            }
            if ($cur === null) {
                // A heading-styled lead with no colon starts a note whose term is the heading itself.
                if ($frags[$i]['head']) {
                    $cur = ['term' => P::trimSet($frags[$i]['text'], " \t:：-–—"), 'def' => [], 'raw' => [$frags[$i]['raw']], 'colon' => false, 'y' => $frags[$i]['y']];
                } else {
                    $cur = ['term' => '', 'def' => [$frags[$i]['text']], 'raw' => [$frags[$i]['raw']], 'colon' => false, 'y' => $frags[$i]['y']];
                }
                $i++;

                continue;
            }
            if ($frags[$i]['head'] && $cur['def'] !== [] && !$cur['colon']) {
                $entries[] = $cur;
                $cur = ['term' => P::trimSet($frags[$i]['text'], " \t:：-–—"), 'def' => [], 'raw' => [$frags[$i]['raw']], 'colon' => false, 'y' => $frags[$i]['y']];
                $i++;

                continue;
            }
            $cur['def'][] = $frags[$i]['text'];
            $cur['raw'][] = $frags[$i]['raw'];
            $i++;
        }
        if ($cur !== null) {
            $entries[] = $cur;
        }

        $out = [];
        $texts = [];
        foreach ($entries as $e) {
            $def = P::norm(implode(' ', $e['def']));
            $term = $e['term'];
            if ($term === '' && $def === '') {
                continue;
            }
            $assembled = $term !== '' ? ($e['colon'] ? $term . ': ' . $def : $term . ' ' . $def) : $def;
            $assembled = P::norm($assembled);
            $texts[] = $assembled;
            $out[] = ['page' => $page, 'term' => $term, 'definition' => $def, 'evidence' => $assembled, 'colon' => $e['colon'], 'fragments' => count($e['raw']), 'y' => (float) ($e['y'] ?? 0)];
        }

        return [$out, $texts];
    }

    /**
     * If a term starts at fragment $i, the index of the fragment that closes it (the one ending with a colon).
     *
     * @param list<array<string,mixed>> $frags
     */
    private function termEndAt(array $frags, int $i): ?int
    {
        $n = count($frags);
        $limit = min($n - 1, $i + 3);
        $words = 0;
        for ($j = $i; $j <= $limit; $j++) {
            $t = $frags[$j]['text'];
            $words += P::words($t);
            if ($words > 6) {
                return null;
            }
            if (preg_match('/[:：]$/u', $t) === 1) {
                return $j;
            }
            if (preg_match('/[.!?।]$/u', $t) === 1) {
                return null;
            }
        }

        return null;
    }
}
