<?php

namespace Tests\Unit;

use App\Domain\AI\Lifecycle\Flows\DashboardBriefingFlow;
use App\Services\Mcp\RoleBriefings;
use PHPUnit\Framework\TestCase;

/**
 * Every question each role's dashboard suggests is recognised as the topic that role has, and each answer is built from
 * the dashboard's figures. Invented figures only; nothing is read from a database.
 */
class RoleBriefingsTest extends TestCase
{
    /** The suggestions the dashboard shows each role (RoleWorkspaceDashboard.tsx), and the topic each should be. */
    private const CHIPS = [
        'admin' => ['What are the three most important things I should do today?' => 'priorities', 'Which classes or departments need my attention, and why?' => 'attention', 'What changed since yesterday?' => 'changes'],
        'assistant_admin' => ['Which follow-ups should I make first?' => 'followups', 'Who is absent or on leave that affects today?' => 'absence'],
        'principal' => ['Which classes need my attention today, and why?' => 'attention', 'Summarise the biggest risks to the school this week.' => 'risks'],
        'vice_principal' => ['Which classes need my attention today, and why?' => 'attention', 'Which periods have no substitute?' => 'substitutes'],
        'trustee' => ['What decisions need my approval?' => 'decisions', 'Is the school healthy? Where should I intervene?' => 'health', 'Why is fee collection where it is?' => 'fees'],
        'counsellor' => ['Which students need guidance this week?' => 'guidance', 'Which students keep missing school?' => 'missing', 'Which parent messages are most overdue?' => 'parent_overdue'],
        'clerk' => ['Which fee issues should I follow up first?' => 'fee_followup', 'Which enquiries should I call today?' => 'enquiries', 'What is waiting on me at the desk?' => 'waiting'],
        'assistant_clerk' => ['Which enquiries should I call today?' => 'enquiries', 'What is waiting on me at the desk?' => 'waiting'],
        'librarian' => ['Which overdue books should I chase first?' => 'overdue_books', 'What is waiting on me today?' => 'waiting'],
        'store_keeper' => ['What needs ordering or approving?' => 'ordering', 'Which requisitions are waiting the longest?' => 'requisitions'],
        'exam_department' => ['Which exams need preparation next?' => 'exams_next', 'Which classes have marks still to enter?' => 'marks_pending'],
        'teacher' => ['Which of my students need help this week, and why?' => 'support_students', 'What should I teach differently for the concepts my students find hard?' => 'teach_differently', 'What do I need to do today?' => 'today'],
        'student' => ['What should I learn today?' => 'learn_today', 'Which concepts am I weak at, and how can I improve?' => 'weak', 'Which homework is due first?' => 'homework_due'],
        'peon' => ['What are my tasks today?' => 'today'],
        'workspace' => ['What are my tasks today?' => 'today'],
    ];

    public function test_every_suggested_question_resolves_to_a_topic_its_role_has(): void
    {
        foreach (self::CHIPS as $role => $chips) {
            foreach ($chips as $question => $expected) {
                $mine = array_values(array_intersect(DashboardBriefingFlow::candidates($question), RoleBriefings::ROLE_TOPICS[$role]));

                $this->assertSame($expected, $mine[0] ?? null, "$role: $question");
            }
        }
    }

    public function test_every_topic_has_widgets_and_a_question_to_offer_next(): void
    {
        foreach (RoleBriefings::ROLE_TOPICS as $role => $topics) {
            foreach ($topics as $topic) {
                $this->assertArrayHasKey($topic, RoleBriefings::TOPIC_WIDGETS, "$role/$topic has no widgets");
                $this->assertArrayHasKey($topic, RoleBriefings::QUESTIONS, "$role/$topic has no question");
            }
        }
    }

    public function test_a_clerks_question_is_not_taken_for_a_teacher(): void
    {
        $candidates = DashboardBriefingFlow::candidates('Which enquiries should I call today?');

        $this->assertContains('enquiries', $candidates);
        $this->assertSame([], array_values(array_intersect($candidates, RoleBriefings::ROLE_TOPICS['teacher'])));
    }

    public function test_overdue_books_are_listed_longest_first_and_never_invented(): void
    {
        $spec = RoleBriefings::build('overdue_books', 'librarian', ['library_overdue' => ['total' => 2, 'items' => [
            ['id' => 1, 'title' => 'Panchatantra', 'detail' => 'A B', 'days' => 40, 'date' => '2026-10-01'],
            ['id' => 2, 'title' => 'Atlas', 'detail' => 'C D', 'days' => 3, 'date' => '2026-11-20'],
        ]]]);

        $this->assertSame('2 books are overdue; the longest is 40 days late.', $spec['headline']);
        $this->assertSame('Panchatantra', $spec['sections'][0]['items'][0]['title']);
        $this->assertSame('danger', $spec['sections'][0]['items'][0]['tone']);

        $this->assertSame('No book is overdue.', RoleBriefings::build('overdue_books', 'librarian', ['library_overdue' => ['total' => 0, 'items' => []]])['headline']);
        $this->assertStringContainsString('could not read', RoleBriefings::build('overdue_books', 'librarian', ['library_overdue' => null])['headline']);
    }

    public function test_requisitions_come_longest_waiting_first(): void
    {
        $spec = RoleBriefings::build('requisitions', 'store_keeper', ['requisitions_waiting' => ['total' => 2, 'items' => [
            ['number' => 'REQ-1', 'date' => '2026-08-17', 'items' => 1, 'days' => 101],
        ]]]);

        $this->assertStringContainsString('waited 101 days', $spec['headline']);
        $this->assertSame('Requisition REQ-1', $spec['sections'][0]['items'][0]['title']);
    }

    public function test_marks_pending_does_not_claim_marks_are_in_when_no_exam_was_held(): void
    {
        $none = RoleBriefings::build('marks_pending', 'exam_department', ['marks_pending' => ['days' => 90, 'held' => 0, 'total' => 0, 'items' => []]]);
        $done = RoleBriefings::build('marks_pending', 'exam_department', ['marks_pending' => ['days' => 90, 'held' => 4, 'total' => 0, 'items' => []]]);

        $this->assertStringContainsString('No exam was held', $none['headline']);
        $this->assertStringContainsString('Marks are entered for every exam', $done['headline']);
    }

    public function test_a_student_sees_the_homework_due_first_and_that_it_is_late(): void
    {
        $spec = RoleBriefings::build('homework_due', 'student', ['my_work' => ['total' => 2, 'overdue' => 1, 'items' => [
            ['id' => 'H1', 'title' => 'Integers', 'detail' => 'Homework · Maths', 'date' => '2026-10-28', 'overdue' => true],
            ['id' => 'H2', 'title' => 'Light', 'detail' => 'Assignment · Science', 'date' => '2026-12-01', 'overdue' => false],
        ]]]);

        $this->assertStringContainsString('"Integers" is due first', $spec['headline']);
        $this->assertStringContainsString('already late', $spec['headline']);
        $this->assertSame('Late', $spec['sections'][0]['items'][0]['badge']);
    }

    public function test_a_peon_with_nothing_to_do_is_told_so(): void
    {
        $spec = RoleBriefings::build('today', 'peon', [
            'tasks_pending_me' => ['count' => 0, 'items' => []],
            'my_leaves_pending' => 0,
            'recent_circulars' => [],
        ]);

        $this->assertSame('You have nothing outstanding today.', $spec['headline']);
    }

    public function test_a_teachers_day_lists_what_is_still_to_do(): void
    {
        $spec = RoleBriefings::build('today', 'teacher', [
            'today_schedule' => ['total' => 2, 'items' => [['title' => 'Maths · 9 - A', 'detail' => 'Period 1', 'time' => '08:00–08:40']]],
            'attendance_pending' => ['total' => 1, 'items' => [['label' => '9 - A']]],
            'homework_pending' => ['total' => 5, 'students' => 3],
            'tasks_pending_me' => ['count' => 0, 'items' => []],
            'my_leaves_pending' => 1,
        ]);

        $this->assertStringContainsString('2 periods', $spec['headline']);
        $this->assertSame('To do', $spec['sections'][0]['title']);
        $this->assertSame('Mark attendance for 9 - A', $spec['sections'][0]['items'][0]['title']);
        $this->assertSame('1 of your leave request is pending', $spec['sections'][0]['items'][2]['title']);
    }
}
