<?php
/*
 * Builds the second reviewer's batches from the first reviewer's results.
 *
 *   php docs/image-library/tools/make_b_batches.php <review-dir>
 *
 * For each resultA_NN.json that has no batchB_NN.json yet, writes batchB_NN.json holding ONLY the pictures reviewer A passed and the rules
 * still allow (AiReviewPolicy says NEEDS_SECOND): a picture A rejected needs no second look, and a map is held for a person. Each entry
 * carries A's alt text and one-line teaching purpose for B to verify, and deliberately NOT A's grade or reasons: B judges the picture afresh.
 *
 * Reads and writes only files in <review-dir>. No database, no network.
 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';

use App\Services\ImageLibrary\Review\AiReviewPolicy;

$dir = rtrim($argv[1] ?? '', '/\\');
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "usage: make_b_batches.php <review-dir>\n");
    exit(1);
}

$made = 0;
foreach (glob("$dir/resultA_*.json") ?: [] as $resultFile) {
    $n = preg_replace('/\D+/', '', basename($resultFile));
    $out = "$dir/batchB_$n.json";
    $batchFile = "$dir/batch_$n.json";
    if (is_file($out) || !is_file($batchFile)) {
        continue;
    }
    $results = [];
    foreach (json_decode((string) file_get_contents($resultFile), true) ?: [] as $row) {
        $results[(int) $row['id']] = $row;
    }

    $items = [];
    foreach (json_decode((string) file_get_contents($batchFile), true) ?: [] as $item) {
        $a = $results[(int) $item['id']] ?? null;
        if ($a === null || AiReviewPolicy::decide($a, null)['action'] !== AiReviewPolicy::NEEDS_SECOND) {
            continue;
        }
        $items[] = $item + ['first_reviewer_alt_text' => $a['alt_text'] ?? '', 'first_reviewer_teaches' => $a['teaches'] ?? ''];
    }

    file_put_contents($out, json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    printf("batchB_%s.json: %d picture(s) for the second reviewer (of %d in the batch)\n", $n, count($items), count($results));
    $made++;
}
echo $made === 0 ? "nothing new to build\n" : "built $made second-reviewer batch(es)\n";
