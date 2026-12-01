<?php

namespace Tests\Unit;

use App\Domain\AI\Lifecycle\Flows\DashboardBriefingFlow;
use App\Services\Mcp\DashboardBriefingService;
use PHPUnit\Framework\TestCase;

/**
 * The dashboard assistant's three suggested questions are answered from the dashboard's own figures. These use
 * invented figures only; nothing is read from a database.
 */
class DashboardBriefingTest extends TestCase
{
    public function test_the_three_suggested_questions_are_recognised(): void
    {
        $this->assertSame('priorities', DashboardBriefingFlow::topic('What are the three most important things I should do today?'));
        $this->assertSame('attention', DashboardBriefingFlow::topic('Which classes or departments need my attention, and why?'));
        $this->assertSame('changes', DashboardBriefingFlow::topic('What changed since yesterday?'));
    }

    public function test_other_questions_are_left_alone(): void
    {
        foreach (['How many students are enrolled?', 'Fees collected yesterday', 'Show the teachers', 'What is photosynthesis?', ''] as $q) {
            $this->assertNull(DashboardBriefingFlow::topic($q), $q);
        }
    }

    public function test_priorities_are_ranked_and_an_open_critical_signal_comes_first(): void
    {
        $w = [
            'signals' => ['items' => [
                ['id' => 's1', 'title' => 'Fee arrears rising', 'severity' => 'critical', 'affected' => 40, 'total' => 400, 'unit' => 'accounts', 'why' => 'Arrears grew.', 'recommendation' => ['title' => 'Send reminders'], 'decision' => null],
                ['id' => 's2', 'title' => 'Handled one', 'severity' => 'critical', 'decision' => ['status' => 'approved']],
            ]],
            'pending_approvals' => ['total' => 3, 'leaves' => 2, 'requisitions' => 1, 'purchase_orders' => 0],
            'attendance_today' => ['present' => 90, 'absent' => 10, 'not_marked' => 0, 'total_students' => 100],
        ];

        $ranked = DashboardBriefingService::rank($w);

        $this->assertSame('Fee arrears rising', $ranked[0]['title']);
        $this->assertSame('Send reminders', $ranked[0]['do']);
        $this->assertSame('3 approvals are waiting for you', $ranked[1]['title']);
        $this->assertNotContains('Handled one', array_column($ranked, 'title'), 'a signal with an approved decision is not a priority');
    }

    public function test_unmarked_attendance_is_flagged_on_a_school_day_but_not_on_sunday(): void
    {
        $w = ['attendance_today' => ['present' => 0, 'absent' => 0, 'not_marked' => 100, 'total_students' => 100]];

        $this->assertSame('Attendance has not been marked today', DashboardBriefingService::rank($w, true)[0]['title']);
        $this->assertSame([], DashboardBriefingService::rank($w, false));
    }

    public function test_nothing_is_invented_when_no_figure_trips_a_rule(): void
    {
        $this->assertSame([], DashboardBriefingService::rank([]));
        $this->assertSame([], DashboardBriefingService::rank(['pending_approvals' => null, 'task_aging' => ['total' => 4, 'late_7' => 0, 'late_30' => 0, 'late_over' => 0]]));
    }

    public function test_attention_names_low_attendance_and_poor_homework_classes_with_reasons(): void
    {
        $w = [
            'class_attendance' => ['date' => '2026-11-26', 'rows' => [
                ['standard_name' => '7', 'present' => 20, 'absent' => 10, 'rate' => 66.7],
                ['standard_name' => '8', 'present' => 29, 'absent' => 1, 'rate' => 96.7],
            ]],
            'homework_rate' => ['days' => 30, 'rows' => [
                ['standard_name' => '7', 'total' => 10, 'done' => 2, 'rate' => 20.0],
            ]],
            'parent_msg_age' => ['total' => 5, 'gt7' => 2, 'oldest_days' => 12],
        ];

        $a = DashboardBriefingService::attention($w);

        $this->assertCount(1, $a['classes']);
        $this->assertSame('Class 7', $a['classes'][0]['name']);
        $this->assertCount(2, $a['classes'][0]['issues']);
        $this->assertStringContainsString('66.7%', $a['classes'][0]['issues'][0]);
        $this->assertSame('Parent communication', $a['departments'][0]['name']);
    }

    public function test_changes_compare_today_with_yesterday(): void
    {
        $trend = array_fill(0, 28, ['rate' => null]);
        $trend[] = ['rate' => 96.0];
        $trend[] = ['rate' => 98.0];

        $rows = DashboardBriefingService::changes([
            'attendance_trend' => $trend,
            'fees_period' => ['amount' => 0.0, 'previous' => 3200.0],
        ]);

        $this->assertSame('98% present', $rows[0]['today']);
        $this->assertSame('up', $rows[0]['direction']);
        $this->assertSame('₹0', $rows[1]['today']);
        $this->assertSame('down', $rows[1]['direction']);
    }

    public function test_the_trustees_suggested_questions_are_recognised(): void
    {
        $this->assertSame('decisions', DashboardBriefingFlow::topic('What decisions need my approval?'));
        $this->assertSame('health', DashboardBriefingFlow::topic('Is the school healthy? Where should I intervene?'));
        $this->assertSame('fees', DashboardBriefingFlow::topic('Why is fee collection where it is?'));
    }

    public function test_decisions_are_listed_with_urgency_and_never_invented(): void
    {
        $d = DashboardBriefingService::decisions(['decisions_for_me' => ['total' => 7, 'urgent' => 2, 'items' => [
            ['id' => 'r1', 'title' => 'Assign a head to every department', 'why' => 'No owner.', 'impact' => '18 of 18 departments', 'urgency' => 'high', 'confidence' => 0.91],
        ]]]);

        $this->assertTrue($d['known']);
        $this->assertSame(7, $d['total']);
        $this->assertTrue($d['items'][0]['urgent']);
        $this->assertSame(91, $d['items'][0]['confidence']);
        $this->assertFalse(DashboardBriefingService::decisions(['decisions_for_me' => null])['known']);
    }

    public function test_health_judges_only_against_a_target_the_school_set(): void
    {
        $h = DashboardBriefingService::health([
            'health' => [
                ['key' => 'attendance_rate', 'label' => 'Student attendance', 'unit' => '%', 'value' => 80.0, 'target' => 90.0, 'status' => 'act', 'detail' => 'Average of the last 14 marked days'],
                ['key' => 'retention_rate', 'label' => 'Students retained', 'unit' => '%', 'value' => 100.0, 'target' => null, 'status' => 'no_target', 'detail' => '0 left'],
            ],
            'management_delivery' => ['overdue' => 3, 'by_owner' => [['owner' => 'A B', 'overdue' => 3]]],
        ]);

        $this->assertSame(1, $h['counts']['act']);
        $this->assertSame(1, $h['counts']['no_target']);
        $this->assertSame('Student attendance is below its target', $h['intervene'][0]['title']);
        $this->assertSame('3 management instructions are overdue', $h['intervene'][1]['title']);
    }

    public function test_fees_reasons_come_only_from_recorded_signals(): void
    {
        $f = DashboardBriefingService::fees([
            'health' => [['key' => 'fees_collection_rate', 'value' => 74.9, 'target' => null, 'status' => 'no_target', 'detail' => 'X of Y']],
            'signals' => ['items' => [
                ['title' => 'Fee arrears rising', 'topic' => 'Finance', 'why' => 'Accounts overdue.', 'recommendation' => ['title' => 'Send reminders'], 'decision' => null],
                ['title' => 'Homework fell', 'topic' => 'Academics', 'why' => 'x', 'decision' => null],
            ]],
        ]);

        $this->assertCount(1, $f['signals']);
        $this->assertSame('Fee arrears rising', $f['signals'][0]['title']);
        $this->assertSame(74.9, $f['rate']['value']);
    }
}
