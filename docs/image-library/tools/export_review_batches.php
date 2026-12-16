<?php
/*
 * Copies queued Image Library candidates to a local folder, with the context an AI reviewer needs, split into batches.
 *
 *   php docs/image-library/tools/export_review_batches.php <out-dir> [batch-size=20] [min-id=0]
 *
 * READ-ONLY: it reads the database and downloads each picture's stored rendition; it changes nothing in the library.
 *
 * Only `candidate` / `unreviewed` platform pictures with id >= min-id are exported, so a second wave (after more harvesting)
 * can be exported without the first. Each batch file lists the pictures and WHERE their image files are; a reviewer opens each
 * file and looks at it. A reviewer is deliberately given no earlier verdict about a picture.
 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImageTopicBrief;
use App\Services\ImageLibrary\ImageStorage;
use Illuminate\Support\Facades\DB;

$out = rtrim($argv[1] ?? '', '/\\');
$size = max(1, (int) ($argv[2] ?? 20));
$minId = (int) ($argv[3] ?? 0);
if ($out === '') {
    fwrite(STDERR, "usage: export_review_batches.php <out-dir> [batch-size] [min-id]\n");
    exit(1);
}
@mkdir("$out/img", 0777, true);

$storage = app(ImageStorage::class);
$platform = (int) config('image_library.platform_tenant', 1);
$subjects = DB::table('subject')->pluck('subject_name', 'id')->all();

$assets = ImageAsset::query()
    ->where('sub_institute_id', $platform)->where('status', ImageAsset::STATUS_CANDIDATE)->where('accuracy_status', 'unreviewed')
    ->where('id', '>=', $minId)->with(['files', 'alignments'])->orderBy('id')->get();

$items = [];
foreach ($assets as $a) {
    $file = $a->files->firstWhere('kind', 'preview') ?? $a->files->firstWhere('kind', 'original');
    if (!$file) {
        continue;
    }
    $ext = strtolower(pathinfo($file->path, PATHINFO_EXTENSION)) ?: 'jpg';
    $local = "$out/img/{$a->id}.$ext";
    if (!is_file($local)) {
        file_put_contents($local, $storage->get($file->path));
    }

    $topicIds = $a->alignments->pluck('topic_id')->filter()->unique()->values()->all();
    $briefs = $topicIds ? ImageTopicBrief::where('sub_institute_id', $platform)->whereIn('topic_id', $topicIds)->get() : collect();
    $subjectId = $a->alignments->pluck('subject_id')->filter()->first();
    $chapterId = $a->alignments->pluck('chapter_id')->filter()->first();

    $item = [
        'id' => (int) $a->id,
        'image' => str_replace('\\', '/', $local),
        'source' => $a->source_system,
        'standard' => 'Class 10 (CBSE)',
        'subject' => $subjects[$subjectId] ?? null,
        'chapter' => $chapterId ? DB::table('chapter_master')->where('id', $chapterId)->value('chapter_name') : null,
        'topics' => $briefs->pluck('topic_name')->all(),
        'concepts' => $briefs->pluck('concept_names')->filter()->implode(' | ') ?: null,
        'file_title' => $a->title,
        'printed_caption' => $a->source_system === 'ncert' ? $a->caption : null,
    ];
    if ($a->source_system === 'ncert') {
        // The textbook chapter title and figure number are in the keywords the importer wrote.
        $item['textbook_note'] = $a->long_description;
    }
    $items[] = $item;
}

foreach (array_chunk($items, $size) as $i => $chunk) {
    file_put_contents(sprintf('%s/batch_%02d.json', $out, $i + 1), json_encode($chunk, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
printf("%d pictures exported into %d batch(es) of up to %d -> %s\n", count($items), (int) ceil(count($items) / $size), $size, $out);
echo 'by source: ' . json_encode(array_count_values(array_column($items, 'source'))) . "\n";
