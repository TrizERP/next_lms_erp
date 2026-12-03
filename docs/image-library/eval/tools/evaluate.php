<?php
/*
 * Scores the methods against the graders, exactly as PROTOCOL.md fixed in advance.
 *
 *   php docs/image-library/eval/tools/evaluate.php <eval-dir> <work-dir>
 *
 * <eval-dir>  golden_set.json, textbook_match.json (read) and grades_A.json, grades_B.json, judge.json, results.json (written)
 * <work-dir>  the per-batch files the grader and judge agents wrote: grades_A_b*.json, grades_B_b*.json, judge_b*.json
 *
 * Tuning uses the `dev` split only. The `heldout` split is read once, after the choices are made. No database, no network.
 */

$dir = rtrim($argv[1] ?? '', '/\\');
$work = rtrim($argv[2] ?? '', '/\\');
if (!is_file("$dir/golden_set.json") || !is_dir($work)) {
    fwrite(STDERR, "usage: evaluate.php <eval-dir> <work-dir>\n");
    exit(2);
}

// ---------- statistics ----------
function wilson(int $k, int $n): array
{
    if ($n === 0) {
        return [null, null];
    }
    $z = 1.96;
    $p = $k / $n;
    $den = 1 + $z * $z / $n;
    $centre = ($p + $z * $z / (2 * $n)) / $den;
    $half = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $den;

    return [round(max(0, $centre - $half), 3), round(min(1, $centre + $half), 3)];
}

function pct(?float $x): string
{
    return $x === null ? 'n/a' : sprintf('%.0f%%', 100 * $x);
}

function ci(int $k, int $n): string
{
    if ($n === 0) {
        return 'n/a (0 listed)';
    }
    [$lo, $hi] = wilson($k, $n);

    return sprintf('%s (%d/%d, 95%% CI %s-%s)', pct($k / $n), $k, $n, pct($lo), pct($hi));
}

/** Quadratically weighted kappa on 0..3 grades. */
function weightedKappa(array $a, array $b, int $levels = 4): ?float
{
    $n = count($a);
    if ($n === 0) {
        return null;
    }
    $obs = array_fill(0, $levels, array_fill(0, $levels, 0.0));
    $ra = array_fill(0, $levels, 0.0);
    $rb = array_fill(0, $levels, 0.0);
    foreach ($a as $i => $x) {
        $obs[$x][$b[$i]]++;
        $ra[$x]++;
        $rb[$b[$i]]++;
    }
    $num = 0.0;
    $den = 0.0;
    for ($i = 0; $i < $levels; $i++) {
        for ($j = 0; $j < $levels; $j++) {
            $w = (($i - $j) ** 2) / (($levels - 1) ** 2);
            $num += $w * $obs[$i][$j] / $n;
            $den += $w * ($ra[$i] / $n) * ($rb[$j] / $n);
        }
    }

    return $den > 0 ? round(1 - $num / $den, 3) : null;
}

function cohen(array $a, array $b): ?float
{
    $n = count($a);
    if ($n === 0) {
        return null;
    }
    $agree = 0;
    $pa = 0;
    $pb = 0;
    foreach ($a as $i => $x) {
        $agree += $x === $b[$i] ? 1 : 0;
        $pa += $x ? 1 : 0;
        $pb += $b[$i] ? 1 : 0;
    }
    $po = $agree / $n;
    $pe = ($pa / $n) * ($pb / $n) + (1 - $pa / $n) * (1 - $pb / $n);

    return $pe < 1 ? round(($po - $pe) / (1 - $pe), 3) : null;
}

// ---------- load and merge ----------
$golden = json_decode(file_get_contents("$dir/golden_set.json"), true);
$textbook = json_decode(@file_get_contents("$dir/textbook_match.json") ?: '{}', true);
$pairs = [];
foreach ($golden['pairs'] as $p) {
    $pairs[$p['pair_id']] = $p;
}

function merge(string $work, string $glob, array $pairs): array
{
    $rows = [];
    foreach (glob("$work/$glob") ?: [] as $file) {
        foreach ((array) json_decode((string) file_get_contents($file), true) as $r) {
            if (isset($r['pair_id'], $pairs[$r['pair_id']]) && isset($r['grade']) && in_array((int) $r['grade'], [0, 1, 2, 3], true)) {
                $r['grade'] = (int) $r['grade'];
                $rows[$r['pair_id']] = $r;
            }
        }
    }

    return $rows;
}
$A = merge($work, 'grades_A_b*.json', $pairs);
$B = merge($work, 'grades_B_b*.json', $pairs);
$J = merge($work, 'judge_b*.json', $pairs);
$ids = array_keys(array_intersect_key($A, $B));
printf("pairs: %d in the golden set; graded by A: %d, by B: %d, by both: %d; judged: %d\n", count($pairs), count($A), count($B), count($ids), count($J));
file_put_contents("$dir/grades_A.json", json_encode(array_values($A), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
file_put_contents("$dir/grades_B.json", json_encode(array_values($B), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
file_put_contents("$dir/judge.json", json_encode(array_values($J), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

// ---------- labels ----------
$label = [];
foreach ($ids as $id) {
    $min = min($A[$id]['grade'], $B[$id]['grade']);
    $label[$id] = ['usable' => $min >= 2, 'teach' => $min === 3, 'min' => $min];
}
$report = ['counts' => ['golden' => count($pairs), 'graded_both' => count($ids), 'judged' => count($J)]];

// ---------- 1. agreement ----------
$ga = array_map(fn ($i) => $A[$i]['grade'], $ids);
$gb = array_map(fn ($i) => $B[$i]['grade'], $ids);
$exact = count(array_filter($ids, fn ($i) => $A[$i]['grade'] === $B[$i]['grade']));
$within1 = count(array_filter($ids, fn ($i) => abs($A[$i]['grade'] - $B[$i]['grade']) <= 1));
$ua = array_map(fn ($g) => $g >= 2, $ga);
$ub = array_map(fn ($g) => $g >= 2, $gb);
$confusion = array_fill(0, 4, array_fill(0, 4, 0));
foreach ($ids as $i) {
    $confusion[$A[$i]['grade']][$B[$i]['grade']]++;
}
$report['agreement'] = [
    'exact' => round($exact / max(1, count($ids)), 3), 'within_one' => round($within1 / max(1, count($ids)), 3),
    'weighted_kappa_0_3' => weightedKappa($ga, $gb), 'kappa_usable_vs_not' => cohen($ua, $ub),
    'grade_distribution_A' => array_count_values($ga), 'grade_distribution_B' => array_count_values($gb), 'confusion_A_rows_B_cols' => $confusion,
];
printf("\n== AGREEMENT (two blind AI graders, n=%d)\nexact %s, within one grade %s, weighted kappa %s, kappa on usable/not %s\n", count($ids), pct($report['agreement']['exact']), pct($report['agreement']['within_one']), $report['agreement']['weighted_kappa_0_3'], $report['agreement']['kappa_usable_vs_not']);

// ---------- method decisions ----------
// Kinds that state facts in labels, values or borders, so a human must always review them. Two vocabularies are in play: the library's own
// (config/image_library.php) and the one the judge and graders used (photograph, diagram, map, chart, apparatus_or_circuit, artwork, other).
// An earlier version listed only the first, so every judge-labelled "diagram" counted as label-free. Both are named here.
$labelBearing = [
    'labelled_diagram', 'unlabelled_diagram', 'flowchart_process', 'chart_graph', 'infographic', 'map', 'geometric_figure', 'circuit_apparatus', 'equation_formula', 'scientific_image',
    'diagram', 'chart', 'apparatus_or_circuit',
];
$vocab = array_map(fn ($t) => array_flip($t['vocab'] ?? []), $textbook['topics'] ?? []);

function wordsOf(array $labels): array
{
    $w = [];
    foreach ($labels as $l) {
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $l)) ?: [] as $t) {
            if (mb_strlen($t) >= 3 && !ctype_digit($t)) {
                $w[] = rtrim($t, 's');
            }
        }
    }

    return $w;
}

/** Share of a picture's label words that the textbook's vocabulary for this topic contains. null when it has too few labels to judge. */
$labelCoverage = function (string $id) use ($J, $pairs, $vocab): ?float {
    $words = wordsOf((array) ($J[$id]['labels_read'] ?? []));
    if (count($words) < 3) {
        return null;
    }
    $v = $vocab[$pairs[$id]['topic_id']] ?? [];
    $vv = array_flip(array_map(fn ($x) => rtrim($x, 's'), array_keys($v)));
    $hit = count(array_filter($words, fn ($w) => isset($vv[$w])));

    return $hit / count($words);
};

$decide = [
    'rule' => fn ($id) => $pairs[$id]['role'] === 'pick',
];
$judgeDecide = fn (int $T, float $L) => function ($id) use ($J, $labelCoverage, $T, $L) {
    if (!isset($J[$id]) || $J[$id]['grade'] < $T) {
        return false;
    }
    $cov = $labelCoverage($id);

    return !($L > 0 && $cov !== null && $cov < $L);
};
$textbookDecide = fn (float $theta) => function ($id) use ($textbook, $theta) {
    $r = $textbook['pairs'][$id] ?? null;

    return $r && $r['has_evidence'] && $r['score'] >= $theta;
};

$subset = fn (string $split) => array_values(array_filter($ids, fn ($i) => $pairs[$i]['split'] === $split));
$dev = $subset('dev');
$held = $subset('heldout');

function tally(array $set, callable $decide, array $label): array
{
    $listed = 0;
    $tp = 0;
    $usable = 0;
    foreach ($set as $i) {
        $u = $label[$i]['usable'];
        $usable += $u ? 1 : 0;
        if ($decide($i)) {
            $listed++;
            $tp += $u ? 1 : 0;
        }
    }

    return ['listed' => $listed, 'tp' => $tp, 'usable_total' => $usable, 'precision' => $listed ? $tp / $listed : null, 'recall' => $usable ? $tp / $usable : null];
}

// Tune on DEV only: among settings whose dev precision is at least the current rule's, take the highest recall; else the highest precision.
$ruleDev = tally($dev, $decide['rule'], $label);
$choose = function (array $candidates) use ($dev, $label, $ruleDev) {
    $best = null;
    foreach ($candidates as $name => $fn) {
        $t = tally($dev, $fn, $label);
        if ($t['listed'] < 5) {
            continue;
        }
        $ok = $ruleDev['precision'] !== null && $t['precision'] >= $ruleDev['precision'];
        $key = [$ok ? 1 : 0, $ok ? $t['recall'] : $t['precision'], $t['recall']];
        if ($best === null || $key > $best['key']) {
            $best = ['name' => $name, 'fn' => $fn, 'key' => $key, 'dev' => $t];
        }
    }

    return $best;
};
$judgeGrid = [];
foreach ([2, 3] as $T) {
    foreach ([0.0, 0.3, 0.4, 0.5, 0.6, 0.7] as $L) {
        $judgeGrid["judge>=$T, label coverage>=" . ($L ?: 'off')] = $judgeDecide($T, $L);
    }
}
$tbGrid = [];
foreach ([0.05, 0.1, 0.15, 0.2, 0.25, 0.3, 0.4, 0.5] as $theta) {
    $tbGrid["textbook score>=$theta"] = $textbookDecide($theta);
}
$judgeBest = $choose($judgeGrid);
$tbBest = $choose($tbGrid);
$methods = ['current rule' => ['name' => 'unchanged', 'fn' => $decide['rule'], 'dev' => $ruleDev]];
if ($judgeBest) {
    $methods['vision judge + OCR label check'] = $judgeBest;
}
if ($tbBest) {
    $methods['textbook-caption matching'] = $tbBest;
}

// ---------- 2. held-out results ----------
printf("\n== TUNED ON DEV (n=%d), REPORTED ON HELD-OUT (n=%d)\n", count($dev), count($held));
$report['methods'] = [];
$ruleHeld = null;
foreach ($methods as $name => $m) {
    $all = tally($held, $m['fn'], $label);
    $nonLabel = tally(array_values(array_filter($held, fn ($i) => !in_array($J[$i]['kind'] ?? ($pairs[$i]['kind_hint'] ?? 'unknown'), $labelBearing, true) && ($J[$i]['kind'] ?? ($pairs[$i]['kind_hint'] ?? null)) !== null)), $m['fn'], $label);
    $ruleHeld ??= $all;
    [$lo, $hi] = wilson($all['listed'] - $all['tp'], $all['listed']);
    $beats = $name !== 'current rule' && $all['precision'] !== null && $ruleHeld['precision'] !== null
        && $all['precision'] >= $ruleHeld['precision'] + 0.05 && ($all['recall'] ?? 0) >= ($ruleHeld['recall'] ?? 0) - 0.10;
    $report['methods'][$name] = ['setting' => $m['name'], 'dev' => $m['dev'], 'heldout' => $all, 'heldout_non_label_pictures' => $nonLabel, 'false_accept_ci' => [$lo, $hi], 'beats_current_rule' => $beats];
    printf("\n[%s]  setting chosen on dev: %s\n  held-out listed %d of %d usable | precision %s | recall %s | false-accept %s\n  pictures without labels only: precision %s\n  beats current rule (precision +5 pts, recall not -10): %s\n",
        $name, $m['name'], $all['listed'], $all['usable_total'], ci($all['tp'], $all['listed']), pct($all['recall']),
        $all['listed'] ? sprintf('%s (upper bound %s)', pct(1 - $all['precision']), pct($hi)) : 'n/a', ci($nonLabel['tp'], $nonLabel['listed']), $name === 'current rule' ? '(baseline)' : ($beats ? 'YES' : 'no'));
}

// ---------- 3. the current rule, per topic (precision@3, coverage) on held-out ----------
$perTopic = function (array $topicRows, array $set) use ($label, $pairs) {
    $p3 = [];
    $covered = 0;
    $teach = 0;
    $n = 0;
    $misses = [];
    foreach ($topicRows as $t) {
        $mine = array_values(array_intersect($t['pair_ids'], $set));
        if ($mine === []) {
            continue;
        }
        $n++;
        $picks = array_values(array_filter($mine, fn ($i) => $pairs[$i]['role'] === 'pick'));
        $good = count(array_filter($picks, fn ($i) => $label[$i]['usable']));
        if ($picks) {
            $p3[] = $good / count($picks);
        }
        $covered += $good >= 1 ? 1 : 0;
        $teach += count(array_filter($picks, fn ($i) => $label[$i]['teach'])) >= 1 ? 1 : 0;
        if ($good === 0) {
            $others = array_diff($mine, $picks);
            $misses[$t['topic_id']] = match (true) {
                $picks === [] && $others === [] => 'nothing retrieved',
                count(array_filter($others, fn ($i) => $label[$i]['usable'])) > 0 => 'a usable picture existed but the rule rejected it',
                $picks !== [] => 'the rule picked wrong ones',
                default => 'retrieved, but nothing usable',
            };
        }
    }

    return ['topics' => $n, 'precision_at_3' => $p3 ? array_sum($p3) / count($p3) : null, 'topics_with_picks' => count($p3), 'coverage_usable' => $n ? $covered / $n : null, 'coverage_teach_ready' => $n ? $teach / $n : null, 'covered' => $covered, 'misses' => $misses];
};
$heldTopics = $perTopic($golden['topics'], $held);
$devTopics = $perTopic($golden['topics'], $dev);
$report['current_rule_per_topic'] = ['heldout' => $heldTopics, 'dev' => $devTopics];
printf("\n== CURRENT RULE, PER TOPIC (held-out, %d topics)\n  precision@3 %s over %d topics that got picks | coverage: %d of %d topics have a usable pick (%s), teach-ready %s\n", $heldTopics['topics'], pct($heldTopics['precision_at_3']), $heldTopics['topics_with_picks'], $heldTopics['covered'], $heldTopics['topics'], pct($heldTopics['coverage_usable']), pct($heldTopics['coverage_teach_ready']));
$why = array_count_values($heldTopics['misses']);
printf("  why topics missed (%d of %d): %s\n", count($heldTopics['misses']), $heldTopics['topics'], json_encode($why));

// ---------- 4. by subject and by kind (current rule's picks, held-out + dev together for size) ----------
$by = function (string $field) use ($ids, $pairs, $label, $J) {
    $out = [];
    foreach ($ids as $i) {
        if ($pairs[$i]['role'] !== 'pick') {
            continue;
        }
        $k = $field === 'kind' ? ($J[$i]['kind'] ?? ($pairs[$i]['kind_hint'] ?? 'unknown')) : $pairs[$i][$field];
        $out[$k]['n'] = ($out[$k]['n'] ?? 0) + 1;
        $out[$k]['usable'] = ($out[$k]['usable'] ?? 0) + ($label[$i]['usable'] ? 1 : 0);
    }
    ksort($out);

    return $out;
};
$report['picks_by_subject'] = $by('subject');
$report['picks_by_kind'] = $by('kind');
echo "\n== THE CURRENT RULE'S PICKS BY SUBJECT (dev + held-out; small numbers)\n";
foreach ($report['picks_by_subject'] as $k => $v) {
    printf("  %-18s %s\n", $k, ci($v['usable'], $v['n']));
}
echo "== ... BY KIND OF PICTURE\n";
foreach ($report['picks_by_kind'] as $k => $v) {
    printf("  %-18s %s\n", $k, ci($v['usable'], $v['n']));
}

// ---------- 5. why picks were graded unusable (reason codes from either grader) ----------
$codes = [];
foreach ($ids as $i) {
    if ($pairs[$i]['role'] === 'pick' && !$label[$i]['usable']) {
        $seen = [];
        foreach ([$A[$i], $B[$i]] as $g) {
            foreach ((array) ($g['reasons'] ?? []) as $c) {
                $seen[$c] = true;
            }
        }
        foreach (array_keys($seen) as $c) {
            $codes[$c] = ($codes[$c] ?? 0) + 1;
        }
    }
}
arsort($codes);
$report['reason_codes_for_unusable_picks'] = $codes;
echo "\n== REASON CODES ON PICKS GRADED UNUSABLE: " . json_encode($codes) . "\n";

// ---------- 6. the OCR label check on its own (as a reject-only filter) ----------
$lc = ['labelled' => 0, 'unusable' => 0, 'caught' => 0, 'usable' => 0, 'wrongly_rejected' => 0];
foreach ($held as $i) {
    $cov = $labelCoverage($i);
    if ($cov === null) {
        continue;
    }
    $lc['labelled']++;
    $reject = $cov < 0.5;
    if ($label[$i]['usable']) {
        $lc['usable']++;
        $lc['wrongly_rejected'] += $reject ? 1 : 0;
    } else {
        $lc['unusable']++;
        $lc['caught'] += $reject ? 1 : 0;
    }
}
$report['label_check_heldout_at_0.5'] = $lc;
printf("== LABEL CHECK as a reject-only filter (coverage < 50%%), held-out, pictures with 3+ readable labels: %d\n  of %d unusable it catches %d; of %d usable it wrongly rejects %d\n", $lc['labelled'], $lc['unusable'], $lc['caught'], $lc['usable'], $lc['wrongly_rejected']);

// ---------- textbook coverage ----------
$tbPairs = $textbook['pairs'] ?? [];
$report['textbook_coverage'] = ['pairs' => count($tbPairs), 'with_caption' => count(array_filter($tbPairs, fn ($r) => $r['has_caption_evidence'])), 'with_any_evidence' => count(array_filter($tbPairs, fn ($r) => $r['has_evidence']))];
printf("== TEXTBOOK EVIDENCE: %d of %d pairs have an NCERT figure caption to compare with; %d have a concept definition\n", $report['textbook_coverage']['with_caption'], count($tbPairs), $report['textbook_coverage']['with_any_evidence']);

// ---------- 7. exploratory: Commons' human-made `depicts` tags (not one of the three pre-registered methods) ----------
$sdc = json_decode(@file_get_contents("$dir/sdc.json") ?: '{}', true);
if ($sdc !== []) {
    $stem = fn (string $s) => rtrim(mb_strtolower($s), 's');
    $words = fn (string $text) => array_values(array_unique(array_filter(array_map($stem, preg_split('/[^\p{L}\p{N}]+/u', $text) ?: []), fn ($w) => mb_strlen($w) >= 4)));
    $tag = function ($id) use ($sdc, $pairs, $words) {
        $labels = $sdc[$id]['depicts'] ?? [];
        if ($labels === []) {
            return null;                    // no tag: it has no opinion
        }
        $topic = array_flip($words($pairs[$id]['topic_name'] . ' ' . $pairs[$id]['concept_names']));

        return count(array_intersect_key($topic, array_flip($words(implode(' ', $labels))))) > 0;
    };
    $tagged = array_values(array_filter($ids, fn ($i) => $tag($i) !== null));
    $agree = tally($tagged, fn ($i) => $tag($i) === true, $label);
    $report['exploratory_depicts_tags'] = ['pairs_with_tags' => count($tagged), 'of' => count($ids), 'listed_when_tag_matches_topic' => $agree];
    printf("\n== EXPLORATORY: Commons depicts tags. %d of %d pictures have one (%s). Where they do, 'listed when the tag names something in the topic' has precision %s, recall %s\n",
        count($tagged), count($ids), pct(count($tagged) / max(1, count($ids))), ci($agree['tp'], $agree['listed']), pct($agree['recall']));
}

file_put_contents("$dir/results.json", json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "\nwrote $dir/results.json\n";
