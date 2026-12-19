<?php

namespace App\Services\AI\ExamAssessment;

use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\AI\Pipeline\SharedPipelineStore;
use App\Services\Lms\ChapterQuestionBankFiller;
use App\Services\Lms\ChapterTypeBatchGenerator;
use App\Services\Lms\ContentAgentService;
use App\Services\Mcp\McpRequestContext;
use App\Services\Mcp\QuestionPaperAssemblyService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Exam & Assessment — the agent workflow for the work a teacher does by hand to MAKE a question paper, in the order they do it:
 *
 *   look at what the Question Master holds for a chapter     → 1 Question Bank Reader
 *   add the questions that are missing (Add Question / AI)   → 2 Question Generator        (writes lms_question_master, after approval)
 *   pick the questions for the paper                         → 3 Paper Builder
 *   check the paper and save it in the Exam module           → 4 Paper Validator & Publisher (writes question_paper, after approval)
 *
 * It runs on the same engine and screen as the other module workflows. A run is for ONE chapter (no chapter: Agent 1 lists every chapter's
 * readiness and stops so a person can choose). Nothing is assumed from an earlier run: Agent 1 counts the table again every time, so a run that
 * stopped early (the generator's time allowance, a provider limit) is finished by the next one, which generates only what is still missing.
 *
 * The two writes are the two approvals. Agent 2 generates only when the run carries `approve_generation` equal to the number of questions its
 * plan shows; Agent 4 saves only when it carries `approve_publish` equal to the fingerprint of the paper it validated. Without them each agent
 * prepares its work, shows it, and the run stops there, saying what it is waiting for.
 *
 * The generator is the module's own (QuestionGenerationService through ChapterQuestionBankFiller: same formats, validation and tenant checks as
 * Add Question), on the AI provider configured in AI Providers. The paper is saved by QuestionPaperAssemblyService, the one routine behind the
 * confirmed `exam_assessment.create_question_paper` tool, so a paper made here and one made in the Teach/Learn builder are identical.
 */
class ExamAssessmentSequencePipeline extends ModuleAgentPipeline
{
    public const ROWS = 60;

    /** How long one run may keep starting generator calls: a web request must come back; the next run generates the rest. */
    public const GENERATE_SECONDS = 100;

    public const DEFAULT_QUESTIONS = 20;

    public const MAX_QUESTIONS = 100;

    public function module(): string
    {
        return 'exam_assessment';
    }

    public function auditModule(): string
    {
        return 'exam_assessment_sequence';
    }

    protected function persistAgentKey(): ?string
    {
        return 'k12_exam_assessment';
    }

    protected function optionKeys(): array
    {
        return ['persist', 'chapter_id', 'easy_pct', 'hard_pct', 'exam_type', 'paper_name', 'time_allowed', 'approve_generation', 'approve_publish', 'per_type', 'auto_approve'];
    }

    protected function auditRowCap(): int
    {
        return 200;
    }

    public function agents(): array
    {
        return [
            1 => [
                'order' => 1, 'name' => 'Question Bank Reader', 'agent_id' => 'agt_ea_bank_reader', 'gate_name' => 'Question bank evidence',
                'purpose' => 'Reads the chapter the way a teacher would before making papers: the school\'s Paper Types (the values of the Paper Type dropdown), the papers this chapter already has for each, the valid questions in the Question Master, and how many questions each paper type still lacks to reach 10.',
                'tasks' => ['Find the chapter, its standard and subject, and its concepts.', 'List every Paper Type of the school, read from the database (never fixed).', 'Find the papers of this standard and subject that are made only of this chapter\'s questions, and which Paper Type each is.', 'Set aside 10 unused valid questions for every Paper Type that has no paper yet, mixed by difficulty and concept, never giving one question to two papers.', 'Work out how many questions are still missing, and how many batches of 10 that is.', 'With no chapter chosen: list every chapter with its readiness.'],
                'tables' => ['chapter_master', 'lms_concept', 'lms_question_master', 'answer_master', 'question_paper'], 'graph' => [], 'tools' => [],
                'receives' => 'The chapter chosen on the screen, and the school and academic year from the signed-in session.',
                'produces' => 'For each Paper Type: its paper (if any), the questions required, available and still to generate.',
                'stored' => 'Nothing is written. One stored step record for this run.',
                'passes_to' => 'Agent 2 receives how many questions are missing; Agent 3 receives the questions set aside for each paper.',
                'validation' => ['The chapter belongs to the signed-in school', 'Paper types were found', 'No question is set aside for two papers', 'Missing questions can be filed under a concept of the chapter'],
                'safeguards' => ['Read-only', 'Every read is filtered to the signed-in school'],
            ],
            2 => [
                'order' => 2, 'name' => 'Question Generator', 'agent_id' => 'agt_ea_generator', 'gate_name' => 'Generated question validation',
                'purpose' => 'Generates only the questions the papers still lack, in batches of 10, one batch at a time, with the AI provider configured for the school, and stores them in the Question Master exactly as Add Question does. After every batch it checks what it stored and counts again.',
                'tasks' => ['Do nothing when every paper type already has its 10 questions.', 'Show the plan and wait for approval before writing anything.', 'Generate one batch of up to 10 in the question type the chapter has least of (the module\'s own generator: format validation, de-duplication, tenant checks).', 'Re-read every question the batch stored: stem, answer, options with a correct one, concept, difficulty, Bloom level, marks, and that it is filed under this chapter, subject and standard.', 'Count again from the database and continue with the next batch until nothing is missing. A question type the generator cannot make after two tries is skipped and reported.'],
                'tables' => ['lms_question_master', 'answer_master', 'lms_concept'], 'graph' => [], 'tools' => ['Question generator (AI Providers)'],
                'receives' => 'Agent 1\'s count of missing questions.',
                'produces' => 'New, validated questions in the Question Master, and counts of what was generated, rejected as duplicate or invalid, and still missing.',
                'stored' => 'lms_question_master and answer_master (the same tables Add Question writes).',
                'passes_to' => 'Agent 3 receives a chapter in which every paper type has its 10 questions.',
                'validation' => ['Approval matches the work', 'Every stored question belongs to this chapter, subject, standard and a concept of the chapter', 'Every stored question has a stem and an answer', 'Every option question has at least two options and a correct one'],
                'safeguards' => ['Writes only after the work was approved', 'Only the shortfall is generated', 'One run at a time per chapter', 'Stopping is safe: the next run counts again and continues'],
            ],
            3 => [
                'order' => 3, 'name' => 'Paper Builder', 'agent_id' => 'agt_ea_builder', 'gate_name' => 'Selection quality',
                'purpose' => 'Assembles one paper of exactly 10 questions for each Paper Type that has none, from the chapter\'s real questions, with no question used by two papers.',
                'tasks' => ['Read the chapter\'s valid questions again and the papers it already has.', 'For each Paper Type without a paper, take its 10 questions (easy and hard share from the requirements, spread over the concepts).', 'Count the marks, the difficulty spread and the concepts covered of each paper.', 'List every selected question under its paper.'],
                'tables' => ['lms_question_master', 'answer_master', 'question_paper'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 2\'s chapter in which every paper type has its questions.',
                'produces' => 'The papers assembled, each with its 10 questions, marks, difficulty spread and concept coverage.',
                'stored' => 'Nothing is written.',
                'passes_to' => 'Agent 4 receives the papers to validate and save.',
                'validation' => ['Every paper has exactly 10 questions', 'No question is used by two papers'],
                'safeguards' => ['Read-only', 'The same questions always give the same papers'],
            ],
            4 => [
                'order' => 4, 'name' => 'Paper Validator & Publisher', 'agent_id' => 'agt_ea_publisher', 'gate_name' => 'Paper validation and save',
                'purpose' => 'Validates each paper and, once approved, saves them in the Exam module (question_paper) as the paper builder does, then reads every one back.',
                'tasks' => ['Check each paper: question count, total marks, difficulty spread, duplicate questions, an identical paper already existing.', 'Show the papers and wait for approval before saving anything.', 'Save each paper with its Paper Type, standard, subject, name and time allowed, and make its PDF.', 'Read each saved paper back and confirm it matches what was approved.'],
                'tables' => ['question_paper', 'lms_question_master'], 'graph' => [], 'tools' => ['exam_assessment.create_question_paper'],
                'receives' => 'Agent 3\'s papers.',
                'produces' => 'One question paper per Paper Type in the Exam module.',
                'stored' => 'question_paper (shown under Exam → Question Paper); the PDF files.',
                'passes_to' => 'End of this chapter. The screen moves to the next chapter when more were chosen.',
                'validation' => ['Each paper has 10 questions and marks', 'Difficulty spread is accounted for', 'Approval matches the validated papers', 'Each saved paper reads back identical'],
                'safeguards' => ['Writes only after the validated papers were approved', 'An identical paper is never created twice', 'Papers are saved unscheduled: nothing is shown to students until a teacher schedules it'],
            ],
        ];
    }

    // ───────────────────────── scope & live state ─────────────────────────

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        if (! empty($options['academic_year'])) {
            return ['year' => (int) $options['academic_year'], 'source' => 'request'];
        }
        if ($base->academicYear) {
            return ['year' => (int) $base->academicYear, 'source' => 'session'];
        }
        $current = (int) app(ContentAgentService::class)->currentSyear($inst);

        return $current > 0
            ? ['year' => $current, 'source' => 'current_academic_year']
            : ['year' => null, 'source' => 'unresolved', 'error' => 'the current academic year of this school could not be found.'];
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        $scope = $this->resolveScope($inst, $base, $options);
        $papers = DB::table('question_paper')->where('sub_institute_id', $inst)->where(fn ($q) => $q->whereNull('exam_type')->orWhere('exam_type', '<>', 'PAL'));
        $row = $scope['year'] ? (clone $papers)->where('syear', $scope['year'])->selectRaw("COUNT(*) AS papers, SUM(ai_generated = '1') AS agent_made")->first() : null;

        $chapters = $this->chapterOptions($inst);
        $standards = [];
        foreach ($chapters as $c) {
            $standards[(int) $c['standard_id']] = $c['standard'];
        }

        return [
            'sub_institute_id' => $inst, 'academic_year' => $scope['year'], 'academic_year_source' => $scope['source'],
            'live' => $row ? ['papers' => (int) $row->papers, 'agent_made' => (int) $row->agent_made] : [],
            'knowledge_graph' => ['reachable' => null, 'note' => 'This pipeline does not use the Knowledge Graph.'],
            'defaults' => ['question_count' => self::DEFAULT_QUESTIONS, 'target' => (int) config('assessment_bank.target_per_chapter', 100)],
            'chapters' => $chapters,
            'standards_count' => count($standards),
            'exam_types' => $this->examTypes($inst),
            'recent_runs' => $this->recentRuns($inst),
            'queue' => $this->queueState($inst),
        ];
    }

    /** @return list<array<string,mixed>> every chapter of the school with its real question count, for the chapter picker */
    private function chapterOptions(int $inst): array
    {
        $chapters = DB::table('chapter_master')->where('sub_institute_id', $inst)->orderBy('standard_id')->orderBy('subject_id')->orderBy('id')->limit(3000)->get(['id', 'chapter_name', 'standard_id', 'subject_id']);
        if ($chapters->isEmpty()) {
            return [];
        }
        $valid = app(ChapterQuestionBankFiller::class)->validCountsForChapters($chapters->pluck('id')->all());
        $concepts = DB::table('lms_concept')->where('sub_institute_id', $inst)->selectRaw('chapter_id, COUNT(*) as n')->groupBy('chapter_id')->pluck('n', 'chapter_id');
        $lk = $this->lk();
        $target = (int) config('assessment_bank.target_per_chapter', 100);

        return $chapters->map(fn ($c) => [
            'id' => (int) $c->id, 'name' => (string) $c->chapter_name,
            'standard_id' => (int) $c->standard_id, 'standard' => $this->std($lk, $c->standard_id),
            'subject_id' => (int) $c->subject_id, 'subject' => $this->sub($lk, $c->subject_id),
            'valid' => (int) ($valid[$c->id] ?? 0), 'target' => $target, 'concepts' => (int) ($concepts[$c->id] ?? 0),
        ])->all();
    }

    /** @return list<string> */
    private function examTypes(int $inst): array
    {
        return app(QuestionPaperAssemblyService::class)->paperTypes($inst);
    }

    protected function execute(int $n, array $state, McpRequestContext $ctx): array
    {
        return match ($n) {
            1 => $this->agent1($state),
            2 => $this->agent2($state, $ctx),
            3 => $this->agent3($state),
            default => $this->agent4($state, $ctx),
        };
    }

    // ───────────────────────── helpers ─────────────────────────

    private function lk(): array
    {
        return [
            'standards' => DB::table('standard')->pluck('name', 'id')->all(),
            'subjects' => DB::table('subject')->pluck('subject_name', 'id')->all(),
        ];
    }

    private function std(array $lk, $id): string
    {
        $n = $lk['standards'][$id] ?? null;

        return $n === null ? "Standard #{$id}" : (preg_match('/^(std|standard)\b/i', (string) $n) ? (string) $n : 'Standard ' . $n);
    }

    private function sub(array $lk, $id): string
    {
        return $lk['subjects'][$id] ?? "Subject #{$id}";
    }

    private function cut(string $s, int $n = 140): string
    {
        $s = trim($s);

        return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1) . '…' : $s;
    }

    /** @return list<int> */
    private function ids(?string $csv): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $csv)), fn ($i) => $i > 0));
    }

    /** easy | medium | hard | other, from the difficulty label the question carries. */
    public static function bucketOf(?string $difficulty): string
    {
        $d = mb_strtolower(trim((string) $difficulty));

        return match (true) {
            $d === '' => 'other',
            (bool) preg_match('/easy|simple|basic|low|recall/', $d) => 'easy',
            (bool) preg_match('/hard|difficult|challeng|high/', $d) => 'hard',
            (bool) preg_match('/med|moderate|average|standard|apply/', $d) => 'medium',
            default => 'other',
        };
    }

    /**
     * Picks the questions for a paper. Pure and deterministic: the same pool and requirements always give the same selection.
     *
     * The difficulty quotas come from the requirements (easy % and hard % of the paper, the rest medium) and are then limited to what the
     * pool can supply, the surplus going to whatever has questions left. Each pick is the question from the bucket furthest below its
     * quota, taken from the concept (then the format) the paper has the fewest of so far, so every concept is covered before any is repeated.
     *
     * @param list<array<string,mixed>> $pool rows of ChapterQuestionBankFiller::questionPool()
     * @return array{ids:list<int>,quota:array<string,int>,wanted:array<string,int>,supply:array<string,int>}
     */
    public static function selectQuestions(array $pool, int $count, int $easyPct, int $hardPct): array
    {
        $count = max(0, min($count, count($pool)));
        $supply = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'other' => 0];
        foreach ($pool as $q) {
            $supply[self::bucketOf($q['difficulty'] ?? null)]++;
        }

        $easyPct = max(0, min(100, $easyPct));
        $hardPct = max(0, min(100 - $easyPct, $hardPct));
        $wanted = ['easy' => (int) round($count * $easyPct / 100), 'hard' => (int) round($count * $hardPct / 100)];
        $wanted['medium'] = max(0, $count - $wanted['easy'] - $wanted['hard']);
        $wanted['other'] = 0;

        $quota = [];
        foreach ($wanted as $b => $w) {
            $quota[$b] = min($w, $supply[$b]);
        }
        $left = $count - array_sum($quota);
        foreach (['medium', 'easy', 'hard', 'other'] as $b) {
            if ($left <= 0) {
                break;
            }
            $add = min($left, $supply[$b] - $quota[$b]);
            $quota[$b] += $add;
            $left -= $add;
        }

        $byBucket = ['easy' => [], 'medium' => [], 'hard' => [], 'other' => []];
        foreach ($pool as $q) {
            $byBucket[self::bucketOf($q['difficulty'] ?? null)][] = $q;
        }

        $picked = [];
        $perConcept = [];
        $perFormat = [];
        $chosen = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'other' => 0];
        for ($i = 0; $i < $count; $i++) {
            $bucket = null;
            $gap = 0;
            foreach (['medium', 'easy', 'hard', 'other'] as $b) {
                if ($quota[$b] - $chosen[$b] > $gap && $byBucket[$b] !== []) {
                    $gap = $quota[$b] - $chosen[$b];
                    $bucket = $b;
                }
            }
            if ($bucket === null) {
                break;
            }
            $best = null;
            $bestKey = null;
            foreach ($byBucket[$bucket] as $idx => $q) {
                $key = [$perConcept[(string) ($q['concept_id'] ?? 0)] ?? 0, $perFormat[(string) ($q['format_code'] ?? '')] ?? 0, (int) $q['id']];
                if ($bestKey === null || $key < $bestKey) {
                    $bestKey = $key;
                    $best = $idx;
                }
            }
            $q = $byBucket[$bucket][$best];
            array_splice($byBucket[$bucket], $best, 1);
            $picked[] = (int) $q['id'];
            $chosen[$bucket]++;
            $perConcept[(string) ($q['concept_id'] ?? 0)] = ($perConcept[(string) ($q['concept_id'] ?? 0)] ?? 0) + 1;
            $perFormat[(string) ($q['format_code'] ?? '')] = ($perFormat[(string) ($q['format_code'] ?? '')] ?? 0) + 1;
        }

        // In the order the Question Master lists them, so the paper reads concept by concept.
        $order = array_flip(array_map(fn ($q) => (int) $q['id'], $pool));
        usort($picked, fn ($a, $b) => $order[$a] <=> $order[$b]);

        return ['ids' => $picked, 'quota' => $quota, 'wanted' => $wanted, 'supply' => $supply];
    }

    /**
     * Allocate disjoint question sets in paper-type order.
     *
     * @param list<array<string,mixed>> $pool
     * @param list<string> $types
     * @return array<string,list<int>>
     */
    public static function selectDistinctQuestionSets(array $pool, array $types, int $count, int $easyPct, int $hardPct): array
    {
        $remaining = $pool;
        $sets = [];
        foreach (array_values(array_unique($types)) as $type) {
            $ids = self::selectQuestions($remaining, $count, $easyPct, $hardPct)['ids'];
            $sets[$type] = $ids;
            $selected = array_fill_keys($ids, true);
            $remaining = array_values(array_filter($remaining, fn ($question) => ! isset($selected[(int) ($question['id'] ?? 0)])));
        }

        return $sets;
    }

    /** @param list<array<string,mixed>> $rows @return list<array{value:string,count:int}> */
    private function spread(array $rows, string $key, string $empty = 'Not set'): array
    {
        $c = [];
        foreach ($rows as $q) {
            $v = trim((string) ($q[$key] ?? '')) ?: $empty;
            $c[$v] = ($c[$v] ?? 0) + 1;
        }
        arsort($c);

        return array_map(fn ($k, $n) => ['value' => (string) $k, 'count' => $n], array_keys($c), $c);
    }

    private function chapterRow(int $inst, int $chapterId): ?object
    {
        return $chapterId > 0 ? DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $inst)->first(['id', 'chapter_name', 'standard_id', 'subject_id', 'grade_id']) : null;
    }

    /** What stops a run that needs a person. */
    private function waiting(string $headline, string $next): array
    {
        return ['stop' => $headline, 'final' => ['headline' => $headline, 'next_action' => $next]];
    }

    // ───────────────────────── Agent 1 — Question Bank Reader ─────────────────────────

    private function agent1(array $state): array
    {
        $inst = $state['inst'];
        $bank = app(ChapterQuestionBankFiller::class);
        $target = (int) config('assessment_bank.target_per_chapter', 100);
        $floor = (int) config('assessment_bank.min_per_concept', 1);
        $chapterId = (int) ($state['options']['chapter_id'] ?? 0);

        if ($chapterId <= 0) {
            return $this->survey($inst, $bank, $target);
        }

        $chapter = $this->sql('The chapter', ['chapter_master'], fn () => $this->chapterRow($inst, $chapterId));
        if ($chapter === null) {
            return [
                'tool' => 'question_bank_read', 'input' => ['chapter_id' => $chapterId], 'summary' => [], 'records' => ['fetched' => 0, 'processed' => 0, 'produced' => 0],
                'findings' => ['The chapter was not found for this school.'], 'gate_checks' => ['chapter_in_school' => [false, "Chapter #{$chapterId} is not a chapter of this school."]],
            ];
        }

        $lk = $this->lk();
        $concepts = $this->sql('Concepts and their valid questions', ['lms_concept', 'lms_question_master', 'answer_master'], fn () => $bank->concepts($inst, $chapterId));
        $pool = $this->sql('Valid questions of the chapter', ['lms_question_master', 'answer_master', 'lms_concept'], fn () => $bank->questionPool($inst, $chapterId));
        $plan = $this->sql('Paper types and the papers the chapter already has', ['question_paper', 'lms_question_master'], fn () => $this->paperPlan($inst, $chapter, $pool, $state['options']));
        $conceptRows = [];
        foreach ($concepts as $c) {
            $conceptRows[] = ['concept' => $c['name'], 'valid' => $c['count'], 'status' => $c['count'] < $floor ? 'Has no question' : 'Covered'];
        }
        $missing = $plan['missing'];
        $noConcepts = $concepts === [];
        $batches = (int) ceil($missing / ChapterTypeBatchGenerator::BATCH);
        $toBuild = count(array_filter($plan['rows'], fn ($r) => $r['paper_id'] === null));
        $canGenerate = $missing === 0 || ! $noConcepts;

        // A chapter is left for later (not failed) when its questions cannot be made now: Teach/Learn is still generating them, or there is no concept to file them under.
        $active = (int) DB::table('ai_generation_runs')->where('sub_institute_id', $inst)->where('chapter_id', $chapterId)->where('entity_kind', 'assessment')
            ->whereIn('status', ['queued', 'running'])->where('queued_at', '>', now()->subMinutes(60))->count();
        $skip = $active > 0
            ? "Teach/Learn is still generating this chapter's questions ({$active} task(s) queued or running), so it is skipped for now. Run it again once they are stored."
            : ($noConcepts && $missing > 0 ? "{$chapter->chapter_name} has no concepts, so the {$missing} missing question(s) cannot be generated. Skipped." : null);
        if ($skip !== null) {
            return [
                'tool' => 'question_bank_read', 'input' => ['chapter_id' => $chapterId, 'school' => $inst], 'summary' => ['skipped' => true, 'reason' => $skip],
                'records' => ['fetched' => count($pool), 'processed' => count($pool), 'produced' => 0],
                'metrics' => [['label' => 'Chapter', 'value' => $chapter->chapter_name], ['label' => 'Valid questions', 'value' => count($pool)], ['label' => 'Still required', 'value' => $missing]],
                'tables' => [$this->table('types', 'Paper types and their papers', self::TYPE_COLUMNS, $plan['public_rows'])], 'findings' => [$skip], 'sources' => [],
                'gate_checks' => ['chapter_in_school' => [true, "Chapter #{$chapterId} is in school {$inst}."], 'chapter_can_be_processed' => [true, $skip]],
                'data' => [],
                ...$this->waiting($skip, 'The run moves on to the next chapter.'),
            ];
        }

        $tables = [
            $this->table('types', 'Paper types: the papers this chapter has and the questions each still needs', self::TYPE_COLUMNS, $plan['public_rows'], null,
                'Every paper type of the school is listed. Each needs one paper of ' . self::PAPER_QUESTIONS . ' questions of its own; a question is never used by two papers.', null, true),
            $this->table('concepts', 'Concepts of the chapter', [['concept', 'Concept'], ['valid', 'Valid questions'], ['status', 'Status']], $conceptRows),
        ];

        $headline = $noConcepts && $missing > 0
            ? "{$chapter->chapter_name} has no concepts, so the {$missing} missing question(s) cannot be generated."
            : "{$chapter->chapter_name}: " . count($plan['rows']) . ' paper types; ' . ($toBuild === 0 ? 'every type already has its paper.' : "{$toBuild} paper(s) to make" . ($missing > 0 ? ", {$missing} question(s) to generate in {$batches} batch(es)." : '; the questions are all available.'));

        return [
            'tool' => 'question_bank_read',
            'input' => ['chapter_id' => $chapterId, 'school' => $inst, 'questions_per_paper' => self::PAPER_QUESTIONS],
            'summary' => ['chapter' => $chapter->chapter_name, 'valid' => count($pool), 'paper_types' => count($plan['rows']), 'papers_to_make' => $toBuild, 'to_generate' => $missing, 'batches_left' => $batches],
            'records' => ['fetched' => count($pool) + count($plan['rows']), 'processed' => count($pool), 'produced' => $missing],
            'metrics' => [
                ['label' => 'Chapter', 'value' => $chapter->chapter_name],
                ['label' => 'Standard · subject', 'value' => $this->std($lk, $chapter->standard_id) . ' · ' . $this->sub($lk, $chapter->subject_id)],
                ['label' => 'Valid questions in the chapter', 'value' => count($pool)],
                ['label' => 'Paper types', 'value' => count($plan['rows'])],
                ['label' => 'Papers to make', 'value' => $toBuild],
                ['label' => 'Questions still required', 'value' => $missing],
                ['label' => 'Batches pending', 'value' => $batches],
            ],
            'tables' => $tables,
            'findings' => [$headline],
            'sources' => [],
            'gate_checks' => [
                'chapter_in_school' => [true, "Chapter #{$chapterId} is in school {$inst}."],
                'paper_types_found' => [count($plan['rows']) > 0, count($plan['rows']) . ' paper type(s) are available in this school.'],
                'no_question_used_twice' => [$plan['unique'], $plan['unique'] ? 'No question is set aside for two papers.' : 'A question was set aside for two papers.'],
                'can_generate_what_is_missing' => [$canGenerate, $canGenerate ? ($missing > 0 ? count($concepts) . ' concept(s) to file the new questions under.' : 'Nothing needs generating.') : 'The chapter has no concepts to file questions under.'],
            ],
            'data' => [
                'chapter' => ['id' => (int) $chapter->id, 'name' => (string) $chapter->chapter_name, 'standard_id' => (int) $chapter->standard_id, 'subject_id' => (int) $chapter->subject_id],
                'valid' => count($pool), 'target' => $target, 'board' => ['rows' => $plan['public_rows']], 'to_generate' => $missing, 'batches_left' => $batches, 'to_build' => $toBuild,
            ],
            'handoff' => [
                'chapter_resolved' => [true, "Chapter {$chapter->chapter_name} resolved."],
                'plan_known' => [true, $toBuild === 0 ? 'Every paper type already has a paper.' : "{$toBuild} paper(s) to make; {$missing} question(s) to generate."],
            ],
            'handoff_message' => $toBuild === 0 ? 'Every paper type of this chapter already has its paper.' : "{$toBuild} paper(s) to make for {$chapter->chapter_name}; {$missing} question(s) must be generated first.",
        ];
    }

    // ───────────────────────── paper types, papers, questions (all from the database) ─────────────────────────

    public const PAPER_QUESTIONS = 10;

    private const TYPE_COLUMNS = [['type', 'Paper type'], ['paper', 'Question paper'], ['required', 'Required'], ['available', 'Already available'], ['generated', 'New questions'], ['missing', 'Still to generate'], ['status', 'Status']];

    private function baselineKey(int $inst, int $cid): string
    {
        return "ea-gen:baseline:{$inst}:{$cid}";
    }

    private function strikeKey(int $inst, int $cid, string $code): string
    {
        return "ea-gen:strikes:{$inst}:{$cid}:{$code}";
    }

    private function batchKey(int $inst, int $cid): string
    {
        return "ea-gen:batches:{$inst}:{$cid}";
    }

    /**
     * What the chapter has, paper type by paper type, counted from the database now.
     *
     * The paper types are the school's own (the values of the Paper Type dropdown: QuestionPaperAssemblyService::paperTypes). A type is done only
     * when the school already has a paper of that type with ten distinct questions from this chapter. For the others, ten questions are set aside,
     * in dropdown order, from the chapter's valid questions that no paper uses yet and that no earlier type has taken, mixed by difficulty and
     * concept (selectQuestions). What cannot be set aside is what must be generated.
     *
     * @param list<array<string,mixed>> $pool
     * @param array<string,mixed> $options
     * @return array{rows:list<array<string,mixed>>,public_rows:list<array<string,mixed>>,missing:int,unique:bool}
     */
    private function paperPlan(int $inst, object $chapter, array $pool, array $options): array
    {
        $cid = (int) $chapter->id;
        $types = app(QuestionPaperAssemblyService::class)->paperTypes($inst);
        $inChapter = array_flip(DB::table('lms_question_master')->where('chapter_id', $cid)->pluck('id')->all());
        $papers = DB::table('question_paper')->where('sub_institute_id', $inst)->where('standard_id', $chapter->standard_id)->where('subject_id', $chapter->subject_id)
            ->whereIn('exam_type', $types)->orderBy('id')->limit(3000)->get(['id', 'paper_name', 'exam_type', 'total_ques', 'total_marks', 'question_ids']);

        $byType = [];
        $used = [];
        foreach ($papers as $p) {
            $ids = $this->ids($p->question_ids);
            if ($ids === [] || count(array_diff_key(array_flip($ids), $inChapter)) > 0) {
                continue; // a paper that is not made only of this chapter's questions is not this chapter's paper
            }
            foreach ($ids as $i) {
                $used[$i] = true;
            }
            if (count($ids) === self::PAPER_QUESTIONS && count(array_unique($ids)) === self::PAPER_QUESTIONS) {
                $byType[(string) $p->exam_type] ??= $p;
            }
        }

        $free = array_values(array_filter($pool, fn ($q) => ! isset($used[$q['id']])));
        $baseline = Cache::get($this->baselineKey($inst, $cid));
        $easy = isset($options['easy_pct']) ? (int) $options['easy_pct'] : 30;
        $hard = isset($options['hard_pct']) ? (int) $options['hard_pct'] : 20;
        $newTypes = array_values(array_filter($types, fn ($type) => ! isset($byType[$type])));
        $selectedByType = self::selectDistinctQuestionSets($free, $newTypes, self::PAPER_QUESTIONS, $easy, $hard);

        $rows = [];
        $missing = 0;
        $taken = [];
        $firstNeed = null;
        foreach ($types as $t) {
            if (isset($byType[$t])) {
                $p = $byType[$t];
                $rows[] = ['type' => $t, 'paper_id' => (int) $p->id, 'paper_name' => (string) $p->paper_name, 'ids' => $this->ids($p->question_ids), 'have' => (int) $p->total_ques, 'new' => 0, 'missing' => 0];
                continue;
            }
            $pick = $selectedByType[$t] ?? [];
            foreach ($pick as $i) {
                $taken[$i] = ($taken[$i] ?? 0) + 1;
            }
            $gap = self::PAPER_QUESTIONS - count($pick);
            $missing += $gap;
            $firstNeed ??= $t;
            $rows[] = ['type' => $t, 'paper_id' => null, 'paper_name' => null, 'ids' => $pick, 'have' => count($pick), 'new' => $baseline === null ? 0 : count(array_filter($pick, fn ($i) => $i > (int) $baseline)), 'missing' => $gap];
        }

        // Saving a paper also needs the chapter itself complete (its target reached and every concept holding a question): what is short there
        // is generated too, and it covers the paper shortfall where they overlap.
        $missing = max($missing, (int) app(ChapterQuestionBankFiller::class)->shortfall($inst, $cid)['to_generate']);

        $public = array_map(fn ($r) => [
            'type' => ucfirst($r['type']),
            'paper' => $r['paper_id'] !== null ? '#' . $r['paper_id'] . ' ' . $this->cut((string) $r['paper_name'], 40) : '—',
            'required' => $r['paper_id'] !== null ? $r['have'] : self::PAPER_QUESTIONS,
            'available' => $r['have'],
            'generated' => $r['new'],
            'missing' => $r['missing'],
            'status' => $r['paper_id'] !== null ? 'Paper exists' : ($r['missing'] === 0 ? 'Ready to build' : ($r['type'] === $firstNeed ? 'Next: needs ' . $r['missing'] . ' more' : 'Waiting: needs ' . $r['missing'] . ' more')),
        ], $rows);

        $existingPapers = count(array_filter($rows, fn ($r) => $r['paper_id'] !== null));

        return ['rows' => $rows, 'public_rows' => $public, 'missing' => $missing, 'unique' => $taken === [] || max($taken) === 1, 'existing_papers' => $existingPapers];
    }

    /**
     * Count distinct school Paper Types that currently have a saved paper made solely of each chapter's questions.
     *
     * @param list<array<string,mixed>> $chapterRows entries with id, standard_id, subject_id
     * @return array<int,int> chapter_id => saved paper type count
     */
    private function matchedPaperTypesByChapter(int $inst, array $chapterRows): array
    {
        $chapterIds = array_values(array_unique(array_filter(array_map(fn ($c) => (int) ($c['id'] ?? 0), $chapterRows))));
        if ($chapterIds === []) {
            return [];
        }

        $types = app(QuestionPaperAssemblyService::class)->paperTypes($inst);
        if ($types === []) {
            return array_fill_keys($chapterIds, 0);
        }

        $stdIds = array_values(array_unique(array_filter(array_map(fn ($c) => (int) ($c['standard_id'] ?? 0), $chapterRows))));
        $subIds = array_values(array_unique(array_filter(array_map(fn ($c) => (int) ($c['subject_id'] ?? 0), $chapterRows))));

        // Group question_master IDs by chapter_id in one batch query.
        $qChapter = DB::table('lms_question_master')
            ->whereIn('chapter_id', $chapterIds)
            ->pluck('chapter_id', 'id')
            ->all();

        $paperQuery = DB::table('question_paper')
            ->where('sub_institute_id', $inst)
            ->whereIn('exam_type', $types);
        if ($stdIds !== []) {
            $paperQuery->whereIn('standard_id', $stdIds);
        }
        if ($subIds !== []) {
            $paperQuery->whereIn('subject_id', $subIds);
        }

        $papers = $paperQuery->get(['standard_id', 'subject_id', 'exam_type', 'question_ids']);

        $byKey = [];
        foreach ($chapterRows as $c) {
            $cid = (int) ($c['id'] ?? 0);
            if ($cid > 0) {
                $byKey[((int) ($c['standard_id'] ?? 0)) . ':' . ((int) ($c['subject_id'] ?? 0))][$cid] = true;
            }
        }

        $matchedTypes = array_fill_keys($chapterIds, []);
        foreach ($papers as $p) {
            $ids = $this->ids($p->question_ids);
            if ($ids === []) {
                continue;
            }
            $ownerCid = null;
            $sameChapter = true;
            foreach ($ids as $qid) {
                $qidCid = isset($qChapter[$qid]) ? (int) $qChapter[$qid] : 0;
                if ($qidCid <= 0) {
                    $sameChapter = false;
                    break;
                }
                if ($ownerCid === null) {
                    $ownerCid = $qidCid;
                } elseif ($ownerCid !== $qidCid) {
                    $sameChapter = false;
                    break;
                }
            }
            if (! $sameChapter || $ownerCid === null) {
                continue;
            }
            $pairKey = ((int) $p->standard_id) . ':' . ((int) $p->subject_id);
            if (! isset($byKey[$pairKey][$ownerCid])) {
                continue;
            }
            $matchedTypes[$ownerCid][(string) $p->exam_type] = true;
        }

        $counts = [];
        foreach ($chapterIds as $cid) {
            $counts[$cid] = count($matchedTypes[$cid] ?? []);
        }

        return $counts;
    }

    private function countChapterSavedPapers(int $inst, int $chapterId, int $standardId, int $subjectId): int
    {
        $counts = $this->matchedPaperTypesByChapter($inst, [[
            'id' => $chapterId,
            'standard_id' => $standardId,
            'subject_id' => $subjectId,
        ]]);

        return (int) ($counts[$chapterId] ?? 0);
    }

    /**
     * Reconcile queue chapter `papers` counts and completion states against real DB rows in question_paper.
     *
     * @param list<array<string,mixed>> $chapters
     */
    private function reconcileQueueChapterPapers(int $inst, array &$chapters): bool
    {
        $checkRows = [];
        foreach ($chapters as $idx => $c) {
            if (in_array($c['state'] ?? '', ['done', 'pending'], true) && (int) ($c['id'] ?? 0) > 0) {
                $checkRows[$idx] = $c;
            }
        }
        if ($checkRows === []) {
            return false;
        }

        $targetTypes = count(app(QuestionPaperAssemblyService::class)->paperTypes($inst));
        $counts = $this->matchedPaperTypesByChapter($inst, array_values($checkRows));
        $changed = false;
        foreach ($checkRows as $idx => $c) {
            $cid = (int) $c['id'];
            $actual = (int) ($counts[$cid] ?? 0);
            $recorded = (int) ($c['papers'] ?? 0);
            if ($actual > $recorded) {
                $chapters[$idx]['papers'] = $actual;
                $note = (string) ($chapters[$idx]['note'] ?? '');
                if ($note === '' || str_starts_with($note, '0 question paper(s) saved') || str_contains($note, 'already has its paper: nothing to build') || preg_match('/^\d+\s+question paper\(s\)\s+saved\b/i', $note)) {
                    $chapters[$idx]['note'] = "{$actual} question paper(s) saved in the Exam module for {$c['name']}, " . self::PAPER_QUESTIONS . ' questions each.';
                }
                $changed = true;
            }
            if (($c['state'] ?? '') === 'pending' && $targetTypes > 0 && $actual >= $targetTypes) {
                $chapters[$idx]['state'] = 'done';
                $chapters[$idx]['papers'] = $actual;
                $chapters[$idx]['note'] = "{$actual} question paper(s) saved in the Exam module for {$c['name']}, " . self::PAPER_QUESTIONS . ' questions each.';
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Hydrate initial chapter states from existing `question_paper` rows so restarting the loop never resets
     * already-completed chapters to Pending/0 and resumes directly at the first incomplete chapter.
     *
     * @param list<array<string,mixed>> $chapters
     * @return array{chapters:list<array<string,mixed>>,first_pending:int,done_count:int,papers_total:int}
     */
    private function hydrateCompletedChapters(int $inst, array $chapters): array
    {
        $targetTypes = count(app(QuestionPaperAssemblyService::class)->paperTypes($inst));
        $counts = $chapters === [] ? [] : $this->matchedPaperTypesByChapter($inst, $chapters);

        $firstPending = null;
        $doneCount = 0;
        $papersTotal = 0;

        foreach ($chapters as $idx => $c) {
            $cid = (int) ($c['id'] ?? 0);
            $actual = (int) ($counts[$cid] ?? 0);
            if ($actual > (int) ($c['papers'] ?? 0)) {
                $chapters[$idx]['papers'] = $actual;
            }
            if ($targetTypes > 0 && $actual >= $targetTypes) {
                $chapters[$idx]['state'] = 'done';
                $chapters[$idx]['note'] = "{$actual} question paper(s) saved in the Exam module for {$c['name']}, " . self::PAPER_QUESTIONS . ' questions each.';
                $doneCount++;
            } else {
                if ($actual > 0) {
                    $chapters[$idx]['note'] = "{$actual} of {$targetTypes} paper type(s) already saved; remaining types will be built without duplicates.";
                }
                if ($firstPending === null && ($chapters[$idx]['state'] ?? 'pending') === 'pending') {
                    $firstPending = $idx;
                }
            }
            $papersTotal += (int) ($chapters[$idx]['papers'] ?? 0);
        }

        return [
            'chapters' => $chapters,
            'first_pending' => $firstPending ?? count($chapters),
            'done_count' => $doneCount,
            'papers_total' => $papersTotal,
        ];
    }

    /** No chapter chosen: every chapter's readiness, then stop so a person chooses. */
    private function survey(int $inst, ChapterQuestionBankFiller $bank, int $target): array
    {
        $lk = $this->lk();
        $chapters = $this->sql('Chapters of the school', ['chapter_master'], fn () => DB::table('chapter_master')->where('sub_institute_id', $inst)->orderBy('standard_id')->orderBy('subject_id')->orderBy('id')->get(['id', 'chapter_name', 'standard_id', 'subject_id']));
        $valid = $this->sql('Valid questions per chapter', ['lms_question_master', 'answer_master'], fn () => $bank->validCountsForChapters($chapters->pluck('id')->all()));
        $concepts = $this->sql('Concepts per chapter', ['lms_concept'], fn () => DB::table('lms_concept')->where('sub_institute_id', $inst)->selectRaw('chapter_id, COUNT(*) as n')->groupBy('chapter_id')->pluck('n', 'chapter_id'));

        $rows = [];
        $ready = $partial = $empty = 0;
        foreach ($chapters as $c) {
            $v = (int) ($valid[$c->id] ?? 0);
            $k = (int) ($concepts[$c->id] ?? 0);
            $status = $k === 0 ? 'No concepts' : ($v >= $target ? 'Ready for a paper' : ($v === 0 ? 'Empty' : 'Needs ' . ($target - $v) . ' more'));
            $v >= $target ? $ready++ : ($v === 0 ? $empty++ : $partial++);
            $rows[] = ['chapter' => $c->chapter_name, 'standard' => $this->std($lk, $c->standard_id), 'subject' => $this->sub($lk, $c->subject_id), 'concepts' => $k, 'valid' => $v, 'status' => $status, 'sort' => $v >= $target ? 0 : 1];
        }
        usort($rows, fn ($a, $b) => [$a['sort'], -$a['valid']] <=> [$b['sort'], -$b['valid']]);
        $total = count($rows);
        $rows = array_map(fn ($r) => array_diff_key($r, ['sort' => 1]), array_slice($rows, 0, self::ROWS));
        $headline = "{$total} chapter(s): {$ready} ready for a paper, {$partial} part-filled, {$empty} empty. Choose a chapter to build a paper.";

        return [
            'tool' => 'question_bank_survey', 'input' => ['school' => $inst], 'summary' => ['chapters' => $total, 'ready' => $ready],
            'records' => ['fetched' => $total, 'processed' => $total, 'produced' => $total],
            'metrics' => [['label' => 'Chapters', 'value' => $total], ['label' => 'Ready for a paper', 'value' => $ready], ['label' => 'Part-filled', 'value' => $partial], ['label' => 'Empty', 'value' => $empty], ['label' => 'Target per chapter', 'value' => $target]],
            'tables' => [$this->table('chapters', 'Chapters and their Question Master readiness', [['chapter', 'Chapter'], ['standard', 'Standard'], ['subject', 'Subject'], ['concepts', 'Concepts'], ['valid', 'Valid questions'], ['status', 'Status']], $rows, $total, 'Ready chapters first, then the fullest.')],
            'findings' => [$headline], 'sources' => [],
            'gate_checks' => [
                'chapters_read' => [$total > 0, "{$total} chapter(s) read."],
                'readiness_adds_up' => [$ready + $partial + $empty === $total, ($ready + $partial + $empty) . " of {$total} chapters classified."],
            ],
            'data' => [],
            ...$this->waiting($headline, 'Choose a chapter on this screen and run the agents: they generate what is missing, build the paper and save it after you approve.'),
        ];
    }

    // ───────────────────────── Agent 2 — Question Generator ─────────────────────────

    /** One batch of up to 10 per run, in the question type the chapter has least of; the screen runs the next batch by itself. */
    private function agent2(array $state, McpRequestContext $ctx): array
    {
        $inst = $state['inst'];
        $d = $state['data'];
        $chapter = $d['chapter'];
        $cid = $chapter['id'];
        $toGenerate = (int) $d['to_generate'];
        $bank = app(ChapterQuestionBankFiller::class);
        $gen = app(ChapterTypeBatchGenerator::class);
        $approved = (int) ($state['options']['approve_generation'] ?? 0);
        $batchSize = ChapterTypeBatchGenerator::BATCH;
        $boardTable = $this->table('types', 'Paper types and the questions each needs', self::TYPE_COLUMNS, $d['board']['rows'], null, 'Counted from the database.');

        if ($toGenerate === 0) {
            return [
                'tool' => 'question_generator', 'input' => ['chapter_id' => $cid, 'to_generate' => 0],
                'summary' => ['generated' => 0, 'reason' => 'nothing missing'], 'records' => ['fetched' => (int) $d['valid'], 'processed' => 0, 'produced' => 0],
                'metrics' => [['label' => 'Valid questions', 'value' => (int) $d['valid']], ['label' => 'Generated', 'value' => 0]],
                'tables' => [], 'findings' => ['Every paper type has the ' . self::PAPER_QUESTIONS . ' questions it needs: nothing needed generating.'], 'sources' => [],
                'gate_checks' => ['nothing_missing' => [true, 'No question is missing: nothing was generated and nothing was written.']],
                'data' => [],
                'handoff' => ['questions_available' => [true, 'Every paper type has its questions.']],
                'handoff_message' => 'Every paper type has its ' . self::PAPER_QUESTIONS . ' questions.',
            ];
        }

        $autoApprove = ! empty($state['options']['auto_approve']);
        $mismatch = $approved > 0
            ? "The work changed (it now needs {$toGenerate} question(s), you approved {$approved}). Review and approve it again."
            : "Ready to generate {$toGenerate} question(s) for {$chapter['name']} in {$d['batches_left']} batch(es) of up to {$batchSize}. Waiting for your approval: nothing has been written.";
        if (! $autoApprove && $approved !== $toGenerate) {
            return [
                'tool' => 'question_generator', 'input' => ['chapter_id' => $cid, 'to_generate' => $toGenerate, 'approved' => $approved],
                'summary' => ['generated' => 0, 'waiting_for_approval' => $toGenerate], 'records' => ['fetched' => (int) $d['valid'], 'processed' => 0, 'produced' => 0],
                'metrics' => [['label' => 'To generate', 'value' => $toGenerate], ['label' => 'Batches', 'value' => (int) $d['batches_left']], ['label' => 'Approved', 'value' => $approved > 0 ? 'Not for this work' : 'Not yet']],
                'tables' => [$boardTable], 'findings' => [$mismatch], 'sources' => [],
                'gate_checks' => ['work_planned' => [true, "{$toGenerate} question(s) required."], 'nothing_written' => [true, 'Nothing was written: generation needs your approval.']],
                'data' => [],
                ...$this->waiting($mismatch, "Approve generating {$toGenerate} question(s). The agents then generate batch after batch by themselves, then build and save the papers."),
            ];
        }

        $lock = Cache::lock("ea-gen:{$inst}:{$cid}", 600);
        if (! $lock->get()) {
            return [
                'tool' => 'question_generator', 'input' => ['chapter_id' => $cid], 'summary' => [], 'records' => ['fetched' => 0, 'processed' => 0, 'produced' => 0],
                'findings' => ['Another run is generating questions for this chapter right now.'], 'gate_checks' => ['no_other_run' => [false, 'Another run is generating questions for this chapter. Wait for it to finish.']],
            ];
        }

        $forType = null;
        foreach ($d['board']['rows'] as $r) {
            if ((int) $r['missing'] > 0) {
                $forType = $r['type'];
                break;
            }
        }

        try {
            if (Cache::get($this->baselineKey($inst, $cid)) === null) {
                Cache::put($this->baselineKey($inst, $cid), (int) DB::table('lms_question_master')->where('chapter_id', $cid)->max('id'), 43200);
            }
            $maxBefore = (int) DB::table('lms_question_master')->where('chapter_id', $cid)->max('id');

            // The question type of this batch: the one the chapter has least of (that the generator can still make); the concept: one with no question first, then the fewest.
            $have = $bank->formatCounts($cid);
            $formats = array_values(array_filter($gen->types($inst), fn ($t) => (int) Cache::get($this->strikeKey($inst, $cid, $t['code']), 0) < 2));
            usort($formats, fn ($a, $b) => ($have[$a['code']] ?? 0) <=> ($have[$b['code']] ?? 0));
            if ($formats === []) {
                return [
                    'tool' => 'question_generator', 'input' => ['chapter_id' => $cid], 'summary' => ['generated' => 0], 'records' => ['fetched' => (int) $d['valid'], 'processed' => 0, 'produced' => 0],
                    'findings' => ['The generator could not make any question type for this chapter, so the missing questions cannot be generated now.'],
                    'gate_checks' => ['a_type_can_be_generated' => [false, 'Every question type failed twice for this chapter. Check the AI provider, then run again.']],
                ];
            }
            $format = $formats[0];
            $concepts = $bank->concepts($inst, $cid);
            $floor = (int) config('assessment_bank.min_per_concept', 1);
            uasort($concepts, fn ($a, $b) => [$a['count'] >= $floor ? 1 : 0, $a['count']] <=> [$b['count'] >= $floor ? 1 : 0, $b['count']]);
            $conceptId = (int) array_key_first($concepts);
            $conceptName = $concepts[$conceptId]['name'] ?? "Concept #{$conceptId}";
            $count = min($batchSize, $toGenerate);

            $res = $gen->generate($inst, $cid, $ctx->userId, $format['code'], $count, $conceptId);
            $batchNo = (int) Cache::get($this->batchKey($inst, $cid), 0) + 1;
            Cache::put($this->batchKey($inst, $cid), $batchNo, 43200);
            $this->note('Question generator', "Batch {$batchNo} ({$format['label']}): asked {$count}, stored {$res['inserted']}." . ($res['ok'] ? '' : ' ' . $res['message']));

            $strikes = 0;
            if ($res['inserted'] === 0) {
                $strikes = (int) Cache::get($this->strikeKey($inst, $cid, $format['code']), 0) + 1;
                Cache::put($this->strikeKey($inst, $cid, $format['code']), $strikes, 3600);
            }
        } finally {
            optional($lock)->release();
        }

        $label = $format['label'] . ($forType ? " (for the {$forType} paper)" : '');
        $new = $this->sql('The questions this batch stored', ['lms_question_master'], fn () => DB::table('lms_question_master')->where('chapter_id', $cid)->where('id', '>', $maxBefore)
            ->get(['id', 'question_title', 'answer', 'h5p_content_id', 'concept_id', 'chapter_id', 'subject_id', 'standard_id', 'g_difficulty', 'g_bloom', 'points', 'status', DB::raw('COALESCE(question_format_code, g_qtype_code) as format_code')]));
        $ids = $new->pluck('id')->all();
        $options = $ids === [] ? collect() : DB::table('answer_master')->whereIn('question_id', $ids)->selectRaw('question_id, COUNT(*) as n, SUM(correct_answer = 1) as ok')->groupBy('question_id')->get()->keyBy('question_id');
        $conceptIds = array_keys($bank->concepts($inst, $cid));

        $bad = ['stem' => 0, 'answer' => 0, 'options' => 0, 'filing' => 0, 'labels' => 0];
        $sample = [];
        foreach ($new as $q) {
            $o = $options[$q->id] ?? null;
            $hasAnswer = trim((string) $q->answer) !== '' || $q->h5p_content_id !== null || ($o && (int) $o->ok > 0);
            $badStem = mb_strlen(trim(strip_tags((string) $q->question_title))) < 8;
            $badOptions = $o && ((int) $o->n < 2 || (int) $o->ok < 1);
            $badFiling = (int) $q->chapter_id !== $cid || (int) $q->subject_id !== $chapter['subject_id'] || (int) $q->standard_id !== $chapter['standard_id'] || ! in_array((int) $q->concept_id, $conceptIds, true);
            $badLabels = trim((string) $q->g_difficulty) === '' || trim((string) $q->g_bloom) === '' || (int) $q->points < 1;
            $bad['stem'] += $badStem ? 1 : 0;
            $bad['answer'] += $hasAnswer ? 0 : 1;
            $bad['options'] += $badOptions ? 1 : 0;
            $bad['filing'] += $badFiling ? 1 : 0;
            $bad['labels'] += $badLabels ? 1 : 0;
            if (count($sample) < self::ROWS) {
                $sample[] = ['id' => '#' . $q->id, 'concept' => $conceptName, 'format' => $q->format_code ?: '—', 'difficulty' => $q->g_difficulty ?: '—', 'bloom' => $q->g_bloom ?: '—', 'marks' => (int) $q->points, 'question' => $this->cut(trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $q->question_title), ENT_QUOTES, 'UTF-8')) ?? ''), 110), 'checks' => ($badStem || ! $hasAnswer || $badOptions || $badFiling || $badLabels) ? 'Problem' : 'Passed'];
            }
        }
        $stored = $new->count();

        // Counted again: what each paper type still needs after this batch.
        $chapterRow = $this->chapterRow($inst, $cid);
        $poolNow = $bank->questionPool($inst, $cid);
        $planNow = $this->paperPlan($inst, $chapterRow, $poolNow, $state['options']);
        $remaining = $planNow['missing'];
        $boardNowTable = $this->table('types', 'Paper types and the questions each needs (counted again)', self::TYPE_COLUMNS, $planNow['public_rows'], null, 'Counted from the database after this batch.');
        $batchTable = $this->table('batch', "Batch {$batchNo}: {$label}", [['what', 'Step'], ['count', 'Questions']], [
            ['what' => 'Question type generated: ' . $format['label'] . ' · concept: ' . $conceptName, 'count' => $count],
            ['what' => 'Asked for', 'count' => $count],
            ['what' => 'Generated and stored', 'count' => $res['inserted']],
            ['what' => 'Rejected as duplicates', 'count' => $res['skipped_duplicate']],
            ['what' => 'Rejected as invalid', 'count' => $res['skipped_invalid']],
            ['what' => 'Still required for the papers', 'count' => $remaining],
        ], null, 'Saved in lms_question_master (answers in answer_master).');
        $newTable = $this->table('new_questions', 'The questions stored by this batch, after checking', [['id', 'Question'], ['concept', 'Concept'], ['format', 'Format'], ['difficulty', 'Difficulty'], ['bloom', 'Bloom'], ['marks', 'Marks'], ['question', 'Question'], ['checks', 'Checked']], $sample, $stored);

        $complete = $remaining === 0;
        $message = $res['inserted'] > 0
            ? "Batch {$batchNo} ({$format['label']}): {$res['inserted']} of {$count} question(s) stored. {$remaining} still required."
            : "Batch {$batchNo} ({$format['label']}) stored nothing" . ($res['message'] !== '' ? ': ' . $this->cut($res['message'], 160) : '.') . ($strikes >= 2 ? ' This question type is skipped: the generator could not make it twice.' : ' It will be tried once more.');

        return [
            'tool' => 'question_generator',
            'input' => ['chapter_id' => $cid, 'question_type' => $format['label'], 'batch' => $batchNo, 'asked' => $count, 'approved' => $approved],
            'summary' => ['generated' => $res['inserted'], 'remaining' => $remaining, 'complete' => $complete, 'question_type' => $label, 'batch' => $batchNo, 'asked' => $count, 'duplicates' => $res['skipped_duplicate'], 'invalid' => $res['skipped_invalid'], 'continue_generation' => $complete ? null : $remaining],
            'records' => ['fetched' => (int) $d['valid'], 'processed' => $stored, 'produced' => $res['inserted']],
            'metrics' => [
                ['label' => 'Question type', 'value' => $format['label']], ['label' => 'Batch', 'value' => $batchNo], ['label' => 'Asked for', 'value' => $count], ['label' => 'Stored', 'value' => $res['inserted']],
                ['label' => 'Duplicates rejected', 'value' => $res['skipped_duplicate']], ['label' => 'Invalid rejected', 'value' => $res['skipped_invalid']],
                ['label' => 'Valid questions now', 'value' => count($poolNow)], ['label' => 'Still required', 'value' => $remaining],
            ],
            'tables' => [$batchTable, $boardNowTable, $newTable],
            'findings' => [$message],
            'sources' => [],
            'gate_checks' => [
                'approval_matches_work' => [true, $autoApprove ? "Automatic execution enabled for {$toGenerate} missing question(s)." : "You approved {$toGenerate} question(s); that is what was required."],
                'batch_ran' => [$res['ok'] || $strikes > 0, $res['ok'] ? "{$stored} question(s) stored." : 'The generator returned nothing for this batch (' . $this->cut($res['message'], 120) . ').'],
                'stored_questions_complete' => [$bad['stem'] === 0 && $bad['answer'] === 0, 'Stem and answer present on ' . ($stored - max($bad['stem'], $bad['answer'])) . " of {$stored} stored question(s)."],
                'options_valid' => [$bad['options'] === 0, $bad['options'] === 0 ? 'Every option question has two or more options and a correct one.' : "{$bad['options']} question(s) have fewer than two options or no correct option."],
                'filed_correctly' => [$bad['filing'] === 0, $bad['filing'] === 0 ? 'Every stored question is under this chapter, subject, standard and a concept of the chapter.' : "{$bad['filing']} question(s) are filed under the wrong place."],
                'labelled' => [$bad['labels'] === 0, $bad['labels'] === 0 ? 'Every stored question has difficulty, Bloom level and marks.' : "{$bad['labels']} question(s) lack difficulty, Bloom level or marks."],
            ],
            'data' => ['generated' => $res['inserted'], 'valid_after' => count($poolNow), 'complete' => $complete],
            'handoff' => ['questions_available' => [$complete, $complete ? 'Every paper type has its questions.' : "{$remaining} question(s) are still required."]],
            'handoff_message' => 'Every paper type now has its ' . self::PAPER_QUESTIONS . ' questions.',
            ...($complete ? [] : $this->waiting($message, 'The next batch runs by itself. Stop here if you want to pause: nothing is lost, the next run counts again and continues.')),
        ];
    }

    // ───────────────────────── Agent 3 — Paper Builder ─────────────────────────

    private function agent3(array $state): array
    {
        $inst = $state['inst'];
        $chapter = $state['data']['chapter'];
        $cid = $chapter['id'];
        $bank = app(ChapterQuestionBankFiller::class);

        $pool = $this->sql('Valid questions of the chapter (read again)', ['lms_question_master', 'answer_master', 'lms_concept'], fn () => $bank->questionPool($inst, $cid));
        $plan = $this->sql('Paper types and the papers the chapter already has', ['question_paper', 'lms_question_master'], fn () => $this->paperPlan($inst, $this->chapterRow($inst, $cid), $pool, $state['options']));
        $byId = array_column($pool, null, 'id');
        $todo = array_values(array_filter($plan['rows'], fn ($r) => $r['paper_id'] === null));

        if ($todo === []) {
            $existing = (int) ($plan['existing_papers'] ?? count($plan['rows']));
            $headline = 'Every paper type of ' . $chapter['name'] . ' already has its paper: nothing to build.';

            return [
                'tool' => 'paper_builder', 'input' => ['chapter_id' => $cid], 'summary' => ['papers' => 0, 'total_papers_saved' => $existing],
                'records' => ['fetched' => count($pool), 'processed' => count($plan['rows']), 'produced' => 0],
                'metrics' => [['label' => 'Paper types', 'value' => count($plan['rows'])], ['label' => 'Papers to build', 'value' => 0], ['label' => 'Papers already saved', 'value' => $existing]],
                'tables' => [$this->table('types', 'Paper types and their papers', self::TYPE_COLUMNS, $plan['public_rows'])], 'findings' => [$headline], 'sources' => [],
                'gate_checks' => ['nothing_to_build' => [true, 'All ' . count($plan['rows']) . ' paper type(s) already have a paper.']],
                'data' => [],
                'stop' => $headline, 'final' => ['headline' => $headline, 'next_action' => 'Open the papers under Exam → Question Paper.'],
            ];
        }

        $papers = [];
        $built = [];
        $listRows = [];
        $short = [];
        $dupes = 0;
        foreach ($todo as $r) {
            $sel = array_map(fn ($id) => $byId[$id], $r['ids']);
            if (count($sel) !== self::PAPER_QUESTIONS) {
                $short[] = ucfirst($r['type']) . ' (' . count($sel) . ')';
            }
            $marks = (int) array_sum(array_column($sel, 'marks'));
            $mix = [];
            foreach ($sel as $q) {
                $b = self::bucketOf($q['difficulty'] ?? null);
                $mix[$b] = ($mix[$b] ?? 0) + 1;
            }
            $dupes += count($r['ids']) - count(array_unique($r['ids']));
            $papers[] = ['type' => $r['type'], 'ids' => $r['ids']];
            $built[] = ['type' => ucfirst($r['type']), 'questions' => count($sel), 'marks' => $marks, 'easy' => $mix['easy'] ?? 0, 'medium' => ($mix['medium'] ?? 0) + ($mix['other'] ?? 0), 'hard' => $mix['hard'] ?? 0, 'concepts' => count(array_unique(array_filter(array_column($sel, 'concept_id'))))];
            foreach ($sel as $i => $q) {
                if (count($listRows) < 200) {
                    $listRows[] = ['paper' => ucfirst($r['type']), 'no' => $i + 1, 'id' => '#' . $q['id'], 'concept' => $q['concept'] ?? '—', 'format' => $q['format_label'] ?? ($q['format_code'] ?? '—'), 'difficulty' => $q['difficulty'] ?? '—', 'marks' => $q['marks'], 'question' => $this->cut($q['question'], 100)];
                }
            }
        }
        $totalQ = (int) array_sum(array_column($built, 'questions'));
        $headline = count($todo) . " paper(s) assembled for {$chapter['name']}: " . self::PAPER_QUESTIONS . ' questions each, no question used twice.';

        return [
            'tool' => 'paper_builder',
            'input' => ['chapter_id' => $cid, 'questions_per_paper' => self::PAPER_QUESTIONS, 'papers' => count($todo)],
            'summary' => ['papers' => count($todo), 'questions' => $totalQ],
            'records' => ['fetched' => count($pool), 'processed' => count($pool), 'produced' => $totalQ],
            'metrics' => [['label' => 'Papers assembled', 'value' => count($todo)], ['label' => 'Questions selected', 'value' => $totalQ], ['label' => 'Questions per paper', 'value' => self::PAPER_QUESTIONS], ['label' => 'Pool it chose from', 'value' => count($pool)]],
            'tables' => [
                $this->table('assembled', 'The papers assembled', [['type', 'Paper type'], ['questions', 'Questions'], ['marks', 'Total marks'], ['easy', 'Easy'], ['medium', 'Medium'], ['hard', 'Hard'], ['concepts', 'Concepts covered']], $built, null, 'Each paper takes its own questions from the chapter; the easy and hard share follows the requirements as far as the questions allow.'),
                $this->table('selected_questions', 'The questions selected for each paper', [['paper', 'Paper'], ['no', '#'], ['id', 'Question'], ['concept', 'Concept'], ['format', 'Format'], ['difficulty', 'Difficulty'], ['marks', 'Marks'], ['question', 'Question']], $listRows, $totalQ, null, null, true),
            ],
            'findings' => [$headline],
            'sources' => [],
            'gate_checks' => [
                'ten_questions_each' => [$short === [], $short === [] ? 'Every paper has exactly ' . self::PAPER_QUESTIONS . ' questions.' : 'Not enough questions for: ' . implode(', ', $short) . '. Generate the rest first.'],
                'no_question_twice' => [$dupes === 0 && $plan['unique'], 'No question is used by two papers.'],
            ],
            'data' => ['papers' => $papers],
            'handoff' => ['papers_assembled' => [$papers !== [], count($papers) . ' paper(s) handed over.']],
            'handoff_message' => count($papers) . ' paper(s) of ' . self::PAPER_QUESTIONS . ' questions are ready to validate and save.',
        ];
    }

    // ───────────────────────── Agent 4 — Paper Validator & Publisher ─────────────────────────

    private function agent4(array $state, McpRequestContext $ctx): array
    {
        $inst = $state['inst'];
        $d = $state['data'];
        $chapter = $d['chapter'];
        $o = $state['options'];
        $svc = app(QuestionPaperAssemblyService::class);

        $checks = [];
        $rows = [];
        $fps = [];
        $failed = [];
        $argsByType = [];
        foreach ($d['papers'] as $p) {
            $args = array_filter([
                'chapter_id' => $chapter['id'], 'question_ids' => $p['ids'], 'exam_type' => $p['type'],
                'paper_name' => mb_substr($chapter['name'] . ' - ' . ucfirst($p['type']) . ' Question Paper', 0, 250),
                'time_allowed' => (int) ($o['time_allowed'] ?? 0) ?: null,
            ], fn ($v) => $v !== null);
            $argsByType[$p['type']] = $args;
            $prev = $this->sql('Check the ' . $p['type'] . ' paper before saving', ['lms_question_master', 'question_paper'], fn () => $svc->preview($ctx, $args));
            if (! ($prev['success'] ?? false)) {
                $failed[] = ucfirst($p['type']) . ': ' . ($prev['message'] ?? 'could not be validated');
                continue;
            }
            $pv = $prev['data'];
            $diff = (array) ($pv['distribution']['difficulty'] ?? []);
            $okDiff = (int) array_sum($diff) === (int) $pv['question_count'];
            if ((int) $pv['question_count'] !== self::PAPER_QUESTIONS || (int) $pv['total_marks'] <= 0 || ! $okDiff) {
                $failed[] = ucfirst($p['type']) . ': ' . $pv['question_count'] . ' question(s), ' . $pv['total_marks'] . ' marks';
            }
            $fps[$p['type']] = (string) $pv['fingerprint'];
            $rows[] = [
                'type' => ucfirst($p['type']), 'questions' => (int) $pv['question_count'], 'marks' => (int) $pv['total_marks'], 'minutes' => $pv['paper']['time_allowed'],
                'difficulty' => implode(', ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($diff), $diff)) ?: '—',
                'duplicate' => $pv['duplicate'] ? 'Identical paper #' . $pv['duplicate']['id'] . ' exists' : 'No',
            ];
        }

        $paperTable = $this->table('paper', 'The papers that will be saved', [['type', 'Paper type'], ['questions', 'Questions'], ['marks', 'Marks'], ['minutes', 'Minutes'], ['difficulty', 'Difficulty'], ['duplicate', 'Identical paper already?']], $rows);
        $checks['papers_valid'] = [$failed === [] && $rows !== [], $failed === [] ? count($rows) . ' paper(s) pass: ' . self::PAPER_QUESTIONS . ' questions each, marks counted, difficulty accounted for, no duplicate question.' : implode(' | ', $failed)];
        $fingerprint = sha1(implode('|', $fps));
        $approved = (string) ($o['approve_publish'] ?? '');
        $autoApprove = ! empty($o['auto_approve']);
        $count = count($rows);

        if ($failed !== []) {
            return [
                'tool' => 'exam_assessment.create_question_paper', 'input' => ['chapter_id' => $chapter['id'], 'papers' => $count], 'summary' => [],
                'records' => ['fetched' => $count, 'processed' => $count, 'produced' => 0], 'tables' => [$paperTable], 'findings' => ['A paper did not pass validation: ' . implode(' | ', $failed)],
                'gate_checks' => $checks,
            ];
        }

        if (! $autoApprove && $approved !== $fingerprint) {
            $msg = $approved !== ''
                ? 'The papers changed after they were reviewed. Review them and approve again.'
                : "{$count} paper(s) validated for {$chapter['name']}. Waiting for your approval: nothing has been saved.";

            return [
                'tool' => 'exam_assessment.create_question_paper', 'input' => ['chapter_id' => $chapter['id'], 'papers' => $count],
                'summary' => ['fingerprint' => $fingerprint, 'papers' => $count, 'waiting_for_approval' => true],
                'records' => ['fetched' => $count, 'processed' => $count, 'produced' => 0],
                'metrics' => [['label' => 'Papers validated', 'value' => $count], ['label' => 'Questions each', 'value' => self::PAPER_QUESTIONS], ['label' => 'Approved', 'value' => 'Not yet']],
                'tables' => [$paperTable], 'findings' => [$msg], 'sources' => [],
                'gate_checks' => $checks + ['nothing_written' => [true, 'Nothing was saved: saving needs your approval.']],
                ...$this->waiting($msg, 'Approve to save these papers in the Exam module.'),
            ];
        }

        $savedRows = [];
        $errors = [];
        $created = 0;
        foreach ($d['papers'] as $p) {
            $res = $svc->create($ctx, $argsByType[$p['type']], $fps[$p['type']]);
            if (! ($res['success'] ?? false)) {
                $errors[] = ucfirst($p['type']) . ': ' . $res['message'];
                continue;
            }
            $r = $res['data'];
            $row = DB::table('question_paper')->where('id', (int) $r['paper_id'])->where('sub_institute_id', $inst)->first();
            $want = $p['ids'];
            sort($want);
            $have = $row ? $this->ids($row->question_ids) : [];
            sort($have);
            $ok = $row && $have === $want && (string) $row->exam_type === (string) $r['exam_type'];
            if (! $ok) {
                $errors[] = ucfirst($p['type']) . ': the saved paper does not match what was approved.';
            }
            $created += ($r['duplicate'] ?? false) ? 0 : 1;
            $savedRows[] = ['type' => ucfirst($p['type']), 'paper' => '#' . $r['paper_id'] . ' ' . $this->cut((string) $r['name'], 50), 'questions' => $r['question_count'], 'marks' => $r['total_marks'], 'saved_in' => 'question_paper (Exam → Question Paper)', 'pdf' => ($res['data']['pdf_status'] ?? 'pending') === 'ready' ? 'Created' : 'Being created', 'read_back' => $ok ? 'Matches' : 'Differs'];
        }
        $totalSaved = $this->countChapterSavedPapers($inst, (int) $chapter['id'], (int) $chapter['standard_id'], (int) $chapter['subject_id']);
        $headline = "{$created} question paper(s) saved in the Exam module for {$chapter['name']}, " . self::PAPER_QUESTIONS . ' questions each.';
        $savedTable = $this->table('published', 'The papers saved in the Exam module', [['type', 'Paper type'], ['paper', 'Paper'], ['questions', 'Questions'], ['marks', 'Marks'], ['saved_in', 'Saved in'], ['pdf', 'PDF'], ['read_back', 'Read back']], $savedRows);

        return [
            'tool' => 'exam_assessment.create_question_paper', 'input' => ['chapter_id' => $chapter['id'], 'approved' => true, 'papers' => $count],
            'summary' => ['papers_saved' => $created, 'total_papers_saved' => $totalSaved, 'papers' => $count],
            'records' => ['fetched' => $count, 'processed' => $count, 'produced' => $created],
            'metrics' => [['label' => 'Papers saved', 'value' => $created], ['label' => 'Questions each', 'value' => self::PAPER_QUESTIONS], ['label' => 'Saved in', 'value' => 'question_paper']],
            'tables' => [$savedTable, $paperTable], 'findings' => array_merge([$headline], $errors), 'sources' => [],
            'gate_checks' => $checks + [
                'approval_matches_papers' => [true, $autoApprove ? 'Automatic execution enabled for the validated papers.' : 'The approval was for exactly these papers.'],
                'papers_saved' => [$errors === [] && count($savedRows) === $count, $errors === [] ? $headline : implode(' | ', $errors)],
            ],
            'final' => ['headline' => $headline, 'next_action' => 'Open the papers under Exam → Question Paper to print them or schedule the online one.'],
        ];
    }

    // ───────────────────────── the chapter queue: runs on the server, not in a browser ─────────────────────────
    //
    // "Run the agents" hands the list of chapters to the server. From then on the background worker (ai:pipeline-worker, or the scheduler's
    // ai:pipeline-tick) runs one pass of the four agents per turn, chapter after chapter, whether or not any page is open. The queue's state is
    // one cache entry per school; every figure in it is what an agent returned. Refreshing or closing the page changes nothing, and opening it
    // again shows where the run is. What each chapter already has is always read again from the database, so a run that was stopped (or lost)
    // is simply started again and carries on from what is really there.

    private const QUEUE_INDEX = 'ea-queue:index';

    private function queueKey(int $inst): string
    {
        return "ea-queue:{$inst}";
    }

    private function queuePriorityKey(int $inst): string
    {
        return "ea-queue:{$inst}:priority-request";
    }

    private function queueBackfillRequestKey(int $inst): string
    {
        return "ea-queue:{$inst}:missing-paper-backfill";
    }

    private function queuePriorityLockKey(int $inst): string
    {
        return "ea-queue:{$inst}:priority-lock";
    }

    /** Preserve the active loop, and temporarily replace it with a one-chapter priority run. */
    public static function suspendQueueForPriority(array $queue, array $chapter, array $priority): array
    {
        $paused = $queue;
        $paused['resume_status'] = $queue['status'] ?? 'running';
        $paused['status'] = 'paused';
        $paused['current_activity'] = 'Paused for a selected priority chapter.';

        $chapter['state'] = 'pending';
        $chapter['note'] = 'Priority chapter requested.';
        $queue['paused_loop'] = $paused;
        $queue['chapters'] = [$chapter];
        $queue['index'] = 0;
        $queue['status'] = 'running';
        $queue['current_agent'] = null;
        $queue['run_id'] = null;
        $queue['waiting'] = null;
        $queue['approvals'] = [];
        $queue['batches'] = [];
        $queue['priority'] = $priority;
        $queue['consecutive_failures'] = 0;
        unset($queue['papers_synced_at']);

        return $queue;
    }

    /** Restore the prior loop after the isolated priority run reaches a terminal chapter state. */
    public static function restorePausedQueueAfterPriority(array $queue): array
    {
        $paused = $queue['paused_loop'] ?? null;
        if (! is_array($paused)) {
            return $queue;
        }

        $priority = $queue['priority'] ?? null;
        $resumeStatus = (string) ($paused['resume_status'] ?? 'running');
        unset($paused['resume_status']);
        $paused['status'] = $resumeStatus;
        $paused['current_agent'] = null;
        $paused['waiting'] = null;
        $paused['approvals'] = [];
        $paused['priority'] = $priority;
        $priorityState = (string) ($priority['state'] ?? 'completed');
        $priorityName = (string) ($priority['chapter_name'] ?? 'Selected chapter');
        $paused['current_activity'] = "Priority chapter {$priorityName} {$priorityState}; original loop resumed.";

        if (isset($paused['agent_statuses']) && is_array($paused['agent_statuses'])) {
            foreach ($paused['agent_statuses'] as &$agent) {
                if (($agent['status'] ?? '') === 'running') {
                    $agent['status'] = 'pending';
                }
            }
            unset($agent);
        }

        return $paused;
    }

    /** @return array<string,mixed>|null */
    private function queueRaw(int $inst): ?array
    {
        $s = SharedPipelineStore::get($this->queueKey($inst));

        return is_array($s) ? $s : null;
    }

    private function queueSave(int $inst, array $s): void
    {
        $s['updated_at'] = Carbon::now()->toIso8601String();
        SharedPipelineStore::put($this->queueKey($inst), $s);
    }

    /** @return array<int,array<string,mixed>> */
    private function buildAgentStatuses(): array
    {
        $out = [];
        foreach ($this->agents() as $n => $a) {
            $out[$n] = [
                'order' => $n,
                'agent_id' => $a['agent_id'],
                'name' => $a['name'],
                'status' => 'pending',
                'activity' => null,
                'duration_ms' => null,
                'started_at' => null,
                'finished_at' => null,
            ];
        }

        return $out;
    }

    private function agentWorkingDescription(int $n, array $ch): string
    {
        $where = trim(($ch['standard'] ?? '') . ' · ' . ($ch['subject'] ?? ''), ' ·');
        $ctx = $where !== '' ? "{$ch['name']} ({$where})" : $ch['name'];

        return match ($n) {
            1 => "Reading chapter concepts, paper types and existing questions for {$ctx}",
            2 => "Generating missing questions in batches for {$ctx}",
            3 => "Assembling question papers across all paper types for {$ctx}",
            default => "Validating and saving question papers in Exam module for {$ctx}",
        };
    }

    /** @param list<array<string,mixed>> $chapters @return array{chapters:list<array<string,mixed>>,changed:bool} */
    private function enrichQueueChapters(int $inst, array $chapters): array
    {
        $missingIds = [];
        foreach ($chapters as $c) {
            if (! isset($c['standard'], $c['subject'], $c['standard_id'], $c['subject_id'])) {
                $missingIds[] = (int) ($c['id'] ?? 0);
            }
        }
        $missingIds = array_values(array_filter(array_unique($missingIds)));
        if ($missingIds === []) {
            return ['chapters' => $chapters, 'changed' => false];
        }

        $rows = DB::table('chapter_master')
            ->where('sub_institute_id', $inst)
            ->whereIn('id', $missingIds)
            ->get(['id', 'chapter_name', 'standard_id', 'subject_id'])
            ->keyBy('id');
        $lk = $this->lk();

        foreach ($chapters as &$c) {
            $row = $rows[(int) ($c['id'] ?? 0)] ?? null;
            if ($row === null) {
                $c['standard_id'] ??= 0;
                $c['standard'] ??= 'Unknown Standard';
                $c['subject_id'] ??= 0;
                $c['subject'] ??= 'Unknown Subject';
                continue;
            }
            $c['standard_id'] = (int) $row->standard_id;
            $c['standard'] = $this->std($lk, $row->standard_id);
            $c['subject_id'] = (int) $row->subject_id;
            $c['subject'] = $this->sub($lk, $row->subject_id);
        }
        unset($c);

        return ['chapters' => $chapters, 'changed' => true];
    }

    /**
     * Pure progress breakdown for Chapters and Standards.
     *
     * @param list<array<string,mixed>> $chapters
     * @return array{chapters:array<string,int>,standards:array<string,int>,standards_list:list<array<string,mixed>>}
     */
    public static function computeQueueProgress(array $chapters): array
    {
        $chDone = $chSkipped = $chFailed = $chProcessing = $chPending = $papersSaved = 0;
        $byStd = [];

        foreach ($chapters as $c) {
            $state = (string) ($c['state'] ?? 'pending');
            $papers = (int) ($c['papers'] ?? 0);
            $papersSaved += $papers;

            $stdId = (int) ($c['standard_id'] ?? 0);
            $stdName = (string) ($c['standard'] ?? ($stdId > 0 ? "Standard #{$stdId}" : 'Unknown Standard'));
            $stdKey = $stdId > 0 ? 'id:' . $stdId : 'name:' . $stdName;

            if (! isset($byStd[$stdKey])) {
                $byStd[$stdKey] = [
                    'standard_id' => $stdId,
                    'standard' => $stdName,
                    'total_chapters' => 0,
                    'completed_chapters' => 0,
                    'processing_chapters' => 0,
                    'pending_chapters' => 0,
                    'failed_chapters' => 0,
                    'papers_saved' => 0,
                ];
            }
            $byStd[$stdKey]['total_chapters']++;
            $byStd[$stdKey]['papers_saved'] += $papers;

            if ($state === 'done') {
                $chDone++;
                $byStd[$stdKey]['completed_chapters']++;
            } elseif ($state === 'skipped') {
                $chSkipped++;
                $byStd[$stdKey]['completed_chapters']++;
            } elseif ($state === 'failed') {
                $chFailed++;
                $byStd[$stdKey]['failed_chapters']++;
            } elseif ($state === 'running' || $state === 'waiting') {
                $chProcessing++;
                $byStd[$stdKey]['processing_chapters']++;
            } else {
                $chPending++;
                $byStd[$stdKey]['pending_chapters']++;
            }
        }

        $stdCompleted = $stdProcessing = $stdPending = 0;
        $standardsList = [];
        foreach ($byStd as $std) {
            $finished = $std['completed_chapters'] + $std['failed_chapters'];
            if ($std['pending_chapters'] === 0 && $std['processing_chapters'] === 0) {
                $status = 'completed';
                $stdCompleted++;
            } elseif ($std['processing_chapters'] > 0 || $finished > 0) {
                $status = 'processing';
                $stdProcessing++;
            } else {
                $status = 'pending';
                $stdPending++;
            }
            $std['status'] = $status;
            $standardsList[] = $std;
        }

        return [
            'chapters' => [
                'total' => count($chapters),
                'completed' => $chDone + $chSkipped,
                'done' => $chDone,
                'skipped' => $chSkipped,
                'failed' => $chFailed,
                'processing' => $chProcessing,
                'pending' => $chPending,
                'papers_saved' => $papersSaved,
            ],
            'standards' => [
                'total' => count($standardsList),
                'completed' => $stdCompleted,
                'processing' => $stdProcessing,
                'pending' => $stdPending,
            ],
            'standards_list' => $standardsList,
        ];
    }

    private function resumeWaitingIfNeeded(int $inst, array $s): array
    {
        if (($s['status'] ?? null) !== 'waiting') {
            return $s;
        }
        $kind = $s['waiting']['kind'] ?? null;
        $val = $s['waiting']['value'] ?? null;
        if ($kind === 'generation' && $val !== null) {
            $s['approvals'] = ['approve_generation' => (int) $val];
        } elseif ($kind === 'publish' && $val !== null) {
            $s['approvals'] = ['approve_publish' => (string) $val];
        }
        $s['auto_approve'] = true;
        $s['waiting'] = null;
        $s['status'] = 'running';
        foreach ($s['chapters'] as &$c) {
            if (($c['state'] ?? '') === 'waiting') {
                $c['state'] = 'running';
            }
        }
        unset($c);
        $this->queueSave($inst, $s);

        return $s;
    }

    /** What the screen may see: everything except who the run acts as. @return array<string,mixed>|null */
    public function queueState(int $inst): ?array
    {
        $s = $this->queueRaw($inst);
        if ($s === null) {
            return null;
        }
        $s = $this->resumeWaitingIfNeeded($inst, $s);
        $enriched = $this->enrichQueueChapters($inst, (array) ($s['chapters'] ?? []));
        $changed = $enriched['changed'];
        if ($changed) {
            $s['chapters'] = $enriched['chapters'];
        }
        $lastSynced = (int) ($s['papers_synced_at'] ?? 0);
        if ($lastSynced <= 0 || (time() - $lastSynced) >= 15) {
            if ($this->reconcileQueueChapterPapers($inst, $s['chapters'])) {
                $changed = true;
            }
            if (($s['status'] ?? '') === 'running') {
                $curIdx = (int) ($s['index'] ?? 0);
                while ($curIdx < count($s['chapters']) && ! in_array($s['chapters'][$curIdx]['state'] ?? 'pending', ['pending', 'running'], true)) {
                    $curIdx++;
                }
                if ($curIdx !== (int) ($s['index'] ?? 0)) {
                    $s['index'] = $curIdx;
                    if ($curIdx >= count($s['chapters'])) {
                        $s['status'] = 'completed';
                        $s['current_agent'] = null;
                        $s['current_activity'] = 'All chapters and paper types completed.';
                    }
                    $changed = true;
                }
            }
            $s['papers_synced_at'] = time();
            $changed = true;
        }
        if ($changed) {
            $this->queueSave($inst, $s);
        }

        $priorityRequest = SharedPipelineStore::get($this->queuePriorityKey($inst));
        if (is_array($priorityRequest['priority'] ?? null)) {
            $s['priority'] = $priorityRequest['priority'];
            if (! in_array($s['status'] ?? null, ['running', 'completed'], true)) {
                $s['priority']['state'] = 'cancelled';
                $s['priority']['note'] = 'The chapter loop ended before this priority request could run.';
                $s['priority']['finished_at'] = Carbon::now()->toIso8601String();
                SharedPipelineStore::forget($this->queuePriorityKey($inst));
            }
        }

        $progress = self::computeQueueProgress($s['chapters']);
        $idx = (int) ($s['index'] ?? 0);
        $curCh = $s['chapters'][$idx] ?? null;
        if (is_array($curCh)) {
            $curCh['index'] = $idx;
            $curCh['number'] = $idx + 1;
        }

        $pausedLoop = $s['paused_loop'] ?? null;
        if (is_array($pausedLoop)) {
            $pausedChapters = (array) ($pausedLoop['chapters'] ?? []);
            $pausedProgress = self::computeQueueProgress($pausedChapters);
            $pausedIndex = (int) ($pausedLoop['index'] ?? 0);
            $pausedChapter = $pausedChapters[$pausedIndex] ?? null;
            if (is_array($pausedChapter)) {
                $pausedChapter['index'] = $pausedIndex;
                $pausedChapter['number'] = $pausedIndex + 1;
            }
            $s['paused_loop'] = [
                'status' => 'paused',
                'index' => $pausedIndex,
                'total' => count($pausedChapters),
                'current_chapter' => $pausedChapter,
                'progress' => $pausedProgress['chapters'],
            ];
        }

        $backfill = $s['backfill'] ?? null;
        $backfillRequest = SharedPipelineStore::get($this->queueBackfillRequestKey($inst));
        if (is_array($backfillRequest) && ($backfill['status'] ?? null) !== 'running') {
            $backfillChapters = array_map(static fn (array $chapter) => $chapter + [
                'state' => 'pending',
                'papers_saved' => 0,
                'missing_types' => [],
                'note' => null,
            ], (array) ($backfillRequest['chapters'] ?? []));
            $backfill = [
                'status' => 'queued',
                'chapters' => $backfillChapters,
                'index' => 0,
                'started_at' => $backfillRequest['requested_at'] ?? null,
                'note' => 'Only missing paper types will be added; completed chapters and existing papers will not be restarted.',
            ];
        }
        if (is_array($backfill)) {
            $backfillChapters = (array) ($backfill['chapters'] ?? []);
            $backfill['progress'] = self::computePaperBackfillProgress($backfillChapters);
            $backfill['current_chapter'] = $backfillChapters[(int) ($backfill['index'] ?? 0)] ?? null;
            unset($backfill['ctx']);
            $s['backfill'] = $backfill;
        }

        unset($s['ctx']);
        $s['auto_approve'] = true;
        $s['waiting'] = null;
        $s['agents'] = array_values((array) ($s['agent_statuses'] ?? $this->buildAgentStatuses()));
        $s['current_chapter'] = $curCh;
        $s['current_activity'] = $s['current_activity'] ?? ($s['note'] ?? null);
        $s['progress'] = ['chapters' => $progress['chapters'], 'standards' => $progress['standards']];
        $s['standards'] = $progress['standards_list'];
        $s['server_time'] = Carbon::now()->toIso8601String();

        return $s;
    }

    /**
     * Select only chapters already completed by the continuous queue.
     *
     * @param list<array<string,mixed>> $chapters
     * @return list<array<string,mixed>>
     */
    public static function completedQueueChapters(array $chapters): array
    {
        return array_values(array_filter($chapters, static fn ($chapter) => is_array($chapter)
            && ($chapter['state'] ?? null) === 'done'
            && (int) ($chapter['id'] ?? 0) > 0));
    }

    /**
     * @param list<array<string,mixed>> $chapters
     * @return array{total:int,processed:int,completed:int,failed:int,skipped:int,pending:int,processing:int,papers_saved:int}
     */
    private static function computePaperBackfillProgress(array $chapters): array
    {
        $counts = ['completed' => 0, 'failed' => 0, 'skipped' => 0, 'pending' => 0, 'processing' => 0, 'papers_saved' => 0];
        foreach ($chapters as $chapter) {
            $state = (string) ($chapter['state'] ?? 'pending');
            if (array_key_exists($state, $counts)) {
                $counts[$state]++;
            }
            $counts['papers_saved'] += (int) ($chapter['papers_saved'] ?? 0);
        }

        return [
            'total' => count($chapters),
            'processed' => $counts['completed'] + $counts['failed'] + $counts['skipped'],
            ...$counts,
        ];
    }

    /**
     * @param list<int> $chapterIds in the order they are to be processed (empty = all chapters of the school)
     * @param array<string,mixed> $options easy_pct, hard_pct, auto_approve
     * @return array<string,mixed>
     */
    public function startQueue(int $inst, McpRequestContext $base, array $chapterIds, array $options): array
    {
        $cur = $this->queueRaw($inst);
        if (($cur !== null && $cur['status'] === 'running')
            || SharedPipelineStore::has($this->queueBackfillRequestKey($inst))
            || ($cur['backfill']['status'] ?? null) === 'running') {
            throw new \RuntimeException('A run is already in progress for this school. Stop it first, or wait for it to finish.');
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $chapterIds))));
        $query = DB::table('chapter_master')->where('sub_institute_id', $inst);
        if ($ids !== []) {
            $rows = $query->whereIn('id', $ids)->get(['id', 'chapter_name', 'standard_id', 'subject_id'])->keyBy('id');
        } else {
            $rows = $query->orderBy('standard_id')->orderBy('subject_id')->orderBy('id')->get(['id', 'chapter_name', 'standard_id', 'subject_id'])->keyBy('id');
            $ids = $rows->keys()->map(fn ($id) => (int) $id)->all();
        }

        $lk = $this->lk();
        $chapters = [];
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $r = $rows[$id];
                $chapters[] = [
                    'id' => (int) $r->id,
                    'name' => (string) $r->chapter_name,
                    'standard_id' => (int) $r->standard_id,
                    'standard' => $this->std($lk, $r->standard_id),
                    'subject_id' => (int) $r->subject_id,
                    'subject' => $this->sub($lk, $r->subject_id),
                    'state' => 'pending',
                    'papers' => 0,
                    'note' => '',
                ];
            }
        }
        if ($chapters === []) {
            throw new \RuntimeException('None of the chosen chapters belongs to this school.');
        }

        $hydrated = $this->hydrateCompletedChapters($inst, $chapters);
        $chapters = $hydrated['chapters'];
        $firstPending = (int) $hydrated['first_pending'];
        $allAlreadyDone = $firstPending >= count($chapters);
        $activity = $hydrated['done_count'] > 0
            ? ($allAlreadyDone
                ? "All {$hydrated['done_count']} chapter(s) already have {$hydrated['papers_total']} saved paper(s)."
                : "Resumed with {$hydrated['done_count']} completed chapter(s) ({$hydrated['papers_total']} paper(s) already saved); starting from {$chapters[$firstPending]['name']}.")
            : 'Starting automatic execution across ' . count($chapters) . ' chapter(s)…';

        $this->queueSave($inst, [
            'status' => $allAlreadyDone ? 'completed' : 'running',
            'ctx' => ['user' => $base->userId, 'role' => $base->role, 'profile' => $base->userProfileId, 'client' => $base->clientId, 'term' => $base->termId, 'admin' => $base->isAdmin],
            'options' => ['easy_pct' => max(0, min(100, (int) ($options['easy_pct'] ?? 30))), 'hard_pct' => max(0, min(100, (int) ($options['hard_pct'] ?? 20)))],
            'auto_approve' => true,
            'chapters' => $chapters, 'index' => $firstPending, 'approvals' => [], 'waiting' => null, 'batches' => [], 'current_agent' => null, 'run_id' => null,
            'agent_statuses' => $this->buildAgentStatuses(),
            'current_activity' => $activity,
            'consecutive_failures' => 0,
            'papers_synced_at' => time(),
            'started_at' => Carbon::now()->toIso8601String(), 'note' => null,
        ]);
        $index = SharedPipelineStore::get(self::QUEUE_INDEX, []);
        $index = is_array($index) ? $index : [];
        SharedPipelineStore::put(self::QUEUE_INDEX, array_values(array_unique(array_merge($index, [$inst]))));

        return $this->queueState($inst);
    }

    /** Queue a paper-only pass over completed chapters without changing their sequence state. */
    public function backfillMissingPapersForCompletedChapters(int $inst, McpRequestContext $base): array
    {
        $queue = $this->queueRaw($inst);
        if ($queue === null) {
            throw new \RuntimeException('There is no chapter sequence to check for completed chapters.');
        }
        if (in_array($queue['priority']['state'] ?? null, ['queued', 'running'], true)) {
            throw new \RuntimeException('Wait for the selected chapter run to finish before adding missing papers.');
        }
        if (SharedPipelineStore::has($this->queueBackfillRequestKey($inst)) || ($queue['backfill']['status'] ?? null) === 'running') {
            throw new \RuntimeException('A missing-paper pass is already queued or running.');
        }

        $completed = self::completedQueueChapters((array) ($queue['chapters'] ?? []));
        if ($completed === []) {
            throw new \RuntimeException('There are no completed chapters in this sequence to check.');
        }

        $request = [
            'chapter_ids' => array_values(array_unique(array_map(static fn ($chapter) => (int) $chapter['id'], $completed))),
            'chapters' => array_map(static fn (array $chapter) => array_intersect_key($chapter, array_flip(['id', 'name', 'standard', 'subject', 'standard_id', 'subject_id'])), $completed),
            'ctx' => ['user' => $base->userId, 'role' => $base->role, 'profile' => $base->userProfileId, 'client' => $base->clientId, 'term' => $base->termId, 'admin' => $base->isAdmin],
            'options' => (array) ($queue['options'] ?? ['easy_pct' => 30, 'hard_pct' => 20]),
            'requested_at' => Carbon::now()->toIso8601String(),
        ];
        if (! SharedPipelineStore::add($this->queueBackfillRequestKey($inst), $request, 604800)) {
            throw new \RuntimeException('A missing-paper pass was just queued. Refresh the queue to see its progress.');
        }

        $index = SharedPipelineStore::get(self::QUEUE_INDEX, []);
        $index = is_array($index) ? $index : [];
        SharedPipelineStore::put(self::QUEUE_INDEX, array_values(array_unique(array_merge($index, [$inst]))));

        return $this->queueState($inst) ?? throw new \RuntimeException('The chapter queue could not be read after queuing the missing-paper pass.');
    }

    /** Queue one school-owned chapter ahead of the active sequence, preserving the sequence to resume afterward. */
    public function prioritizeQueue(int $inst, int $chapterId): array
    {
        $queue = $this->queueRaw($inst);
        if ($queue === null || ! in_array($queue['status'] ?? null, ['running', 'waiting', 'completed'], true)) {
            throw new \RuntimeException('A chapter can only be prioritized while the chapter loop is running.');
        }

        $row = DB::table('chapter_master')
            ->where('sub_institute_id', $inst)
            ->where('id', $chapterId)
            ->first(['id', 'chapter_name', 'standard_id', 'subject_id']);
        if ($row === null) {
            throw new \RuntimeException('The selected chapter does not belong to this school.');
        }

        $lk = $this->lk();
        $chapter = [
            'id' => (int) $row->id,
            'name' => (string) $row->chapter_name,
            'standard_id' => (int) $row->standard_id,
            'standard' => $this->std($lk, $row->standard_id),
            'subject_id' => (int) $row->subject_id,
            'subject' => $this->sub($lk, $row->subject_id),
            'state' => 'pending',
            'papers' => 0,
            'note' => 'Queued for the next safe worker checkpoint.',
        ];
        $state = $this->queueState($inst);
        if ($state === null) {
            throw new \RuntimeException('The chapter loop ended before the priority request could be queued.');
        }

        $lock = SharedPipelineStore::lock($this->queuePriorityLockKey($inst), 10);
        if (! $lock->get()) {
            throw new \RuntimeException('Another priority chapter request is being processed. Try again shortly.');
        }

        try {
            $queue = $this->queueRaw($inst);
            if ($queue === null || ! in_array($queue['status'] ?? null, ['running', 'waiting', 'completed'], true)) {
                throw new \RuntimeException('The chapter loop is no longer running. Start a new run instead.');
            }

            $pending = SharedPipelineStore::get($this->queuePriorityKey($inst));
            $activePriority = (array) ($queue['priority'] ?? []);
            if (is_array($pending) || in_array($activePriority['state'] ?? null, ['queued', 'running'], true)) {
                throw new \RuntimeException('A priority chapter is already queued or running. Wait for it to finish first.');
            }

            $priority = [
                'chapter_id' => $chapter['id'],
                'chapter_name' => $chapter['name'],
                'standard' => $chapter['standard'],
                'subject' => $chapter['subject'],
                'state' => 'queued',
                'note' => 'Queued for the next safe worker checkpoint; the existing loop will resume afterward.',
                'requested_at' => Carbon::now()->toIso8601String(),
                'finished_at' => null,
                'run_id' => null,
                'papers_saved' => 0,
                'agents' => [],
                'batches' => [],
            ];
            SharedPipelineStore::put($this->queuePriorityKey($inst), ['priority' => $priority, 'chapter' => $chapter], 604800);
        } finally {
            optional($lock)->release();
        }

        $state['priority'] = $priority;

        return $state;
    }

    /** @return array<string,mixed>|null */
    public function stopQueue(int $inst): ?array
    {
        $s = $this->queueRaw($inst);
        $backfillRequested = SharedPipelineStore::has($this->queueBackfillRequestKey($inst));
        if ($s !== null && (in_array($s['status'], ['running', 'waiting'], true)
            || ($s['backfill']['status'] ?? null) === 'running'
            || $backfillRequested)) {
            if (in_array($s['status'], ['running', 'waiting'], true)) {
                $s['status'] = 'stopped';
                $s['waiting'] = null;
                $s['current_agent'] = null;
                $s['current_activity'] = 'Stopped by user.';
                $s['note'] = 'Stopped by user. Completed chapters remain completed.';
                foreach ($s['chapters'] as &$c) {
                    if ($c['state'] === 'running' || $c['state'] === 'waiting') {
                        $c['state'] = 'pending';
                    }
                }
                unset($c);
                if (isset($s['agent_statuses']) && is_array($s['agent_statuses'])) {
                    foreach ($s['agent_statuses'] as &$a) {
                        if (($a['status'] ?? '') === 'running') {
                            $a['status'] = 'pending';
                        }
                    }
                    unset($a);
                }
            }
            if (in_array($s['priority']['state'] ?? null, ['queued', 'running'], true)) {
                $s['priority']['state'] = 'cancelled';
                $s['priority']['note'] = 'Priority run cancelled because the chapter loop was stopped.';
                $s['priority']['finished_at'] = Carbon::now()->toIso8601String();
            }
            if (($s['backfill']['status'] ?? null) === 'running' || $backfillRequested) {
                $s['backfill']['status'] = 'stopped';
                $s['backfill']['note'] = 'Stopped by user. Completed chapters and saved papers were left unchanged.';
                $s['backfill']['finished_at'] = Carbon::now()->toIso8601String();
                if (isset($s['backfill']['chapters']) && is_array($s['backfill']['chapters'])) {
                    foreach ($s['backfill']['chapters'] as &$backfillChapter) {
                        if (($backfillChapter['state'] ?? null) === 'running') {
                            $backfillChapter['state'] = 'pending';
                        }
                    }
                    unset($backfillChapter);
                }
            }
            SharedPipelineStore::forget($this->queueBackfillRequestKey($inst));
            $this->queueSave($inst, $s);

            $priorityLock = SharedPipelineStore::lock($this->queuePriorityLockKey($inst), 10);
            if ($priorityLock->get()) {
                SharedPipelineStore::forget($this->queuePriorityKey($inst));
                $priorityLock->release();
            }
        }

        return $this->queueState($inst);
    }

    /** Apply a queued priority chapter only at a safe boundary between chapter runs. */
    private function applyQueuedPriority(int $inst, array $s): array
    {
        $lock = SharedPipelineStore::lock($this->queuePriorityLockKey($inst), 10);
        if (! $lock->get()) {
            return $s;
        }

        try {
            $request = SharedPipelineStore::get($this->queuePriorityKey($inst));
            if (! is_array($request) || ! is_array($request['chapter'] ?? null) || ! is_array($request['priority'] ?? null)) {
                return $s;
            }

            $latest = $this->queueRaw($inst);
            if ($latest === null || ! in_array($latest['status'] ?? null, ['running', 'completed'], true)) {
                SharedPipelineStore::forget($this->queuePriorityKey($inst));
                $latest ??= $s;
                $latest['priority'] = array_merge($request['priority'], [
                    'state' => 'cancelled',
                    'note' => 'The chapter loop stopped before this priority request could run.',
                    'finished_at' => Carbon::now()->toIso8601String(),
                ]);
                if ($this->queueRaw($inst) !== null) {
                    $this->queueSave($inst, $latest);
                }

                return $latest;
            }
            if (! in_array($s['status'] ?? null, ['running', 'completed'], true)) {
                return $s;
            }

            $s = self::suspendQueueForPriority($s, $request['chapter'], array_merge($request['priority'], [
                'state' => 'queued',
                'note' => 'Scheduled for the next safe checkpoint; the existing chapter loop will resume afterward.',
            ]));
            $s['agent_statuses'] = $this->buildAgentStatuses();
            $s['started_at'] = $request['priority']['requested_at'];
            $s['current_activity'] = 'Original chapter loop paused; running priority chapter ' . $request['priority']['chapter_name'] . '.';
            $this->queueSave($inst, $s);
            SharedPipelineStore::forget($this->queuePriorityKey($inst));

            return $s;
        } finally {
            optional($lock)->release();
        }
    }

    /** The person's approval for exactly what the run is waiting on. @return array<string,mixed>|null */
    public function approveQueue(int $inst, string $kind): ?array
    {
        $s = $this->queueRaw($inst);
        if ($s === null || $s['status'] !== 'waiting' || ($s['waiting']['kind'] ?? null) !== $kind) {
            throw new \RuntimeException('The run is not waiting for that approval.');
        }
        $s['approvals'] = $kind === 'generation' ? ['approve_generation' => (int) $s['waiting']['value']] : ['approve_publish' => (string) $s['waiting']['value']];
        $s['waiting'] = null;
        $s['status'] = 'running';
        $this->queueSave($inst, $s);

        return $this->queueState($inst);
    }

    private function initializePaperBackfillRequest(int $inst, array &$s): void
    {
        $request = SharedPipelineStore::pull($this->queueBackfillRequestKey($inst));
        if (! is_array($request)) {
            return;
        }

        $requestedIds = array_fill_keys(array_map('intval', (array) ($request['chapter_ids'] ?? [])), true);
        $items = [];
        foreach (self::completedQueueChapters((array) ($s['chapters'] ?? [])) as $chapter) {
            $chapterId = (int) $chapter['id'];
            if (! isset($requestedIds[$chapterId])) {
                continue;
            }
            $items[] = array_intersect_key($chapter, array_flip(['id', 'name', 'standard', 'subject', 'standard_id', 'subject_id'])) + [
                'state' => 'pending',
                'papers_saved' => 0,
                'missing_types' => [],
                'note' => null,
            ];
        }

        $s['backfill'] = [
            'status' => $items === [] ? 'completed' : 'running',
            'chapters' => $items,
            'index' => 0,
            'ctx' => (array) ($request['ctx'] ?? []),
            'options' => (array) ($request['options'] ?? ['easy_pct' => 30, 'hard_pct' => 20]),
            'started_at' => $request['requested_at'] ?? Carbon::now()->toIso8601String(),
            'finished_at' => $items === [] ? Carbon::now()->toIso8601String() : null,
            'note' => $items === [] ? 'No completed chapters remain in this sequence.' : 'Checking completed chapters and adding only missing paper types.',
        ];
        $this->queueSave($inst, $s);
    }

    private function advancePaperBackfill(int $inst, array $s): void
    {
        $backfill = (array) ($s['backfill'] ?? []);
        $chapters = (array) ($backfill['chapters'] ?? []);
        $index = (int) ($backfill['index'] ?? 0);
        while ($index < count($chapters) && ($chapters[$index]['state'] ?? null) !== 'pending') {
            $index++;
        }
        if ($index >= count($chapters)) {
            $backfill['index'] = count($chapters);
            $backfill['status'] = 'completed';
            $backfill['finished_at'] = Carbon::now()->toIso8601String();
            $backfill['note'] = 'Missing-paper check finished. Completed chapters were not restarted.';
            $s['backfill'] = $backfill;
            $this->queueSave($inst, $s);

            return;
        }

        $backfill['index'] = $index;
        $chapters[$index]['state'] = 'running';
        $backfill['chapters'] = $chapters;
        $backfill['current_chapter_id'] = (int) $chapters[$index]['id'];
        $s['backfill'] = $backfill;
        $this->queueSave($inst, $s);

        $chapterId = (int) $chapters[$index]['id'];
        $note = '';
        $paperCount = 0;
        $savedCount = 0;
        $resultState = 'failed';
        try {
            $row = $this->chapterRow($inst, $chapterId);
            if ($row === null) {
                throw new \RuntimeException('The completed chapter no longer belongs to this school.');
            }

            $bank = app(ChapterQuestionBankFiller::class);
            $pool = $bank->questionPool($inst, $chapterId);
            $plan = $this->paperPlan($inst, $row, $pool, (array) ($backfill['options'] ?? []));
            $todo = array_values(array_filter($plan['rows'], static fn ($paper) => $paper['paper_id'] === null));
            $missingTypes = array_values(array_map(static fn ($paper) => (string) $paper['type'], $todo));
            $short = array_filter($todo, static fn ($paper) => count($paper['ids']) !== self::PAPER_QUESTIONS);
            $chapters[$index]['missing_types'] = $missingTypes;

            if ($todo === []) {
                $resultState = 'completed';
                $note = 'Every configured paper type already has a complete paper; nothing was regenerated.';
            } elseif ($bank->shortfall($inst, $chapterId)['needs'] || $short !== []) {
                $resultState = 'skipped';
                $note = 'Not enough unused, valid questions are available for every missing paper. No question-bank generation or existing-paper changes were made.';
            } else {
                $lk = $this->lk();
                $chapter = [
                    'id' => $chapterId,
                    'name' => (string) $row->chapter_name,
                    'standard_id' => (int) $row->standard_id,
                    'standard' => $this->std($lk, $row->standard_id),
                    'subject_id' => (int) $row->subject_id,
                    'subject' => $this->sub($lk, $row->subject_id),
                ];
                $options = [
                    'chapter_id' => $chapterId,
                    'easy_pct' => (int) ($backfill['options']['easy_pct'] ?? 30),
                    'hard_pct' => (int) ($backfill['options']['hard_pct'] ?? 20),
                    'auto_approve' => true,
                ];
                $built = $this->agent3(['inst' => $inst, 'data' => ['chapter' => $chapter], 'options' => $options]);
                $papers = (array) ($built['data']['papers'] ?? []);
                if ($papers === []) {
                    $resultState = 'failed';
                    $note = 'The missing papers could not be assembled. Retry the missing-paper pass after checking the chapter question bank.';
                } else {
                    $ctxData = (array) ($backfill['ctx'] ?? []);
                    $ctx = new McpRequestContext(
                        (int) ($ctxData['user'] ?? 0),
                        (string) ($ctxData['role'] ?? ''),
                        $inst,
                        [$inst],
                        $ctxData['profile'] ?? null,
                        $ctxData['client'] ?? null,
                        null,
                        $ctxData['term'] ?? null,
                        (bool) ($ctxData['admin'] ?? false),
                        false,
                    );
                    $published = $this->agent4([
                        'inst' => $inst,
                        'data' => ['chapter' => $chapter, 'papers' => $papers],
                        'options' => $options,
                    ], $ctx);
                    $savedCount = (int) ($published['summary']['papers_saved'] ?? 0);
                    $resultState = ! empty($published['gate_checks']['papers_saved'][0]) ? 'completed' : 'failed';
                    $note = (string) ($published['final']['headline'] ?? $published['findings'][0] ?? 'Missing-paper pass finished.');
                }
            }

            $paperCount = $this->countChapterSavedPapers($inst, $chapterId, (int) $row->standard_id, (int) $row->subject_id);
            foreach ($s['chapters'] as &$queueChapter) {
                if ((int) ($queueChapter['id'] ?? 0) === $chapterId) {
                    $queueChapter['papers'] = $paperCount;
                    if (($queueChapter['state'] ?? null) === 'done') {
                        $queueChapter['note'] = "{$paperCount} question paper(s) saved in the Exam module for {$queueChapter['name']}, " . self::PAPER_QUESTIONS . ' questions each.';
                    }
                    break;
                }
            }
            unset($queueChapter);
        } catch (Throwable $e) {
            Log::warning("Exam Assessment missing-paper backfill failed for school {$inst}, chapter {$chapterId}: " . $e->getMessage());
            $note = 'The missing-paper check failed. Retry the missing-paper pass; existing papers were left in place.';
        }

        $backfill['chapters'][$index]['state'] = $resultState;
        $backfill['chapters'][$index]['papers_saved'] = $savedCount;
        $backfill['chapters'][$index]['note'] = $note;
        $backfill['index'] = $index + 1;
        if ($backfill['index'] >= count($backfill['chapters'])) {
            $backfill['status'] = 'completed';
            $backfill['finished_at'] = Carbon::now()->toIso8601String();
            $backfill['note'] = 'Missing-paper check finished. Completed chapters were not restarted.';
        }
        $s['backfill'] = $backfill;
        $this->queueSave($inst, $s);
    }

    /** Processes the current chapter continuously across all 4 agents (and all batches) without pausing for manual approval. */
    public function advanceQueue(int $inst): void
    {
        $lock = SharedPipelineStore::lock("ea-queue-run:{$inst}", 1500);
        if (! $lock->get()) {
            return;
        }

        try {
            $s = $this->queueRaw($inst);
            if ($s === null) {
                return;
            }
            $s = $this->resumeWaitingIfNeeded($inst, $s);
            $hasPriorityRequest = SharedPipelineStore::has($this->queuePriorityKey($inst));
            $hasBackfillRequest = SharedPipelineStore::has($this->queueBackfillRequestKey($inst));
            $backfillRunning = ($s['backfill']['status'] ?? null) === 'running';
            if ($s['status'] !== 'running' && ! ($s['status'] === 'completed' && $hasPriorityRequest)
                && ! $hasBackfillRequest && ! $backfillRunning) {
                return;
            }
            $s = $this->applyQueuedPriority($inst, $s);
            $priorityRunning = in_array($s['priority']['state'] ?? null, ['queued', 'running'], true);
            if (! $priorityRunning && SharedPipelineStore::has($this->queueBackfillRequestKey($inst))) {
                $this->initializePaperBackfillRequest($inst, $s);
            }
            if (! $priorityRunning && ($s['backfill']['status'] ?? null) === 'running') {
                $this->advancePaperBackfill($inst, $s);
                $s = $this->queueRaw($inst) ?? $s;
                if ($s['status'] !== 'running') {
                    return;
                }
            }
            if ($s['status'] !== 'running') {
                return;
            }

            $enriched = $this->enrichQueueChapters($inst, (array) ($s['chapters'] ?? []));
            if ($enriched['changed']) {
                $s['chapters'] = $enriched['chapters'];
            }
            $this->reconcileQueueChapterPapers($inst, $s['chapters']);

            $i = (int) $s['index'];
            while ($i < count($s['chapters']) && ($s['chapters'][$i]['state'] ?? 'pending') !== 'pending') {
                $i++;
            }
            $s['index'] = $i;
            if ($i >= count($s['chapters'])) {
                $s['status'] = 'completed';
                $s['current_agent'] = null;
                $s['current_activity'] = 'All chapters and paper types completed.';
                $this->queueSave($inst, $s);

                return;
            }

            $c = $s['ctx'];
            $ctx = new McpRequestContext((int) $c['user'], (string) $c['role'], $inst, [$inst], $c['profile'] ?? null, $c['client'] ?? null, null, $c['term'] ?? null, (bool) ($c['admin'] ?? false), false);
            $ch = $s['chapters'][$i];
            $s['chapters'][$i]['state'] = 'running';
            if (($s['priority']['chapter_id'] ?? null) === ($ch['id'] ?? null) && ($s['priority']['state'] ?? null) === 'queued') {
                $s['priority']['state'] = 'running';
                $s['priority']['note'] = 'The selected chapter is now running; the original chapter loop will resume afterward.';
            }
            $s['agent_statuses'] = $this->buildAgentStatuses();
            $chapterDeadline = time() + 600;

            while (true) {
                $now = $this->queueRaw($inst);
                if ($now === null || $now['status'] !== 'running') {
                    return; // stopped while this pass was running: the stop is kept as it is
                }

                $approvals = $s['approvals'];
                $s['approvals'] = [];
                $opts = [
                    'chapter_id' => $ch['id'],
                    'easy_pct' => $s['options']['easy_pct'],
                    'hard_pct' => $s['options']['hard_pct'],
                    'auto_approve' => true,
                ] + $approvals;
                $runId = null;
                $continueChapter = false;

                for ($n = 1; $n <= $this->stepCount(); $n++) {
                    $now = $this->queueRaw($inst);
                    if ($now === null || $now['status'] !== 'running') {
                        return;
                    }

                    $agentMeta = $this->agents()[$n];
                    $workingDesc = $this->agentWorkingDescription($n, $ch);
                    $s['current_agent'] = $n;
                    $s['current_activity'] = "Agent {$n} · {$agentMeta['name']}: {$workingDesc}";
                    $s['agent_statuses'][$n] = [
                        'order' => $n,
                        'agent_id' => $agentMeta['agent_id'],
                        'name' => $agentMeta['name'],
                        'status' => 'running',
                        'activity' => $workingDesc,
                        'duration_ms' => null,
                        'started_at' => Carbon::now()->toIso8601String(),
                        'finished_at' => null,
                    ];
                    $this->queueSave($inst, $s);

                    $r = $this->runStep($inst, $ctx, $n, $n === 1 ? $opts : ['run_id' => $runId]);
                    if ($n === 1 && isset($r['run_id'])) {
                        $runId = $r['run_id'];
                        $s['run_id'] = $runId;
                    }
                    if (! ($r['success'] ?? false)) {
                        $err = (string) ($r['error'] ?? 'An agent stopped at its quality gate.');
                        $s['agent_statuses'][$n]['status'] = 'failed';
                        $s['agent_statuses'][$n]['activity'] = $err;
                        $s['agent_statuses'][$n]['finished_at'] = Carbon::now()->toIso8601String();
                        for ($k = $n + 1; $k <= $this->stepCount(); $k++) {
                            $s['agent_statuses'][$k]['status'] = 'skipped';
                        }
                        $this->handleChapterFailure($s, $i, $ch, $err);
                        $s = $this->applyQueuedPriority($inst, $s);
                        $this->queueSave($inst, $s);

                        return;
                    }

                    $stepFinding = (string) (($r['step_result']['findings'][0] ?? '') ?: ($r['final_output']['headline'] ?? $workingDesc));
                    $s['agent_statuses'][$n]['status'] = 'completed';
                    $s['agent_statuses'][$n]['activity'] = $stepFinding;
                    $s['agent_statuses'][$n]['duration_ms'] = (int) ($r['step_result']['duration_ms'] ?? 0);
                    $s['agent_statuses'][$n]['finished_at'] = Carbon::now()->toIso8601String();

                    if (empty($r['report_complete'])) {
                        $this->queueSave($inst, $s);
                        continue;
                    }

                    $sum = (array) ($r['step_result']['output_summary'] ?? []);
                    $headline = (string) ($r['final_output']['headline'] ?? $r['note'] ?? '');
                    if (isset($sum['total_papers_saved'])) {
                        $s['chapters'][$i]['papers'] = max((int) $s['chapters'][$i]['papers'], (int) $sum['total_papers_saved']);
                    } elseif ($n === 4 && isset($sum['papers_saved'])) {
                        $s['chapters'][$i]['papers'] += (int) $sum['papers_saved'];
                    }
                    if (($n === 3 || $n === 4) && (int) $s['chapters'][$i]['papers'] > 0 && (str_starts_with($headline, '0 question paper(s) saved') || str_contains($headline, 'nothing to build') || preg_match('/^\d+\s+question paper\(s\)\s+saved\b/i', $headline))) {
                        $savedCount = (int) $s['chapters'][$i]['papers'];
                        $headline = "{$savedCount} question paper(s) saved in the Exam module for {$ch['name']}, " . self::PAPER_QUESTIONS . ' questions each.';
                    }
                    if ($n === 2 && isset($sum['batch'])) {
                        $s['batches'][] = [
                            'chapter' => $ch['name'],
                            'standard' => $ch['standard'] ?? '',
                            'subject' => $ch['subject'] ?? '',
                            'type' => (string) ($sum['question_type'] ?? ''),
                            'batch' => (int) $sum['batch'],
                            'asked' => (int) ($sum['asked'] ?? 0),
                            'stored' => (int) ($sum['generated'] ?? 0),
                            'duplicates' => (int) ($sum['duplicates'] ?? 0),
                            'invalid' => (int) ($sum['invalid'] ?? 0),
                            'remaining' => (int) ($sum['remaining'] ?? 0),
                            'at' => Carbon::now()->toIso8601String(),
                        ];
                        $s['batches'] = array_slice($s['batches'], -300);
                    }

                    if ($n === 1 && ! empty($sum['skipped'])) {
                        for ($k = 2; $k <= $this->stepCount(); $k++) {
                            $s['agent_statuses'][$k]['status'] = 'skipped';
                        }
                        $s['consecutive_failures'] = 0;
                        $this->queueChapterDone($s, $i, 'skipped', $headline);
                        $s = $this->applyQueuedPriority($inst, $s);
                    } elseif ($n === 2 && ! empty($sum['continue_generation'])) {
                        $s['approvals'] = ['approve_generation' => (int) $sum['continue_generation']];
                        $s['chapters'][$i]['note'] = $headline;
                        $s['agent_statuses'][2]['status'] = 'running';
                        $s['current_activity'] = "Agent 2 · Question Generator: {$headline} — {$ch['name']} ({$ch['standard']} · {$ch['subject']})";
                        $continueChapter = true;
                    } elseif ($n === 2 && isset($sum['waiting_for_approval']) && is_int($sum['waiting_for_approval'])) {
                        $s['approvals'] = ['approve_generation' => (int) $sum['waiting_for_approval']];
                        $s['chapters'][$i]['note'] = $headline;
                        $s['agent_statuses'][2]['status'] = 'running';
                        $continueChapter = true;
                    } elseif ($n === 4 && ! empty($sum['waiting_for_approval']) && isset($sum['fingerprint'])) {
                        $s['approvals'] = ['approve_publish' => (string) $sum['fingerprint']];
                        $s['chapters'][$i]['note'] = $headline;
                        $s['agent_statuses'][4]['status'] = 'running';
                        $continueChapter = true;
                    } else {
                        for ($k = $n + 1; $k <= $this->stepCount(); $k++) {
                            $s['agent_statuses'][$k]['status'] = 'skipped';
                        }
                        $s['consecutive_failures'] = 0;
                        $this->queueChapterDone($s, $i, 'done', $headline);
                        $s = $this->applyQueuedPriority($inst, $s);
                    }
                    break;
                }

                if ($continueChapter && SharedPipelineStore::has($this->queuePriorityKey($inst))) {
                    if (isset($s['chapters'][$i]) && ($s['chapters'][$i]['state'] ?? null) === 'running') {
                        $s['chapters'][$i]['state'] = 'pending';
                    }
                    $this->queueSave($inst, $s);
                    $s = $this->applyQueuedPriority($inst, $s);
                    $i = (int) $s['index'];
                    $ch = $s['chapters'][$i];
                    $s['chapters'][$i]['state'] = 'running';
                    if (($s['priority']['chapter_id'] ?? null) === ($ch['id'] ?? null) && ($s['priority']['state'] ?? null) === 'queued') {
                        $s['priority']['state'] = 'running';
                        $s['priority']['note'] = 'The selected chapter is now running; the original chapter loop will resume afterward.';
                    }
                    $s['agent_statuses'] = $this->buildAgentStatuses();
                    $chapterDeadline = time() + 600;
                    $this->queueSave($inst, $s);
                    continue;
                }

                if (! $continueChapter || time() >= $chapterDeadline) {
                    break;
                }
                $this->queueSave($inst, $s);
            }

            $s['current_agent'] = null;
            if ($s['status'] === 'completed') {
                $s['current_activity'] = 'All chapters and paper types completed.';
            } elseif ($continueChapter) {
                $s['current_agent'] = 2;
            }
            $this->queueSave($inst, $s);
        } catch (Throwable $e) {
            Log::warning($this->module() . ' chapter queue failed: ' . $e->getMessage());
            $s = $this->queueRaw($inst);
            if ($s !== null && $s['status'] === 'running') {
                $i = (int) $s['index'];
                $ch = $s['chapters'][$i] ?? ['name' => 'Chapter'];
                $this->handleChapterFailure($s, $i, $ch, $e->getMessage());
                $s = $this->applyQueuedPriority($inst, $s);
                $this->queueSave($inst, $s);
            }
        } finally {
            optional($lock)->release();
        }
    }

    private function handleChapterFailure(array &$s, int $i, array $ch, string $error): void
    {
        if (isset($s['chapters'][$i])) {
            $s['chapters'][$i]['state'] = 'failed';
            $s['chapters'][$i]['note'] = $error;
        }
        $s['current_agent'] = null;
        $s['approvals'] = [];
        $s['consecutive_failures'] = (int) ($s['consecutive_failures'] ?? 0) + 1;

        if ($s['consecutive_failures'] >= 5) {
            $s['status'] = 'failed';
            $s['current_activity'] = 'Stopped after 5 consecutive chapter failures: ' . $error;
            $s['note'] = 'Stopped at ' . ($ch['name'] ?? 'Chapter') . ': ' . $error;
            $this->finishPriorityChapter($s, $ch, 'failed', $error);

            return;
        }

        $s['index'] = $i + 1;
        $s['current_activity'] = ($ch['name'] ?? 'Chapter') . ' failed; continuing to the next chapter.';
        if ($s['index'] >= count($s['chapters'])) {
            $s['status'] = 'completed';
            $s['current_activity'] = 'All chapters processed.';
            $s['note'] = 'All chapters of this run are processed.';
        }
        $this->finishPriorityChapter($s, $ch, 'failed', $error);
    }

    /** The chapter is finished (or skipped): the queue moves on, or completes. */
    private function queueChapterDone(array &$s, int $i, string $state, string $note): void
    {
        $s['chapters'][$i]['state'] = $state;
        $s['chapters'][$i]['note'] = $note;
        $s['index'] = $i + 1;
        $s['approvals'] = [];
        if ($s['index'] >= count($s['chapters'])) {
            $s['status'] = 'completed';
            $s['current_activity'] = 'All chapters and paper types completed.';
            $s['note'] = 'All chapters of this run are processed.';
        } else {
            $next = $s['chapters'][$s['index']];
            $s['current_activity'] = 'Completed ' . $s['chapters'][$i]['name'] . '; moving to ' . $next['name'] . ' (' . ($next['standard'] ?? '') . ' · ' . ($next['subject'] ?? '') . ').';
        }
        $this->finishPriorityChapter($s, $s['chapters'][$i], $state, $note);
    }

    private function finishPriorityChapter(array &$s, array $chapter, string $result, string $note): void
    {
        if (($s['priority']['state'] ?? null) !== 'running' || (int) ($s['priority']['chapter_id'] ?? 0) !== (int) ($chapter['id'] ?? 0)) {
            return;
        }

        $priorityState = $result === 'failed' ? 'failed' : ($result === 'skipped' ? 'skipped' : 'completed');
        $s['priority']['state'] = $priorityState;
        $s['priority']['note'] = $note;
        $s['priority']['finished_at'] = Carbon::now()->toIso8601String();
        $s['priority']['run_id'] = $s['run_id'] ?? null;
        $s['priority']['papers_saved'] = (int) ($chapter['papers'] ?? 0);
        $s['priority']['agents'] = array_values((array) ($s['agent_statuses'] ?? []));
        $s['priority']['batches'] = array_values((array) ($s['batches'] ?? []));
        $s = self::restorePausedQueueAfterPriority($s);
    }

    /** Whether one school's queue has active or queued work (including priority or backfill requests). */
    public function hasRunningQueueFor(int $inst): bool
    {
        $s = $this->queueRaw($inst);
        if ($s === null) {
            return false;
        }
        $status = $s['status'] ?? '';
        $priorityPending = SharedPipelineStore::has($this->queuePriorityKey($inst)) && in_array($status, ['running', 'waiting', 'completed'], true);
        $backfillPending = SharedPipelineStore::has($this->queueBackfillRequestKey($inst)) || ($s['backfill']['status'] ?? null) === 'running';

        return in_array($status, ['running', 'waiting'], true) || $priorityPending || $backfillPending;
    }

    /** Whether a queue is active or has a priority request waiting at a safe checkpoint. */
    public function hasRunningQueues(): bool
    {
        $index = SharedPipelineStore::get(self::QUEUE_INDEX, []);
        foreach (is_array($index) ? $index : [] as $inst) {
            if ($this->hasRunningQueueFor((int) $inst)) {
                return true;
            }
        }

        return false;
    }

    public function autoState(int $inst): array
    {
        $base = parent::autoState($inst);
        $q = $this->queueState($inst);
        if ($q === null) {
            return $base;
        }

        $running = $q['status'] === 'running';

        return array_merge($base, [
            'active' => $running,
            'cycle_running' => $running,
            'running_run_id' => $q['run_id'] ?? null,
            'current_agent' => $q['current_agent'] ?? null,
            'current_activity' => $q['current_activity'] ?? null,
            'current_chapter' => $q['current_chapter'] ?? null,
            'agents' => $q['agents'] ?? $this->buildAgentStatuses(),
            'progress' => $q['progress'] ?? null,
            'started_at' => $q['started_at'] ?? $base['started_at'],
            'last_cycle_at' => $q['updated_at'] ?? $base['last_cycle_at'],
            'last_cycle_status' => $q['status'],
            'last_cycle_run_id' => $q['run_id'] ?? $base['last_cycle_run_id'],
            'last_error' => $q['status'] === 'failed' ? ($q['note'] ?? null) : null,
            'cycles' => (int) ($q['progress']['chapters']['completed'] ?? $base['cycles']),
        ]);
    }

    public function startAuto(int $inst, McpRequestContext $ctx, ?int $interval = null, array $options = []): array
    {
        $cur = $this->queueRaw($inst);
        if ($cur === null || $cur['status'] !== 'running') {
            $this->startQueue($inst, $ctx, (array) ($options['chapter_ids'] ?? []), $options);
        }

        return $this->autoState($inst);
    }

    public function stopAuto(int $inst, McpRequestContext $ctx): array
    {
        $this->stopQueue($inst);
        parent::stopAuto($inst, $ctx);

        return $this->autoState($inst);
    }

    /** The scheduler / worker entry: the base class's continuous automation, and every school's chapter queue that is running. */
    public function tickActive(int $graceSeconds = 0): int
    {
        $active = parent::tickActive($graceSeconds);
        $index = SharedPipelineStore::get(self::QUEUE_INDEX, []);
        foreach (is_array($index) ? $index : [] as $inst) {
            $s = $this->queueRaw((int) $inst);
            if ($s === null) {
                continue;
            }
            $s = $this->resumeWaitingIfNeeded((int) $inst, $s);
            $hasPriorityRequest = SharedPipelineStore::has($this->queuePriorityKey((int) $inst));
            $backfillPending = SharedPipelineStore::has($this->queueBackfillRequestKey((int) $inst)) || ($s['backfill']['status'] ?? null) === 'running';
            if ($s['status'] !== 'running' && ! ($s['status'] === 'completed' && $hasPriorityRequest) && ! $backfillPending) {
                continue;
            }
            $active++;
            try {
                $this->advanceQueue((int) $inst);
            } catch (Throwable $e) {
                Log::warning($this->module() . ' queue tick failed: ' . $e->getMessage());
            }
        }

        return $active;
    }
}
