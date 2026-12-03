<?php
/*
 * Builds the evaluation's golden set: topic-picture pairs a grader will judge, plus what the system would have done with each.
 *
 *   php docs/image-library/eval/tools/build_golden.php <image-dir> <json-dir> [seed]
 *
 * For a stratified, seeded sample of Std 10 priority-1 topics it mirrors CommonsHarvester exactly (same search forms, same mapper,
 * same interleave + series rule) and keeps three kinds of pair:
 *   pick       what the harvester WOULD take (up to 3): measures precision@3.
 *   near_miss  files that passed every gate except relevance, closest first: measures what the rules wrongly drop.
 *   random     one other file from the retrieved pool: the "known-bad-ish" control, so graders do not see only the system's best.
 * Nothing is written to the library. It downloads at most ~6 pictures per topic, politely, to the image directory.
 *
 * Pair ids are shuffled, so an id says nothing about its role. The grader-facing sheet leaves out every system field.
 */

$root = realpath(__DIR__ . '/../../../..');
$imageDir = rtrim($argv[1] ?? '', '/\\');
$jsonDir = rtrim($argv[2] ?? '', '/\\');
$seed = (int) ($argv[3] ?? 20261202);
if ($imageDir === '' || $jsonDir === '') {
    fwrite(STDERR, "usage: build_golden.php <image-dir> <json-dir> [seed]\n");
    exit(2);
}
@mkdir($imageDir, 0777, true);
@mkdir($jsonDir, 0777, true);

chdir($root);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ImageLibrary\ImageTopicBrief;
use App\Services\ImageLibrary\Harvest\CommonsClient;
use App\Services\ImageLibrary\Harvest\CommonsFileMapper;
use App\Services\ImageLibrary\LicenseGate;

mt_srand($seed);
$cfg = (array) config('image_library.harvest.commons');
$cfg['max_width'] = 960;                    // a standard Commons thumbnail size, and enough to grade a diagram's labels
$client = new CommonsClient($cfg);
$mapper = new CommonsFileMapper(new LicenseGate(), $cfg);

// Stratified by subject. Quotas are what the review queue will contain most of: Science and the language/social subjects.
$quota = [3975 => 16, 3976 => 8, 4064 => 2, 4469 => 4, 4470 => 3, 4472 => 4, 5333 => 6, 3978 => 2, 4435 => 2, 3977 => 3, 4512 => 3];
$subjectNames = [3975 => 'Science', 3976 => 'Mathematics', 4064 => 'Social Science', 4469 => 'Social Sciences-2', 4470 => 'Social Sciences-3', 4472 => 'Economics', 5333 => 'Health and PE', 3978 => 'English', 4435 => 'English-2', 3977 => 'Hindi-A', 4512 => 'Hindi-B'];

$topics = [];
foreach ($quota as $subject => $n) {
    $ids = ImageTopicBrief::where('standard_id', 43)->where('subject_id', $subject)->where('priority', 1)->orderBy('topic_id')->pluck('topic_id')->all();
    for ($i = count($ids) - 1; $i > 0; $i--) {          // seeded Fisher-Yates
        $j = mt_rand(0, $i);
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    }
    foreach (array_slice($ids, 0, $n) as $k => $id) {
        $topics[] = ['topic_id' => $id, 'subject_id' => $subject, 'split' => $k % 2 === 0 ? 'dev' : 'heldout'];
    }
}
echo count($topics) . " topics sampled\n";

function interleave(array $lists): array
{
    $out = [];
    $seen = [];
    for ($i = 0, $longest = max([0, ...array_map('count', $lists)]); $i < $longest; $i++) {
        foreach ($lists as $list) {
            $c = $list[$i] ?? null;
            if ($c !== null && !isset($seen[$c['file_title']])) {
                $seen[$c['file_title']] = true;
                $out[] = $c;
            }
        }
    }

    return $out;
}

function saveJpeg(string $bytes, string $path, int $maxEdge = 900): ?array
{
    $im = @imagecreatefromstring($bytes);
    if ($im === false) {
        return null;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $scale = min(1.0, $maxEdge / max($w, $h));
    $nw = max(1, (int) round($w * $scale));
    $nh = max(1, (int) round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // a transparent diagram is graded on white, as on a slide
    imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagejpeg($dst, $path, 85);

    return ['width' => $w, 'height' => $h];
}

$pairs = [];
$topicRows = [];
$dropped = 0;

foreach ($topics as $t) {
    $brief = ImageTopicBrief::where('topic_id', $t['topic_id'])->first();
    $terms = array_slice(array_values(array_filter((array) $brief->visual_terms, 'strlen')), 0, 4);

    $pool = [];           // file_title => candidate passing every gate except relevance
    $accepted = [];       // term => candidates the relevance rule accepts for that term, best first
    foreach ($terms as $term) {
        $found = [];
        foreach ($mapper->queryForms($term) as $form) {
            $pages = $client->search($form, 30, 960);
            if ($pages === null) {
                if ($client->blocked()) {
                    fwrite(STDERR, "BLOCKED by Wikimedia: stopping\n");
                    exit(3);
                }
                continue;
            }
            foreach ($pages as $page) {
                $base = $mapper->map((array) $page, '');
                if (!$base['ok']) {
                    continue;
                }
                $pool[$base['candidate']['file_title']] ??= $base['candidate'];
                $mapped = $mapper->map((array) $page, $term);
                if ($mapped['ok']) {
                    $found[$mapped['candidate']['file_title']] ??= $mapped['candidate'];
                }
            }
            if (count($found) >= 6) {
                break;
            }
        }
        usort($found, fn ($a, $b) => $mapper->score($b) <=> $mapper->score($a));
        $accepted[$term] = array_values($found);
    }

    // What the harvester would pick: interleave across phrases, one picture per series, three.
    $picks = [];
    $series = [];
    foreach (interleave(array_values($accepted)) as $c) {
        $key = $mapper->seriesKey($c['title']);
        if ($key !== '' && isset($series[$key])) {
            continue;
        }
        $series[$key] = true;
        $picks[$c['file_title']] = $c;
        if (count($picks) >= 3) {
            break;
        }
    }

    $acceptedTitles = [];
    foreach ($accepted as $list) {
        foreach ($list as $c) {
            $acceptedTitles[$c['file_title']] = true;
        }
    }

    // Near misses: passed every gate but relevance, ranked by how close the best phrase came.
    $near = [];
    foreach ($pool as $title => $c) {
        if (isset($acceptedTitles[$title])) {
            continue;
        }
        $closest = 0.0;
        foreach ($terms as $term) {
            $r = $mapper->relevance($term, $c['title'] . ' ' . implode(' ', $c['keywords']), $c['description']);
            $closest = max($closest, $r['needed'] > 0 ? $r['hits'] / $r['needed'] : 0.0);
        }
        $near[$title] = $closest;
    }
    arsort($near);
    $nearTitles = array_slice(array_keys($near), 0, 2);

    // One control from what is left of the pool.
    $rest = array_values(array_diff(array_keys($pool), array_keys($picks), $nearTitles, array_keys($acceptedTitles)));
    $randomTitles = $rest === [] ? [] : [$rest[mt_rand(0, count($rest) - 1)]];

    $chosen = [];
    foreach ($picks as $title => $c) {
        $chosen[] = ['role' => 'pick', 'cand' => $c, 'rank' => count($chosen) + 1];
    }
    foreach ($nearTitles as $title) {
        $chosen[] = ['role' => 'near_miss', 'cand' => $pool[$title], 'rank' => null];
    }
    foreach ($randomTitles as $title) {
        $chosen[] = ['role' => 'random', 'cand' => $pool[$title], 'rank' => null];
    }

    $topicPairIds = [];
    foreach ($chosen as $item) {
        $c = $item['cand'];
        $dl = $client->download($c['download_url']);
        if ($dl === null) {
            $dropped++;
            if ($client->blocked()) {
                fwrite(STDERR, "BLOCKED by Wikimedia: stopping\n");
                exit(3);
            }
            continue;
        }
        $tmp = sprintf('%s/_tmp_%d.jpg', $imageDir, getmypid());
        $size = saveJpeg($dl['bytes'], $tmp);
        if ($size === null) {
            $dropped++;
            continue;
        }
        $pairs[] = [
            'tmp' => $tmp, 'bytes' => file_get_contents($tmp),
            'split' => $t['split'], 'subject_id' => $t['subject_id'], 'subject' => $subjectNames[$t['subject_id']],
            'topic_id' => $t['topic_id'], 'topic_name' => $brief->topic_name, 'concept_names' => $brief->concept_names,
            'role' => $item['role'], 'pick_rank' => $item['rank'],
            'file_title' => $c['file_title'], 'title' => $c['title'], 'description' => $c['description'], 'keywords' => $c['keywords'],
            'kind_hint' => $c['image_type_hint'], 'license' => $c['license_code'], 'creator' => $c['creator'], 'source_url' => $c['source_url'],
            'is_svg' => $c['is_svg'], 'label_lang' => $c['label_lang'], 'orig_w' => $size['width'], 'orig_h' => $size['height'],
            'title_hits' => $c['title_hits'], 'score' => round($mapper->score($c), 4),
        ];
        @unlink($tmp);
        $topicPairIds[] = count($pairs) - 1;
    }

    $topicRows[] = $t + [
        'topic_name' => $brief->topic_name, 'subject' => $subjectNames[$t['subject_id']],
        'retrieved_usable' => count($pool), 'system_accepted' => count($acceptedTitles), 'picked' => count($picks), 'pair_indexes' => $topicPairIds,
    ];
    printf("[%s] %-9s #%d %s: pool %d, accepted %d, pairs %d\n", $t['split'], mb_strimwidth($subjectNames[$t['subject_id']], 0, 9, ''), $t['topic_id'], mb_strimwidth($brief->topic_name, 0, 40, '...'), count($pool), count($acceptedTitles), count($topicPairIds));
}

// Shuffle so an id carries no information, then write the images and the two sheets.
$order = array_keys($pairs);
for ($i = count($order) - 1; $i > 0; $i--) {
    $j = mt_rand(0, $i);
    [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
}
$idOf = [];
$full = [];
$blind = [];
foreach ($order as $n => $index) {
    $id = sprintf('G%03d', $n + 1);
    $idOf[$index] = $id;
    $p = $pairs[$index];
    $path = $imageDir . '/' . $id . '.jpg';
    file_put_contents($path, $p['bytes']);
    unset($p['tmp'], $p['bytes']);
    $full[] = ['pair_id' => $id, 'image_path' => $path] + $p;
    $blind[] = [
        'pair_id' => $id, 'image_path' => $path, 'subject' => $p['subject'], 'topic' => $p['topic_name'],
        'concepts' => $p['concept_names'], 'commons_title' => $p['title'],
    ];
}
foreach ($topicRows as &$row) {
    $row['pair_ids'] = array_map(fn ($i) => $idOf[$i], $row['pair_indexes']);
    unset($row['pair_indexes']);
}
unset($row);

file_put_contents($jsonDir . '/golden_set.json', json_encode(['seed' => $seed, 'pairs' => $full, 'topics' => $topicRows, 'dropped_downloads' => $dropped], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
file_put_contents($jsonDir . '/grading_sheet.json', json_encode($blind, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

$byRole = array_count_values(array_column($full, 'role'));
$byKind = array_count_values(array_map(fn ($p) => $p['kind_hint'] ?? 'unknown', $full));
$bySplit = array_count_values(array_column($full, 'split'));
printf("\n%d pairs written (%d downloads dropped)\n  roles: %s\n  kinds: %s\n  split: %s\n", count($full), $dropped, json_encode($byRole), json_encode($byKind), json_encode($bySplit));
