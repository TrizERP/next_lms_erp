<?php

namespace App\Services\QuestionPapers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decides the `question_paper.chapter_id` of a Homework or Assignment paper.
 *
 * One rule for every creation path (Exam module, AI paper builder, AI Stack, legacy web form): a homework or
 * assignment paper is saved against its chapter(s) as a comma-separated list ("8592" or "8592,8599"), every
 * chapter is looked up (never trusted), and each must belong to the paper's standard, subject and school. Other paper types (online, term, quiz, PAL, worksheet,
 * project...) are not touched.
 *
 * "Assignment" papers are stored under exam_type 'offline' -- the pool the assignment screens pick from -- so
 * 'offline' and the literal 'assignment' both count.
 */
final class PaperChapterResolver
{
    /** Lower-case `question_paper.exam_type` values this rule applies to. */
    public const TYPES = ['homework', 'offline', 'assignment'];

    public static function applies(?string $examType): bool
    {
        return in_array(strtolower(trim((string) $examType)), self::TYPES, true);
    }

    /** False until the add_chapter_id migration has run; validation still happens, only the write is skipped. */
    public static function columnExists(): bool
    {
        static $has = null;

        return $has ??= Schema::hasColumn('question_paper', 'chapter_id');
    }

    /**
     * @param int|string|null        $requestedChapterId the chapter(s) the user picked, array or comma list
     * @param array<int,mixed>|string|null $questionIds   ids as an array or the stored comma list
     * @return array{ok:bool, applies:bool, chapter_id:?string, code:string, message:string} chapter_id is the comma-separated list stored in question_paper.chapter_id
     */
    public static function resolve(?string $examType, $requestedChapterId, $questionIds, $standardId, $subjectId, $subInstituteId): array
    {
        if (! self::applies($examType)) {
            return self::result(true, false, null, 'not_applicable', '');
        }

        $ids = self::ids($questionIds);
        // The picked chapters, as an array or a comma list; order kept, duplicates dropped.
        $requested = self::ids($requestedChapterId);

        $questionChapters = [];
        if ($ids !== []) {
            $questionChapters = DB::table('lms_question_master')
                ->whereIn('id', $ids)
                ->whereNull('deleted_at')
                ->pluck('chapter_id')
                ->map(fn ($c) => (int) $c)
                ->filter(fn ($c) => $c > 0)
                ->unique()
                ->sort()
                ->values()
                ->all();
        }

        if ($requested !== []) {
            if (array_diff($questionChapters, $requested) !== []) {
                return self::result(false, true, null, 'questions_outside_chapter',
                    'Some selected questions belong to a chapter that is not selected. Select that chapter too, or remove those questions.');
            }
            $chapters = $requested;
        } elseif ($questionChapters !== []) {
            $chapters = $questionChapters;
        } else {
            return self::result(false, true, null, 'chapter_unresolved',
                'Choose a chapter for this paper. The selected questions are not linked to a chapter, so it cannot be worked out automatically.');
        }

        $rows = DB::table('chapter_master')->whereIn('id', $chapters)->get(['id', 'standard_id', 'subject_id', 'sub_institute_id'])->keyBy('id');
        foreach ($chapters as $chapter) {
            $row = $rows->get($chapter);
            if (! $row) {
                return self::result(false, true, null, 'chapter_not_found', 'A chosen chapter does not exist.');
            }
            if ((int) $row->standard_id !== (int) $standardId || (int) $row->subject_id !== (int) $subjectId) {
                return self::result(false, true, null, 'chapter_scope_mismatch', 'A chosen chapter does not belong to the selected standard and subject.');
            }
            // Shared chapters carry institute 0/null; anything else must be this school's.
            $owner = (int) $row->sub_institute_id;
            if ($owner !== 0 && $owner !== (int) $subInstituteId) {
                return self::result(false, true, null, 'chapter_other_institute', 'A chosen chapter does not belong to this school.');
            }
        }

        return self::result(true, true, implode(',', $chapters), 'ok', '');
    }

    /** @return array<int,int> */
    private static function ids($questionIds): array
    {
        $list = is_array($questionIds) ? $questionIds : explode(',', (string) $questionIds);

        return array_values(array_unique(array_filter(array_map('intval', $list), fn ($i) => $i > 0)));
    }

    private static function result(bool $ok, bool $applies, ?string $chapterId, string $code, string $message): array
    {
        return ['ok' => $ok, 'applies' => $applies, 'chapter_id' => $chapterId, 'code' => $code, 'message' => $message];
    }
}
