<?php

namespace App\Services\Documents\Textbook;

/**
 * Finds the stored row whose name is the same as a given name (normalised, at least 90 per cent alike) without
 * comparing against every row.
 *
 * Exact normalised names are a hash lookup. Otherwise only rows that share a fair part of the name's character
 * trigrams are compared with similar_text, and only when their lengths are close enough to reach 90 per cent at all.
 * That keeps a 500-page textbook (thousands of concepts against thousands of stored ones) to a fraction of a second.
 * The result is the same as comparing against every row, except for pairs that differ in many scattered places.
 */
final class TextbookNameIndex
{
    /** @var list<array{row:array<string,mixed>,norm:string,len:int}> */
    private array $entries = [];
    /** @var array<string,int> */
    private array $exact = [];
    /** @var array<string,list<int>> */
    private array $postings = [];
    /** @var array<int,list<string>> lower-case words of each entry, for phrase containment */
    private array $words = [];

    /** @param list<array<string,mixed>> $rows each needs a 'name' */
    public function __construct(array $rows = [])
    {
        foreach ($rows as $row) {
            $this->add($row);
        }
    }

    /** @param array<string,mixed> $row */
    public function add(array $row): void
    {
        $norm = TextbookNames::norm((string) ($row['name'] ?? ''));
        if ($norm === '') {
            return;
        }
        $i = count($this->entries);
        $this->entries[] = ['row' => $row, 'norm' => $norm, 'len' => mb_strlen($norm)];
        $this->words[$i] = self::words((string) ($row['name'] ?? ''));
        $this->exact[$norm] ??= $i;
        foreach ($this->grams($norm) as $g) {
            $this->postings[$g][] = $i;
        }
    }

    /** @return array{row:array<string,mixed>,score:float}|null */
    public function find(string $name): ?array
    {
        $q = TextbookNames::norm($name);
        if ($q === '') {
            return null;
        }
        if (isset($this->exact[$q])) {
            return ['row' => $this->entries[$this->exact[$q]]['row'], 'score' => 1.0];
        }
        $grams = $this->grams($q);
        if ($grams === []) {
            return null;
        }
        $hits = [];
        foreach ($grams as $g) {
            foreach ($this->postings[$g] ?? [] as $i) {
                $hits[$i] = ($hits[$i] ?? 0) + 1;
            }
        }
        $need = max(1, (int) ceil(0.34 * count($grams)));
        $lq = mb_strlen($q);
        $best = null;
        $bestScore = 0.0;
        foreach ($hits as $i => $n) {
            if ($n < $need) {
                continue;
            }
            $e = $this->entries[$i];
            // similar_text cannot reach 90 per cent when one string is much longer than the other.
            if (min($lq, $e['len']) / max($lq, $e['len']) < 0.81) {
                continue;
            }
            similar_text($q, $e['norm'], $pct);
            $score = $pct / 100;
            if ($score >= 0.9 && $score > $bestScore && $this->sameWords($name, (string) ($e['row']['name'] ?? ''))) {
                $bestScore = $score;
                $best = $e['row'];
            }
        }

        return $best === null ? null : ['row' => $best, 'score' => round($bestScore, 4)];
    }

    /**
     * The match rule for TOPICS, shared by the review preview and by storing so the two can never disagree: a name that is
     * (nearly) the same, else a whole-word phrase inside exactly one stored topic. Concepts keep using find() alone.
     *
     * @return array{row:array<string,mixed>,score:float}|null
     */
    public function findTopic(string $name): ?array
    {
        return $this->find($name) ?? $this->findPhrase($name);
    }

    /**
     * Second-tier match for topics only. A curriculum often lists ONE topic that is really a list of parts, "Introduction
     * to ocean relief, movement of ocean water- waves, tides and currents", which a textbook splits into its own headings
     * ("Ocean Relief", "Movement of Ocean Water—Waves, Tides, and Currents"). Whole-name similarity cannot see that, so each
     * heading used to be stored as a second copy of the same topic.
     *
     * The rule is narrow on purpose, because an audit of every chapter showed that a plain "contains" test merges different
     * topics ("A Line" / "A Line Segment", "Principles of Management" / "Nature of Principles of Management"):
     *   - the STORED name must itself be a list of parts (split at , ; : dashes); a plain name never absorbs another;
     *   - the incoming heading must be exactly one part or several consecutive parts of it, word for word, allowing only a
     *     leading "Introduction to" / "The" on the first part; it is never a fragment of a part;
     *   - only that direction: a longer incoming heading never matches a shorter stored topic;
     *   - at least two words, and when more than one stored name qualifies nothing is matched (that would be a guess).
     *
     * @return array{row:array<string,mixed>,score:float}|null
     */
    public function findPhrase(string $name): ?array
    {
        $q = self::words($name);
        if (count($q) < 2) {
            return null;
        }
        $hit = null;
        foreach ($this->entries as $i => $e) {
            $segments = self::segments((string) ($e['row']['name'] ?? ''));
            if (count($segments) < 2 || !self::alignsWithParts($segments, $q)) {
                continue;
            }
            if ($hit !== null) {
                return null;
            }
            $hit = $i;
        }
        if ($hit === null) {
            return null;
        }

        return ['row' => $this->entries[$hit]['row'], 'score' => round(count($q) / max(1, count($this->words[$hit])), 4)];
    }

    /** @return list<list<string>> the parts of a name, each as lower-case words */
    private static function segments(string $name): array
    {
        $parts = preg_split('/\s*[,;:\x{2014}\x{2013}]\s*|\s+-\s*|\s*-\s+/u', $name) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $w = self::words($p);
            if ($w !== []) {
                $out[] = $w;
            }
        }

        return $out;
    }

    /**
     * True when the words are exactly the parts i..j joined, for some consecutive parts. The first part may lose a leading
     * filler ("introduction to", "the"), so "Ocean Relief" lines up with "Introduction to ocean relief".
     *
     * @param list<list<string>> $segments @param list<string> $q
     */
    private static function alignsWithParts(array $segments, array $q): bool
    {
        $n = count($segments);
        for ($i = 0; $i < $n; $i++) {
            $starts = [$segments[$i]];
            $stripped = self::stripFiller($segments[$i]);
            if ($stripped !== $segments[$i] && $stripped !== []) {
                $starts[] = $stripped;
            }
            foreach ($starts as $first) {
                $joined = $first;
                for ($j = $i; $j < $n; $j++) {
                    if ($j > $i) {
                        $joined = array_merge($joined, $segments[$j]);
                    }
                    if ($joined === $q) {
                        return true;
                    }
                    if (count($joined) > count($q)) {
                        break;
                    }
                }
            }
        }

        return false;
    }

    /** @param list<string> $words @return list<string> */
    private static function stripFiller(array $words): array
    {
        foreach ([['introduction', 'to'], ['introduction'], ['the']] as $filler) {
            if (array_slice($words, 0, count($filler)) === $filler) {
                return array_slice($words, count($filler));
            }
        }

        return $words;
    }

    /** @return list<string> lower-case words of a name */
    private static function words(string $name): array
    {
        $name = mb_strtolower(str_replace(['’', '‘', '´'], "'", $name));

        return preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
    /**
     * Two names of the same number of words are the same name only when each word pair is itself alike: a typo or a plural
     * passes, a different word does not ("Western Region" and "Eastern Region" are 93 per cent alike as strings).
     */
    private function sameWords(string $a, string $b): bool
    {
        $x = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($a), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $y = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($b), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Small linking words come and go ("The Meaning of Public Policy" / "Meaning of Public Policy"); what is compared is the rest.
        $link = ['the', 'a', 'an', 'of', 'and', 'in', 'on', 'to', 'for', 'is', 'are'];
        $xs = array_values(array_diff($x, $link));
        $ys = array_values(array_diff($y, $link));
        if ($xs !== [] && $ys !== []) {
            [$x, $y] = [$xs, $ys];
        }
        if (count($x) !== count($y)) {
            return true; // words split or joined by the reader ("P rotection"): judged by the whole string
        }
        foreach ($x as $i => $w) {
            if ($w === $y[$i]) {
                continue;
            }
            [$short, $long] = mb_strlen($w) <= mb_strlen($y[$i]) ? [$w, $y[$i]] : [$y[$i], $w];
            if (mb_strlen($short) >= 4 && str_starts_with($long, $short) && mb_strlen($long) - mb_strlen($short) <= 3) {
                continue; // an inflection: trench / trenches
            }
            similar_text($w, $y[$i], $pct);
            if ($pct < 90.0) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> unique character trigrams (the whole string when it is shorter than three) */
    private function grams(string $norm): array
    {
        $chars = mb_str_split($norm);
        $n = count($chars);
        if ($n < 3) {
            return [$norm];
        }
        $out = [];
        for ($i = 0; $i <= $n - 3; $i++) {
            $out[$chars[$i] . $chars[$i + 1] . $chars[$i + 2]] = true;
        }

        return array_keys($out);
    }
}
