<?php
/*
 * Runs the PRODUCTION picture check (App\Services\ImageLibrary\Review\PictureJudge, through the central AI settings) over the golden
 * set, so its answers can be compared with the graders' on the same 310 topic-picture pairs. This is the "re-measure through a real
 * provider" step of eval/DECISION.md: the first judge was a stand-in of the same model family as the graders.
 *
 *   php docs/image-library/eval/tools/judge_provider.php <golden_set.json> <out-dir> [worker=0] [of=1] [gap-seconds=1.5]
 *
 * One pass, no tuning: whatever the production prompt says is what is measured. Resumable: one JSON line per pair, and a pair already
 * in the output is not asked again. Stops (exit 2) after three provider outages in a row rather than writing a file of failures.
 * Calls the configured provider, so it costs real (small) usage on the platform's shared AI key pool.
 */
require dirname(__DIR__, 4) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 4) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\ImageLibrary\Review\PictureJudge;
use App\Services\ImageLibrary\Review\PictureJudgeException;

[$goldenPath, $outDir] = [$argv[1] ?? null, rtrim($argv[2] ?? '', '/\\')];
$worker = (int) ($argv[3] ?? 0);
$of = max(1, (int) ($argv[4] ?? 1));
$gap = (float) ($argv[5] ?? 1.5);
if (!$goldenPath || !is_file($goldenPath) || $outDir === '') {
    fwrite(STDERR, "usage: judge_provider.php <golden_set.json> <out-dir> [worker] [of] [gap]\n");
    exit(1);
}
@mkdir($outDir, 0777, true);

$pairs = json_decode(file_get_contents($goldenPath), true)['pairs'];
$file = "$outDir/judge_gemini_w{$worker}.jsonl";
$done = [];
if (is_file($file)) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $row = json_decode($line, true);
        if (isset($row['pair_id']) && empty($row['error'])) {
            $done[$row['pair_id']] = true;
        }
    }
}

$judge = $app->make(PictureJudge::class);
echo "worker $worker/$of · provider: " . $judge->describe() . " · prompt " . PictureJudge::PROMPT_VERSION . " · already done: " . count($done) . "\n";
if (!$judge->isAvailable()) {
    fwrite(STDERR, "No provider is configured for the picture check.\n");
    exit(2);
}

$outages = 0;
$count = 0;
foreach ($pairs as $i => $p) {
    if ($i % $of !== $worker || isset($done[$p['pair_id']])) {
        continue;
    }
    $started = microtime(true);
    $row = ['pair_id' => $p['pair_id']];
    try {
        $verdict = $judge->judge((string) file_get_contents($p['image_path']), [
            'standard' => 'Class 10',
            'board' => 'CBSE',
            'subject' => $p['subject'],
            'topic' => $p['topic_name'],
            'concepts' => $p['concept_names'],
        ]);
        $row += $verdict->toArray();
        $outages = 0;
    } catch (PictureJudgeException $e) {
        $row['error'] = $e->getMessage();
        $row['outage'] = $e->outage;
        $outages = $e->outage ? $outages + 1 : 0;
    }
    $row['ms'] = (int) round((microtime(true) - $started) * 1000);
    file_put_contents($file, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
    $count++;
    if ($count % 10 === 0) {
        echo "  worker $worker: $count asked\n";
    }
    if ($outages >= 3) {
        fwrite(STDERR, "Three provider failures in a row, last: " . ($row['error'] ?? '?') . "\nStopping; run again to resume.\n");
        exit(2);
    }
    usleep((int) ($gap * 1_000_000));
}
echo "worker $worker finished: $count asked\n";
