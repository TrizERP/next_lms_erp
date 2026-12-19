<?php

namespace App\Services\Mcp;

use App\Http\Controllers\lms\questionpaperController;
use App\Models\lms\questionpaperModel;
use App\Services\AI\Pipeline\SharedPipelineStore;
use App\Services\Lms\ChapterQuestionBankFiller;
use App\Services\Lms\ContentAgentService;
use App\Services\QuestionPapers\PaperChapterResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the Exam & Assessment agent does with a chapter's Question Master once Teach/Learn has filled it: lists the questions that can be
 * chosen for a paper, checks a teacher's selection, and turns it into a Question Paper in the Exam module.
 *
 * It writes only through the Exam module's own table (`question_paper`, the same row the manual "create question paper" and the AI paper
 * save make) and its own PDF step, so a paper made here is listed, opened, edited and deleted by the Exam module like any other.
 *
 * Every rule is checked against the database, not against what the caller says:
 *  - the chapter must belong to the school of the signed-in user (never defaulted);
 *  - the Question Master must be complete for the chapter (the same test that completes the Assessment: 100 valid questions, every
 *    concept covered), otherwise there is nothing to make a paper from yet;
 *  - every selected question must be one of that chapter's valid questions, listed once, with no two the same question;
 *  - an identical paper (same school, standard, subject and set of questions) is reported, never created a second time.
 */
final class QuestionPaperAssemblyService
{
    public const TOOL_POOL = 'exam_assessment.chapter_question_pool';

    public const TOOL_CREATE = 'exam_assessment.create_question_paper';

    public function __construct(private readonly ChapterQuestionBankFiller $bank)
    {
    }

    // ------------------------------------------------------------------ the pool

    /**
     * @param array<string,mixed> $arguments chapter_id
     * @return array<string,mixed> ToolResult
     */
    public function pool(McpRequestContext $context, array $arguments): array
    {
        $chapter = $this->chapter($context, $arguments, self::TOOL_POOL);
        if (isset($chapter['failure'])) {
            return $chapter['failure'];
        }
        $row = $chapter['chapter'];
        $tenant = $context->selectedInstituteId;

        $gap = $this->bank->shortfall($tenant, (int) $row->id);
        $questions = $this->bank->questionPool($tenant, (int) $row->id);
        $ready = ! $gap['needs'];

        return ToolResult::success(self::TOOL_POOL, $ready
            ? sprintf('The Question Master has %d valid questions for this chapter; they can be selected for a paper.', count($questions))
            : sprintf('The Question Master has %d of %d valid questions for this chapter (or a concept has none); a paper can be made once it is complete.', $gap['valid'], $gap['target']), [
            'chapter' => ['id' => (int) $row->id, 'name' => $row->chapter_name, 'standard_id' => (int) $row->standard_id, 'subject_id' => (int) $row->subject_id],
            'ready' => $ready,
            'valid_questions' => count($questions),
            'target' => $gap['target'],
            'shortfall' => $gap['to_generate'],
            'questions' => $questions,
            'distribution' => $this->distribution($questions),
            'exam_types' => $this->examTypes($tenant),
        ]);
    }

    // ------------------------------------------------------------------ preview

    /**
     * Checks the selection and says exactly what would be created. Creates nothing.
     *
     * @param array<string,mixed> $arguments chapter_id, question_ids, paper_name?, paper_desc?, exam_type?, time_allowed?
     * @return array<string,mixed> ToolResult
     */
    public function preview(McpRequestContext $context, array $arguments): array
    {
        $r = $this->resolve($context, $arguments);
        if (! $r['ok']) {
            return $r['failure'];
        }

        $existing = $this->existingPaper($r);
        $message = $existing !== null
            ? sprintf('An identical question paper already exists ("%s", #%d). Confirming will not create another.', $existing->paper_name, $existing->id)
            : sprintf('Ready to create "%s": %d questions, %d marks, %d minutes.', $r['name'], count($r['ids']), $r['marks'], $r['minutes']);

        return ToolResult::success(self::TOOL_CREATE, $message, [
            'chapter' => ['id' => (int) $r['chapter']->id, 'name' => $r['chapter']->chapter_name, 'standard_id' => (int) $r['chapter']->standard_id, 'subject_id' => (int) $r['chapter']->subject_id],
            'paper' => ['name' => $r['name'], 'description' => $r['desc'], 'exam_type' => $r['type'], 'time_allowed' => $r['minutes'], 'syear' => $r['syear']],
            'question_count' => count($r['ids']),
            'total_marks' => $r['marks'],
            'distribution' => $this->distribution($r['selected']),
            'duplicate' => $existing === null ? null : ['id' => (int) $existing->id, 'name' => $existing->paper_name],
            'fingerprint' => $r['fingerprint'],
        ]);
    }

    // ------------------------------------------------------------------ create

    /**
     * Creates the paper, once the selection has been approved. Safe to call twice: an identical paper is returned, not made again.
     *
     * @param array<string,mixed> $arguments the arguments that were previewed
     * @return array<string,mixed> ToolResult
     */
    public function create(McpRequestContext $context, array $arguments, ?string $approvedFingerprint = null): array
    {
        $r = $this->resolve($context, $arguments);
        if (! $r['ok']) {
            return $r['failure'];
        }
        if ($approvedFingerprint !== null && $approvedFingerprint !== '' && ! hash_equals($r['fingerprint'], $approvedFingerprint)) {
            return ToolResult::failure(self::TOOL_CREATE, 'The selection changed after it was reviewed, so nothing was created. Review it again.', 'selection_changed');
        }

        $lock = SharedPipelineStore::lock("question-paper-create:{$context->selectedInstituteId}:{$r['chapter']->id}", 120);
        if (! $lock->get()) {
            return ToolResult::failure(self::TOOL_CREATE, 'A question paper for this chapter is being created right now. Wait a moment and look in the Exam module.', 'in_progress');
        }

        try {
            if ($existing = $this->existingPaper($r)) {
                return ToolResult::success(self::TOOL_CREATE, sprintf('An identical question paper already exists ("%s", #%d); no second copy was made.', $existing->paper_name, $existing->id), $this->result($r, (int) $existing->id, true));
            }

            $paper = questionpaperModel::create(($r['paper_chapter_id'] && PaperChapterResolver::columnExists() ? ['chapter_id' => $r['paper_chapter_id']] : []) + [
                'grade_id' => $r['grade_id'],
                'standard_id' => (int) $r['chapter']->standard_id,
                'subject_id' => (int) $r['chapter']->subject_id,
                'paper_name' => $r['name'],
                'paper_desc' => $r['desc'],
                'open_date' => null,
                'close_date' => null,
                'timelimit_enable' => 1,
                'time_allowed' => $r['minutes'],
                'total_ques' => count($r['ids']),
                'total_marks' => $r['marks'],
                'question_ids' => implode(',', $r['ids']),
                'shuffle_question' => 0,
                'attempt_allowed' => 1,
                'show_feedback' => 0,
                'show_hide' => 1,
                'result_show_ans' => 0,
                'created_by' => $context->userId,
                'sub_institute_id' => $context->selectedInstituteId,
                'syear' => $r['syear'],
                'exam_type' => $r['type'],
                'ai_generated' => '1',
                'difficulty_distribution' => json_encode($this->distribution($r['selected'])['difficulty']),
                'taxonomy_distribution' => json_encode($this->distribution($r['selected'])['bloom']),
                'sections_config' => json_encode([]),
            ]);
            $id = (int) $paper->id;


            // Completed means the saved row is read back and matches what was approved.
            $row = DB::table('question_paper')->where('id', $id)->where('sub_institute_id', $context->selectedInstituteId)->first();
            $stored = $row ? array_values(array_filter(array_map('intval', explode(',', (string) $row->question_ids)))) : [];
            $inChapter = $stored === [] ? 0 : DB::table('lms_question_master')->whereIn('id', $stored)->where('chapter_id', $r['chapter']->id)->count();
            if (! $row || count($stored) !== count($r['ids']) || $inChapter !== count($r['ids'])) {
                if ($row) {
                    DB::table('question_paper')->where('id', $id)->delete(); // our own row, just made, that failed the read-back
                }

                return ToolResult::failure(self::TOOL_CREATE, 'The paper was saved but could not be read back correctly, so it was removed and nothing was created.', 'not_persisted');
            }

            // The paper's PDF, as the Exam module's own save makes it. In a web request it is rendered right after the response is sent, so
            // a slow first render can never hold the teacher's request (or hit a gateway timeout) once the paper itself is saved and
            // verified; the Exam module also renders a missing PDF on demand when the paper is opened. From the command line it is
            // rendered here, so the outcome is known.
            $pdfStatus = 'pending';
            $pdfError = null;
            if (app()->runningInConsole()) {
                $pdfError = $this->renderPdf($id, $context->selectedInstituteId, $r['syear']);
                $pdfStatus = $pdfError === null ? 'ready' : 'failed';
            } else {
                app()->terminating(fn () => $this->renderPdf($id, $context->selectedInstituteId, $r['syear']));
            }

            return ToolResult::success(self::TOOL_CREATE, sprintf('Question paper "%s" was created with %d questions (%d marks).', $r['name'], count($r['ids']), $r['marks']),
                $this->result($r, $id, false) + ['pdf_status' => $pdfStatus, 'pdf_generated' => $pdfStatus === 'ready', 'pdf_error' => $pdfError]);
        } finally {
            optional($lock)->release();
        }
    }

    // ------------------------------------------------------------------ the checks

    /** @param array<string,mixed> $arguments */
    private function chapter(McpRequestContext $context, array $arguments, string $tool): array
    {
        $tenant = $context->selectedInstituteId;
        if ($tenant <= 0 || (! $context->isAdmin && ! in_array($tenant, $context->allowedInstituteIds, true))) {
            return ['failure' => ToolResult::failure($tool, 'No school is selected for this request, or it is outside your access.', 'forbidden_school')];
        }
        if ($context->isStudent) {
            return ['failure' => ToolResult::failure($tool, 'Question papers are made by staff, and your login is a student login.', 'not_allowed')];
        }
        $chapterId = (int) ($arguments['chapter_id'] ?? 0);
        $chapter = $chapterId > 0 ? DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $tenant)->first(['id', 'chapter_name', 'standard_id', 'subject_id', 'grade_id']) : null;
        if ($chapter === null) {
            return ['failure' => ToolResult::failure($tool, 'The chapter was not found for this school.', 'chapter_not_found')];
        }

        return ['chapter' => $chapter];
    }

    /**
     * Everything a preview or a create needs, checked once.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed> ['ok'=>true, ...] or ['ok'=>false, 'failure'=>ToolResult]
     */
    private function resolve(McpRequestContext $context, array $arguments): array
    {
        $tool = self::TOOL_CREATE;
        $found = $this->chapter($context, $arguments, $tool);
        if (isset($found['failure'])) {
            return ['ok' => false, 'failure' => $found['failure']];
        }
        $chapter = $found['chapter'];
        $tenant = $context->selectedInstituteId;

        $gap = $this->bank->shortfall($tenant, (int) $chapter->id);
        if ($gap['needs']) {
            return ['ok' => false, 'failure' => ToolResult::failure($tool, sprintf('The Question Master has %d of %d valid questions for this chapter (or a concept has none), so a paper cannot be made yet. Generate the rest in Teach/Learn first.', $gap['valid'], $gap['target']), 'question_master_not_ready', $gap)];
        }

        $pool = [];
        foreach ($this->bank->questionPool($tenant, (int) $chapter->id) as $q) {
            $pool[$q['id']] = $q;
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($arguments['question_ids'] ?? [])), fn ($i) => $i > 0)));
        if ($ids === []) {
            return ['ok' => false, 'failure' => ToolResult::failure($tool, 'Select at least one question for the paper.', 'no_questions_selected')];
        }
        $unknown = array_values(array_diff($ids, array_keys($pool)));
        if ($unknown !== []) {
            return ['ok' => false, 'failure' => ToolResult::failure($tool, sprintf('%d selected question(s) are not valid questions of this chapter and school, so nothing was created.', count($unknown)), 'questions_not_available', ['question_ids' => array_slice($unknown, 0, 10)])];
        }

        // In the order the Question Master lists them (by concept), so the same selection always makes the same paper.
        $order = array_flip(array_keys($pool));
        usort($ids, fn ($a, $b) => $order[$a] <=> $order[$b]);
        $selected = array_map(fn ($id) => $pool[$id], $ids);

        $seen = [];
        $same = [];
        foreach ($selected as $q) {
            $key = mb_strtolower($q['question']);
            if (isset($seen[$key])) {
                $same[] = [$seen[$key], $q['id']];
            }
            $seen[$key] = $q['id'];
        }
        if ($same !== []) {
            return ['ok' => false, 'failure' => ToolResult::failure($tool, sprintf('%d pair(s) of selected questions are the same question. Keep one of each.', count($same)), 'duplicate_questions', ['pairs' => array_slice($same, 0, 10)])];
        }

        $types = $this->examTypes($tenant);
        $type = trim((string) ($arguments['exam_type'] ?? '')) ?: 'offline';
        if (! in_array($type, $types, true)) {
            return ['ok' => false, 'failure' => ToolResult::failure($tool, 'Paper type "' . $type . '" is not one this school uses (' . implode(', ', $types) . ').', 'invalid_exam_type')];
        }

        // Homework and assignment ('offline') papers are stored against their chapter; checked again here against standard, subject and school.
        $paperChapter = PaperChapterResolver::resolve($type, (int) $chapter->id, $ids, $chapter->standard_id, $chapter->subject_id, $tenant);
        if (! $paperChapter['ok']) {
            return ['ok' => false, 'failure' => ToolResult::failure($tool, $paperChapter['message'], $paperChapter['code'])];
        }

        $marks = (int) array_sum(array_column($selected, 'marks'));
        $minutes = isset($arguments['time_allowed']) && is_numeric($arguments['time_allowed']) && (int) $arguments['time_allowed'] > 0
            ? (int) $arguments['time_allowed']
            : max(5, (int) ceil($marks * (float) config('assessment_bank.paper_minutes_per_mark', 1.5)));
        $name = mb_substr(trim((string) ($arguments['paper_name'] ?? '')) ?: ($chapter->chapter_name . ' - Question Paper'), 0, 250);
        $desc = mb_substr(trim((string) ($arguments['paper_desc'] ?? '')) ?: (string) $chapter->chapter_name, 0, 250);
        $syear = (int) ($context->academicYear ?: app(ContentAgentService::class)->currentSyear($tenant));
        $grade = (int) ($chapter->grade_id ?: DB::table('standard')->where('id', $chapter->standard_id)->value('grade_id'));

        $sorted = $ids;
        sort($sorted);

        return [
            'ok' => true, 'chapter' => $chapter, 'ids' => $ids, 'selected' => $selected, 'marks' => $marks, 'minutes' => $minutes,
            'paper_chapter_id' => $paperChapter['chapter_id'],
            'name' => $name, 'desc' => $desc, 'type' => $type, 'syear' => $syear, 'grade_id' => $grade, 'tenant' => $tenant,
            'fingerprint' => sha1(json_encode([$tenant, (int) $chapter->id, $sorted, $name, $type, $minutes, $syear])),
        ];
    }

    /** Renders the paper's PDF through the Exam module's own routine. @return string|null the error, or null when it was made */
    private function renderPdf(int $paperId, int $tenant, int $syear): ?string
    {
        try {
            (new questionpaperController())->generatePDF(['sub_institute_id' => $tenant, 'syear' => $syear], $paperId);

            return null;
        } catch (Throwable $e) {
            // The paper is saved and verified; only its file is missing, and it is rendered again when the paper is opened.
            Log::error("Question paper {$paperId} was saved but its PDF could not be made: {$e->getMessage()}");

            return $e->getMessage();
        }
    }

    /** An identical paper already in the Exam module: same school, standard, subject and the very same set of questions. */
    private function existingPaper(array $r): ?object
    {
        $sorted = $r['ids'];
        sort($sorted);
        $candidates = DB::table('question_paper')
            ->where('sub_institute_id', $r['tenant'])->where('standard_id', $r['chapter']->standard_id)->where('subject_id', $r['chapter']->subject_id)
            ->where('total_ques', count($sorted))->limit(500)->get(['id', 'paper_name', 'question_ids']);

        foreach ($candidates as $c) {
            $set = array_values(array_filter(array_map('intval', explode(',', (string) $c->question_ids))));
            sort($set);
            if ($set === $sorted) {
                return $c;
            }
        }

        return null;
    }

    /** @return array<string,mixed> */
    private function result(array $r, int $paperId, bool $duplicate): array
    {
        return [
            'paper_id' => $paperId,
            'duplicate' => $duplicate,
            'name' => $r['name'],
            'chapter_id' => (int) $r['chapter']->id,
            'standard_id' => (int) $r['chapter']->standard_id,
            'subject_id' => (int) $r['chapter']->subject_id,
            'question_count' => count($r['ids']),
            'total_marks' => $r['marks'],
            'time_allowed' => $r['minutes'],
            'exam_type' => $r['type'],
            'syear' => $r['syear'],
            'pdf_file' => $paperId . '_' . $r['tenant'] . '_' . $r['syear'] . '.pdf',
        ];
    }

    /** The values of the Paper Type dropdown for this school, read from the database. @return list<string> */
    public function paperTypes(int $tenant): array
    {
        return $this->examTypes($tenant);
    }

    /** The Paper Types, from config/exam_paper_types.php: the one list every paper step uses. @return list<string> */
    private function examTypes(int $tenant): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t), (array) config('exam_paper_types.types', ['offline'])))));
    }

    /**
     * Counts by Bloom level, difficulty and format.
     *
     * @param list<array<string,mixed>> $questions
     * @return array{bloom:array<string,int>,difficulty:array<string,int>,format:array<string,int>,marks:int}
     */
    private function distribution(array $questions): array
    {
        $count = fn (string $key, string $none) => array_count_values(array_map(fn ($q) => (string) ($q[$key] ?? '') !== '' ? (string) $q[$key] : $none, $questions));

        return [
            'bloom' => $count('bloom', 'Unspecified'),
            'difficulty' => $count('difficulty', 'Unspecified'),
            'format' => array_count_values(array_map(fn ($q) => (string) ($q['format_label'] ?? $q['format_code'] ?? 'Other'), $questions)),
            'marks' => (int) array_sum(array_column($questions, 'marks')),
        ];
    }
}
