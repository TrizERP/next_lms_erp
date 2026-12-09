<?php

namespace App\Services\VideoGeneration;

/**
 * Checks a video plan against the chapter's own sources BEFORE a teacher sees it. Pure and deterministic: no model call, no database.
 *
 * Checks (issue code):
 *   duplicate_scene / duplicate_concept   the same idea explained twice
 *   missing_concept / missing_outcome     something the chapter or curriculum requires is taught nowhere
 *   ungrounded_scene / ungrounded_quote   a teaching scene with no textbook sentence behind it
 *   unsupported_number                    a number spoken that is in no source text
 *   sequence                              concepts taught out of the textbook's order
 *   reading_level                         sentences too long for the standard
 *   bad_template / bad_params / no_animation / monotony   visual plan problems
 *   unsupported_visual                    the template is valid but the video engine cannot draw it: rendering is blocked
 *   timing                                a scene with no or far too much narration
 *   long_question                         a question too long to follow when spoken (warning)
 *   missing_outcome                       a required learning outcome that no scene is mapped to (error)
 *   math_error / too_many_scenes          a wrong written calculation; more scenes than the limit (errors)
 *   knowledge_check                       the number or the build of the knowledge checks (warnings; an answer index outside the options is an error)
 *   bad_item / item_order                 animation steps that name list items that do not exist or reveal a sequence out of order (warnings)
 *
 * severity: error = must be fixed before approval (the generator repairs these), warning = shown to the teacher, info = report only.
 */
class PlanValidator
{
    private const STOP = ['the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'is', 'are', 'was', 'were', 'it', 'its', 'that', 'this', 'these', 'those', 'for', 'with', 'as', 'by', 'at', 'from', 'be', 'can', 'we', 'you', 'they', 'their', 'our', 'your', 'not', 'but', 'so', 'if', 'then', 'than', 'how', 'what', 'why', 'which', 'who', 'do', 'does', 'will', 'has', 'have', 'had', 'into', 'about', 'also', 'when', 'there', 'one', 'more', 'some', 'any', 'all', 'each', 'every', 'only', 'just', 'like', 'let', 'us', 'now', 'here', 'because'];

    public function __construct(private readonly ChapterBrief $brief = new ChapterBrief())
    {
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $brief ChapterBrief::build()
     * @return array{issues:list<array<string,mixed>>,report:array<string,mixed>}
     */
    public function validate(array $plan, array $brief): array
    {
        $scenes = array_values((array) ($plan['scenes'] ?? []));
        $templates = (array) config('video_visuals.templates');
        $revisiting = (array) config('video_visuals.revisiting');
        $issues = [];
        $add = function (string $code, string $severity, ?string $scene, string $message, array $extra = []) use (&$issues) {
            $issues[] = ['code' => $code, 'severity' => $severity, 'scene' => $scene, 'message' => $message] + $extra;
        };

        $conceptById = [];
        foreach ($brief['concepts'] as $c) {
            $conceptById[$c['id']] = $c;
        }
        $truth = $this->brief->key($brief['textbook'] . ' ' . $brief['evidence_text']);

        // --- duplicates -----------------------------------------------------------------------------------------------------
        $taughtIn = [];
        foreach ($scenes as $i => $s) {
            $isRevisit = in_array($s['visual']['template'] ?? '', $revisiting, true);
            foreach ((array) ($s['concept_ids'] ?? []) as $cid) {
                if (!$isRevisit) {
                    $taughtIn[(int) $cid][] = $s['id'];
                }
            }
        }
        foreach ($taughtIn as $cid => $ids) {
            if (count($ids) > 1) {
                $add('duplicate_concept', 'error', $ids[1], 'The concept "' . ($conceptById[$cid]['name'] ?? $cid) . '" is taught in ' . count($ids) . ' scenes (' . implode(', ', $ids) . '). Teach it once.', ['concept_id' => $cid, 'scenes' => $ids]);
            }
        }
        $dupPairs = [];
        for ($i = 0; $i < count($scenes); $i++) {
            for ($j = $i + 1; $j < count($scenes); $j++) {
                if (in_array($scenes[$i]['visual']['template'] ?? '', $revisiting, true) || in_array($scenes[$j]['visual']['template'] ?? '', $revisiting, true)) {
                    continue;
                }
                $sim = $this->jaccard($this->contentWords($scenes[$i]['narration'] ?? ''), $this->contentWords($scenes[$j]['narration'] ?? ''));
                if ($sim >= 0.42) {
                    $dupPairs[] = [$scenes[$i]['id'], $scenes[$j]['id'], round($sim, 2)];
                    $add('duplicate_scene', 'error', $scenes[$j]['id'], 'Scenes ' . $scenes[$i]['id'] . ' and ' . $scenes[$j]['id'] . ' repeat the same explanation (' . round($sim * 100) . '% of the same words).', ['scenes' => [$scenes[$i]['id'], $scenes[$j]['id']]]);
                }
            }
        }

        // --- coverage -------------------------------------------------------------------------------------------------------
        $covered = [];
        $outcomesCovered = [];
        foreach ($scenes as $s) {
            foreach ((array) ($s['concept_ids'] ?? []) as $cid) {
                $covered[(int) $cid] = true;
            }
            foreach ((array) ($s['outcome_codes'] ?? []) as $code) {
                $outcomesCovered[(string) $code] = true;
                // A code with a suffix ("C7.1-LO-7") counts for the outcome it extends ("C7.1").
                if (str_contains((string) $code, '-')) {
                    $outcomesCovered[explode('-', (string) $code, 2)[0]] = true;
                }
            }
        }
        $missingConcepts = [];
        foreach ($brief['concepts'] as $c) {
            if (!isset($covered[$c['id']])) {
                $missingConcepts[] = $c['id'];
                $add('missing_concept', 'error', null, 'The concept "' . $c['name'] . '" is not taught in any scene.', ['concept_id' => $c['id']]);
            }
        }
        // Only outcomes that belong to THIS chapter are mandatory; "uncertain" ones are reported for review and never block; others are not this chapter's.
        $missingOutcomes = [];
        $review = [];
        foreach ($brief['outcomes'] as $o) {
            $relevance = (string) ($o['relevance'] ?? 'relevant');
            if ($relevance === 'uncertain') {
                $review[] = ['code' => $o['code'], 'text' => mb_substr((string) ($o['text'] ?? ''), 0, 200), 'mapped' => isset($outcomesCovered[$o['code']]), 'score' => $o['score'] ?? null];
            }
            if ($relevance !== 'relevant') {
                continue;
            }
            if (!isset($outcomesCovered[$o['code']])) {
                $missingOutcomes[] = $o['code'];
                $add('missing_outcome', 'error', null, 'Learning outcome ' . $o['code'] . ' ("' . mb_substr((string) ($o['text'] ?? ''), 0, 160) . '") is not mapped to any scene. Map it to the scene that teaches it.', ['outcome' => $o['code']]);
            }
        }
        foreach ($scenes as $s) {
            foreach ((array) ($s['concept_ids'] ?? []) as $cid) {
                if (!isset($conceptById[(int) $cid])) {
                    $add('unknown_concept', 'error', $s['id'], 'Scene ' . $s['id'] . ' names a concept id (' . $cid . ') that is not in this chapter.', ['concept_id' => $cid]);
                }
            }
        }

        // --- grounding and facts --------------------------------------------------------------------------------------------
        $ungrounded = 0;
        foreach ($scenes as $s) {
            $needsSource = !in_array($s['visual']['template'] ?? '', $revisiting, true) && !empty($s['concept_ids']);
            $good = 0;
            foreach ((array) ($s['source_refs'] ?? []) as $ref) {
                if ($this->quoteFound((string) ($ref['quote'] ?? ''), $truth)) {
                    $good++;
                } else {
                    $add('ungrounded_quote', 'warning', $s['id'], 'Scene ' . $s['id'] . ' quotes text that is not in the textbook: "' . mb_substr((string) ($ref['quote'] ?? ''), 0, 70) . '".');
                }
            }
            if ($needsSource && $good === 0) {
                $ungrounded++;
                $add('ungrounded_scene', 'error', $s['id'], 'Scene ' . $s['id'] . ' has no textbook sentence behind it.');
            }
            foreach ($this->numbers($s['narration'] ?? '') as $n) {
                if (!preg_match('/(?<![0-9.])' . preg_quote($n, '/') . '(?![0-9])/', $brief['textbook'] . ' ' . $brief['evidence_text']) && !$this->illustrative((string) ($s['narration'] ?? ''), $n)) {
                    $add('unsupported_number', 'warning', $s['id'], 'Scene ' . $s['id'] . ' says the number ' . $n . ', which is not in the textbook text.', ['number' => $n]);
                }
            }
        }

        // --- sequence -------------------------------------------------------------------------------------------------------
        $orderOf = [];
        foreach ($brief['concepts'] as $idx => $c) {
            $orderOf[$c['id']] = $idx;
        }
        $maxSeen = -1;
        $outOfOrder = 0;
        foreach ($scenes as $s) {
            if (in_array($s['visual']['template'] ?? '', $revisiting, true)) {
                continue;
            }
            $idxs = array_values(array_filter(array_map(fn ($cid) => $orderOf[(int) $cid] ?? null, (array) ($s['concept_ids'] ?? [])), fn ($x) => $x !== null));
            if ($idxs === []) {
                continue;
            }
            if (min($idxs) < $maxSeen - 3) {
                $outOfOrder++;
                $add('sequence', 'error', $s['id'], 'Scene ' . $s['id'] . ' teaches an earlier part of the chapter after a later one. Follow the textbook order.');
            }
            $maxSeen = max($maxSeen, max($idxs));
        }

        // --- knowledge checks -----------------------------------------------------------------------------------------------
        $checkAt = [];
        foreach ($scenes as $i => $s) {
            if (($s['visual']['template'] ?? '') === 'knowledge_check') {
                $checkAt[] = $i;
            }
        }
        if (isset($brief['expected_checks']) && abs(count($checkAt) - (int) $brief['expected_checks']) > 1) {
            $add('knowledge_check', 'warning', null, 'The plan has ' . count($checkAt) . ' knowledge checks; about ' . (int) $brief['expected_checks'] . ' suit this chapter and video.');
        }
        foreach ($checkAt as $k => $i) {
            if ($i === 0 || $i === count($scenes) - 1 || ($k > 0 && $checkAt[$k - 1] === $i - 1)) {
                $add('knowledge_check', 'warning', $scenes[$i]['id'], 'The knowledge check in scene ' . $scenes[$i]['id'] . ' is first, last or right next to another one; place it after a topic cluster.');
            }
        }

        // --- reading level and timing ---------------------------------------------------------------------------------------
        $limit = (int) $brief['level']['avg_sentence_words'];
        $totalSeconds = 0.0;
        foreach ($scenes as $s) {
            $sentences = Narration::sentences($s['narration'] ?? '');
            $words = Narration::wordCount($s['narration'] ?? '');
            $totalSeconds += Narration::seconds($s['narration'] ?? '');
            if ($sentences === [] || $words < 20) {
                $add('timing', 'error', $s['id'], 'Scene ' . $s['id'] . ' has too little narration.');
                continue;
            }
            // The limit follows what the scene teaches (its narration budget); a plan from before budgets existed keeps the old 190.
            $budget = (array) ($s['narration_budget'] ?? []);
            $maxWords = (int) ($budget['max_words'] ?? 190);
            if ($words > $maxWords) {
                $add('timing', 'warning', $s['id'], 'Scene ' . $s['id'] . ' is long (' . $words . ' words; about ' . $maxWords . ' suit what it teaches). Consider splitting it.');
            }
            if (isset($budget['max_sentences']) && count($sentences) > (int) $budget['max_sentences'] + 2) {
                $add('timing', 'warning', $s['id'], 'Scene ' . $s['id'] . ' has ' . count($sentences) . ' sentences; its budget is ' . $budget['min_sentences'] . ' to ' . $budget['max_sentences'] . '.');
            }
            foreach (NarrationSplitter::longQuestions((string) ($s['narration'] ?? '')) as $q) {
                $add('long_question', 'warning', $s['id'], 'Scene ' . $s['id'] . ' has a long question that is hard to follow when spoken: "' . mb_substr($q, 0, 80) . '...". Split it into shorter questions.');
            }
            $avg = $words / count($sentences);
            if ($avg > $limit + 2) {
                $add('reading_level', 'warning', $s['id'], 'Scene ' . $s['id'] . ' averages ' . round($avg) . ' words a sentence; about ' . $limit . ' suits standard ' . $brief['grade'] . '.', ['average' => round($avg, 1)]);
            }
        }

        // --- scene limit and calculations -----------------------------------------------------------------------------------
        $maxScenes = (int) config('video_generation.max_scenes', 40);
        if (count($scenes) > $maxScenes) {
            $add('too_many_scenes', 'error', null, 'The plan has ' . count($scenes) . ' scenes but the limit is ' . $maxScenes . '. Nothing was dropped: raise the scene limit (video_generation.max_scenes) or split the chapter into two videos.');
        }
        foreach ($this->mathIssues($scenes) as $i) {
            $issues[] = $i;
        }

        // --- visual plan and renderer ---------------------------------------------------------------------------------------
        $visual = $this->visuals($scenes);
        $pending = $visual['unsupported'];
        foreach ($visual['issues'] as $i) {
            $issues[] = $i;
        }

        $errors = count(array_filter($issues, fn ($i) => $i['severity'] === 'error'));
        $report = [
            'scenes' => count($scenes),
            'concepts_total' => count($brief['concepts']),
            'concepts_covered' => count($brief['concepts']) - count($missingConcepts),
            'missing_concepts' => $missingConcepts,
            'outcomes_total' => count(array_filter($brief['outcomes'], fn ($o) => ($o['relevance'] ?? 'relevant') === 'relevant')),
            'outcomes_covered' => count(array_filter($brief['outcomes'], fn ($o) => ($o['relevance'] ?? 'relevant') === 'relevant')) - count($missingOutcomes),
            'missing_outcomes' => $missingOutcomes,
            'outcomes_review' => $review,
            'outcomes_other_chapters' => count(array_filter($brief['outcomes'], fn ($o) => ($o['relevance'] ?? 'relevant') === 'other')),
            'duplicate_pairs' => $dupPairs,
            'duplicate_concepts' => count(array_filter($taughtIn, fn ($ids) => count($ids) > 1)),
            'ungrounded_scenes' => $ungrounded,
            'out_of_order_scenes' => $outOfOrder,
            'templates_used' => array_count_values(array_map(fn ($s) => (string) ($s['visual']['template'] ?? '?'), $scenes)),
            'renderer_pending' => $pending,
            'estimated_seconds' => (int) round($totalSeconds),
            'errors' => $errors,
            'warnings' => count(array_filter($issues, fn ($i) => $i['severity'] === 'warning')),
        ];

        return ['issues' => $issues, 'report' => $report];
    }

    /**
     * The visual half of the plan: known template, valid params, an animation sequence tied to real sentences, and a renderer that can draw
     * it. A template the engine cannot draw is an ERROR, never a quiet downgrade to a plain slide: this is also the gate before any render.
     *
     * @param list<array<string,mixed>> $scenes
     * @return array{issues:list<array<string,mixed>>,unsupported:array<string,int>}
     */
    public function visuals(array $scenes): array
    {
        $templates = (array) config('video_visuals.templates');
        $issues = [];
        $unsupported = [];
        $add = function (string $code, string $severity, ?string $scene, string $message, array $extra = []) use (&$issues) {
            $issues[] = ['code' => $code, 'severity' => $severity, 'scene' => $scene, 'message' => $message] + $extra;
        };
        foreach ($scenes as $s) {
            $t = (string) ($s['visual']['template'] ?? '');
            if (!isset($templates[$t])) {
                $add('bad_template', 'error', $s['id'], 'Scene ' . $s['id'] . ' uses the unknown visual "' . $t . '".');
                continue;
            }
            foreach ($this->missingParams($templates[$t]['params'], (array) ($s['visual']['params'] ?? [])) as $p) {
                $add('bad_params', 'error', $s['id'], 'Scene ' . $s['id'] . ' (' . $t . ') is missing or has an invalid "' . $p . '".', ['param' => $p]);
            }
            $count = count(Narration::sentences($s['narration'] ?? ''));
            $beats = (array) ($s['visual']['animation_sequence'] ?? []);
            // A scene with no animation steps is still drawn (its items are spread over the narration), so it is only a warning.
            if ($beats === []) {
                $add('no_animation', 'warning', $s['id'], 'Scene ' . $s['id'] . ' has no animation steps; its objects will appear evenly spaced instead of at the words that name them.');
            }
            foreach ($beats as $b) {
                if (!isset($b['at_sentence']) || (int) $b['at_sentence'] < 1 || (int) $b['at_sentence'] > max(1, $count)) {
                    $add('no_animation', 'error', $s['id'], 'Scene ' . $s['id'] . ' has an animation step that is not tied to one of its sentences.');
                    break;
                }
            }
            if (trim((string) ($s['visual']['description'] ?? '')) === '') {
                $add('no_animation', 'error', $s['id'], 'Scene ' . $s['id'] . ' has no visual description.');
            }
            foreach ($this->visualWarnings($s, $t, $beats, $count) as $w) {
                // A math_model the renderer cannot place draws nothing, so that one blocks; every other quality finding is advice.
                $add($w[0], $w[0] === 'bad_math_model' ? 'error' : 'warning', $s['id'], $w[1]);
            }
            if (!($templates[$t]['engine_ready'] ?? false)) {
                $unsupported[$t] = ($unsupported[$t] ?? 0) + 1;
                $add('unsupported_visual', 'error', $s['id'], 'Scene ' . $s['id'] . ' uses "' . $t . '", which the video engine cannot draw yet. Rendering is blocked until it is replaced or built.', ['template' => $t]);
            }
        }

        return ['issues' => $issues, 'unsupported' => $unsupported];
    }

    /**
     * Errors that stop a plan from being approved: every error left in the report. Kept in one place so the generator (which stores the
     * list with the plan) and the approve step agree on what "critical" means.
     *
     * @param list<array<string,mixed>> $issues
     * @return list<array<string,mixed>>
     */
    public static function critical(array $issues): array
    {
        return array_values(array_filter($issues, fn ($i) => ($i['severity'] ?? '') === 'error'));
    }

    /**
     * Arithmetic written out in a scene is recomputed: "12 × 3 = 36" is right, "12 × 3 = 38" is an error the model must fix. A chain such
     * as "2 + 3 × 4 = 14" is evaluated with the usual order of operations. Only digits are checked (no units, no words), so a sentence
     * that merely contains numbers and an equals sign is not misread; rounded results are allowed a 1% tolerance.
     *
     * @param list<array<string,mixed>> $scenes
     * @return list<array<string,mixed>>
     */
    public function mathIssues(array $scenes): array
    {
        $issues = [];
        foreach ($scenes as $s) {
            $texts = array_merge([(string) ($s['narration'] ?? '')], array_map('strval', (array) ($s['on_screen_text'] ?? [])), $this->flatStrings((array) ($s['visual']['params'] ?? [])));
            $seen = [];
            foreach ($texts as $text) {
                // Exact arithmetic: integers, decimals, fractions, negatives, percentages, brackets, powers and multi-step chains.
                foreach (MathExpression::equations($text) as $eq) {
                    if ($eq['ok'] || isset($seen[$eq['raw']])) {
                        continue;
                    }
                    $seen[$eq['raw']] = true;
                    $issues[] = ['code' => 'math_error', 'severity' => 'error', 'scene' => $s['id'], 'message' => 'Scene ' . $s['id'] . ' has a wrong calculation: "' . $eq['raw'] . '" (the left side works out to ' . $eq['lhs'] . ' and the right side to ' . $eq['rhs'] . '). Recompute it step by step and correct it everywhere it appears.'];
                }
            }
        }

        return $issues;
    }

    /** @return list<string> every string value inside nested params */
    private function flatStrings(array $v): array
    {
        $out = [];
        array_walk_recursive($v, function ($x) use (&$out) {
            if (is_string($x)) {
                $out[] = $x;
            }
        });

        return $out;
    }

    /**
     * Visual quality checks that only ever warn (the engine can still draw the scene): an animation cue that is an instruction instead of
     * something that appears, cues that do not follow the narration, more items than the engine lays out, a formula whose symbols are not
     * explained, and diagram labels the narration never says.
     *
     * @param array<string,mixed> $s
     * @param list<array<string,mixed>> $beats
     * @return list<array{0:string,1:string}>
     */
    private function visualWarnings(array $s, string $template, array $beats, int $sentenceCount): array
    {
        $out = [];
        $id = $s['id'];
        foreach ($beats as $b) {
            if (preg_match('/^\s*(show|display|present|add)\b|\b(slide|bullet|title card|text appears|on screen text)\b/i', (string) ($b['action'] ?? ''))) {
                $out[] = ['weak_animation', 'Scene ' . $id . ' has an animation cue that reads like a slide instruction ("' . mb_substr((string) $b['action'], 0, 50) . '"). Name what appears or changes instead.'];
                break;
            }
        }
        $at = array_values(array_unique(array_map(fn ($b) => (int) ($b['at_sentence'] ?? 0), $beats)));
        if ($sentenceCount >= 5 && count($at) < (int) ceil($sentenceCount / 3)) {
            $out[] = ['sparse_animation', 'Scene ' . $id . ' animates only ' . count($at) . ' of its ' . $sentenceCount . ' sentences; the visual would sit still while the narration goes on.'];
        }
        $params = (array) ($s['visual']['params'] ?? []);
        foreach ($params as $name => $v) {
            $list = is_array($v) && array_is_list($v) ? $v : (is_array($v) && isset($v['items']) ? (array) $v['items'] : null);
            if ($list !== null && count($list) > 6) {
                $out[] = ['engine_limits', 'Scene ' . $id . ' has ' . count($list) . ' items in "' . $name . '"; the engine lays out at most 6 clearly.'];
            }
        }
        foreach ($this->flatStrings($params) as $text) {
            if (mb_strlen($text) > 160) {
                $out[] = ['engine_limits', 'Scene ' . $id . ' has on-screen text of ' . mb_strlen($text) . ' characters, which will not fit; keep each item short.'];
                break;
            }
        }
        $onScreen = array_values(array_filter(array_map('strval', (array) ($s['on_screen_text'] ?? []))));
        if (count($onScreen) > 3) {
            $out[] = ['on_screen_text', 'Scene ' . $id . ' has ' . count($onScreen) . ' on-screen labels; use at most 3 and only what the picture needs.'];
        }
        foreach ($onScreen as $label) {
            if (Narration::wordCount($label) > 8) {
                $out[] = ['on_screen_text', 'Scene ' . $id . ' has an on-screen label of more than 8 words ("' . mb_substr($label, 0, 40) . '..."): that is a sentence, not a label.'];
                break;
            }
        }
        // math_model draws numbers, so every item label must be a plain number or fraction the renderer can place.
        if ($template === 'math_model') {
            $kind = (string) ($params['kind'] ?? '');
            if (!in_array($kind, ['number_line', 'fraction_bar'], true)) {
                $out[] = ['bad_math_model', 'Scene ' . $id . ' (math_model) needs kind "number_line" or "fraction_bar".'];
            }
            foreach ((array) ($params['items'] ?? []) as $it) {
                $label = is_array($it) ? (string) ($it['label'] ?? '') : (string) $it;
                $v = MathExpression::evaluate($label);
                if ($v === null || !preg_match('/^[-+−]?\s*\d+(?:\.\d+)?(?:\s*\/\s*\d+)?$/u', trim($label))) {
                    $out[] = ['bad_math_model', 'Scene ' . $id . ' has a math_model item "' . mb_substr($label, 0, 30) . '" that is not a plain number or fraction (write -3/4, 0.5 or 2).'];
                    break;
                }
                if ($kind === 'fraction_bar' && ($v[0] < 0 || $v[1] > 12 || $v[0] > 2 * $v[1])) {
                    $out[] = ['bad_math_model', 'Scene ' . $id . ' draws "' . $label . '" as a fraction bar, which shows positive fractions with a denominator up to 12 and at most two wholes.'];
                    break;
                }
            }
        }
        // Beats that name items: they must exist, and a sequence is revealed in its own order.
        $listName = ((array) config('video_visuals.item_lists'))[$template] ?? null;
        $listLen = $listName !== null ? count((array) ($params[$listName] ?? [])) : 0;
        $lastItem = -1;
        foreach ($beats as $b) {
            foreach ((array) ($b['items'] ?? []) as $it) {
                $it = (int) $it;
                if ($listName === null) {
                    $out[] = ['bad_item', 'Scene ' . $id . ' (' . $template . ') numbers items in an animation step, but this template has no item list; the numbers are ignored.'];
                    break 2;
                }
                if ($it > $listLen || ($it === 0 && $template !== 'cause_effect')) {
                    $out[] = ['bad_item', 'Scene ' . $id . ' names item ' . $it . ' but its "' . $listName . '" list has ' . $listLen . ' items.'];
                    break 2;
                }
                if (in_array($template, ['process_flow', 'cycle', 'timeline'], true) && $it < $lastItem) {
                    $out[] = ['item_order', 'Scene ' . $id . ' reveals step ' . $it . ' after step ' . $lastItem . '; a sequence is revealed in order.'];
                    break 2;
                }
                $lastItem = max($lastItem, $it);
            }
        }
        if ($template === 'knowledge_check') {
            $options = (array) ($params['options'] ?? []);
            $reveal = array_values(array_filter($beats, fn ($b) => ($b['reveal'] ?? false) === true));
            if (isset($params['answer_index']) && ((int) $params['answer_index'] < 0 || (int) $params['answer_index'] >= count($options))) {
                $out[] = ['bad_answer', 'Scene ' . $id . ' has an answer_index that is not one of its options.'];
            }
            if ($reveal === []) {
                $out[] = ['knowledge_check', 'Scene ' . $id . ' does not mark the sentence that gives the answer ("reveal": true), so the answer is shown at a default time instead of when it is spoken.'];
            } elseif ($sentenceCount >= 4 && (int) $reveal[0]['at_sentence'] < 3) {
                $out[] = ['knowledge_check', 'Scene ' . $id . ' reveals the answer at sentence ' . (int) $reveal[0]['at_sentence'] . ', before the learner has heard the options and had time to think.'];
            }
            if (trim((string) ($params['explanation'] ?? '')) === '') {
                $out[] = ['knowledge_check', 'Scene ' . $id . ' has no short explanation of why the answer is correct.'];
            }
        } elseif (array_filter($beats, fn ($b) => ($b['reveal'] ?? false) === true)) {
            $out[] = ['knowledge_check', 'Scene ' . $id . ' marks an answer reveal but is not a knowledge check; it is ignored.'];
        }
        $narration = $this->brief->key((string) ($s['narration'] ?? ''));
        if ($template === 'labeled_diagram') {
            foreach ((array) ($params['parts'] ?? []) as $p) {
                $label = $this->brief->key((string) ($p['label'] ?? ''));
                if ($label !== '' && !str_contains($narration, $label)) {
                    $out[] = ['unspoken_label', 'Scene ' . $id . ' labels "' . $p['label'] . '" in the diagram but the narration never says it.'];
                    break;
                }
            }
        }
        if ($template === 'equation_walkthrough') {
            $symbols = [];
            preg_match_all('/(?<![A-Za-z])[A-Za-z](?![A-Za-z])/', (string) ($params['expression'] ?? ''), $sym);
            foreach (array_unique($sym[0]) as $x) {
                $symbols[] = $x;
            }
            $labels = implode(' ', array_map(fn ($t) => (string) ($t['label'] ?? ''), (array) ($params['terms'] ?? [])));
            foreach ($symbols as $x) {
                if (!preg_match('/(?<![A-Za-z])' . preg_quote($x, '/') . '(?![A-Za-z])/', $labels)) {
                    $out[] = ['formula_terms', 'Scene ' . $id . ' uses the symbol "' . $x . '" in its formula but does not explain it in the terms.'];
                    break;
                }
            }
        }

        return $out;
    }

    /** True when every sentence that says $number (or the one before it) introduces it as an example, so it is illustrative and not a textbook fact. */
    private function illustrative(string $narration, string $number): bool
    {
        $marker = '/\b(for example|for instance|suppose|imagine|let us (take|say)|let\'s (take|say)|say we have|sample|consider)\b/i';
        $sentences = Narration::sentences($narration);
        $found = false;
        foreach ($sentences as $i => $sentence) {
            if (!preg_match('/(?<![0-9.])' . preg_quote($number, '/') . '(?![0-9])/', $sentence)) {
                continue;
            }
            $found = true;
            if (!preg_match($marker, $sentence) && !($i > 0 && preg_match($marker, $sentences[$i - 1]))) {
                return false;
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function contentWords(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^a-z0-9]+/', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            if (mb_strlen($w) > 3 && !in_array($w, self::STOP, true)) {
                $out[$w] = true;
            }
        }

        return array_keys($out);
    }

    /** @param list<string> $a @param list<string> $b */
    private function jaccard(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }

        return count(array_intersect($a, $b)) / count(array_unique(array_merge($a, $b)));
    }

    /** A quote counts as found when most of its 4-word runs appear in the source text (spelling and punctuation ignored). */
    private function quoteFound(string $quote, string $truthKey): bool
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

    /** @return list<string> digits as written (e.g. "9.8", "100"); single digits are ignored: they are usually counting words. */
    private function numbers(string $text): array
    {
        preg_match_all('/(?<![\w.])\d+(?:\.\d+)?(?![\w])/', $text, $m);

        return array_values(array_unique(array_filter($m[0], fn ($n) => mb_strlen($n) > 1)));
    }

    /** @return list<string> the params that are absent or of the wrong shape */
    private function missingParams(array $spec, array $params): array
    {
        $bad = [];
        foreach ($spec as $name => $type) {
            $optional = str_ends_with($type, '?');
            $type = rtrim($type, '?');
            $v = $params[$name] ?? null;
            $ok = match ($type) {
                'string' => is_string($v) && trim($v) !== '',
                'int' => is_int($v) || (is_string($v) && ctype_digit($v)),
                'bool' => is_bool($v),
                'list' => is_array($v) && count($v) >= 2 && count(array_filter($v, 'is_string')) === count($v),
                'pairs' => is_array($v) && count($v) >= 2 && count(array_filter($v, fn ($p) => is_array($p) && trim((string) ($p['label'] ?? '')) !== '')) === count($v),
                'side' => is_array($v) && trim((string) ($v['heading'] ?? '')) !== '' && is_array($v['items'] ?? null) && count($v['items']) >= 1,
                default => false,
            };
            if (!$ok && !($optional && ($v === null || $v === ''))) {
                $bad[] = $name;
            }
        }

        return $bad;
    }
}
