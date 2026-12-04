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
    public const VERSION = 3; // 3: the paper is drawn from the Question Master (AssessmentPaperBuilder) instead of written by a model

    public const MARKER = 'data-assessment-version="' . self::VERSION . '"';

    private const TIERS = [
        'remember' => ['Tier 1', 'Foundational Recall', 'Remember', 2],
        'understand' => ['Tier 2', 'Conceptual Explanation', 'Understand', 2],
        'apply' => ['Tier 3', 'Scenario-Based Application', 'Apply', 2],
        'analyze' => ['Tier 4', 'Analytical Diagnosis', 'Analyze', 1],
        'evaluate' => ['Tier 5', 'Critical Evaluation & Reflection', 'Evaluate', 1],
    ];

    /** @var array<string,list<array{question:string,marks:int,answer:string,marking_points:list<string>}>> the paper of the last successful write() */
    private array $paper = [];

    /**
     * The validated questions of the last write(), in paper order, so the caller can file them in the Question Bank too.
     *
     * @return list<array{question:string,marks:int,answer:string,marking_points:list<string>,bloom:string,tier:string}>
     */
    public function questions(): array
    {
        $out = [];
        foreach (self::TIERS as $key => [$tier, $label, $bloom]) {
            foreach ($this->paper[$key] ?? [] as $q) {
                $out[] = $q + ['bloom' => $bloom, 'tier' => $tier];
            }
        }

        return $out;
    }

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
        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $prompt]];

        // One model call, reported to the observer so the screen can say "calling Gemini" while it is really waiting on it.
        $ask = function (callable $call) use ($ctx, $teachingApproach): string {
            $this->observer?->__invoke('before');
            try {
                $reply = (string) $call();
                $this->paper = $this->validate($this->extractJson($reply));
            } finally {
                $this->observer?->__invoke('after');
            }

            return $this->render($ctx, $teachingApproach, $this->paper);
        };

        $lastError = 'The model could not write the assessment.';
        // The whole run is bounded: a provider that times out (120 s a call) must not keep one assessment running for many minutes.
        $deadline = time() + self::MAX_SECONDS;

        for ($pass = 0; $pass < 3 && time() < $deadline; $pass++) {
            $transient = false;

            // 1. The models configured for this school, in order. (Key rotation across the centralized Gemini keys happens inside the client.)
            foreach ($clients as $gemini) {
                if (time() >= $deadline) {
                    break 2;
                }
                try {
                    return $ask(fn () => (new GeminiCompleter($gemini['client'], 120))->complete($system, $prompt, 8000));
                } catch (Throwable $e) {
                    $lastError = $e->getMessage();
                    $transient = $transient || self::isTransient($lastError);
                    Log::warning('Chapter assessment generation failed', ['chapter_id' => $ctx['chapter_id'] ?? null, 'model' => $gemini['model'] ?? null, 'pass' => $pass + 1, 'kind' => self::failureKind($lastError), 'error' => $lastError]);
                }
            }

            // 2. Those failed. Unless the failure is a malformed paper (another model may do better) or a retired/refused model, the
            // platform's lighter sibling models (GEMINI_FALLBACK_MODELS / the catalogue) are tried on the same keys.
            foreach (array_slice((array) config('ai.provider.gemini.fallback_models', []), 0, 2) as $alt) {
                if (time() >= $deadline || $clients === []) {
                    break;
                }
                try {
                    return $ask(fn () => $clients[0]['client']->chat($messages, $alt, 8000, null, false, 120));
                } catch (Throwable $e) {
                    $lastError = $e->getMessage();
                    $transient = $transient || self::isTransient($lastError);
                    Log::warning('Chapter assessment generation failed on a sibling model', ['chapter_id' => $ctx['chapter_id'] ?? null, 'model' => $alt, 'kind' => self::failureKind($lastError), 'error' => $lastError]);
                }
            }

            // 3. Only a temporary problem (busy, rate limit, timeout, a malformed paper) is worth waiting out and asking again.
            if (! $transient) {
                break;
            }
            sleep(min(5 * ($pass + 1), max(0, $deadline - time())));
        }

        throw new RuntimeException($lastError);
    }

    /** Seconds a whole assessment may spend asking models before it gives up and says why. */
    private const MAX_SECONDS = 420;

    /** Called with 'before' / 'after' around each model call (the tracked run's heartbeat). */
    public ?\Closure $observer = null;

    /** What went wrong with a model call, for the log and for deciding whether to wait: model_gone | rate_limited | busy | timeout | bad_key | invalid_paper | error. */
    public static function failureKind(string $message): string
    {
        $m = strtolower($message);

        return match (true) {
            str_contains($m, 'does not recognise the configured model'), str_contains($m, 'no longer available'), str_contains($m, '"code": 404') => 'model_gone',
            str_contains($m, 'rate limit'), str_contains($m, 'quota'), str_contains($m, '"code": 429') => 'rate_limited',
            str_contains($m, 'timed out'), str_contains($m, 'curl error 28') => 'timeout',
            str_contains($m, 'is busy at the provider'), str_contains($m, 'unavailable'), str_contains($m, '"code": 503') => 'busy',
            str_contains($m, 'rejected the configured credential'), str_contains($m, 'api key') => 'bad_key',
            str_contains($m, 'incomplete'), str_contains($m, 'not valid json'), str_contains($m, 'empty answer') => 'invalid_paper',
            default => 'error',
        };
    }

    /** True for a failure that time can fix. A retired model or a refused key will not get better by waiting. */
    public static function isTransient(string $message): bool
    {
        return in_array(self::failureKind($message), ['rate_limited', 'busy', 'timeout', 'invalid_paper'], true);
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
    public function render(array $ctx, string $teachingApproach, array $paper): string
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
