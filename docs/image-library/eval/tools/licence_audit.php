<?php
/*
 * Licence audit: checks a random sample of harvested Commons pictures against each file's OWN page and history, not the label we stored.
 *
 *   php docs/image-library/eval/tools/licence_audit.php <json-out-dir> [sample=50] [seed]
 *
 * LicenseGate trusts the licence label Commons shows. Commons does not warrant that label: uploaders mislabel other people's work.
 * So for each sampled file this reads, from Commons itself:
 *   - the CURRENT licence label and author, compared with what we stored (did it change after we harvested it?);
 *   - the page's own wikitext: does it say "own work" (self-declared) or give an external source, and has a human reviewed the
 *     licence ({{LicenseReview}} / Flickr review / OTRS-VRT permission)?;
 *   - maintenance categories that mean trouble (copyright violation, disputed, no permission, deletion request, "license review needed");
 *   - the edit history: any edit whose summary mentions copyright, permission, deletion or a licence change.
 * Verdicts: PASS (nothing against it), WATCH (provenance cannot be confirmed from the page), FAIL (a flag or a changed/missing licence).
 * Read-only: nothing is changed in the library. One request at a time, with a gap.
 */

$root = realpath(__DIR__ . '/../../../..');
$out = rtrim($argv[1] ?? '', '/\\');
$sample = (int) ($argv[2] ?? 50);
$seed = (int) ($argv[3] ?? 20261202);
if ($out === '') {
    fwrite(STDERR, "usage: licence_audit.php <json-out-dir> [sample] [seed]\n");
    exit(2);
}
chdir($root);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ImageLibrary\ImageAsset;
use Illuminate\Support\Facades\Http;

$ua = trim((string) config('pal_content.image.user_agent', '')) ?: 'EduERP-ImageLibrary/1.0 (+https://github.com/TrizERP/next_lms_erp; licence audit)';
$endpoint = (string) config('image_library.harvest.commons.endpoint');
$last = 0.0;
$api = function (array $params) use ($ua, $endpoint, &$last) {
    $wait = 1.3 - (microtime(true) - $last);
    if ($wait > 0) {
        usleep((int) ($wait * 1e6));
    }
    $last = microtime(true);
    for ($try = 0; $try < 3; $try++) {
        $r = Http::withUserAgent($ua)->timeout(40)->retry(0)->get($endpoint, $params + ['format' => 'json', 'formatversion' => 2, 'maxlag' => 5]);
        if ($r->status() === 429) {
            sleep(max(10, (int) $r->header('Retry-After')));
            continue;
        }

        return $r->successful() ? $r->json() : null;
    }

    return null;
};
$plain = fn ($h) => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $h), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

// A seeded random sample of what is actually in the library.
mt_srand($seed);
$ids = ImageAsset::where('source_system', 'commons')->orderBy('id')->pluck('id')->all();
for ($i = count($ids) - 1; $i > 0; $i--) {
    $j = mt_rand(0, $i);
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
}
$assets = ImageAsset::with('provenance')->whereIn('id', array_slice($ids, 0, $sample))->orderBy('id')->get();
echo $assets->count() . " files sampled of " . count($ids) . " harvested\n";

// 1) Current label, author, categories and wikitext for all of them in batched calls.
$live = [];
foreach (array_chunk($assets->pluck('source_asset_id')->all(), 20) as $titles) {
    $json = $api([
        'action' => 'query', 'titles' => implode('|', $titles),
        'prop' => 'imageinfo|categories|revisions', 'iiprop' => 'extmetadata', 'iiextmetadatafilter' => 'LicenseShortName|Artist|Credit|UsageTerms|Permission|AttributionRequired|Restrictions',
        'cllimit' => 'max', 'rvprop' => 'content', 'rvslots' => 'main',
    ]);
    foreach (($json['query']['pages'] ?? []) as $p) {
        $live[$p['title']] = $p;
    }
}

$troubleCategory = '/(copyright violation|copyvio|possibly unfree|disputed|no permission|no source|no author|deletion request|speedy|license review needed|licence review needed|unverified|dubious|not.?free|fair use)/i';
// Only language that means a COPYRIGHT PROBLEM was raised. Not "source" or "copyright" alone: those appear in routine edits.
$troubleHistory = '/(copyvio|copyright violation|possible copyvio|no permission|permission (?:missing|needed|pending|required)|speedy|deletion request|nominat\w+ for deletion|licen[sc]e (?:change|problem|issue|dispute|review needed|fix)|relicen[sc]|changed? (?:the )?licen[sc]e|disputed|not own work|stolen|vrt ticket|otrs ticket)/i';
// Routine edits that must never count: bots adding structured data, first-upload summaries that ARE the page markup, tool notes.
$routineHistory = '/(wbeditentity|structured data|\{\{\s*Information|^==|UploadWizard|Archiving source|^Uploaded|^Transferred from|^\{\{|^\|\s*\w+\s*=|bot\b|Cat-a-lot|HotCat|categor)/i';
$rows = [];

foreach ($assets as $a) {
    $title = $a->source_asset_id;
    $page = $live[$title] ?? null;
    $prov = $a->provenance;
    $row = ['asset_id' => $a->id, 'file' => $title, 'stored_licence' => $prov->license_code, 'stored_creator' => $prov->creator, 'tier' => $a->license_tier, 'flags' => [], 'notes' => []];

    if ($page === null || isset($page['missing'])) {
        $row['verdict'] = 'FAIL';
        $row['flags'][] = 'file page no longer exists on Commons (deleted or renamed)';
        $rows[] = $row;
        continue;
    }

    $meta = $page['imageinfo'][0]['extmetadata'] ?? [];
    $liveLicence = $plain($meta['LicenseShortName']['value'] ?? '');
    $liveArtist = $plain($meta['Artist']['value'] ?? '');
    $wikitext = (string) ($page['revisions'][0]['slots']['main']['content'] ?? '');
    $cats = array_map(fn ($c) => preg_replace('/^Category:/', '', $c['title']), $page['categories'] ?? []);
    $row['live_licence'] = $liveLicence;
    $row['live_creator'] = $liveArtist;

    // Did the label change since we stored it?
    $norm = fn ($s) => strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $s));
    if ($liveLicence === '') {
        $row['flags'][] = 'Commons now shows no licence label';
    } elseif ($norm($liveLicence) !== $norm($prov->license_code)) {
        $row['flags'][] = "licence label changed: stored '{$prov->license_code}', now '{$liveLicence}'";
    }
    if ($plain($meta['Restrictions']['value'] ?? '') !== '') {
        $row['flags'][] = 'Commons now lists a restriction: ' . $plain($meta['Restrictions']['value']);
    }

    // Provenance statements in the page's own text.
    $ownWork = (bool) preg_match('/\{\{\s*self\s*\||\|\s*source\s*=\s*\{\{\s*own work|\bown work\b/i', $wikitext);
    $humanReviewed = (bool) preg_match('/\{\{\s*(?:LicenseReview|Licensereview|Flickr-?review|Flickrreview|Review ?license|OTRS|VRT|PermissionTicket|Permission ?OTRS)/i', $wikitext)
        || (bool) preg_grep('/(flickr review passed|license review passed|licence review passed|OTRS|VRT permission)/i', $cats);
    $sourceLine = '';
    if (preg_match('/\|\s*source\s*=\s*(.+)/i', $wikitext, $m)) {
        $sourceLine = trim(mb_substr($m[1], 0, 140));
    }
    $oldPd = (bool) preg_match('/\{\{\s*(?:PD-old|PD-US|PD-Art|PD-scan|PD-because|PD-author|PD-Britannica|PD-USGov|PD-textlogo)/i', $wikitext);
    $row['provenance'] = $humanReviewed ? 'human-reviewed' : ($ownWork ? 'self-declared own work' : ($oldPd ? 'public-domain claim (age/government rationale)' : 'external source, not reviewed'));
    $row['source_line'] = $sourceLine;

    foreach ($cats as $c) {
        if (preg_match($troubleCategory, $c)) {
            $row['flags'][] = "maintenance category: {$c}";
        }
    }

    // Does the creator we credit match what Commons says now?
    if ($liveArtist !== '' && $prov->creator !== null && $norm($liveArtist) !== $norm($prov->creator) && !str_contains($norm($liveArtist), $norm($prov->creator)) && !str_contains($norm($prov->creator), $norm($liveArtist))) {
        $row['notes'][] = "creator differs: stored '{$prov->creator}', now '{$liveArtist}'";
    }

    // 2) The file's edit history: any summary that smells of a copyright problem.
    $hist = $api(['action' => 'query', 'titles' => $title, 'prop' => 'revisions', 'rvprop' => 'timestamp|user|comment', 'rvlimit' => 40]);
    $revs = $hist['query']['pages'][0]['revisions'] ?? [];
    $row['revisions'] = count($revs);
    foreach ($revs as $rev) {
        $comment = (string) ($rev['comment'] ?? '');
        if ($comment !== '' && !preg_match($routineHistory, $comment) && preg_match($troubleHistory, $comment)) {
            $row['notes'][] = 'history: "' . mb_substr($comment, 0, 90) . '" (' . substr((string) ($rev['timestamp'] ?? ''), 0, 10) . ')';
        }
    }

    // A third party's work claimed under a free licence with nobody having checked is exactly what an audit exists to catch.
    if ($row['provenance'] === 'external source, not reviewed') {
        $row['notes'][] = 'the page names an external source and no reviewer has confirmed the licence';
    }

    $row['verdict'] = $row['flags'] !== [] ? 'FAIL' : ($row['notes'] !== [] ? 'WATCH' : 'PASS');
    $rows[] = $row;
    printf("  %-5s #%d %s\n", $row['verdict'], $a->id, mb_strimwidth($title, 5, 62, '...'));
}

$counts = array_count_values(array_column($rows, 'verdict'));
$byProvenance = array_count_values(array_map(fn ($r) => $r['provenance'] ?? 'n/a', $rows));
file_put_contents($out . '/licence_audit.json', json_encode(['seed' => $seed, 'sampled' => count($rows), 'harvested' => count($ids), 'verdicts' => $counts, 'provenance' => $byProvenance, 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "\nverdicts: " . json_encode($counts) . "\nprovenance: " . json_encode($byProvenance) . "\n";
