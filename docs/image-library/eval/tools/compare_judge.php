<?php
/*
 * Scores the PRODUCTION picture check (run by judge_provider.php) against the two graders, the way the evaluation scored its stand-in
 * judge, so the two are directly comparable. Nothing here is tuned: "listed" is grade >= 2, "usable" is both graders >= 2, the split is
 * the pre-registered one.
 *
 *   php docs/image-library/eval/tools/compare_judge.php <eval-dir> <work-dir-with-judge_gemini_w*.jsonl>
 *
 * Writes <eval-dir>/judge_gemini.json (the merged verdicts) and <eval-dir>/results_gemini.json (the numbers).
 */
$dir = rtrim($argv[1] ?? '', '/\\');
$work = rtrim($argv[2] ?? '', '/\\');
if ($dir === '' || $work === '') {
    fwrite(STDERR, "usage: compare_judge.php <eval-dir> <work-dir>\n");
    exit(1);
}

$pairs = [];
foreach (json_decode(file_get_contents("$dir/golden_set.json"), true)['pairs'] as $p) {
    $pairs[$p['pair_id']] = $p;
}
$load = fn (string $f) => array_column(json_decode(file_get_contents("$dir/$f"), true), null, 'pair_id');
$A = $load('grades_A.json');
$B = $load('grades_B.json');
$C = $load('judge.json'); // the first, stand-in judge (same model family as the graders)

$G = [];
$errors = [];
foreach (glob("$work/judge_gemini_w*.jsonl") as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $row = json_decode($line, true);
        if (!isset($row['pair_id'])) {
            continue;
        }
        if (!empty($row['error'])) {
            $errors[$row['pair_id']] = $row['error'];
        } else {
            $G[$row['pair_id']] = $row;
            unset($errors[$row['pair_id']]);
        }
    }
}
// A pair asked again after an error and answered the second time is not an error.
foreach (array_keys($G) as $id) {
    unset($errors[$id]);
}
file_put_contents("$dir/judge_gemini.json", json_encode(array_values($G), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

function wilson(int $k, int $n): array
{
    if ($n === 0) {
        return [null, null, null];
    }
    $z = 1.96;
    $p = $k / $n;
    $den = 1 + $z * $z / $n;
    $c = ($p + $z * $z / (2 * $n)) / $den;
    $h = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $den;

    return [$p, max(0, $c - $h), min(1, $c + $h)];
}
function fmt(int $k, int $n): string
{
    [$p, $lo, $hi] = wilson($k, $n);

    return $p === null ? 'n/a (0)' : sprintf('%3.0f%% (%d/%d, CI %.0f-%.0f%%)', 100 * $p, $k, $n, 100 * $lo, 100 * $hi);
}
function qwk(array $a, array $b): float
{
    $n = count($a);
    $o = array_fill(0, 4, array_fill(0, 4, 0.0));
    $ra = array_fill(0, 4, 0.0);
    $rb = array_fill(0, 4, 0.0);
    foreach ($a as $i => $x) {
        $o[$x][$b[$i]]++;
        $ra[$x]++;
        $rb[$b[$i]]++;
    }
    $num = $den = 0.0;
    for ($i = 0; $i < 4; $i++) {
        for ($j = 0; $j < 4; $j++) {
            $w = (($i - $j) ** 2) / 9;
            $num += $w * $o[$i][$j] / $n;
            $den += $w * ($ra[$i] / $n) * ($rb[$j] / $n);
        }
    }

    return $den > 0 ? round(1 - $num / $den, 3) : 0.0;
}

$labelKinds = ['diagram', 'chart', 'map', 'apparatus_or_circuit'];
$ids = array_values(array_filter(array_keys($pairs), fn ($i) => isset($A[$i], $B[$i])));
$answered = array_values(array_filter($ids, fn ($i) => isset($G[$i])));
printf("pairs graded by both graders: %d · answered by the production check: %d · unanswered: %d\n", count($ids), count($answered), count($ids) - count($answered));
foreach (array_slice($errors, 0, 3, true) as $id => $msg) {
    echo "   unanswered $id: " . mb_substr($msg, 0, 100) . "\n";
}

$usable = fn ($i) => min($A[$i]['grade'], $B[$i]['grade']) >= 2;
$listed = fn ($i) => $G[$i]['grade'] >= 2;
$listedC = fn ($i) => $C[$i]['grade'] >= 2;
$isLabel = fn ($i) => in_array($G[$i]['kind'] ?? 'other', $labelKinds, true);

$report = ['answered' => count($answered), 'of' => count($ids)];
$score = function (string $name, array $set, callable $pass) use ($usable, &$report) {
    $listedSet = array_filter($set, $pass);
    $usableSet = array_filter($set, $usable);
    $tp = count(array_filter($listedSet, $usable));
    $kept = count(array_filter($usableSet, $pass));

    return ['name' => $name, 'listed' => count($listedSet), 'of' => count($set), 'tp' => $tp, 'usable' => count($usableSet), 'kept' => $kept];
};
$line = function (array $s) {
    return sprintf(
        "  %-34s lists %3d of %3d | precision %s | recall %s",
        $s['name'], $s['listed'], $s['of'], fmt($s['tp'], $s['listed']), fmt($s['kept'], $s['usable'])
    );
};

foreach (['heldout' => 'HELD-OUT (the number that counts)', 'dev' => 'DEV half (shown for comparison only)'] as $split => $title) {
    $set = array_values(array_filter($answered, fn ($i) => $pairs[$i]['split'] === $split));
    echo "\n== $title: " . count($set) . " pairs\n";
    $rows = [
        $score('production check (Gemini), grade>=2', $set, $listed),
        $score('first stand-in judge, grade>=2', $set, $listedC),
        $score('current word rule (its picks)', $set, fn ($i) => $pairs[$i]['role'] === 'pick'),
    ];
    foreach ($rows as $r) {
        echo $line($r) . "\n";
    }
    $report[$split]['methods'] = $rows;

    $noLabel = array_values(array_filter($set, fn ($i) => $listed($i) && !$isLabel($i)));
    $noLabelTp = count(array_filter($noLabel, $usable));
    printf("  production check, listed pictures WITHOUT printed labels (kind by the check): precision %s\n", fmt($noLabelTp, count($noLabel)));
    $fa = count($noLabel) - $noLabelTp;
    [, , $faHi] = wilson($fa, count($noLabel));
    printf("    false accepts among them: %d of %d (upper bound %.0f%%; the auto-listing bar was 10%%)\n", $fa, count($noLabel), 100 * ($faHi ?? 0));
    $report[$split]['no_label'] = ['listed' => count($noLabel), 'tp' => $noLabelTp, 'false_accepts' => $fa, 'fa_upper' => $faHi];

    // The pipeline as it would run: the word rule proposes, the check filters, a teacher decides.
    $picks = array_values(array_filter($set, fn ($i) => $pairs[$i]['role'] === 'pick'));
    $afterCheck = array_values(array_filter($picks, $listed));
    $picksUsable = count(array_filter($picks, $usable));
    printf(
        "  PIPELINE rule -> check: of %d rule picks (%d usable), %d reach a teacher, %d of them usable (precision %s); %d of %d usable picks kept (%s)\n",
        count($picks), $picksUsable, count($afterCheck), count(array_filter($afterCheck, $usable)),
        fmt(count(array_filter($afterCheck, $usable)), count($afterCheck)),
        count(array_filter($afterCheck, $usable)), $picksUsable, $picksUsable ? sprintf('%.0f%%', 100 * count(array_filter($afterCheck, $usable)) / $picksUsable) : 'n/a'
    );
    $report[$split]['pipeline'] = ['picks' => count($picks), 'picks_usable' => $picksUsable, 'reach_teacher' => count($afterCheck), 'reach_usable' => count(array_filter($afterCheck, $usable))];
}

echo "\n== AGREEMENT on all answered pairs (weighted kappa; the two graders agreed at 0.873)\n";
$g = array_map(fn ($i) => $G[$i]['grade'], $answered);
$a = array_map(fn ($i) => $A[$i]['grade'], $answered);
$b = array_map(fn ($i) => $B[$i]['grade'], $answered);
$c = array_map(fn ($i) => $C[$i]['grade'], $answered);
$exact = fn ($x, $y) => count(array_filter(array_keys($x), fn ($k) => $x[$k] === $y[$k])) / max(1, count($x));
printf("  production check vs grader A: kappa %.3f, exact %.0f%%\n", qwk($g, $a), 100 * $exact($g, $a));
printf("  production check vs grader B: kappa %.3f, exact %.0f%%\n", qwk($g, $b), 100 * $exact($g, $b));
printf("  production check vs first stand-in judge (same family as graders): kappa %.3f\n", qwk($g, $c));
printf("  first stand-in judge vs grader A (for reference): kappa %.3f\n", qwk($c, $a));
$report['kappa'] = ['gemini_A' => qwk($g, $a), 'gemini_B' => qwk($g, $b), 'gemini_vs_standin' => qwk($g, $c), 'standin_A' => qwk($c, $a)];

echo "\n== GRADE DISTRIBUTION\n";
foreach (['grader A' => $a, 'grader B' => $b, 'stand-in judge' => $c, 'production check' => $g] as $name => $arr) {
    $n = array_count_values($arr) + [0 => 0, 1 => 0, 2 => 0, 3 => 0];
    ksort($n);
    printf("  %-18s 0:%3d  1:%3d  2:%3d  3:%3d\n", $name, $n[0], $n[1], $n[2], $n[3]);
}

echo "\n== WHERE IT DISAGREES (all answered): production check lists a picture neither grader would (false accepts) vs drops one both liked\n";
$fa = array_values(array_filter($answered, fn ($i) => $listed($i) && !$usable($i)));
$miss = array_values(array_filter($answered, fn ($i) => !$listed($i) && $usable($i)));
printf("  false accepts: %d · missed usable pictures: %d\n", count($fa), count($miss));
$reasons = [];
foreach ($fa as $i) {
    foreach (array_slice(array_merge($A[$i]['reasons'] ?? [], $B[$i]['reasons'] ?? []), 0, 1) as $r) {
        $reasons[$r] = ($reasons[$r] ?? 0) + 1;
    }
}
arsort($reasons);
echo '  graders\' main reason on the false accepts: ' . json_encode(array_slice($reasons, 0, 6)) . "\n";
$bySubject = [];
foreach ($answered as $i) {
    $s = $pairs[$i]['subject'];
    $bySubject[$s]['listed'] = ($bySubject[$s]['listed'] ?? 0) + ($listed($i) ? 1 : 0);
    $bySubject[$s]['tp'] = ($bySubject[$s]['tp'] ?? 0) + ($listed($i) && $usable($i) ? 1 : 0);
}
echo "  precision by subject (small samples):\n";
foreach ($bySubject as $s => $v) {
    printf("    %-24s %s\n", $s, fmt($v['tp'], $v['listed']));
}
$report['false_accepts'] = $fa;
$report['missed'] = $miss;

$ms = array_filter(array_map(fn ($i) => $G[$i]['ms'] ?? null, $answered));
printf("\nlatency: median %.1f s per picture\n", $ms ? (function ($x) { sort($x); return $x[intdiv(count($x), 2)] / 1000; })($ms) : 0);
file_put_contents("$dir/results_gemini.json", json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
