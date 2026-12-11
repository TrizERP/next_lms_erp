<?php

namespace Tests\Feature;

use App\Services\Mcp\AcademicStructureService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * academics.structure with include_student_counts: the strength of each class, for "how many students are in each class".
 * Read-only: the counts are checked against an independent query on the same database.
 */
class AcademicStructureStrengthTest extends TestCase
{
    private function context(?int $year): McpRequestContext
    {
        return new McpRequestContext(1, 'admin', 1, [1], 1, 1, $year, null, true, false);
    }

    private function independentTotal(?int $year): int
    {
        $q = DB::table('tblstudent_enrollment as e')
            ->join('tblstudent as s', 's.id', '=', 'e.student_id')
            ->where('e.sub_institute_id', 1)->whereNull('e.end_date')->where('s.status', 1);

        if ($year !== null) {
            $q->where('e.syear', $year);
        }

        return (int) $q->distinct()->count('e.student_id');
    }

    public function test_the_class_strengths_add_up_to_an_independent_count_of_enrolled_students(): void
    {
        $out = app(AcademicStructureService::class)->structure($this->context(2022), ['include_student_counts' => true]);

        $this->assertSame($this->independentTotal(2022), $out['counts']['students']);
        $this->assertGreaterThan(0, $out['counts']['students']);
        $this->assertStringContainsString('2022', (string) $out['students_basis']);

        // A few enrolments can point at a class the school no longer defines; they are in the total and named separately.
        $listed = array_sum(array_column($out['standards'], 'students'));
        $this->assertSame($out['counts']['students'], $listed + $out['students_in_unlisted_class']);
    }

    public function test_a_class_strength_is_the_sum_of_its_divisions(): void
    {
        $out = app(AcademicStructureService::class)->structure($this->context(2022), ['include_student_counts' => true]);

        foreach ($out['standards'] as $standard) {
            $this->assertSame($standard['students'], array_sum(array_column($standard['by_division'], 'students')), 'class '.$standard['name']);
        }
    }

    public function test_counts_are_not_computed_unless_asked_for(): void
    {
        $out = app(AcademicStructureService::class)->structure($this->context(2022), []);

        $this->assertArrayNotHasKey('students', $out['counts']);
        $this->assertNull($out['students_basis']);
        $this->assertArrayNotHasKey('students', $out['standards'][0]);
    }

    public function test_the_subjects_of_one_class_come_from_the_subject_to_standard_map(): void
    {
        $standard = DB::table('sub_std_map')->where('sub_institute_id', 1)->whereNull('deleted_at')->value('standard_id');
        $expected = DB::table('sub_std_map')->where('sub_institute_id', 1)->where('standard_id', $standard)->whereNull('deleted_at')->distinct()->count('subject_id');

        $out = app(AcademicStructureService::class)->subjects($this->context(2022), ['standard_id' => $standard, 'limit' => 200]);

        $this->assertSame($expected, $out['count']);
        $this->assertLessThan(
            app(AcademicStructureService::class)->subjects($this->context(2022), ['limit' => 200])['count'],
            $out['count'],
            'one class has fewer subjects than the whole catalogue'
        );
    }
}
