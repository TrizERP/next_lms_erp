<?php

namespace App\Services\Documents\Textbook;

/**
 * Matches the chapters read from a textbook to the chapters the curriculum stored (chapter_master rows).
 *
 * Only a confident match fills the mapping. A weaker one is offered as "suggested" and waits for the reviewer.
 * An existing chapter is claimed by at most one textbook chapter, and no chapter is ever created here.
 *
 *   matched    name at least 85 per cent alike, or at least 60 per cent alike and the chapter number agrees
 *   suggested  name at least 50 per cent alike, or only the chapter number agrees
 *   unmatched  nothing close enough
 */
final class TextbookChapterMatcher
{
    /**
     * @param list<array{key:string,printed_number:?string,name:string,vocab?:string}> $chapters textbook chapters (vocab: its topic and concept names)
     * @param list<array{id:int,name:string,sort_order:?int,vocab?:string,outcome_count?:int}> $options chapter_master rows of the curriculum, in order (vocab: its stored outcome statements)
     * @return array<string,array{chapter_id:?int,chapter_name:?string,status:string,score:?float,candidates:list<array{id:int,name:string,score:float}>}>
     */
    public function match(array $chapters, array $options): array
    {
        usort($options, fn ($a, $b) => [$a['sort_order'] ?? PHP_INT_MAX, $a['id']] <=> [$b['sort_order'] ?? PHP_INT_MAX, $b['id']]);
        $rank = [];
        foreach ($options as $i => $o) {
            $rank[$o['id']] = $i + 1;
        }

        $scored = [];
        foreach ($chapters as $c) {
            $number = $this->number($c['printed_number'] ?? null);
            $row = [];
            foreach ($options as $o) {
                $sim = $this->nameScore($c['name'], $o['name']);
                // Position in the curriculum order, not sort_order itself: sort_order values are not always 1..n.
                $numberAgrees = $number !== null && $number === $rank[$o['id']];
                $row[$o['id']] = ['sim' => $sim, 'number' => $numberAgrees];
            }
            $scored[$c['key']] = $row;
        }

        // Greedy claim, best pairs first, so two textbook chapters cannot map to the same stored chapter.
        $pairs = [];
        foreach ($scored as $key => $row) {
            foreach ($row as $optionId => $s) {
                $status = $this->status($s['sim'], $s['number']);
                if ($status !== 'unmatched') {
                    $pairs[] = [$key, $optionId, $s['sim'] + ($s['number'] ? 0.05 : 0.0), $status];
                }
            }
        }
        usort($pairs, fn ($a, $b) => $b[2] <=> $a[2]);

        $names = array_column($options, 'name', 'id');
        $optionById = [];
        foreach ($options as $o) {
            $optionById[$o['id']] = $o;
        }
        $claimedOption = [];
        $result = [];
        foreach ($pairs as [$key, $optionId, $score, $status]) {
            if (isset($result[$key]) || isset($claimedOption[$optionId])) {
                continue;
            }
            $claimedOption[$optionId] = true;
            $result[$key] = [
                'chapter_id' => $status === 'matched' ? (int) $optionId : null,
                'chapter_name' => $status === 'matched' ? $names[$optionId] : null,
                'status' => $status,
                'score' => round(min(1.0, $score), 3),
                'candidates' => [],
                'paired' => ['id' => (int) $optionId, 'name' => $names[$optionId], 'sim' => $scored[$key][$optionId]['sim'], 'number' => $scored[$key][$optionId]['number']],
            ];
        }

        foreach ($chapters as $c) {
            $key = $c['key'];
            $result[$key] ??= ['chapter_id' => null, 'chapter_name' => null, 'status' => 'unmatched', 'score' => null, 'candidates' => []];
            $cands = [];
            $mine = TextbookOutcomeMapper::tokenSet($c['name'] . ' ' . ($c['vocab'] ?? ''));
            foreach ($scored[$key] as $optionId => $s) {
                // Content evidence: how much of the textbook chapter's own vocabulary the curriculum chapter's title and outcome
                // statements use. It only ranks suggestions; it never makes a match, because a title decides that.
                $content = $this->contentScore($mine, TextbookOutcomeMapper::tokenSet($names[$optionId] . ' ' . ($optionById[$optionId]['vocab'] ?? '')));
                if ($s['sim'] >= 0.35 || $s['number'] || $content >= 0.3) {
                    $cands[] = ['id' => (int) $optionId, 'name' => $names[$optionId], 'score' => round($s['sim'], 3), 'content' => $content, 'outcomes' => (int) ($optionById[$optionId]['outcome_count'] ?? 0)];
                }
            }
            usort($cands, fn ($a, $b) => max($b['score'], $b['content']) <=> max($a['score'], $a['content']));
            $result[$key]['candidates'] = array_slice($cands, 0, 3);
            $result[$key]['reason'] = $this->reason($c, $result[$key], count($options));
        }

        return $result;
    }

    /** Share of the smaller word set found in the other; two shared informative words are needed before it counts. */
    private function contentScore(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $shared = count(array_intersect_key($a, $b));

        return $shared >= 2 ? round($shared / min(count($a), count($b)), 3) : 0.0;
    }

    /**
     * Why a chapter is not matched, in words a reviewer can act on.
     *
     * @param array<string,mixed> $c
     * @param array<string,mixed> $r
     */
    private function reason(array $c, array $r, int $optionCount): ?string
    {
        if ($r['status'] === 'matched') {
            return null;
        }
        $top = $r['candidates'][0] ?? null;
        $title = '"' . $c['name'] . '"';
        if ($top === null) {
            return "No curriculum chapter has a title or outcome wording close to $title, so none was linked. The curriculum has $optionCount chapters; add the chapter to the curriculum, or choose one by hand.";
        }
        $pair = $r['paired'] ?? null;
        if ($r['status'] === 'suggested' && $pair !== null && $pair['sim'] < 0.5 && $pair['number']) {
            // Suggested only because the chapter number agrees: a coincidence of order, not of subject.
            $text = 'Only the chapter number agrees: chapter ' . ($c['printed_number'] ?? '?') . ' of the curriculum is "' . $pair['name'] . '", whose title is only '
                . (int) round($pair['sim'] * 100) . '% like ' . $title . ', and no other title or outcome wording is close. Treat it as not covered by the curriculum unless it really is the same chapter.';
            if (($top['content'] ?? 0) >= 0.3) {
                $text .= ' (The outcome wording of "' . $top['name'] . '" does share vocabulary with it: ' . (int) round($top['content'] * 100) . '%.)';
            }

            return $text;
        }
        $pct = (int) round($top['score'] * 100);
        $text = $r['status'] === 'suggested'
            ? "The title $title is only $pct% like \"{$top['name']}\" (a match needs 85%, or 60% with the same chapter number), so it is suggested, not linked."
            : "The closest curriculum chapter, \"{$top['name']}\", has a title only $pct% like $title (a match needs 85%, or 60% with the same chapter number).";
        if (($top['content'] ?? 0) >= 0.3) {
            $text .= ' Its outcome wording does share vocabulary with this chapter (' . (int) round($top['content'] * 100) . '%).';
        }
        if (($top['outcomes'] ?? 0) === 0) {
            $text .= ' That curriculum chapter has no learning outcomes or competencies stored, so even a link would give no outcome to map.';
        }

        return $text;
    }

    private function status(float $sim, bool $numberAgrees): string
    {
        if ($sim >= 0.85 || ($sim >= 0.6 && $numberAgrees)) {
            return 'matched';
        }
        if ($sim >= 0.5 || $numberAgrees) {
            return 'suggested';
        }

        return 'unmatched';
    }

    private function nameScore(string $a, string $b): float
    {
        $na = TextbookNames::norm($a);
        $nb = TextbookNames::norm($b);
        if ($na === '' || $nb === '') {
            return 0.0;
        }
        if ($na === $nb) {
            return 1.0;
        }
        $short = mb_strlen($na) <= mb_strlen($nb) ? $na : $nb;
        $long = $short === $na ? $nb : $na;
        // A chapter title is specific enough that a long contained title is the same chapter ("Motion" is not: needs 8+).
        if (mb_strlen($short) >= 8 && str_contains($long, $short)) {
            return 0.9;
        }

        return TextbookNames::similarity($a, $b);
    }

    private function number(?string $printed): ?int
    {
        if ($printed === null) {
            return null;
        }

        return preg_match('/\d{1,3}/', $printed, $m) ? (int) $m[0] : null;
    }
}
