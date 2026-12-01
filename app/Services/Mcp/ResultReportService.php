<?php

namespace App\Services\Mcp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exam results, as recorded.
 *
 * `result_marks` denormalises the exam, standard and subject names onto each row, so a
 * result can be read without joining four masters — and, more usefully, a result stays
 * readable after a standard is renamed. The ids are still returned for anything that
 * needs to navigate.
 *
 * Absences are reported, never averaged. A child marked absent has no score, and folding
 * that into a mean as a zero would turn a missed exam into a failed one.
 */
class ResultReportService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function report(McpRequestContext $context, array $filters): array
    {
        if (! Schema::hasTable('result_marks')) {
            return ['count' => 0, 'results' => [], 'note' => 'Exam results are not recorded in this estate.'];
        }

        $limit = min(max((int) ($filters['limit'] ?? 100), 1), 300);

        $query = DB::table('result_marks as m')
            ->leftJoin('tblstudent as s', 's.id', '=', 'm.student_id')
            ->where('m.sub_institute_id', $context->selectedInstituteId);

        if (! empty($filters['student_id'])) {
            $query->where('m.student_id', (int) $filters['student_id']);
        }

        if (! empty($filters['exam_id'])) {
            $query->where('m.exam_id', (int) $filters['exam_id']);
        }

        foreach (['subject_name', 'standard_name', 'exam_title'] as $column) {
            if (! empty($filters[$column])) {
                $query->where('m.' . $column, 'like', '%' . $filters[$column] . '%');
            }
        }

        $rows = $query
            ->selectRaw(
                "m.id, m.student_id, m.exam_id, m.points, m.per, m.grade, m.is_absent,
                 m.exam_title, m.standard_name, m.subject_name, m.comment,
                 CONCAT_WS(' ', s.first_name, s.middle_name, s.last_name) AS student_name"
            )
            ->orderByDesc('m.id')
            ->limit($limit)
            ->get();

        $results = [];
        $percentages = [];
        $absent = 0;

        foreach ($rows as $row) {
            $isAbsent = in_array(strtolower(trim((string) $row->is_absent)), ['y', 'yes', '1', 'true'], true);

            if ($isAbsent) {
                $absent++;
            } elseif ($row->per !== null) {
                $percentages[] = (float) $row->per;
            }

            $results[] = [
                'result_id' => (int) $row->id,
                'student_id' => $row->student_id ? (int) $row->student_id : null,
                'student_name' => trim((string) $row->student_name) ?: null,
                'exam_id' => $row->exam_id ? (int) $row->exam_id : null,
                'exam_title' => $row->exam_title,
                'standard_name' => $row->standard_name,
                'subject_name' => $row->subject_name,
                'points' => $isAbsent ? null : ($row->points === null ? null : (float) $row->points),
                'percentage' => $isAbsent ? null : ($row->per === null ? null : (float) $row->per),
                'grade' => $isAbsent ? null : $row->grade,
                'absent' => $isAbsent,
                'comment' => $row->comment,
            ];
        }

        return [
            'count' => count($results),
            'scored_count' => count($percentages),
            'absent_count' => $absent,
            'average_percentage' => $percentages === []
                ? null
                : round(array_sum($percentages) / count($percentages), 2),
            'results' => $results,
            'rule' => 'The average is taken over scored entries only. An absence carries no score '
                . 'and is counted separately rather than averaged in as a zero.',
        ];
    }

    /** A mark below this is counted as "scoring low". It is a reporting line, not a pass mark. */
    public const LOW_MARK = 40;

    /**
     * How each class, or each subject, did in the school's current term. Figures only: no child is named.
     *
     * `result_marks` carries the exam id and nothing else about the paper (the names it denormalises are empty on
     * most rows), so the class and the subject come from `result_create_exam`, which is one exam of one subject for one
     * class. The current term is the term of the latest exam in this school year that has marks entered.
     *
     * @param  array<string, mixed>  $filters  `group_by`: `class` (default) or `subject`.
     * @return array<string, mixed>
     */
    public function performance(McpRequestContext $context, array $filters): array
    {
        if (! Schema::hasTable('result_marks') || ! Schema::hasTable('result_create_exam')) {
            return ['count' => 0, 'groups' => [], 'note' => 'Exam results are not recorded in this estate.'];
        }

        $by = ($filters['group_by'] ?? 'class') === 'subject' ? 'subject' : 'class';
        $institute = $context->selectedInstituteId;
        $year = $context->academicYear;

        $exams = static function () use ($institute, $year) {
            $query = DB::table('result_create_exam as e')->where('e.sub_institute_id', $institute);

            if ($year !== null) {
                $query->where('e.syear', $year);
            }

            return $query;
        };

        // The term of the latest exam that has any mark entered against it.
        $latest = $exams()
            ->whereExists(static fn ($q) => $q->select(DB::raw(1))->from('result_marks as x')
                ->whereColumn('x.exam_id', 'e.id')->where('x.sub_institute_id', $institute))
            ->orderByDesc('e.exam_date')->orderByDesc('e.id')
            ->first(['e.term_id', 'e.exam_date']);

        if ($latest === null) {
            return ['count' => 0, 'group_by' => $by, 'academic_year' => $year, 'groups' => [], 'term_id' => null];
        }

        $absent = "LOWER(TRIM(COALESCE(m.is_absent, ''))) IN ('y', 'yes', '1', 'true')";
        $scored = "NOT ({$absent}) AND m.per IS NOT NULL";
        $low = (int) self::LOW_MARK;

        $query = $exams()
            ->join('result_marks as m', 'm.exam_id', '=', 'e.id')
            ->where('m.sub_institute_id', $institute);

        $latest->term_id === null ? $query->whereNull('e.term_id') : $query->where('e.term_id', $latest->term_id);

        if ($by === 'subject') {
            $query->leftJoin('subject as g', 'g.id', '=', 'e.subject_id')
                ->selectRaw('e.subject_id as group_id, g.subject_name as label')
                ->groupBy('e.subject_id', 'g.subject_name');
        } else {
            $query->leftJoin('standard as g', 'g.id', '=', 'e.standard_id')
                ->selectRaw('e.standard_id as group_id, g.name as label')
                ->groupBy('e.standard_id', 'g.name');
        }

        $rows = $query->selectRaw(
            "COUNT(*) as entries,
             COUNT(DISTINCT m.student_id) as students,
             SUM(CASE WHEN {$absent} THEN 1 ELSE 0 END) as absent,
             SUM(CASE WHEN {$scored} THEN 1 ELSE 0 END) as scored,
             AVG(CASE WHEN {$scored} THEN CAST(m.per AS DECIMAL(8,2)) END) as average,
             SUM(CASE WHEN {$scored} AND CAST(m.per AS DECIMAL(8,2)) < {$low} THEN 1 ELSE 0 END) as low"
        )->limit(80)->get();

        $groups = [];

        foreach ($rows as $row) {
            $groups[] = [
                'id' => $row->group_id === null ? null : (int) $row->group_id,
                'label' => $row->label !== null && trim((string) $row->label) !== '' ? trim((string) $row->label) : null,
                'students' => (int) $row->students,
                'entries' => (int) $row->entries,
                'scored' => (int) $row->scored,
                'absent' => (int) $row->absent,
                'average' => $row->average === null ? null : round((float) $row->average, 1),
                'low' => (int) $row->low,
            ];
        }

        return [
            'count' => count($groups),
            'group_by' => $by,
            'academic_year' => $year,
            'term_id' => $latest->term_id === null ? null : (int) $latest->term_id,
            'latest_exam_date' => $latest->exam_date,
            'low_mark' => $low,
            'groups' => $groups,
            'rule' => 'Averages are over scored entries only; an absence is counted separately, never as a zero. '
                . 'The term is that of the latest exam in this school year with marks entered.',
        ];
    }

    /**
     * The exams that exist, so a result question can name one.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function exams(McpRequestContext $context, array $filters): array
    {
        if (! Schema::hasTable('result_exam_master')) {
            return ['count' => 0, 'exams' => []];
        }

        $query = DB::table('result_exam_master')
            ->where('SubInstituteId', $context->selectedInstituteId);

        if (! empty($filters['standard_id'])) {
            $query->where('standard_id', (int) $filters['standard_id']);
        }

        $exams = $query
            ->orderBy('SortOrder')
            ->limit(min(max((int) ($filters['limit'] ?? 50), 1), 200))
            ->get(['Id', 'Code', 'ExamTitle', 'ExamType', 'standard_id', 'term_id', 'weightage'])
            ->map(static fn ($row) => [
                'exam_id' => (int) $row->Id,
                'code' => $row->Code,
                'title' => $row->ExamTitle,
                'exam_type' => $row->ExamType ? (int) $row->ExamType : null,
                'standard_id' => $row->standard_id ? (int) $row->standard_id : null,
                'term_id' => $row->term_id ? (int) $row->term_id : null,
                'weightage' => $row->weightage ? (int) $row->weightage : null,
            ])
            ->all();

        return [
            'count' => count($exams),
            'exams' => $exams,
        ];
    }
}
