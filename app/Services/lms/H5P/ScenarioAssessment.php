<?php

namespace App\Services\lms\H5P;

/**
 * Rules for scoring and completing a scenario attempt. Pure PHP, unit tested with no database.
 *
 * Two things are kept apart on purpose (they answer different questions):
 *   exploration  how much of the picture has the learner covered? (hotspots whose requirements are met)
 *   assessment   how well did they answer? (correct / scored question blocks)
 * When a scenario has no scored question the assessment falls back to coverage, and says so (`basis`).
 *
 * Grading itself is InteractiveVideoAssessment: a block's block_type is the interaction_type it expects.
 */
class ScenarioAssessment
{
    public const MODES = ['exploration', 'assessment'];

    /** A block as the interactive-video grader wants it. */
    public static function asInteraction(array $block): array
    {
        return [
            'id' => $block['id'] ?? null,
            'interaction_type' => $block['block_type'] ?? null,
            'question' => $block['question'] ?? null,
            'options' => $block['options'] ?? null,
            'correct_answer' => $block['correct_answer'] ?? null,
        ];
    }

    public static function isScored(array $block): bool
    {
        return ScenarioHotspotContent::isQuestion($block['block_type'] ?? null)
            && InteractiveVideoAssessment::isScored(self::asInteraction($block));
    }

    public static function mode(?string $mode): string
    {
        return in_array($mode, self::MODES, true) ? $mode : 'exploration';
    }

    /**
     * A block as a learner may receive it BEFORE answering: no answer key, no answer-dependent feedback.
     * The hint is meant to be read first, so it stays.
     */
    public static function blockForLearner(array $block): array
    {
        // The learner is told THAT a block is scored (so progress can be drawn) but never what the answer is.
        $block['is_scored'] = self::isScored($block);
        unset($block['correct_answer'], $block['feedback_correct'], $block['feedback_incorrect']);

        return $block;
    }

    /** The block ids a learner has to deal with before a hotspot counts as done. */
    public static function requiredIds(array $point): array
    {
        $ids = [];
        foreach ((array) ($point['blocks'] ?? []) as $block) {
            if (! empty($block['is_required'])) {
                $ids[] = (int) $block['id'];
            }
        }

        return $ids;
    }

    /**
     * Whether a hotspot is complete.
     *
     * A content block is satisfied once it has been shown. A question block is satisfied once it has been
     * answered (right or wrong) -- in exploration the learner may keep retrying, but needs no more than one
     * attempt to move on. A hotspot with no blocks (a legacy hotspot: title + description) is complete once opened.
     *
     * @param  int[]  $viewed    block ids shown to the learner
     * @param  int[]  $answered  question block ids with a recorded answer
     */
    public static function pointComplete(array $point, array $viewed, array $answered, bool $opened): bool
    {
        $blocks = (array) ($point['blocks'] ?? []);
        if ($blocks === []) {
            return $opened;
        }
        $required = self::requiredIds($point);
        if ($required === []) {
            return $opened;
        }
        $byId = [];
        foreach ($blocks as $block) {
            $byId[(int) $block['id']] = $block;
        }
        foreach ($required as $id) {
            $isQuestion = ScenarioHotspotContent::isQuestion($byId[$id]['block_type'] ?? null) && self::isScored($byId[$id]);
            $done = $isQuestion ? in_array($id, $answered, true) : (in_array($id, $viewed, true) || in_array($id, $answered, true));
            if (! $done) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int,array>  $points    each with `id` and `blocks` (rows with id, block_type, correct_answer ...)
     * @param  array<int,bool>   $answers   block id => was the recorded answer correct
     * @param  int[]             $viewed    block ids shown
     * @param  int[]             $opened    point ids opened
     * @return array{
     *   exploration:array{done:int,total:int,percent:int,points:array<int,bool>},
     *   assessment:array{basis:string,scored:int,answered:int,correct:int,percent:?int,passed:?bool,complete:bool,missing:int[]}
     * }
     */
    public static function summarise(array $points, array $answers, array $viewed, array $opened, int $passPercentage = 0): array
    {
        $done = 0;
        $perPoint = [];
        $scoredBlocks = [];
        foreach ($points as $point) {
            $pid = (int) $point['id'];
            $complete = self::pointComplete($point, $viewed, array_keys($answers), in_array($pid, $opened, true));
            $perPoint[$pid] = $complete;
            $done += $complete ? 1 : 0;
            foreach ((array) ($point['blocks'] ?? []) as $block) {
                if (self::isScored($block)) {
                    $scoredBlocks[] = self::asInteraction($block);
                }
            }
        }
        $total = count($points);
        $coverage = $total > 0 ? (int) round($done / $total * 100) : 0;

        if ($scoredBlocks === []) {
            $percent = $total > 0 ? $coverage : null;

            return [
                'exploration' => ['done' => $done, 'total' => $total, 'percent' => $coverage, 'points' => $perPoint],
                'assessment' => [
                    'basis' => 'coverage',
                    'scored' => 0,
                    'answered' => 0,
                    'correct' => 0,
                    'percent' => $percent,
                    'passed' => $percent === null ? null : $percent >= $passPercentage,
                    'complete' => $total > 0 && $done === $total,
                    'missing' => [],
                ],
            ];
        }

        $sum = InteractiveVideoAssessment::summarise($scoredBlocks, $answers);

        return [
            'exploration' => ['done' => $done, 'total' => $total, 'percent' => $coverage, 'points' => $perPoint],
            'assessment' => [
                'basis' => 'questions',
                'scored' => $sum['scored'],
                'answered' => $sum['answered'],
                'correct' => $sum['correct'],
                'percent' => $sum['percent'],
                'passed' => $sum['percent'] === null ? null : $sum['percent'] >= $passPercentage,
                // An assessment is finished when every scored question is answered AND every hotspot is complete.
                'complete' => $sum['complete'] && $total > 0 && $done === $total,
                'missing' => $sum['missing'],
            ],
        ];
    }

    /** Whether another attempt may start. max 0 means unlimited. */
    public static function mayStartAttempt(string $mode, int $maxAttempts, int $attemptsUsed, bool $isKnownAttempt): bool
    {
        if ($mode !== 'assessment' || $maxAttempts <= 0 || $isKnownAttempt) {
            return true;
        }

        return $attemptsUsed < $maxAttempts;
    }

    /**
     * What the answer endpoint may reveal after a submission.
     * Exploration: the key and per-blank marks, so the learner can see and retry.
     * Assessment: only right/wrong and per-blank marks -- the key stays hidden until the attempt is complete,
     * otherwise a retry would just be a lookup.
     *
     * @return array{reveal_key:bool}
     */
    public static function revealPolicy(string $mode, bool $attemptComplete): array
    {
        return ['reveal_key' => $mode !== 'assessment' || $attemptComplete];
    }

    /** Per-blank / per-pair marks for a typed answer, or null for the other kinds. */
    public static function details(array $block, mixed $answer): ?array
    {
        if (! in_array($block['block_type'] ?? null, InteractiveVideoAssessment::TYPED_TYPES, true)) {
            return null;
        }

        return InteractiveVideoAssessment::gradeTyped(self::asInteraction($block), $answer)['details'] ?? null;
    }
}
