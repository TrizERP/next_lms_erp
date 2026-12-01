<?php
/*
 * Stress tests for the evaluation's headline numbers. Run after evaluate.php.
 *
 *   php docs/image-library/eval/tools/robustness.php <eval-dir>
 *
 * 1. Does "the rule's picks are mostly unusable" survive a more generous reading of "usable"? (strict = both graders >= 2, middle = the
 *    mean >= 2, generous = EITHER grader >= 2.)
 * 2. Is the vision judge as consistent with the two graders as they are with each other?
 * 3. Grade distributions, and a few concrete pairs to look at, so the numbers can be checked against the pictures.
 */
$dir = rtrim($argv[1] ?? '', '/\\');
$g = json_decode(file_get_contents("$dir/golden_set.json"), true);
$pairs = [];
foreach ($g['pairs'] as $p) {
    $pairs[$p['pair_id']] = $p;
}
$load = fn ($f) => array_column(json_decode(file_get_contents("$dir/$f"), true), null, 'pair_id');
$A = $load('grades_A.json');
$B = $load('grades_B.json');
$J = $load('judge.json');

function wilsonCi(int $k, int $n): string
{
    if ($n === 0) {
        return 'n/a';
    }
    $z = 1.96;
    $p = $k / $n;
    $den = 1 + $z * $z / $n;
    $c = ($p + $z * $z / (2 * $n)) / $den;
    $h = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $den;

    return sprintf('%.0f%% (%d/%d, CI %.0f-%.0f%%)', 100 * $p, $k, $n, 100 * max(0, $c - $h), 100 * min(1, $c + $h));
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
    $num = 0.0;
    $den = 0.0;
    for ($i = 0; $i < 4; $i++) {
        for ($j = 0; $j < 4; $j++) {
            $w = (($i - $j) ** 2) / 9;
            $num += $w * $o[$i][$j] / $n;
            $den += $w * ($ra[$i] / $n) * ($rb[$j] / $n);
        }
    }

    return round(1 - $num / $den, 3);
}

$ids = array_keys($pairs);
$held = array_values(array_filter($ids, fn ($i) => $pairs[$i]['split'] === 'heldout'));

echo "== 1. HOW STRICT IS 'USABLE'? Current rule's picks, held-out (precision = share of picks that are usable)\n";
$defs = [
    'strict   (both graders >= 2)' => fn ($i) => min($A[$i]['grade'], $B[$i]['grade']) >= 2,
    'middle   (mean grade >= 2)' => fn ($i) => ($A[$i]['grade'] + $B[$i]['grade']) / 2 >= 2,
    'generous (either grader >= 2)' => fn ($i) => max($A[$i]['grade'], $B[$i]['grade']) >= 2,
];
foreach ($defs as $name => $usable) {
    $picks = array_filter($held, fn ($i) => $pairs[$i]['role'] === 'pick');
    $tp = count(array_filter($picks, $usable));
    $judge = array_filter($held, fn ($i) => $J[$i]['grade'] >= 2);
    $jtp = count(array_filter($judge, $usable));
    printf("  %-32s rule %s | judge>=2 %s\n", $name, wilsonCi($tp, count($picks)), wilsonCi($jtp, count($judge)));
}

echo "\n== 2. IS THE JUDGE AS CONSISTENT WITH A TEACHER AS THE TEACHERS ARE WITH EACH OTHER? (weighted kappa, all 310)\n";
$a = array_map(fn ($i) => $A[$i]['grade'], $ids);
$b = array_map(fn ($i) => $B[$i]['grade'], $ids);
$j = array_map(fn ($i) => $J[$i]['grade'], $ids);
printf("  teacher A vs teacher B: %.3f\n  judge vs teacher A:     %.3f\n  judge vs teacher B:     %.3f\n", qwk($a, $b), qwk($j, $a), qwk($j, $b));
$exact = fn ($x, $y) => count(array_filter(array_keys($x), fn ($k) => $x[$k] === $y[$k])) / count($x);
printf("  exact agreement: A-B %.0f%% | judge-A %.0f%% | judge-B %.0f%%\n", 100 * $exact($a, $b), 100 * $exact($j, $a), 100 * $exact($j, $b));

echo "\n== 3. GRADE DISTRIBUTIONS (all 310)\n";
foreach (['teacher A' => $a, 'teacher B' => $b, 'judge' => $j] as $name => $arr) {
    $c = array_count_values($arr) + [0 => 0, 1 => 0, 2 => 0, 3 => 0];
    ksort($c);
    printf("  %-10s 0:%3d  1:%3d  2:%3d  3:%3d\n", $name, $c[0], $c[1], $c[2], $c[3]);
}

echo "\n== 4. KIND OF PICTURE the judge saw vs the harvester's own guess (kind_hint), all 310\n";
$cross = [];
foreach ($ids as $i) {
    $cross[$pairs[$i]['kind_hint'] ?? 'unknown'][$J[$i]['kind'] ?? '?'] = ($cross[$pairs[$i]['kind_hint'] ?? 'unknown'][$J[$i]['kind'] ?? '?'] ?? 0) + 1;
}
foreach ($cross as $hint => $row) {
    arsort($row);
    printf("  harvester said %-18s judge saw: %s\n", $hint, json_encode($row));
}

echo "\n== 5. CONCRETE HELD-OUT EXAMPLES (to check against the pictures)\n";
mt_srand(7);
$sets = [
    'rule PICKED, both graders <=1' => array_filter($held, fn ($i) => $pairs[$i]['role'] === 'pick' && max($A[$i]['grade'], $B[$i]['grade']) <= 1),
    'rule PICKED, both graders >=2' => array_filter($held, fn ($i) => $pairs[$i]['role'] === 'pick' && min($A[$i]['grade'], $B[$i]['grade']) >= 2),
    'rule REJECTED, both graders >=2 (a good picture the rule lost)' => array_filter($held, fn ($i) => $pairs[$i]['role'] !== 'pick' && min($A[$i]['grade'], $B[$i]['grade']) >= 2),
];
foreach ($sets as $name => $set) {
    $set = array_values($set);
    shuffle($set);
    echo "  -- $name (" . count($set) . " in held-out)\n";
    foreach (array_slice($set, 0, 3) as $i) {
        printf("     %s  [%s] topic: %s | file: %s | A=%d B=%d J=%d | %s\n", $i, $pairs[$i]['subject'], mb_strimwidth($pairs[$i]['topic_name'], 0, 34, '..'), mb_strimwidth($pairs[$i]['title'], 0, 44, '..'), $A[$i]['grade'], $B[$i]['grade'], $J[$i]['grade'], mb_strimwidth((string) ($A[$i]['note'] ?? ''), 0, 90, '..'));
    }
}
