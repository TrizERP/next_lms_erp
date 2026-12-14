<?php
/**
 * Prints what CurriculumStructureBuilder reads from engine JSON files. No database, no network.
 *   php tests/Support/curriculum-builder-probe.php path/to/engine.json [more.json ...]
 */
require __DIR__ . '/../../vendor/autoload.php';

use App\Services\Documents\Curriculum\CurriculumStructureBuilder;

foreach (array_slice($argv, 1) as $path) {
    $doc = json_decode((string) file_get_contents($path), true);
    $p = (new CurriculumStructureBuilder())->build($doc, basename($path, '.json') . '.pdf');
    $v = $p['validation'];
    echo "=== ", basename($path), "  method={$p['method']} chapters={$v['chapter_count']} ok=" . ($v['ok'] ? 'yes' : 'no')
        . " std=" . json_encode($p['document']['standard_number']) . " subj=" . json_encode($p['document']['subject_hint'], JSON_UNESCAPED_UNICODE)
        . " year=" . json_encode($p['document']['academic_year_label']) . "\n";
    foreach ($p['chapters'] as $c) {
        echo sprintf("  %2d %-8s unit=%-28s | %-46s periods=%-4s topics=%d src=%s\n", $c['printed_number'], (string) $c['part'], mb_substr((string) ($c['unit_name'] ?? ''), 0, 28), mb_substr($c['name'], 0, 46), json_encode($c['periods']), count($c['topics']), $c['source']);
    }
    if ($v['gaps'] || $v['issues'] || $v['duplicate_names']) {
        echo "  gaps=" . json_encode($v['gaps']) . " issues=" . json_encode($v['issues'], JSON_UNESCAPED_UNICODE) . " dups=" . json_encode($v['duplicate_names'], JSON_UNESCAPED_UNICODE) . "\n";
    }
}
