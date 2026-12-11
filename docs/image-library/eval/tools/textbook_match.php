<?php
/*
 * Textbook-caption matching: how well does a picture's own text resemble what the NCERT textbook says about the topic?
 *
 *   php docs/image-library/eval/tools/textbook_match.php <eval-dir>
 *
 * For each topic in the golden set it gathers, from the Std 10 textbook extractions (document_extractions, type "Chapter"):
 *   - the FIGURE CAPTIONS ("Figure 1.1 Burning of a magnesium ribbon in air...") that concern the topic, and
 *   - the topic's concept names and definitions (lms_concept; the definitions come from the textbook).
 * A picture's score is the best TF-IDF cosine between its text (Commons title, categories, description) and any of those.
 * `has_evidence` says whether the textbook gave anything to compare with at all. It often does not: many chapters carry no captions
 * in their extracted text, and the report must show that coverage, because a method that cannot see most topics cannot auto-list them.
 *
 * It also writes each topic's textbook VOCABULARY, which the OCR label check uses: a diagram whose labels are mostly words the textbook
 * never uses for this topic is the wrong diagram. (That catches an off-topic diagram. It cannot catch two labels swapped.)
 */

$root = realpath(__DIR__ . '/../../../..');
$dir = rtrim($argv[1] ?? '', '/\\');
if ($dir === '' || !is_file($dir . '/golden_set.json')) {
    fwrite(STDERR, "usage: textbook_match.php <eval-dir containing golden_set.json>\n");
    exit(2);
}
chdir($root);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const STOP = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'were', 'which', 'when', 'what', 'how', 'its', 'their', 'into', 'out', 'can', 'will', 'has', 'have', 'had', 'not', 'but', 'you', 'your', 'our', 'also', 'such', 'than', 'then', 'these', 'those', 'there', 'they', 'them', 'one', 'two', 'any', 'all', 'other', 'between', 'during', 'about', 'above', 'below', 'file', 'image', 'photo', 'photograph', 'picture', 'diagram', 'figure', 'fig', 'jpg', 'png', 'svg', 'commons', 'wikimedia', 'category'];

function tokens(string $text): array
{
    $out = [];
    foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [] as $w) {
        if (mb_strlen($w) < 3 || ctype_digit($w) || in_array($w, STOP, true)) {
            continue;
        }
        $w = match (true) {
            str_ends_with($w, 'ies') && mb_strlen($w) > 4 => mb_substr($w, 0, -3) . 'y',
            str_ends_with($w, 'ing') && mb_strlen($w) > 5 => mb_substr($w, 0, -3),
            str_ends_with($w, 'es') && mb_strlen($w) > 4 => mb_substr($w, 0, -2),
            str_ends_with($w, 'ed') && mb_strlen($w) > 4 => mb_substr($w, 0, -2),
            str_ends_with($w, 's') && !str_ends_with($w, 'ss') && mb_strlen($w) > 3 => mb_substr($w, 0, -1),
            default => $w,
        };
        $out[] = $w;
    }

    return $out;
}

/** @param array<int,array<string,int>> $docs term-frequency maps */
function idf(array $docs): array
{
    $df = [];
    foreach ($docs as $tf) {
        foreach (array_keys($tf) as $t) {
            $df[$t] = ($df[$t] ?? 0) + 1;
        }
    }
    $n = max(1, count($docs));
    $idf = [];
    foreach ($df as $t => $c) {
        $idf[$t] = log(1 + $n / $c);
    }

    return $idf;
}

function vector(array $tf, array $idf): array
{
    $v = [];
    foreach ($tf as $t => $c) {
        $v[$t] = (1 + log($c)) * ($idf[$t] ?? log(2));
    }

    return $v;
}

function cosine(array $a, array $b): float
{
    $dot = 0.0;
    foreach ($a as $t => $x) {
        $dot += $x * ($b[$t] ?? 0.0);
    }
    $na = sqrt(array_sum(array_map(fn ($x) => $x * $x, $a)));
    $nb = sqrt(array_sum(array_map(fn ($x) => $x * $x, $b)));

    return $na > 0 && $nb > 0 ? $dot / ($na * $nb) : 0.0;
}

$golden = json_decode(file_get_contents($dir . '/golden_set.json'), true);
$subjects = array_values(array_unique(array_column($golden['pairs'], 'subject_id')));

// Textbook text and figure captions per subject, from the Std 10 chapter extractions.
$books = [];
foreach ($subjects as $sid) {
    $books[$sid] = [];
    foreach (DB::table('document_extractions')->where('standard_id', 43)->where('subject_id', $sid)->where('document_type', 'Chapter')->get(['id', 'document_tittle', 'md_content']) as $row) {
        $md = mb_convert_encoding((string) $row->md_content, 'UTF-8', 'UTF-8');
        preg_match_all('/^\s*(?:\*\*)?\s*(Fig(?:ure)?\.?\s*\d+[\.\-]\d+[^\n]{0,160})/mi', $md, $m);
        $books[$sid][] = ['id' => $row->id, 'title' => $row->document_tittle, 'text' => $md, 'captions' => array_map('trim', $m[1])];
    }
}
$captionCount = [];
foreach ($books as $sid => $docs) {
    $captionCount[$sid] = ['chapters' => count($docs), 'with_captions' => count(array_filter($docs, fn ($d) => $d['captions'] !== [])), 'captions' => array_sum(array_map(fn ($d) => count($d['captions']), $docs))];
}

$topics = [];
foreach ($golden['topics'] as $t) {
    $sid = $t['subject_id'];
    $concepts = DB::table('lms_concept')->where('topic_id', $t['topic_id'])->get(['name', 'definition']);
    $topicWords = tokens($t['topic_name'] . ' ' . $concepts->pluck('name')->implode(' '));
    $topicSet = array_flip($topicWords);

    // Evidence 1: captions that concern the topic (share at least two of its words, or one when the topic is a single word).
    $need = count($topicSet) <= 2 ? 1 : 2;
    $captions = [];
    foreach ($books[$sid] ?? [] as $doc) {
        foreach ($doc['captions'] as $cap) {
            if (count(array_intersect_key($topicSet, array_flip(tokens($cap)))) >= $need) {
                $captions[] = $cap;
            }
        }
    }
    // Evidence 2: the concept names and the definitions the textbook gave them.
    $definitions = $concepts->map(fn ($c) => trim($c->name . '. ' . mb_substr((string) $c->definition, 0, 300)))->all();

    // Vocabulary for the label check: the topic and its concepts, plus the textbook chapters that actually discuss those concepts.
    $vocab = array_flip(array_merge($topicWords, tokens(implode(' ', $definitions))));
    $names = $concepts->pluck('name')->map(fn ($n) => mb_strtolower(trim($n)))->filter()->all();
    $scored = [];
    foreach ($books[$sid] ?? [] as $i => $doc) {
        $lower = mb_strtolower($doc['text']);
        $hits = 0;
        foreach ($names as $n) {
            $hits += str_contains($lower, $n) ? 1 : 0;
        }
        $scored[$i] = $hits;
    }
    arsort($scored);
    foreach (array_slice(array_keys(array_filter($scored)), 0, 2) as $i) {
        foreach (tokens($books[$sid][$i]['text']) as $w) {
            $vocab[$w] = true;
        }
    }

    $topics[$t['topic_id']] = ['captions' => $captions, 'definitions' => $definitions, 'vocab' => array_keys($vocab), 'concepts' => count($concepts)];
}

$out = [];
foreach ($golden['pairs'] as $p) {
    $tp = $topics[$p['topic_id']];
    $evidence = array_merge($tp['captions'], $tp['definitions']);
    $candidate = tokens($p['title'] . ' ' . implode(' ', (array) $p['keywords']) . ' ' . mb_substr((string) $p['description'], 0, 400));

    $best = 0.0;
    $bestText = null;
    if ($evidence !== [] && $candidate !== []) {
        $docs = array_map(fn ($e) => array_count_values(tokens($e)), $evidence);
        $cTf = array_count_values($candidate);
        $idf = idf([...$docs, $cTf]);
        $cVec = vector($cTf, $idf);
        foreach ($docs as $i => $tf) {
            $s = cosine($cVec, vector($tf, $idf));
            if ($s > $best) {
                [$best, $bestText] = [$s, $evidence[$i]];
            }
        }
    }
    $out[$p['pair_id']] = [
        'has_caption_evidence' => $tp['captions'] !== [],
        'has_evidence' => $evidence !== [],
        'score' => round($best, 4),
        'best_evidence' => $bestText !== null ? mb_substr($bestText, 0, 140) : null,
    ];
}

file_put_contents($dir . '/textbook_match.json', json_encode([
    'caption_coverage_by_subject' => $captionCount,
    'topics' => array_map(fn ($t) => ['n_captions' => count($t['captions']), 'n_concepts' => $t['concepts'], 'vocab' => $t['vocab']], $topics),
    'pairs' => $out,
], JSON_UNESCAPED_UNICODE));

$withCaption = count(array_filter($out, fn ($r) => $r['has_caption_evidence']));
printf("%d pairs scored; %d (%.0f%%) have an NCERT figure caption to compare with; %d have a concept definition at least\n", count($out), $withCaption, 100 * $withCaption / max(1, count($out)), count(array_filter($out, fn ($r) => $r['has_evidence'])));
foreach ($captionCount as $sid => $c) {
    printf("  subject %d: %d chapters, %d carry figure captions in their text (%d captions)\n", $sid, $c['chapters'], $c['with_captions'], $c['captions']);
}
