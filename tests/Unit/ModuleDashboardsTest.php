<?php

namespace Tests\Unit;

use App\Mcp\ToolRegistry;
use App\Services\Dashboards\ModuleDashboards;
use Tests\TestCase;

/**
 * The module dashboards, with invented figures: what each one says, that nothing unreadable is shown as zero, and that every
 * tool it names is one the registry really has.
 */
class ModuleDashboardsTest extends TestCase
{
    public function test_every_tool_a_dashboard_reads_is_registered(): void
    {
        $registered = array_keys((function () {
            $property = new \ReflectionProperty($this, 'tools');
            $property->setAccessible(true);

            return $property->getValue($this);
        })->call(app(ToolRegistry::class)));

        foreach (ModuleDashboards::MODULES as $slug => [, , $sources]) {
            foreach ($sources as $name => [$tool]) {
                $this->assertContains($tool, $registered, "$slug/$name reads $tool, which is not a registered tool");
            }
        }
    }

    public function test_a_tool_that_could_not_be_read_is_shown_as_unreadable_not_as_zero(): void
    {
        foreach (array_keys(ModuleDashboards::MODULES) as $slug) {
            $sources = array_keys(ModuleDashboards::MODULES[$slug][2]);
            $out = ModuleDashboards::compose($slug, array_fill_keys($sources, null));

            $this->assertSame(count($sources), $out['unreadable'], $slug);
            $this->assertSame([], $out['attention'], "$slug must not raise an item from nothing");

            foreach ($out['kpis'] as $kpi) {
                $this->assertNull($kpi['value'], "$slug / {$kpi['label']} must be null (could not be read), not a number");
            }
        }
    }

    public function test_an_unknown_module_has_nothing(): void
    {
        $out = ModuleDashboards::compose('nope', []);

        $this->assertSame([], $out['kpis']);
        $this->assertSame([], $out['attention']);
    }

    public function test_attendance_flags_the_students_under_75_and_a_day_not_recorded(): void
    {
        $out = ModuleDashboards::compose('attendance', [
            'overview' => ['cohort_attendance_rate' => 0.8, 'cohort_attendance_percent' => '80%', 'students_judged' => 1000, 'students' => [
                ['student_name' => 'A', 'standard_name' => '6', 'division_name' => 'B', 'present_days' => 1, 'absent_days' => 11, 'attendance_rate' => 0.083, 'attendance_percent' => '8.3%'],
                ['student_name' => 'B', 'standard_name' => '7', 'division_name' => 'A', 'present_days' => 9, 'absent_days' => 3, 'attendance_rate' => 0.75, 'attendance_percent' => '75%'],
            ]],
            'today' => ['recorded' => false, 'latest_recorded_date' => '2026-11-27'],
            'staff' => ['distinct_staff' => 4, 'punches' => 9],
        ], '2026-11-30');

        $titles = implode(' | ', array_column($out['attention'], 'title'));
        $this->assertStringContainsString('Attendance is 80% over the last 30 days', $titles);
        $this->assertStringContainsString('1 students are under 75% attendance', $titles);
        $this->assertStringContainsString('has not been recorded today', $titles);
        $this->assertSame('A', $out['lists'][0]['rows'][0]['title'], 'only students under 75% are listed');
        $this->assertCount(1, $out['lists'][0]['rows']);

        // A Sunday is not a school day: no "not recorded today".
        $sunday = ModuleDashboards::compose('attendance', ['overview' => null, 'today' => ['recorded' => false, 'latest_recorded_date' => '2026-11-27'], 'staff' => null], '2026-11-29');
        $this->assertStringNotContainsString('not been recorded today', implode(' | ', array_column($sunday['attention'], 'title')));
    }

    public function test_exam_only_calls_a_class_low_when_it_is_and_never_with_no_marks(): void
    {
        $fine = ModuleDashboards::compose('exam', [
            'classes' => ['term_id' => 1, 'low_mark' => 40, 'groups' => [['label' => '7', 'students' => 11, 'scored' => 66, 'absent' => 0, 'average' => 75.9, 'low' => 0]]],
            'subjects' => ['groups' => [['label' => 'Science', 'students' => 11, 'scored' => 11, 'absent' => 0, 'average' => 75.1, 'low' => 0]]],
            'exams' => ['count' => 12],
        ]);
        $this->assertSame([], $fine['attention']);
        $this->assertSame('Lowest subject average', $fine['kpis'][3]['label']);

        $low = ModuleDashboards::compose('exam', [
            'classes' => ['term_id' => 1, 'low_mark' => 40, 'groups' => [['label' => '8', 'students' => 20, 'scored' => 60, 'absent' => 2, 'average' => 42.0, 'low' => 20]]],
            'subjects' => ['groups' => []], 'exams' => ['count' => 3],
        ]);
        $this->assertSame('Class 8 averages 42%', $low['attention'][0]['title']);
        $this->assertSame('danger', $low['attention'][0]['tone']);

        $none = ModuleDashboards::compose('exam', ['classes' => ['groups' => []], 'subjects' => ['groups' => []], 'exams' => ['count' => 3]]);
        $this->assertSame('No exam marks are entered yet', $none['attention'][0]['title']);
    }

    public function test_inventory_raises_low_stock_and_waiting_requisitions_with_money_in_lakh(): void
    {
        $out = ModuleDashboards::compose('inventory', [
            'low' => ['at_or_below_minimum' => 2, 'items' => [['title' => 'Switch', 'category' => 'IT', 'minimum_stock' => 2, 'recorded_stock' => 2]]],
            'requisitions' => ['count' => 38, 'no_approval_date_recorded' => 16],
            'orders' => ['count' => 19, 'total_amount' => 108118.22],
        ]);

        $this->assertSame('₹1.08 lakh in all', $out['kpis'][3]['hint']);
        $titles = implode(' | ', array_column($out['attention'], 'title'));
        $this->assertStringContainsString('2 items are at or below the minimum stock', $titles);
        $this->assertStringContainsString('16 requisitions are waiting for an approval date', $titles);
        $this->assertSame('Stock 2', $out['lists'][0]['rows'][0]['value']);
    }

    public function test_complaints_and_visitors_use_singular_and_plural_correctly(): void
    {
        $one = ModuleDashboards::compose('complaint', ['summary' => ['count' => 1, 'open' => 1, 'closed' => 0]]);
        $this->assertSame('1 complaint is still open', $one['attention'][0]['title']);

        $many = ModuleDashboards::compose('visitor-management', ['visits' => ['count' => 10, 'exit_recorded' => 7, 'no_exit_recorded' => 3], 'open' => ['visits' => [
            ['visitor_name' => 'V', 'purpose' => 'Admission', 'meet_date' => '2026-11-26', 'visitor_type' => 'Parent', 'contact' => '9000000000', 'email' => 'v@example.com'],
        ]]]);
        $this->assertSame('3 visits have no exit recorded', $many['attention'][0]['title']);
        $this->assertStringNotContainsString('9000000000', json_encode($many), 'a phone number does not belong on a dashboard');
        $this->assertStringNotContainsString('v@example.com', json_encode($many));
    }

    public function test_attention_is_ranked_with_danger_first_and_capped_at_four(): void
    {
        $out = ModuleDashboards::compose('inventory', [
            'low' => ['at_or_below_minimum' => 1, 'items' => []],
            'requisitions' => ['count' => 5, 'no_approval_date_recorded' => 2],
            'orders' => ['count' => 0],
        ]);

        $this->assertLessThanOrEqual(4, count($out['attention']));

        $timetable = ModuleDashboards::compose('timetable', [
            'conflicts' => ['count' => 2, 'conflicts' => [['teacher_name' => 'T', 'period' => 'Period-1', 'classes' => '7 / A | 7 / B']]],
            'schedule' => ['count' => 40],
        ]);
        $this->assertSame('danger', $timetable['attention'][0]['tone']);
    }

    public function test_the_other_modules_say_what_their_figures_show(): void
    {
        $this->assertSame('₹15,621', ModuleDashboards::compose('petty-cash', ['summary' => ['count' => 29, 'total_amount' => 15621, 'without_bill' => 25, 'by_head' => [['head' => 'English', 'transactions' => 5, 'amount' => 4051]]]])['kpis'][0]['value']);
        $this->assertSame('25 of 29 expenses have no bill attached', ModuleDashboards::compose('petty-cash', ['summary' => ['count' => 29, 'total_amount' => 15621, 'without_bill' => 25, 'by_head' => []]])['attention'][0]['title']);
        $this->assertSame('5 consents are still waiting for a decision', ModuleDashboards::compose('consent', ['summary' => ['count' => 5, 'awaiting_decision' => 5, 'decision_recorded' => 0, 'by_decision' => []]])['attention'][0]['title']);
        $this->assertSame('61 records have no file location recorded', ModuleDashboards::compose('inward-outward', ['unfiled' => ['count' => 61, 'missing_file_location' => 61, 'missing_attachment' => 5, 'records' => []]])['attention'][0]['title']);
        $this->assertSame('601', ModuleDashboards::compose('communication', ['channels' => ['channels' => [['label' => 'SMS', 'channel' => 'sms', 'available' => true, 'messages' => 601, 'last_sent' => '2026-11-19 12:30:13']]]])['kpis'][0]['value']);
    }

    public function test_library_lists_overdue_books_longest_first_and_marks_the_list_as_naming_students(): void
    {
        $out = ModuleDashboards::compose('library', [
            'circulation' => ['count' => 3, 'currently_out' => 3, 'overdue' => 2, 'loans' => [
                ['book_title' => 'Short', 'student_name' => 'A', 'due_on' => '2026-11-01', 'overdue' => true, 'days_past_due' => 9],
                ['book_title' => 'Long', 'student_name' => 'B', 'due_on' => '2026-09-01', 'overdue' => true, 'days_past_due' => 60],
                ['book_title' => 'Fine', 'student_name' => 'C', 'due_on' => '2026-12-01', 'overdue' => false, 'days_past_due' => 0],
            ]],
            'catalogue' => ['titles_matched' => 10662, 'copies_held_in_this_institute' => 10778],
        ]);

        $this->assertSame('2 books are overdue', $out['attention'][0]['title']);
        $this->assertSame('The longest is 60 days past due.', $out['attention'][0]['detail']);
        $this->assertSame('danger', $out['attention'][0]['tone']);
        $this->assertSame(['Long', 'Short'], array_column($out['lists'][0]['rows'], 'title'));
        $this->assertTrue($out['lists'][0]['people']);
        $this->assertSame('10,662', $out['kpis'][0]['value']);

        $partial = ModuleDashboards::compose('library', ['circulation' => ['count' => 500, 'currently_out' => 300, 'overdue' => 250, 'loans' => [['book_title' => 'L', 'student_name' => 'B', 'due_on' => '2026-09-01', 'overdue' => true, 'days_past_due' => 60]]], 'catalogue' => []]);
        $this->assertSame('The longest listed is 60 days past due.', $partial['attention'][0]['detail'], 'when not every overdue loan was read, it does not claim the longest');
    }

    public function test_transport_flags_vehicles_over_capacity_and_idle_ones(): void
    {
        $out = ModuleDashboards::compose('transport', [
            'vehicles' => ['count' => 3, 'vehicles' => [
                ['title' => 'BUS-1', 'sitting_capacity' => 3, 'students_assigned_morning' => 5, 'students_assigned_afternoon' => 5, 'over_capacity' => true, 'shift' => 'Morning', 'vehicle_type' => 'Bus'],
                ['title' => 'BUS-2', 'sitting_capacity' => 40, 'students_assigned_morning' => 0, 'students_assigned_afternoon' => 0, 'over_capacity' => false],
                ['title' => 'BUS-3', 'sitting_capacity' => 40, 'students_assigned_morning' => 20, 'students_assigned_afternoon' => 20, 'over_capacity' => false],
            ]],
            'routes' => ['count' => 2], 'assignments' => ['count' => 25],
        ]);

        $this->assertSame('1 vehicle carries more students than seats', $out['attention'][0]['title']);
        $this->assertSame('danger', $out['attention'][0]['tone']);
        $this->assertSame('BUS-1.', $out['attention'][0]['detail']);
        $this->assertStringContainsString('1 vehicle has no student assigned', implode(' | ', array_column($out['attention'], 'title')));
        // Fullest morning first: BUS-3 (20 of 40), then BUS-1 (5 students in 3 seats), then the idle BUS-2.
        $this->assertSame(['BUS-3', 'BUS-1', 'BUS-2'], array_column($out['lists'][0]['rows'], 'title'));
        $this->assertSame('5 / 3', $out['lists'][0]['rows'][1]['value']);
        $this->assertFalse($out['lists'][0]['people'], 'no driver or staff name is on the list');
    }

    public function test_hostel_flags_an_empty_hostel_and_one_with_no_room_left(): void
    {
        $out = ModuleDashboards::compose('hostel', [
            'occupancy' => ['hostels' => [
                ['name' => 'North', 'rooms' => 10, 'rooms_occupied' => 0, 'rooms_unoccupied' => 10, 'occupants_allocated' => 0],
                ['name' => 'South', 'rooms' => 4, 'rooms_occupied' => 4, 'rooms_unoccupied' => 0, 'occupants_allocated' => 9],
            ]],
            'space' => ['count' => 10],
        ]);

        $titles = implode(' | ', array_column($out['attention'], 'title'));
        $this->assertStringContainsString('North has no one allocated', $titles);
        $this->assertStringContainsString('South has no room left to allocate', $titles);
        $this->assertSame('4 of 14', $out['kpis'][1]['value']);
    }
}
