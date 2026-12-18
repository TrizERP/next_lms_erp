<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Finds "term cards" on a page: a row of bold terms with a short definition printed under each, in columns (a glossary
 * grid, an information card block). The pdf-engine reads such a block line by line across the columns, so the terms of
 * one row come out glued together ("Continental Shelf Continental Slope") and the definitions are mixed
 * ("The submerged, shallow edge The steep slope marking the ...").
 *
 * The page's positioned text lines (`textItems`: bbox, font size, font name) are enough to read it correctly, with no book
 * specific rule:
 *  - a term is a short bold line with no regular text next to it on the same line (a bold word inside a sentence is not one);
 *  - a row of two or more terms starts a grid; bold lines in the same column below it continue it;
 *  - the definition of a term is the regular text lines under it, inside its own column, up to the next term or a gap.
 * A single bold line followed by a paragraph is an ordinary sub heading and is left to the normal reading.
 */
final class TextbookCardGrids
{
    /**
     * @param array<string,mixed> $page engine page
     * @param callable(array<int,float>):bool $isMargin true for a bbox that belongs to the margin column
     * @return list<array{cards:list<array{term:string,text:string,bbox:array<int,float>}>,bbox:array<int,float>,title:?array{text:string,bbox:array<int,float>,fs:float}}>
     */
    public static function find(array $page, callable $isMargin, float $footerY): array
    {
        $zones = self::zones($page);
        $items = [];
        foreach ((array) ($page['textItems'] ?? []) as $ti) {
            $bb = is_array($ti) ? ($ti['bbox'] ?? null) : null;
            if (!is_array($bb) || count($bb) < 4) {
                continue;
            }
            $t = trim(P::norm((string) ($ti['text'] ?? '')));
            if ($t === '') {
                continue;
            }
            [$x0, $y0, $x1, $y1] = array_map('floatval', array_values($bb));
            $box = [$x0, $y0, $x1, $y1];
            if ($y0 >= $footerY || $isMargin($box) || self::inside($box, $zones)) {
                continue;
            }
            $font = (string) ($ti['font'] ?? '');
            $items[] = ['t' => $t, 'x0' => $x0, 'y0' => $y0, 'x1' => $x1, 'y1' => $y1, 'fs' => (float) ($ti['fontSize'] ?? 0),
                'bold' => preg_match('/bold|black|heavy|demi/i', $font) === 1 && preg_match('/italic|oblique/i', $font) !== 1];
        }
        if (count($items) < 4) {
            return [];
        }
        $body = self::bodySize($items);
        $terms = self::terms($items, $body);
        if (count($terms) < 2) {
            return [];
        }

        // Rows of two or more terms start a grid; bold lines in the same column continue it.
        usort($terms, static fn ($a, $b) => [$a['y0'], $a['x0']] <=> [$b['y0'], $b['x0']]);
        $rows = [];
        foreach ($terms as $i => $t) {
            $placed = false;
            foreach ($rows as &$r) {
                if (abs($terms[$r[0]]['y0'] - $t['y0']) <= 3.0) {
                    $r[] = $i;
                    $placed = true;
                    break;
                }
            }
            unset($r);
            if (!$placed) {
                $rows[] = [$i];
            }
        }
        $qualified = [];
        $rowOf = [];
        foreach ($rows as $ri => $r) {
            foreach ($r as $i) {
                $rowOf[$i] = $ri;
            }
            if (count($r) >= 2) {
                foreach ($r as $i) {
                    $qualified[$i] = true;
                }
            }
        }
        if ($qualified === []) {
            return [];
        }
        foreach ($terms as $i => $t) {
            if (isset($qualified[$i])) {
                continue;
            }
            foreach (array_keys($qualified) as $q) {
                if (abs($terms[$q]['x0'] - $t['x0']) <= 4.0) {
                    $qualified[$i] = true;
                    break;
                }
            }
        }

        $termKeys = [];
        foreach ($terms as $t) {
            $termKeys[self::key($t)] = true;
        }
        $cards = [];
        foreach (array_keys($qualified) as $i) {
            $t = $terms[$i];
            $mates = array_values(array_filter($rows[$rowOf[$i]], static fn ($j) => $j !== $i));
            $half = 90.0;
            if ($mates !== []) {
                $cx = ($t['x0'] + $t['x1']) / 2;
                $d = min(array_map(static fn ($j) => abs((($terms[$j]['x0'] + $terms[$j]['x1']) / 2) - $cx), $mates));
                $half = max(40.0, $d / 2);
            }
            $cx = ($t['x0'] + $t['x1']) / 2;
            $lines = self::definition($items, $terms, $t, $cx - $half, $cx + $half, $termKeys);
            if ($lines === []) {
                continue;
            }
            $text = trim((string) preg_replace('/\s+([.,;:!?])/u', '$1', implode(' ', array_column($lines, 't'))));
            if (P::words($text) < 2) {
                continue;
            }
            $x0 = min($t['x0'], ...array_column($lines, 'x0'));
            $y0 = $t['y0'];
            $x1 = max($t['x1'], ...array_column($lines, 'x1'));
            $y1 = max(array_column($lines, 'y1'));
            $cards[] = ['term' => rtrim(trim($t['t']), ':'), 'text' => $text, 'bbox' => [$x0, $y0, $x1, $y1], 'row' => $rowOf[$i], 'x' => $t['x0']];
        }
        if (count($cards) < 2) {
            return [];
        }
        usort($cards, static fn ($a, $b) => [$a['row'], $a['x']] <=> [$b['row'], $b['x']]);
        $x0 = min(array_map(static fn ($c) => $c['bbox'][0], $cards));
        $y0 = min(array_map(static fn ($c) => $c['bbox'][1], $cards));
        $x1 = max(array_map(static fn ($c) => $c['bbox'][2], $cards));
        $y1 = max(array_map(static fn ($c) => $c['bbox'][3], $cards));
        $grid = [$x0, $y0, $x1, $y1];

        return [[
            'cards' => array_map(static fn ($c) => ['term' => $c['term'], 'text' => $c['text'], 'bbox' => $c['bbox']], $cards),
            'bbox' => $grid,
            'title' => self::title($page, $grid, $body),
        ]];
    }

    /** @return list<array<int,float>> figure and table boxes: text inside them is a diagram or a data table, never a card */
    private static function zones(array $page): array
    {
        $W = (float) ($page['width'] ?? 0);
        $H = (float) ($page['height'] ?? 0);
        $out = [];
        foreach ((array) ($page['blocks'] ?? []) as $b) {
            $type = strtolower((string) ($b['type'] ?? ''));
            $bb = $b['bbox'] ?? null;
            if (!in_array($type, ['figure', 'table'], true) || !is_array($bb) || count($bb) < 4) {
                continue;
            }
            $bb = array_map('floatval', array_values($bb));
            // A figure that covers most of the page is a background, not a diagram.
            if ($W > 0 && $H > 0 && (($bb[2] - $bb[0]) * ($bb[3] - $bb[1])) > 0.5 * $W * $H) {
                continue;
            }
            $out[] = $bb;
        }

        return $out;
    }

    /** @param array<int,float> $box @param list<array<int,float>> $zones */
    private static function inside(array $box, array $zones): bool
    {
        $cx = ($box[0] + $box[2]) / 2;
        $cy = ($box[1] + $box[3]) / 2;
        foreach ($zones as $z) {
            if ($cx >= $z[0] && $cx <= $z[2] && $cy >= $z[1] && $cy <= $z[3]) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string,mixed>> $items */
    private static function bodySize(array $items): float
    {
        $by = [];
        foreach ($items as $it) {
            if (!$it['bold'] && $it['fs'] > 0) {
                $k = (string) round($it['fs'], 1);
                $by[$k] = ($by[$k] ?? 0) + mb_strlen($it['t']);
            }
        }
        if ($by === []) {
            return 0.0;
        }
        arsort($by);

        return (float) array_key_first($by);
    }

    /** @param array<string,mixed> $t */
    private static function key(array $t): string
    {
        return round($t['x0'], 1) . ':' . round($t['y0'], 1);
    }

    /**
     * Short bold lines with no regular text beside them.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private static function terms(array $items, float $body): array
    {
        // Join bold pieces of one line that touch ("Continental" "Shelf").
        $bold = array_values(array_filter($items, static fn ($i) => $i['bold']));
        usort($bold, static fn ($a, $b) => [round($a['y0'] / 3), $a['x0']] <=> [round($b['y0'] / 3), $b['x0']]);
        $merged = [];
        foreach ($bold as $b) {
            $last = count($merged) - 1;
            if ($last >= 0 && abs($merged[$last]['y0'] - $b['y0']) <= 3.0 && $b['x0'] - $merged[$last]['x1'] < 8.0 && $b['x0'] >= $merged[$last]['x1'] - 1.0) {
                $merged[$last]['t'] .= ' ' . $b['t'];
                $merged[$last]['x1'] = max($merged[$last]['x1'], $b['x1']);
                $merged[$last]['y1'] = max($merged[$last]['y1'], $b['y1']);

                continue;
            }
            $merged[] = $b;
        }
        // A term wrapped over two lines ("Protection and" / "Insurance"): bold lines stacked tightly in one column are one term.
        usort($merged, static fn ($a, $b) => [$a['y0'], $a['x0']] <=> [$b['y0'], $b['x0']]);
        for ($i = 0; $i < count($merged); $i++) {
            for ($j = $i + 1; $j < count($merged); $j++) {
                $a = $merged[$i];
                $b = $merged[$j];
                if ($b['y0'] - $a['y1'] > 4.0) {
                    break;
                }
                if ($b['y0'] - $a['y1'] >= -1.0 && abs((($a['x0'] + $a['x1']) / 2) - (($b['x0'] + $b['x1']) / 2)) <= 25.0 && preg_match('/[.:;]$/u', $a['t']) !== 1) {
                    $merged[$i]['t'] .= ' ' . $b['t'];
                    $merged[$i]['y1'] = $b['y1'];
                    $merged[$i]['x0'] = min($a['x0'], $b['x0']);
                    $merged[$i]['x1'] = max($a['x1'], $b['x1']);
                    array_splice($merged, $j, 1);
                    $j--;
                }
            }
        }
        $regular = array_values(array_filter($items, static fn ($i) => !$i['bold']));
        $out = [];
        foreach ($merged as $c) {
            $name = rtrim(trim($c['t']), ':');
            $words = P::words($name);
            if ($words < 1 || $words > 7 || preg_match_all('/\p{L}/u', $name) < 3 || preg_match('/[.,;]$/u', $name) === 1) {
                continue;
            }
            if ($body > 0 && ($c['fs'] < $body - 2.0 || $c['fs'] > $body + 3.0)) {
                continue;
            }
            // A term starts like a name (capital or digit), is not a question, and is mostly letters: a line that starts in lower
            // case is the continuation of a wrapped heading, and an address or a table of numbers is not a glossary.
            if (preg_match('/^[\p{Lu}\p{Lo}\d(\[]/u', $name) !== 1 || str_ends_with($name, '?') || preg_match_all('/\d/u', $name) > 0.3 * mb_strlen($name)) {
                continue;
            }
            if (P::m(P::LABEL_FIGURE, $name) !== null || P::m(P::LABEL_TABLE, $name) !== null) {
                continue;
            }
            $h = max(1.0, $c['y1'] - $c['y0']);
            $beside = false;
            foreach ($regular as $o) {
                $overlap = min($c['y1'], $o['y1']) - max($c['y0'], $o['y0']);
                $gap = max($o['x0'] - $c['x1'], $c['x0'] - $o['x1']);
                if ($overlap >= 0.5 * $h && $gap < 12.0) {
                    $beside = true;
                    break;
                }
            }
            if (!$beside) {
                $out[] = $c;
            }
        }

        return $out;
    }

    /**
     * Regular lines under a term, inside its column, until the next term in that column or a paragraph gap.
     *
     * @param list<array<string,mixed>> $items
     * @param list<array<string,mixed>> $terms
     * @param array<string,mixed> $term
     * @param array<string,true> $termKeys
     * @return list<array<string,mixed>> one entry per visual line (t, x0, y0, x1, y1)
     */
    private static function definition(array $items, array $terms, array $term, float $left, float $right, array $termKeys): array
    {
        $below = [];
        foreach ($items as $it) {
            if (isset($termKeys[self::key($it)]) && $it['bold']) {
                continue;
            }
            $cx = ($it['x0'] + $it['x1']) / 2;
            if ($it['y0'] >= $term['y1'] - 1.0 && $cx >= $left && $cx <= $right) {
                $below[] = $it;
            }
        }
        usort($below, static fn ($a, $b) => [$a['y0'], $a['x0']] <=> [$b['y0'], $b['x0']]);
        $stop = INF;
        foreach ($terms as $o) {
            $ocx = ($o['x0'] + $o['x1']) / 2;
            if ($o['y0'] > $term['y0'] + 3.0 && $ocx >= $left && $ocx <= $right) {
                $stop = min($stop, $o['y0']);
            }
        }
        $lines = [];
        foreach ($below as $it) {
            if ($it['y0'] >= $stop - 1.0) {
                break;
            }
            $n = count($lines) - 1;
            if ($n >= 0 && abs($lines[$n]['y0'] - $it['y0']) <= 3.0) {
                $lines[$n]['t'] .= ' ' . $it['t'];
                $lines[$n]['x0'] = min($lines[$n]['x0'], $it['x0']);
                $lines[$n]['x1'] = max($lines[$n]['x1'], $it['x1']);
                $lines[$n]['y1'] = max($lines[$n]['y1'], $it['y1']);

                continue;
            }
            $prevEnd = $n >= 0 ? $lines[$n]['y1'] : $term['y1'];
            $h = max(1.0, $it['y1'] - $it['y0']);
            $maxGap = $n >= 0 ? 1.6 * $h : 2.6 * $h;
            if ($it['y0'] - $prevEnd > $maxGap) {
                break;
            }
            $lines[] = ['t' => $it['t'], 'x0' => $it['x0'], 'y0' => $it['y0'], 'x1' => $it['x1'], 'y1' => $it['y1']];
        }

        return $lines;
    }

    /**
     * The heading just above the grid (it names the group, e.g. "Important submarine relief features").
     *
     * @param array<string,mixed> $page
     * @param array<int,float> $grid
     * @return array{text:string,bbox:array<int,float>,fs:float}|null
     */
    private static function title(array $page, array $grid, float $body): ?array
    {
        $best = null;
        foreach ((array) ($page['blocks'] ?? []) as $b) {
            $type = strtolower((string) ($b['type'] ?? ''));
            $bb = $b['bbox'] ?? null;
            if (!in_array($type, ['heading', 'title'], true) || !is_array($bb) || count($bb) < 4) {
                continue;
            }
            [$x0, $y0, $x1, $y1] = array_map('floatval', array_values($bb));
            $above = $grid[1] - $y1;
            if ($above < -2.0 || $above > 45.0 || $x1 < $grid[0] || $x0 > $grid[2]) {
                continue;
            }
            if ($best === null || $y1 > $best['bbox'][3]) {
                $best = ['text' => trim(P::norm((string) ($b['text'] ?? ''))), 'bbox' => [$x0, $y0, $x1, $y1], 'fs' => (float) ($b['fontSize'] ?? 0)];
            }
        }
        // Only a heading set larger than, or in a different style from, the body counts as a title.
        return $best !== null && $best['text'] !== '' && ($body <= 0 || $best['fs'] >= $body) ? $best : null;
    }
}
