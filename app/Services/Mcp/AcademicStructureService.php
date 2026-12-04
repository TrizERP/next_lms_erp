<?php

namespace App\Services\Mcp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The shape of the school: grades, the classes inside them, the sections inside those,
 * and the subjects taught.
 *
 * This is the tool almost every other question needs first. "Which students in 8B have
 * low attendance?" cannot be answered until "8B" is a standard id and a section id, and
 * before this existed the only way to resolve that was a JWT-gated admin endpoint the
 * lifecycle could not call.
 *
 * A note on naming, because it is genuinely confusing in this schema and getting it
 * wrong produces empty results rather than errors: the grade level is `academic_section`
 * (title, e.g. "Secondary"), the class is `standard` (name, e.g. "8"), and the section
 * is `division` (name, e.g. "B"). `grade_master` exists but is not what
 * `tblstudent_enrollment.grade_id` points at — the enrolment joins `academic_section`,
 * which is what the fee reports and the admin API both use.
 */
class AcademicStructureService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function structure(McpRequestContext $context, array $filters): array
    {
        $gradeId = isset($filters['grade_id']) ? (int) $filters['grade_id'] : null;
        $standardId = isset($filters['standard_id']) ? (int) $filters['standard_id'] : null;

        $grades = $this->grades($context);
        $standards = $this->standards($context, $gradeId);
        $divisions = $this->divisions($context);

        // Strength: how many students sit in each class (and division). Asked for on purpose, because it costs a grouped query.
        $strength = ($filters['include_student_counts'] ?? false) === true ? $this->strength($context, $divisions) : null;

        if ($strength !== null) {
            $standards = array_map(static function (array $s) use ($strength) {
                $s['students'] = $strength['by_standard'][$s['standard_id']]['students'] ?? 0;
                $s['by_division'] = $strength['by_standard'][$s['standard_id']]['divisions'] ?? [];

                return $s;
            }, $standards);
        }

        // Divisions are institute-wide rather than per-standard in this schema, so the
        // honest thing is to say so rather than imply a nesting that is not there.
        return [
            'grades' => $grades,
            'standards' => $standardId === null
                ? $standards
                : array_values(array_filter($standards, static fn (array $s) => $s['standard_id'] === $standardId)),
            'divisions' => $divisions,
            'counts' => [
                'grades' => count($grades),
                'standards' => count($standards),
                'divisions' => count($divisions),
            ] + ($strength === null ? [] : ['students' => $strength['total']]),
            'students_basis' => $strength === null ? null : $strength['basis'],
            // Students whose enrolment points at a class that is not defined for this institute: counted in the total, and
            // named here so the classes plus this figure add up to it rather than leaving the reader a few short.
            'students_in_unlisted_class' => $strength === null ? null : max(0, $strength['total'] - array_sum(array_column($standards, 'students'))),
            'note' => 'Divisions are defined for the institute rather than per standard, so a '
                . 'standard and a division are combined at enrolment rather than pre-paired here.',
        ];
    }

    /**
     * Enrolled, active students per standard and division for the request's academic year.
     *
     * @param  array<int, array<string, mixed>>  $divisions
     * @return array{total:int, basis:string, by_standard:array<int, array{students:int, divisions:array<int, array<string,mixed>>}>}
     */
    private function strength(McpRequestContext $context, array $divisions): array
    {
        if (! Schema::hasTable('tblstudent_enrollment') || ! Schema::hasTable('tblstudent')) {
            return ['total' => 0, 'basis' => 'no enrolment table', 'by_standard' => []];
        }

        $query = DB::table('tblstudent_enrollment as e')
            ->join('tblstudent as s', 's.id', '=', 'e.student_id')
            ->where('e.sub_institute_id', $context->selectedInstituteId)
            ->whereNull('e.end_date')
            ->where('s.status', 1);

        if ($context->academicYear !== null) {
            $query->where('e.syear', $context->academicYear);
        }

        $rows = $query
            ->selectRaw('e.standard_id, e.section_id, COUNT(DISTINCT e.student_id) as students')
            ->groupBy('e.standard_id', 'e.section_id')
            ->get();

        $names = [];

        foreach ($divisions as $d) {
            $names[$d['division_id']] = $d['name'];
        }

        $by = [];
        $total = 0;

        foreach ($rows as $r) {
            $std = (int) $r->standard_id;
            $n = (int) $r->students;
            $by[$std]['students'] = ($by[$std]['students'] ?? 0) + $n;
            $by[$std]['divisions'][] = ['division_id' => (int) $r->section_id, 'name' => $names[(int) $r->section_id] ?? null, 'students' => $n];
            $total += $n;
        }

        return [
            'total' => $total,
            'basis' => 'Active students currently enrolled'.($context->academicYear !== null ? ' for academic year '.$context->academicYear : '').'.',
            'by_standard' => $by,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function grades(McpRequestContext $context): array
    {
        if (! Schema::hasTable('academic_section')) {
            return [];
        }

        return DB::table('academic_section')
            ->where('sub_institute_id', $context->selectedInstituteId)
            ->orderBy('sort_order')
            ->get(['id', 'title', 'short_name', 'medium', 'shift'])
            ->map(static fn ($row) => [
                'grade_id' => (int) $row->id,
                'title' => $row->title,
                'short_name' => $row->short_name,
                'medium' => $row->medium,
                'shift' => $row->shift,
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function standards(McpRequestContext $context, ?int $gradeId): array
    {
        if (! Schema::hasTable('standard')) {
            return [];
        }

        $query = DB::table('standard')
            ->where('sub_institute_id', $context->selectedInstituteId);

        if ($gradeId !== null && $gradeId > 0) {
            $query->where('grade_id', $gradeId);
        }

        return $query
            ->orderBy('sort_order')
            ->get(['id', 'grade_id', 'name', 'short_name', 'medium'])
            ->map(static fn ($row) => [
                'standard_id' => (int) $row->id,
                'grade_id' => $row->grade_id ? (int) $row->grade_id : null,
                'name' => $row->name,
                'short_name' => $row->short_name,
                'medium' => $row->medium,
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function divisions(McpRequestContext $context): array
    {
        if (! Schema::hasTable('division')) {
            return [];
        }

        return DB::table('division')
            ->where('sub_institute_id', $context->selectedInstituteId)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn ($row) => [
                'division_id' => (int) $row->id,
                'name' => $row->name,
            ])
            ->all();
    }

    /**
     * The subjects taught, optionally narrowed by a text match.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function subjects(McpRequestContext $context, array $filters): array
    {
        if (! Schema::hasTable('subject')) {
            return ['count' => 0, 'subjects' => []];
        }

        $query = DB::table('subject')
            ->where('sub_institute_id', $context->selectedInstituteId);

        // `status` is an int flag; only filter when the caller asks, because a school
        // that has never set it would otherwise get an empty catalogue.
        if (($filters['active_only'] ?? false) === true) {
            $query->where('status', 1);
        }

        // The subjects of one class, from the school's subject-to-standard mapping (what the timetable and the
        // curriculum are built from). Without this the tool could only list every subject the school has ever defined.
        $standardId = (int) ($filters['standard_id'] ?? 0);

        if ($standardId > 0 && Schema::hasTable('sub_std_map')) {
            $mapped = DB::table('sub_std_map')
                ->where('sub_institute_id', $context->selectedInstituteId)
                ->where('standard_id', $standardId)
                ->when(Schema::hasColumn('sub_std_map', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->pluck('subject_id');

            $query->whereIn('id', $mapped);
        }

        $search = trim((string) ($filters['query'] ?? ''));

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('subject_name', 'like', '%' . $search . '%')
                    ->orWhere('subject_code', 'like', '%' . $search . '%')
                    ->orWhere('short_name', 'like', '%' . $search . '%');
            });
        }

        $subjects = $query
            ->orderBy('subject_name')
            ->limit(min(max((int) ($filters['limit'] ?? 100), 1), 200))
            ->get(['id', 'subject_name', 'subject_code', 'subject_type', 'short_name', 'status'])
            ->map(static fn ($row) => [
                'subject_id' => (int) $row->id,
                'subject_name' => $row->subject_name,
                'subject_code' => $row->subject_code,
                'subject_type' => $row->subject_type,
                'short_name' => $row->short_name,
                'active' => (int) $row->status === 1,
            ])
            ->all();

        return [
            'query' => $search,
            'count' => count($subjects),
            'subjects' => $subjects,
        ];
    }
}
