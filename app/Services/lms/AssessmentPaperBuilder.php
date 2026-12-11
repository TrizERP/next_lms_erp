<?php

namespace App\Services\Lms;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Draws the printable chapter Assessment paper FROM the Question Master, so the stored paper and the Question Bank can never disagree:
 * the paper holds questions that exist in `lms_question_master`, with the answers stored there. Nothing is written by a model here.
 *
 * It takes a few questions per Bloom level (config assessment_bank.paper_questions), preferring ones that read well on paper (the
 * drag-and-drop style formats need a screen and are left out), spreading them over different concepts, newest first.
 */
final class AssessmentPaperBuilder
{
    /** Formats that print as a question with an answer. */
    private const PAPER_FORMATS = ['mcq', 'true_false', 'fill_blank', 'numerical', 'very_short', 'short', 'long', 'case_study', 'assertion_reason'];

    /**
     * @return array<string,list<array{question:string,marks:int,answer:string,marking_points:list<string>}>> tier => questions, in ChapterAssessmentWriter's shape
     *
     * @throws RuntimeException when the bank has too few usable questions for a paper
     */
    public function build(int $chapterId): array
    {
        $want = (array) config('assessment_bank.paper_questions', ['remember' => 2, 'understand' => 2, 'apply' => 2, 'analyze' => 1, 'evaluate' => 1]);

        $query = DB::table('lms_question_master')
            ->where('chapter_id', $chapterId)->where('status', 1)->whereNotNull('g_bloom')
            ->where(fn ($q) => $q->whereNull('question_format_code')->orWhereIn('question_format_code', self::PAPER_FORMATS))
            ->orderByDesc('id')->limit(500);
        if (Schema::hasColumn('lms_question_master', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        $rows = $query->get(['id', 'concept_id', 'question_title', 'points', 'answer', 'g_bloom']);

        $options = DB::table('answer_master')->whereIn('question_id', $rows->pluck('id'))->orderBy('id')->get(['question_id', 'answer', 'correct_answer'])->groupBy('question_id');

        // tier => concept => questions (newest first)
        $byTier = [];
        foreach ($rows as $row) {
            $tier = $this->tier((string) $row->g_bloom);
            $built = $this->question($row, $options->get($row->id, collect()));
            if ($tier !== null && $built !== null) {
                $byTier[$tier][(int) $row->concept_id][] = $built;
            }
        }

        $paper = [];
        $used = [];
        foreach ($want as $tier => $count) {
            $paper[$tier] = $this->spread($byTier[$tier] ?? [], (int) $count);
            foreach ($paper[$tier] as $q) {
                $used[$q['question']] = true;
            }
        }

        // A tier the bank is thin on is made up from the others, so the paper still has its full size.
        $short = array_sum($want) - array_sum(array_map('count', $paper));
        if ($short > 0) {
            foreach ($byTier as $tier => $groups) {
                foreach ($this->spread($groups, $short + 8) as $q) {
                    if ($short > 0 && ! isset($used[$q['question']])) {
                        $paper[$tier][] = $q;
                        $used[$q['question']] = true;
                        $short--;
                    }
                }
            }
        }

        $total = array_sum(array_map('count', $paper));
        if ($total < 6 || count(array_filter($paper)) < 4) {
            throw new RuntimeException("The Question Master has too few suitable questions to make the paper ({$total} usable across " . count(array_filter($paper)) . ' Bloom levels).');
        }

        return $paper;
    }

    private function tier(string $bloom): ?string
    {
        $b = strtolower(trim($bloom));
        $b = $b === 'create' ? 'evaluate' : $b;

        return in_array($b, ['remember', 'understand', 'apply', 'analyze', 'evaluate'], true) ? $b : null;
    }

    /** One question as the paper prints it, or null when it has no answer to print. @return array{question:string,marks:int,answer:string,marking_points:list<string>}|null */
    private function question(object $row, \Illuminate\Support\Collection $options): ?array
    {
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $row->question_title), ENT_QUOTES, 'UTF-8')) ?? '');
        if (mb_strlen($text) < 8) {
            return null;
        }

        $answer = '';
        if ($options->isNotEmpty()) {
            $letters = range('A', 'Z');
            $lines = [];
            $correct = [];
            foreach ($options->values() as $i => $o) {
                $label = '(' . ($letters[$i] ?? $i + 1) . ') ' . trim((string) $o->answer);
                $lines[] = $label;
                if ((int) $o->correct_answer === 1) {
                    $correct[] = $label;
                }
            }
            $text .= ' ' . implode('  ', $lines);
            $answer = $correct === [] ? '' : 'Correct answer: ' . implode('; ', $correct);
        }

        if ($answer === '') {
            $answer = $this->readable($row->answer);
        }
        if ($answer === '') {
            return null;
        }

        return ['question' => $text, 'marks' => max(1, min(4, (int) $row->points)), 'answer' => $answer, 'marking_points' => []];
    }

    /** The model answer of a stored question: plain text, or the `expected_response` / `model_answer` / `answer` of a generated-question envelope. */
    private function readable(mixed $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return '';
        }
        $decoded = ($raw[0] === '{') ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return $raw;
        }
        foreach (['expected_response', 'model_answer', 'answer'] as $key) {
            if (isset($decoded[$key]) && is_string($decoded[$key]) && trim($decoded[$key]) !== '') {
                return trim($decoded[$key]);
            }
        }

        return '';
    }

    /**
     * Up to $count questions taken one from each concept in turn, so the paper covers different concepts.
     *
     * @param array<int,list<array<string,mixed>>> $groups concept => questions
     * @return list<array{question:string,marks:int,answer:string,marking_points:list<string>}>
     */
    private function spread(array $groups, int $count): array
    {
        $out = [];
        while (count($out) < $count && $groups !== []) {
            foreach ($groups as $concept => $list) {
                $out[] = array_shift($groups[$concept]);
                if ($groups[$concept] === []) {
                    unset($groups[$concept]);
                }
                if (count($out) >= $count) {
                    break;
                }
            }
        }

        return $out;
    }
}
