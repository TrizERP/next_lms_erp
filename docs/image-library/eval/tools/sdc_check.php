<?php
/*
 * Reads Commons' Structured Data (human-made `depicts` tags, P180) for every golden-set file and resolves them to Wikidata labels.
 *
 *   php docs/image-library/eval/tools/sdc_check.php <eval-dir>
 *
 * Exploratory, not one of the three pre-registered methods: it answers "how much of what we harvest carries an independent human
 * statement of what it shows?". Writes sdc.json (pair_id => depicts labels). Read-only, batched, one request at a time.
 */

$root = realpath(__DIR__ . '/../../../..');
$dir = rtrim($argv[1] ?? '', '/\\');
if (!is_file("$dir/golden_set.json")) {
    fwrite(STDERR, "usage: sdc_check.php <eval-dir>\n");
    exit(2);
}
chdir($root);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Http;

$ua = trim((string) config('pal_content.image.user_agent', '')) ?: 'EduERP-ImageLibrary/1.0 (+https://github.com/TrizERP/next_lms_erp; evaluation)';
$last = 0.0;
$get = function (string $url, array $params) use ($ua, &$last) {
    $wait = 1.3 - (microtime(true) - $last);
    if ($wait > 0) {
        usleep((int) ($wait * 1e6));
    }
    $last = microtime(true);
    for ($try = 0; $try < 3; $try++) {
        $r = Http::withUserAgent($ua)->timeout(40)->retry(0)->get($url, $params + ['format' => 'json', 'maxlag' => 5]);
        if ($r->status() === 429) {
            sleep(max(10, (int) $r->header('Retry-After')));
            continue;
        }

        return $r->successful() ? $r->json() : null;
    }

    return null;
};

$golden = json_decode(file_get_contents("$dir/golden_set.json"), true);
$byTitle = [];
foreach ($golden['pairs'] as $p) {
    $byTitle[$p['file_title']][] = $p['pair_id'];
}

// 1) Which Wikidata items does each file say it depicts?
// The structured-data answer carries no file title, so go through page ids: a file's MediaInfo entity is "M" + its page id.
$depicts = [];       // file title => [Q-ids]
foreach (array_chunk(array_keys($byTitle), 40) as $titles) {
    $pages = $get('https://commons.wikimedia.org/w/api.php', ['action' => 'query', 'titles' => implode('|', $titles), 'formatversion' => 2]);
    $mediaIds = [];   // "M123" => file title
    foreach (($pages['query']['pages'] ?? []) as $page) {
        if (!isset($page['missing']) && isset($page['pageid'])) {
            $mediaIds['M' . $page['pageid']] = $page['title'];
        }
    }
    if ($mediaIds === []) {
        continue;
    }
    $json = $get('https://commons.wikimedia.org/w/api.php', ['action' => 'wbgetentities', 'ids' => implode('|', array_keys($mediaIds)), 'props' => 'claims']);
    foreach (($json['entities'] ?? []) as $id => $entity) {
        $title = $mediaIds[$id] ?? null;
        if ($title === null) {
            continue;
        }
        $claims = $entity['statements'] ?? $entity['claims'] ?? [];
        $depicts[$title] = array_values(array_filter(array_map(fn ($s) => $s['mainsnak']['datavalue']['value']['id'] ?? null, $claims['P180'] ?? [])));
    }
}

// 2) Their English labels.
$qids = array_values(array_unique(array_merge(...array_values($depicts ?: [[]]))));
$labels = [];
foreach (array_chunk($qids, 45) as $chunk) {
    $json = $get('https://www.wikidata.org/w/api.php', ['action' => 'wbgetentities', 'ids' => implode('|', $chunk), 'props' => 'labels', 'languages' => 'en']);
    foreach (($json['entities'] ?? []) as $id => $e) {
        $labels[$id] = $e['labels']['en']['value'] ?? null;
    }
}

$out = [];
foreach ($byTitle as $title => $pairIds) {
    $names = array_values(array_filter(array_map(fn ($q) => $labels[$q] ?? null, $depicts[$title] ?? [])));
    foreach ($pairIds as $id) {
        $out[$id] = ['has_depicts' => $names !== [], 'depicts' => $names];
    }
}
file_put_contents("$dir/sdc.json", json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
$with = count(array_filter($out, fn ($r) => $r['has_depicts']));
printf("%d of %d golden-set pictures (%.0f%%) carry at least one human-made depicts tag\n", $with, count($out), 100 * $with / max(1, count($out)));
