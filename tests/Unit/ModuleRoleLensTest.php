<?php

namespace Tests\Unit;

use App\Services\Dashboards\ModuleDashboards;
use App\Services\Dashboards\ModuleRoleLens;
use PHPUnit\Framework\TestCase;

/**
 * What each role sees on a module's dashboard, for every module and every role, with invented figures.
 */
class ModuleRoleLensTest extends TestCase
{
    private const ROLES = ['admin', 'assistant_admin', 'principal', 'vice_principal', 'trustee', 'counsellor', 'clerk', 'assistant_clerk', 'librarian', 'store_keeper', 'exam_department', 'teacher', 'peon', 'workspace'];

    public function test_leadership_sees_everything_with_names_and_is_told_what_to_do(): void
    {
        foreach (ModuleRoleLens::LEADERS as $role) {
            foreach (array_keys(ModuleDashboards::MODULES) as $slug) {
                $lens = ModuleRoleLens::lens($slug, $role);

                $this->assertTrue($lens['allowed'], "$role/$slug");
                $this->assertSame('leadership', $lens['view']);
                $this->assertTrue($lens['people']);
                $this->assertSame('act', $lens['mode']);
                $this->assertNull($lens['scope']);
            }
        }
    }

    public function test_the_board_sees_totals_without_names_and_is_told_what_to_ask(): void
    {
        foreach (array_keys(ModuleDashboards::MODULES) as $slug) {
            $lens = ModuleRoleLens::lens($slug, 'trustee');

            if (isset(ModuleRoleLens::ONLY[$slug]) && ! in_array('trustee', ModuleRoleLens::ONLY[$slug], true)) {
                $this->assertFalse($lens['allowed'], "trustee/$slug is not for the board");

                continue;
            }

            $this->assertSame('board', $lens['view'], $slug);
            $this->assertFalse($lens['people'], "$slug: the board is not shown names");
            $this->assertSame('ask', $lens['mode']);
        }
    }

    public function test_a_module_owner_gets_its_desk_and_everyone_else_an_overview(): void
    {
        $this->assertSame('desk', ModuleRoleLens::lens('inventory', 'store_keeper')['view']);
        $this->assertSame('desk', ModuleRoleLens::lens('exam', 'exam_department')['view']);
        $this->assertSame('desk', ModuleRoleLens::lens('visitor-management', 'clerk')['view']);
        $this->assertSame('desk', ModuleRoleLens::lens('fees', 'assistant_clerk')['view']);

        $overview = ModuleRoleLens::lens('inventory', 'librarian');
        $this->assertSame('overview', $overview['view']);
        $this->assertFalse($overview['people']);
        $this->assertStringContainsString('the store keeper', $overview['note']);
    }

    public function test_a_teacher_sees_only_their_classes_where_the_module_is_about_classes(): void
    {
        foreach (ModuleRoleLens::TEACHER_SCOPED as $slug) {
            $lens = ModuleRoleLens::lens($slug, 'teacher');

            $this->assertSame('own_classes', $lens['view'], $slug);
            $this->assertSame('own_classes', $lens['scope']);
            $this->assertTrue($lens['people'], 'a teacher sees their own students by name');
        }

        $this->assertSame('overview', ModuleRoleLens::lens('inventory', 'teacher')['view']);
        $this->assertNull(ModuleRoleLens::lens('inventory', 'teacher')['scope']);
    }

    public function test_petty_cash_and_the_set_up_modules_are_not_for_every_role(): void
    {
        foreach (['teacher', 'librarian', 'store_keeper', 'peon', 'counsellor', 'exam_department'] as $role) {
            $this->assertFalse(ModuleRoleLens::lens('petty-cash', $role)['allowed'], "petty cash / $role");
        }

        foreach (['clerk', 'assistant_clerk', 'trustee', 'principal', 'admin'] as $role) {
            $this->assertTrue(ModuleRoleLens::lens('petty-cash', $role)['allowed'], "petty cash / $role");
        }

        foreach (['utility', 'mobile-apps'] as $slug) {
            foreach (self::ROLES as $role) {
                $this->assertSame(in_array($role, ModuleRoleLens::LEADERS, true), ModuleRoleLens::lens($slug, $role)['allowed'], "$slug / $role");
            }
        }
    }

    public function test_every_module_and_role_has_a_lens_with_a_label_and_a_note(): void
    {
        foreach (array_keys(ModuleDashboards::MODULES) as $slug) {
            $this->assertArrayHasKey($slug, ModuleRoleLens::OWNERS, "$slug has no owners entry");
            $this->assertArrayHasKey($slug, ModuleRoleLens::WHO, "$slug has no one to raise it with");

            foreach (self::ROLES as $role) {
                $lens = ModuleRoleLens::lens($slug, $role);

                $this->assertNotSame('', $lens['label'], "$slug/$role");
                $this->assertNotSame('', $lens['note'], "$slug/$role");
            }
        }
    }

    public function test_apply_drops_lists_that_name_people_and_rewords_the_step_for_a_reader_who_does_not_do_the_work(): void
    {
        $composed = [
            'kpis' => [['label' => 'k', 'value' => '1', 'hint' => null, 'tone' => null]],
            'attention' => [['title' => 'T', 'detail' => 'D', 'do' => 'Call their parents this week.', 'tone' => 'warning', 'score' => 0, 'figure' => '1', 'figure_label' => 'x']],
            'lists' => [
                ['title' => 'Named', 'description' => null, 'rows' => [['title' => 'A Student', 'detail' => '', 'value' => '1']], 'people' => true],
                ['title' => 'Totals', 'description' => null, 'rows' => [['title' => 'Class 6', 'detail' => '', 'value' => '1']], 'people' => false],
            ],
        ];

        $board = ModuleRoleLens::apply($composed, ModuleRoleLens::lens('attendance', 'trustee'));
        $this->assertSame(['Totals'], array_column($board['lists'], 'title'));
        $this->assertSame('Ask the principal what is being done about this, and by when.', $board['attention'][0]['do']);
        $this->assertArrayNotHasKey('people', $board['lists'][0], 'the marker is not sent to the page');

        $overview = ModuleRoleLens::apply($composed, ModuleRoleLens::lens('attendance', 'librarian'));
        $this->assertSame('Raise it with the principal.', $overview['attention'][0]['do']);

        $leader = ModuleRoleLens::apply($composed, ModuleRoleLens::lens('attendance', 'principal'));
        $this->assertSame(['Named', 'Totals'], array_column($leader['lists'], 'title'));
        $this->assertSame('Call their parents this week.', $leader['attention'][0]['do'], 'the people who do the work keep the step to take');
        $this->assertArrayNotHasKey('people', $leader['lists'][0]);
    }

    public function test_the_lists_that_name_people_are_marked_so_the_board_never_sees_them(): void
    {
        $attendance = ModuleDashboards::compose('attendance', [
            'overview' => ['cohort_attendance_rate' => 0.9, 'cohort_attendance_percent' => '90%', 'students_judged' => 10, 'students' => [['student_name' => 'A', 'standard_name' => '6', 'division_name' => 'A', 'present_days' => 1, 'absent_days' => 5, 'attendance_rate' => 0.1, 'attendance_percent' => '10%']]],
            'today' => ['recorded' => true], 'staff' => ['distinct_staff' => 1, 'punches' => 2],
        ]);
        $visitors = ModuleDashboards::compose('visitor-management', ['visits' => ['count' => 2, 'exit_recorded' => 1, 'no_exit_recorded' => 1], 'open' => ['visits' => [['visitor_name' => 'V', 'purpose' => 'x', 'meet_date' => '2026-11-26', 'visitor_type' => 'Parent']]]]);
        $clashes = ModuleDashboards::compose('timetable', ['conflicts' => ['count' => 1, 'conflicts' => [['teacher_name' => 'T', 'period' => 'P1', 'classes' => '7 / A | 7 / B']]], 'schedule' => ['count' => 5]]);

        foreach ([$attendance, $visitors, $clashes] as $composed) {
            $this->assertTrue($composed['lists'][0]['people']);
            $board = ModuleRoleLens::apply($composed, ModuleRoleLens::lens('attendance', 'trustee'));
            $this->assertSame([], $board['lists']);
        }
    }

    public function test_a_teachers_attendance_says_which_of_their_classes_are_not_marked_and_has_no_staff_figure(): void
    {
        $out = ModuleDashboards::compose('attendance', [
            'overview' => ['cohort_attendance_rate' => 0.95, 'cohort_attendance_percent' => '95%', 'students_judged' => 82, 'students' => []],
            'today' => ['recorded' => false, 'latest_recorded_date' => '2026-11-27', 'unmarked_classes' => ['9 C', '9 A']],
            '_scope' => 'own_classes',
        ], '2026-11-30');

        $labels = array_column($out['kpis'], 'label');
        $this->assertNotContains('Staff who punched in, 30 days', $labels);
        $this->assertSame('2 not marked', $out['kpis'][2]['value']);
        $this->assertSame('9 C, 9 A', $out['kpis'][2]['hint']);
        $this->assertSame('Attendance is not marked today for 9 C, 9 A', $out['attention'][0]['title']);
        $this->assertSame(0, $out['unreadable']);

        $allMarked = ModuleDashboards::compose('attendance', ['overview' => null, 'today' => ['recorded' => true, 'unmarked_classes' => []], '_scope' => 'own_classes'], '2026-11-30');
        $this->assertSame('All marked', $allMarked['kpis'][2]['value']);
    }

    public function test_a_teachers_exam_and_timetable_use_their_own_wording_and_leave_out_the_school_wide_figures(): void
    {
        $exam = ModuleDashboards::compose('exam', ['classes' => ['term_id' => 1, 'low_mark' => 40, 'groups' => [['label' => '7', 'students' => 10, 'scored' => 30, 'absent' => 0, 'average' => 70.0, 'low' => 0]]], '_scope' => 'own_classes']);
        $this->assertSame(['Classes with marks', 'Lowest class average'], array_column($exam['kpis'], 'label'));
        $this->assertCount(1, $exam['lists'], 'no subject-wise list: it cannot be narrowed to one teacher\'s classes');

        $timetable = ModuleDashboards::compose('timetable', ['conflicts' => ['count' => 0, 'conflicts' => []], 'schedule' => ['count' => 28], '_scope' => 'own_classes']);
        $this->assertSame(['Your periods', 'Your double-bookings'], array_column($timetable['kpis'], 'label'));
        $this->assertSame('28', $timetable['kpis'][0]['value']);
    }
}
