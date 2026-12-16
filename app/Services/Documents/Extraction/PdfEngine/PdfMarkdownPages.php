<?php

namespace App\Services\Documents\Extraction\PdfEngine;

/**
 * Splits the engine's whole-document Markdown into one string per page.
 *
 * The engine writes `<!-- page N -->` as the first line of every page (pdf-engine/src/extract/markdown.mjs), so the
 * split is exact: nothing is rebuilt or reworded. A marker only counts at the start of a line and when its number is
 * greater than the previous one, so page text that happens to contain the same comment cannot move a boundary.
 */
final class PdfMarkdownPages
{
    /** @return array<int,string> page number => that page's Markdown, without the marker line */
    public static function split(?string $markdown): array
    {
        if ($markdown === null || $markdown === '') {
            return [];
        }
        if (!preg_match_all('/^<!-- page (\d+) -->[ \t]*\r?\n?/m', $markdown, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [];
        }

        $marks = [];
        $last = 0;
        foreach ($m as $hit) {
            $number = (int) $hit[1][0];
            if ($number > $last) {
                $marks[] = ['page' => $number, 'start' => $hit[0][1], 'body' => $hit[0][1] + strlen($hit[0][0])];
                $last = $number;
            }
        }

        $pages = [];
        foreach ($marks as $i => $mark) {
            $end = $marks[$i + 1]['start'] ?? strlen($markdown);
            $pages[$mark['page']] = rtrim(substr($markdown, $mark['body'], $end - $mark['body'])) . "\n";
        }

        return $pages;
    }
}
