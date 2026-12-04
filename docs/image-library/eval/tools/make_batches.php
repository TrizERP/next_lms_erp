<?php
/*
 * Splits the blind grading sheet into batches for the independent graders and the vision judge.
 *
 *   php docs/image-library/eval/tools/make_batches.php <eval-dir> <work-dir> [batches=5]
 *
 * Grader A and grader B get the same pairs in DIFFERENT seeded orders, so fatigue or drift does not fall on the same pictures for both.
 * The vision judge gets a third order and NO Commons title: a production check would have to cope with the picture and the topic alone.
 * None of them is given any system field (role, score, rule verdict, split): grading_sheet.json carries only what a teacher would see.
 */

$dir = rtrim($argv[1] ?? '', '/\\');
$work = rtrim($argv[2] ?? '', '/\\');
$batches = max(1, (int) ($argv[3] ?? 5));
if (!is_file("$dir/grading_sheet.json") || $work === '') {
    fwrite(STDERR, "usage: make_batches.php <eval-dir> <work-dir> [batches]\n");
    exit(2);
}
@mkdir($work, 0777, true);
$sheet = json_decode(file_get_contents("$dir/grading_sheet.json"), true);

$forbidden = ['role', 'score', 'split', 'pick_rank', 'kind_hint', 'title_hits'];
foreach ($sheet as $row) {
    foreach ($forbidden as $f) {
        if (array_key_exists($f, $row)) {
            fwrite(STDERR, "grading sheet leaks a system field: $f\n");
            exit(3);
        }
    }
}

foreach (['A' => 101, 'B' => 202, 'J' => 303] as $who => $seed) {
    mt_srand($seed);
    $rows = $sheet;
    for ($i = count($rows) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        [$rows[$i], $rows[$j]] = [$rows[$j], $rows[$i]];
    }
    if ($who === 'J') {
        $rows = array_map(function ($r) {
            unset($r['commons_title']);

            return $r;
        }, $rows);
    }
    $size = (int) ceil(count($rows) / $batches);
    foreach (array_chunk($rows, $size) as $n => $chunk) {
        file_put_contents(sprintf('%s/batch_%s_b%d.json', $work, $who, $n + 1), json_encode($chunk, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
    printf("%s: %d pairs in %d batches of up to %d\n", $who, count($rows), (int) ceil(count($rows) / $size), $size);
}
