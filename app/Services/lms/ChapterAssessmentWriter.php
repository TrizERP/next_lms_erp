<?php

namespace App\Services\Lms;

use App\Services\StudyDeck\ExtractsJson;
use App\Services\StudyDeck\GeminiCompleter;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Writes the questions and marking scheme of a Chapter Assessment for ONE chapter.
 *
 * The questions come from the model, grounded in the chapter's own name, description and concepts, across the five Bloom
 * tiers. Nothing is stored here and nothing fabricated is returned: when the model cannot produce a valid paper this
 * throws, so the caller stores nothing instead of filing a generic paper under the chapter.
 */
class ChapterAssessmentWriter
{
    use ExtractsJson;

    /** Bump when the stored markup changes; a stored paper with another version is rewritten in place. */
    public const VERSION = 2;

    public const MARKER = 'data-assessment-version="' . self::VERSION . '"';

    private const TIERS = [
        'remember' => ['Tier 1', 'Foundational Recall', 'Remember', 2],
        'understand' => ['Tier 2', 'Conceptual Explanation', 'Understand', 2],
        'apply' => ['Tier 3', 'Scenario-Based Application', 'Apply', 2],
        'analyze' => ['Tier 4', 'Analytical Diagnosis', 'Analyze', 1],
        'evaluate' => ['Tier 5', 'Critical Evaluation & Reflection', 'Evaluate', 1],
    ];

    /**
     * @param array<string,mixed> $ctx PedagogicalContentBuilder::resolveEnrichedContext()
     * @return string the stored HTML body
     *
     * @throws RuntimeException when no model could write a valid paper
     */
    public function write(int $subInstituteId, array $ctx, string $teachingApproach): string
    {
        $clients = app(TeachLearnBranchingService::class)->geminiClients($subInstituteId);
        $prompt = $this->prompt($ctx, $teachingApproach);
        $system = 'You are an experienced school examiner. Reply with one JSON object only, no prose, no code fences.';

        $lastError = 'The model could not write the assessment.';
        foreach ($clients as $gemini) {
            try {
                $reply = (new GeminiCompleter($gemini['client'], 120))->complete($system, $prompt, 8000);
                $paper = $this->validate($this->extractJson($reply));

                return $this->render($ctx, $teachingApproach, $paper);
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                Log::warning('Chapter assessment generation failed', ['chapter_id' => $ctx['chapter_id'] ?? null, 'model' => $gemini['model'] ?? null, 'error' => $lastError]);
            }
        }

        throw new RuntimeException($lastError);
    }

    /** @param array<string,mixed> $ctx */
    private function prompt(array $ctx, string $teachingApproach): string
    {
        $concepts = [];
        foreach (array_slice((array) ($ctx['concepts'] ?? []), 0, 14) as $c) {
            $name = trim((string) ($c['name'] ?? ''));
            if ($name !== '') {
                $desc = trim((string) ($c['description'] ?? ''));
                $concepts[] = '- ' . $name . ($desc !== '' ? ': ' . mb_substr($desc, 0, 200) : '');
            }
        }
        $desc = trim(strip_tags((string) \Illuminate\Support\Facades\DB::table('chapter_master')->where('id', (int) ($ctx['chapter_id'] ?? 0))->value('chapter_desc')));

        return "Write a chapter assessment for Standard {$ctx['standard_name']}, subject {$ctx['subject_name']}, chapter \"{$ctx['chapter_name']}\".\n"
            . ($desc !== '' ? 'Chapter description: ' . mb_substr($desc, 0, 600) . "\n" : '')
            . ($concepts !== [] ? "Concepts taught in this chapter:\n" . implode("\n", $concepts) . "\n" : '')
            . "Teaching approach used in class: {$teachingApproach}.\n\n"
            . "Rules: every question must be about THIS chapter's subject matter only and suit the grade. Questions must be self-contained.\n"
            . "Produce exactly: 2 questions for tier \"remember\", 2 for \"understand\", 2 for \"apply\", 1 for \"analyze\", 1 for \"evaluate\" (8 in all).\n"
            . "Each question has: \"question\" (text), \"marks\" (integer 1-4), \"answer\" (the model answer), \"marking_points\" (array of 2-4 short strings that say where the marks go).\n"
            . "Return JSON of this shape: {\"tiers\":{\"remember\":[{...}],\"understand\":[{...}],\"apply\":[{...}],\"analyze\":[{...}],\"evaluate\":[{...}]}}";
    }

    /**
     * @param array<string,mixed> $json
     * @return array<string,list<array{question:string,marks:int,answer:string,marking_points:list<string>}>>
     */
    private function validate(array $json): array
    {
        $tiers = $json['tiers'] ?? $json;
        $paper = [];
        $total = 0;
        foreach (array_keys(self::TIERS) as $key) {
            $paper[$key] = [];
            foreach ((array) ($tiers[$key] ?? []) as $q) {
                $text = trim((string) ($q['question'] ?? ''));
                $answer = trim((string) ($q['answer'] ?? ''));
                if (mb_strlen($text) < 15 || $answer === '') {
                    continue;
                }
                $points = array_values(array_filter(array_map(fn ($p) => trim((string) $p), (array) ($q['marking_points'] ?? [])), fn ($p) => $p !== ''));
                $paper[$key][] = [
                    'question' => $text,
                    'marks' => max(1, min(4, (int) ($q['marks'] ?? 2))),
                    'answer' => $answer,
                    'marking_points' => array_slice($points, 0, 4),
                ];
                $total++;
            }
        }
        $tiersFilled = count(array_filter($paper));
        if ($total < 6 || $tiersFilled < 4) {
            throw new RuntimeException("The model's paper was incomplete ({$total} usable questions in {$tiersFilled} tiers).");
        }

        return $paper;
    }

    /** @param array<string,list<array<string,mixed>>> $paper */
    private function render(array $ctx, string $teachingApproach, array $paper): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $chap = $e($ctx['chapter_name']);
        $total = 0;
        foreach ($paper as $qs) {
            foreach ($qs as $q) {
                $total += $q['marks'];
            }
        }

        $questions = '';
        $answers = '';
        $n = 0;
        foreach (self::TIERS as $key => [$tier, $label, $bloom]) {
            if (empty($paper[$key])) {
                continue;
            }
            $tierMarks = array_sum(array_column($paper[$key], 'marks'));
            $questions .= '<section class="bloom-tier" data-bloom="' . $key . '"><div class="tier-header"><span class="tier-badge">'
                . "{$tier} &bull; {$label} (Bloom Level: {$bloom})</span><span class=\"tier-marks\">[{$tierMarks} Marks Total]</span></div><ol class=\"question-list\" start=\"" . ($n + 1) . '">';
            foreach ($paper[$key] as $q) {
                $n++;
                $questions .= '<li><div class="question-title"><span>' . $e($q['question']) . '</span><span class="mark-tag">[' . $q['marks'] . ' Marks]</span></div></li>';
                $points = '';
                foreach ($q['marking_points'] as $p) {
                    $points .= '<li>' . $e($p) . '</li>';
                }
                $answers .= '<div class="answer-card"><div class="ans-header"><span class="ans-badge">Question ' . sprintf('%02d', $n) . " &bull; {$tier} ({$bloom})</span><span class=\"ans-marks\">[" . $q['marks'] . ' Marks]</span></div>'
                    . '<div class="ans-body"><p>' . nl2br($e($q['answer'])) . '</p>'
                    . ($points !== '' ? '<div class="marking-rubric-breakdown"><span class="rubric-tag">Mark Distribution:</span><ul>' . $points . '</ul></div>' : '')
                    . '</div></div>';
            }
            $questions .= '</ol></section>';
        }

        $style = '<style>.chapter-assessment-bank{font-family:system-ui,sans-serif;max-width:900px;margin:0 auto;padding:24px;color:#1f2937}'
            . '.chapter-assessment-bank .cover{border-bottom:3px solid #4f46e5;margin-bottom:16px}.chapter-assessment-bank .eyebrow{font-size:12px;color:#4f46e5;font-weight:700}'
            . '.chapter-assessment-bank .eyebrow-pill{float:right;font-size:12px;background:#eef2ff;padding:2px 10px;border-radius:99px}'
            . '.chapter-assessment-bank .bloom-tier{margin:18px 0}.chapter-assessment-bank .tier-header{display:flex;justify-content:space-between;background:#eef2ff;padding:8px 12px;border-radius:8px;font-weight:700}'
            . '.chapter-assessment-bank .question-title{display:flex;justify-content:space-between;gap:12px;margin:10px 0}.chapter-assessment-bank .mark-tag{font-weight:700;white-space:nowrap}'
            . '.chapter-assessment-bank .answer-card{border:1px solid #e5e7eb;border-radius:8px;padding:10px 14px;margin:10px 0}.chapter-assessment-bank .ans-header{display:flex;justify-content:space-between;font-weight:700}'
            . '.chapter-assessment-bank .rubric-tag{font-weight:700;font-size:12px}</style>';

        return $style . '<article class="chapter-assessment-bank" ' . self::MARKER . ' data-chapter="' . $chap . '" data-teaching-approach="' . $e($teachingApproach) . '">'
            . '<header class="cover"><div><span class="eyebrow">Standard ' . $e($ctx['standard_name']) . ' &bull; ' . $e($ctx['subject_name']) . ' &bull; Chapter Assessment</span>'
            . '<span class="eyebrow-pill">Max Marks: ' . $total . '</span></div><h2>' . $chap . ': Chapter Assessment</h2>'
            . '<p class="lede">Questions across five Bloom tiers, written from this chapter\'s own concepts, with a marking scheme.</p></header>'
            . '<div class="assessment-questions-container">' . $questions . '</div>'
            . '<section class="model-answer-section" data-block="model-answers"><h3>Official Marking Scheme</h3><p>Examiner key for teacher grading and student self-check.</p>'
            . '<div class="answer-cards-list">' . $answers . '</div></section></article>';
    }
}
