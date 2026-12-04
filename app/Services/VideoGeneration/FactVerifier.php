<?php

namespace App\Services\VideoGeneration;

use App\Services\StudyDeck\Contracts\Completer;
use App\Services\StudyDeck\ExtractsJson;

/**
 * Checks what the narration CLAIMS against what the textbook and Concept Intelligence actually say. Structural validation (every concept
 * mapped, a quote attached) is not accuracy, so this reads the claims themselves.
 *
 * Per scene the model lists the factual claims and examples in the narration and the visual parameters and judges each against the SOURCE ONLY
 * (the scene's textbook passages, the concepts' definitions, textbook evidence and examples). Then the checker does not trust the judgement
 * blindly: a claim marked "supported" must quote the source, and that quote must really be found in the textbook text, otherwise the claim is
 * downgraded to "unverified". Verdicts:
 *   supported   stated in (or directly entailed by) the source, with a quote that is found in it
 *   extension   an everyday example or analogy that is not in the source and makes no new factual claim about the concept
 *   unverified  marked supported but its quote is not in the source: a person must check it
 *   unsupported a factual statement the source does not contain, or contradicts
 *
 * It is a language-model check of a language-model script: it narrows what a teacher must look at, it does not replace the teacher.
 */
class FactVerifier
{
    use ExtractsJson;

    private const CHUNK = 4;

    /** @var array<string,list<array<string,mixed>>> claims by scene fingerprint, so a scene that did not change is never sent to the model twice */
    private array $checked = [];

    public function __construct(private readonly Completer $completer, private readonly ChapterBrief $brief = new ChapterBrief())
    {
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $brief ChapterBrief::build()
     * @return array<string,mixed>
     */
    public function verify(array $plan, array $brief): array
    {
        $byId = [];
        foreach ($brief['concepts'] as $c) {
            $byId[$c['id']] = $c;
        }
        $truth = $this->brief->key($brief['textbook'] . ' ' . $brief['evidence_text']);
        $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/u', $brief['textbook']) ?: []), fn ($p) => mb_strlen($p) > 40));

        $item = function (array $s) use ($byId, $paragraphs): array {
            $concepts = array_values(array_filter(array_map(fn ($id) => $byId[(int) $id] ?? null, (array) ($s['concept_ids'] ?? []))));

            return [
                'id' => $s['id'], 'narration' => $s['narration'],
                'visual_content' => $s['visual']['params'] ?? [],
                'concepts' => array_map(fn ($c) => ['name' => $c['name'], 'definition' => $c['definition'], 'textbook_evidence' => $c['evidence'], 'examples_in_concept_intelligence' => $c['examples']], $concepts),
                'textbook_passages' => $this->passages($paragraphs, (string) $s['narration'] . ' ' . implode(' ', array_column($concepts, 'name'))),
            ];
        };

        // Only scenes whose text changed since the last check are sent; the plan is verified again after a claims repair and most scenes are untouched by it.
        $out = [];
        $pending = [];
        foreach ($plan['scenes'] as $s) {
            $memo = $this->checked[$this->fingerprint($s)] ?? null;
            if ($memo !== null) {
                $out[$s['id']] = $memo;
            } else {
                $pending[] = $s;
            }
        }
        foreach (array_chunk($pending, self::CHUNK) as $chunk) {
            foreach ($this->ask(array_map($item, $chunk)) as $id => $claims) {
                $out[$id] = $claims;
            }
        }
        // A scene the model skipped or answered with no claims is NOT clean: it is asked again on its own, and if it still comes back empty it
        // is reported as unchecked instead of passing silently.
        foreach ($plan['scenes'] as $s) {
            if (empty($out[$s['id']])) {
                $out[$s['id']] = $this->ask([$item($s)])[$s['id']] ?? [];
            }
            if (!empty($out[$s['id']])) {
                $this->checked[$this->fingerprint($s)] = $out[$s['id']];
            }
        }

        $scenes = [];
        $sum = ['claims' => 0, 'supported' => 0, 'extension' => 0, 'unverified' => 0, 'unsupported' => 0, 'scenes_with_issues' => 0, 'scenes_unchecked' => 0];
        foreach ($plan['scenes'] as $s) {
            $claims = [];
            foreach ($out[$s['id']] ?? [] as $c) {
                $verdict = in_array($c['verdict'] ?? '', ['supported', 'extension', 'unsupported'], true) ? $c['verdict'] : 'unverified';
                $source = is_string($c['source'] ?? null) ? trim($c['source']) : null;
                // The checker's own judgement is only believed when its quote is really in the textbook.
                if ($verdict === 'supported' && !$this->found((string) $source, $truth)) {
                    $verdict = 'unverified';
                }
                $claims[] = ['claim' => mb_substr((string) ($c['claim'] ?? ''), 0, 240), 'verdict' => $verdict, 'source' => $source ? mb_substr($source, 0, 300) : null, 'note' => mb_substr((string) ($c['note'] ?? ''), 0, 240)];
            }
            $counts = array_count_values(array_column($claims, 'verdict'));
            $scenes[$s['id']] = ['claims' => $claims, 'unsupported' => $counts['unsupported'] ?? 0, 'unverified' => $counts['unverified'] ?? 0, 'unchecked' => $claims === []];
            if ($claims === []) {
                $sum['scenes_unchecked']++;
            }
            foreach (['supported', 'extension', 'unverified', 'unsupported'] as $k) {
                $sum[$k] += $counts[$k] ?? 0;
            }
            $sum['claims'] += count($claims);
            if (($counts['unsupported'] ?? 0) + ($counts['unverified'] ?? 0) > 0) {
                $sum['scenes_with_issues']++;
            }
        }

        $limits = [
            'Claims were judged by a language model against the textbook text and Concept Intelligence; a "supported" verdict is kept only when its quote is found in the textbook. A teacher must still read the script.',
            'Concept Intelligence is itself generated from the textbook, so it was used as a second source, never as proof on its own.',
            'Everyday examples are marked "extension": they are not in the textbook, so they are checked for consistency, not for source support.',
        ];
        if (($brief['curriculum']['excerpt'] ?? '') === '') {
            $limits[] = 'The curriculum document had no passage that matches this chapter, so curriculum alignment rests on the learning-outcome codes only; no wording of the curriculum itself was checked.';
        }
        $limits[] = 'Outcome mapping states which outcomes a scene is intended to serve; it does not prove a learner reaches them.';

        return ['scenes' => $scenes, 'summary' => $sum, 'limitations' => $limits, 'checked_at' => now()->toIso8601String()];
    }

    /** What the checker reads of a scene: narration, visual content and the concepts it teaches. A change to any of them is a new check. */
    private function fingerprint(array $scene): string
    {
        return md5(json_encode([$scene['narration'] ?? '', $scene['visual']['params'] ?? [], $scene['concept_ids'] ?? []], JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,list<array<string,mixed>>> claims by scene id
     */
    private function ask(array $items): array
    {
        $prompt = "Check the claims in these video scenes against the SOURCE given with each scene (textbook passages, concept definitions, textbook evidence). Use nothing else, not even what you know to be true.\n"
            . 'For each scene list every factual claim and every example in the narration and in visual_content (numbers, names, definitions, causes, comparisons, experiments, formulas). For each give a verdict: '
            . '"supported" (the source states it or directly entails it; give "source" = a sentence copied EXACTLY from the source), '
            . '"extension" (an everyday example, analogy, or illustrative sample numbers clearly chosen to demonstrate a textbook method without inventing false scientific claims), '
            . '"unsupported" (a factual claim or false textbook rule the source does not contain, or that contradicts it; say why in "note"). '
            . "Be strict: if the source does not say it, it is not supported. Every scene has at least one claim.\n"
            . 'Scenes: ' . json_encode($items, JSON_UNESCAPED_UNICODE) . "\n"
            . 'JSON: {"scenes":[{"id":"s1","claims":[{"claim":"short paraphrase","verdict":"supported|extension|unsupported","source":"exact quote or null","note":""}]}]}';
        $system = 'You are a careful science editor fact-checking an educational script against its textbook. Reply with one valid JSON object {"scenes":[...]} only, no markdown, no code fences.';
        try {
            $reply = $this->extractJsonSalvaging($this->completer->complete($system, $prompt, 14000));
        } catch (\RuntimeException) {
            if (count($items) > 1) {
                $out = [];
                foreach ($items as $single) {
                    $out += $this->ask([$single]);
                }

                return $out;
            }
            $reply = $this->extractJson($this->completer->complete($system, $prompt . "\nReply with compact valid JSON only.", 14000));
        }
        $rows = array_is_list($reply) ? $reply : (array) ($reply['scenes'] ?? []);
        $out = [];
        foreach ($rows as $r) {
            if (is_array($r) && isset($r['id'])) {
                $out[(string) $r['id']] = (array) ($r['claims'] ?? []);
            }
        }

        return $out;
    }

    /** @return list<array{id:string,severity:string,code:string,scene:string,message:string}> the claims a repair round should fix */
    public function issues(array $verification): array
    {
        $issues = [];
        foreach ($verification['scenes'] as $id => $v) {
            foreach ($v['claims'] as $c) {
                if ($c['verdict'] === 'unsupported') {
                    $issues[] = ['code' => 'unsupported_claim', 'severity' => 'error', 'scene' => (string) $id, 'message' => 'Scene ' . $id . ' says something the textbook does not support: "' . $c['claim'] . '"' . ($c['note'] ? ' (' . $c['note'] . ')' : '') . '. Remove it or replace it with what the textbook says.'];
                }
            }
        }

        return $issues;
    }

    /** The textbook paragraphs that share the most content words with the scene, within a size budget. */
    private function passages(array $paragraphs, string $text): array
    {
        $want = array_flip(array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower($text)) ?: [], fn ($w) => mb_strlen($w) > 4));
        $scored = [];
        foreach ($paragraphs as $i => $p) {
            $words = array_unique(preg_split('/[^a-z0-9]+/', mb_strtolower($p)) ?: []);
            $scored[$i] = count(array_intersect_key(array_flip($words), $want));
        }
        arsort($scored);
        $out = [];
        $size = 0;
        foreach (array_keys($scored) as $i) {
            if ($scored[$i] === 0 || $size > 3200) {
                break;
            }
            $out[] = mb_substr($paragraphs[$i], 0, 900);
            $size += mb_strlen($paragraphs[$i]);
        }

        return $out;
    }

    private function found(string $quote, string $truthKey): bool
    {
        $words = preg_split('/\s+/', $this->brief->key($quote), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) < 5) {
            return false;
        }
        $total = 0;
        $hit = 0;
        for ($i = 0; $i + 4 <= count($words); $i++) {
            $total++;
            if (str_contains($truthKey, implode(' ', array_slice($words, $i, 4)))) {
                $hit++;
            }
        }

        return $total > 0 && $hit / $total >= 0.7;
    }
}
