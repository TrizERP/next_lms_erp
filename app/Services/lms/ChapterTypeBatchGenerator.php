<?php

namespace App\Services\Lms;

use App\Services\QuestionGenerationService;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Generates ONE batch of questions of ONE question type for a chapter, the unit the Exam & Assessment agents work in.
 *
 * The question types are not listed here: they are whatever the generator can make right now (QuestionFormatRegistry::generatable(), the same
 * catalogue the Add Question type dropdown reads). A batch is one call to the module's own generator, so format validation, de-duplication,
 * the concept/chapter/subject/standard mapping and the tenant checks are exactly those of Add Question and the Teach/Learn fill.
 */
final class ChapterTypeBatchGenerator
{
    /** Questions asked for in one batch. */
    public const BATCH = 10;

    public function __construct(private readonly ChapterQuestionBankFiller $bank)
    {
    }

    /** @return list<array{code:string,label:string}> every question type the generator can make for this school, in the catalogue's order */
    public function types(int $tenant): array
    {
        $out = [];
        foreach (app(QuestionGenerationService::class)->forInstitute($tenant)->formats()->generatable() as $f) {
            $code = is_array($f) ? ($f['code'] ?? null) : null;
            if ($code !== null && $code !== '') {
                $out[] = ['code' => (string) $code, 'label' => (string) (($f['label'] ?? '') !== '' ? $f['label'] : $code)];
            }
        }

        return $out;
    }

    /**
     * @return array{ok:bool,inserted:int,skipped_duplicate:int,skipped_invalid:int,ids:list<int>,message:string}
     *
     * @throws RuntimeException when the chapter or concept is not this school's
     */
    public function generate(int $tenant, int $chapterId, ?int $userId, string $formatCode, int $count, int $conceptId): array
    {
        $chapter = DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $tenant)->first(['id', 'chapter_name', 'standard_id', 'subject_id']);
        if ($chapter === null) {
            throw new RuntimeException('The chapter was not found for this school.');
        }

        $service = app(QuestionGenerationService::class)->forInstitute($tenant);
        $service->quietReasoning = true;

        try {
            $result = $service->generate([
                'concept_id' => $conceptId, 'chapter_id' => (int) $chapter->id, 'subject_id' => (int) $chapter->subject_id, 'standard_id' => (int) $chapter->standard_id,
                'sub_institute_id' => $tenant, 'created_by' => (int) ($userId ?? 0), 'total_questions' => max(1, min($count, self::BATCH)), 'question_format_code' => $formatCode,
            ]);
        } catch (Throwable $e) {
            $result = ['status' => false, 'message' => $e->getMessage()];
        }

        if (! ($result['status'] ?? false)) {
            if (($result['code'] ?? null) === 'forbidden') {
                throw new RuntimeException((string) ($result['message'] ?? 'The concept does not belong to this school.'));
            }

            return ['ok' => false, 'inserted' => 0, 'skipped_duplicate' => 0, 'skipped_invalid' => 0, 'ids' => [], 'message' => (string) ($result['message'] ?? 'The generator returned no questions.')];
        }

        $data = (array) ($result['data'] ?? []);
        $ids = array_values(array_filter(array_map('intval', (array) ($data['question_ids'] ?? []))));
        $this->bank->assertFiledUnderChapter($ids, $chapter);

        return [
            'ok' => true, 'inserted' => (int) ($data['inserted'] ?? 0), 'skipped_duplicate' => (int) ($data['skipped_duplicate'] ?? 0),
            'skipped_invalid' => (int) ($data['skipped_invalid'] ?? 0), 'ids' => $ids, 'message' => (string) ($result['message'] ?? ''),
        ];
    }
}
