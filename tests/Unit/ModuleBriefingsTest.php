<?php

namespace Tests\Unit;

use App\Domain\AI\Lifecycle\Flows\ModuleBriefingFlow;
use App\Services\Mcp\ModuleBriefings;
use PHPUnit\Framework\TestCase;

/**
 * The questions the Exam, Hostel and Time Table pages suggest are recognised on their own module and only there, and each
 * answer is built from the tool's figures. Invented figures only; nothing is read from a database.
 */
class ModuleBriefingsTest extends TestCase
{
    /** What each module page suggests (ai_suggestions), and the topic each should be. */
    private const CHIPS = [
        'exam' => [
            'Generate the class-wise result report for the current term.' => 'exam_results',
            'Which subjects show the weakest assessment performance this term?' => 'exam_weak',
        ],
        'hostel' => [
            'What is the current hostel occupancy?' => 'hostel_occupancy',
            'Which rooms have space available?' => 'hostel_space',
        ],
        'timetable' => [
            'Is any teacher booked into two classes in the same period?' => 'timetable_clashes',
            'What is the timetable for this class this week?' => 'timetable_class',
            'Which periods is this teacher scheduled for?' => 'timetable_teacher',
        ],
    ];

    public function test_every_suggested_question_is_its_modules_topic(): void
    {
        foreach (self::CHIPS as $module => $chips) {
            foreach ($chips as $question => $expected) {
                $this->assertSame($expected, ModuleBriefingFlow::topicFor($question, $module), "$module: $question");
            }
        }
    }

    public function test_a_question_is_not_taken_on_another_modules_page(): void
    {
        $this->assertNull(ModuleBriefingFlow::topicFor('What is the current hostel occupancy?', 'timetable'));
        $this->assertNull(ModuleBriefingFlow::topicFor('Which rooms have space available?', 'exam'));
        $this->assertNull(ModuleBriefingFlow::topicFor('Which students currently have pending or unpaid fees?', 'fees'));
        $this->assertNull(ModuleBriefingFlow::topicFor('', 'hostel'));
    }

    public function test_every_topic_is_tied_to_a_tool_and_offers_a_question(): void
    {
        foreach (ModuleBriefings::TOPICS as $topic => [$module, $tool, $question]) {
            $this->assertNotSame('', $tool, $topic);
            $this->assertSame($topic, ModuleBriefingFlow::topicFor($question, $module), "its own question must find it: $topic");
        }
    }

    public function test_a_class_or_teacher_named_in_the_question_is_picked_up_and_this_one_is_not(): void
    {
        $this->assertSame('6', ModuleBriefingFlow::classIn('What is the timetable for class 6 this week?'));
        $this->assertSame('10', ModuleBriefingFlow::classIn('timetable for Grade 10th'));
        $this->assertNull(ModuleBriefingFlow::classIn('What is the timetable for this class this week?'));

        $this->assertSame('Rahul', ModuleBriefingFlow::teacherIn('Which periods is teacher Rahul scheduled for?'));
        $this->assertSame('Shah', ModuleBriefingFlow::teacherIn('Which periods is Mr Shah scheduled for?'));
        $this->assertNull(ModuleBriefingFlow::teacherIn('Which periods is this teacher scheduled for?'));
    }

    public function test_the_arguments_asked_of_the_tool(): void
    {
        $this->assertSame(['group_by' => 'class'], ModuleBriefingFlow::arguments('exam_results', 'x'));
        $this->assertSame(['group_by' => 'subject'], ModuleBriefingFlow::arguments('exam_weak', 'x'));
        $this->assertSame(['standard' => '6', 'limit' => 200], ModuleBriefingFlow::arguments('timetable_class', 'timetable for class 6'));
        $this->assertSame(['limit' => 200], ModuleBriefingFlow::arguments('timetable_class', 'timetable for this class'));
    }

    public function test_class_results_name_the_lowest_and_highest_and_never_a_child(): void
    {
        $spec = ModuleBriefings::build('exam_results', ['term_id' => 2, 'low_mark' => 40, 'groups' => [
            ['id' => 1, 'label' => '7', 'students' => 30, 'entries' => 90, 'scored' => 88, 'absent' => 2, 'average' => 71.3, 'low' => 5],
            ['id' => 2, 'label' => '8', 'students' => 28, 'entries' => 80, 'scored' => 80, 'absent' => 0, 'average' => 58.0, 'low' => 12],
        ]]);

        $this->assertStringContainsString('lowest average is class 8 at 58%', $spec['headline']);
        $this->assertStringContainsString('highest is class 7 at 71.3%', $spec['headline']);
        $this->assertSame('Class 8', $spec['sections'][0]['items'][0]['title']);
        $this->assertContains('2 absences (not counted as zero)', $spec['sections'][0]['items'][1]['lines']);
    }

    public function test_results_with_no_marks_say_so_instead_of_inventing_a_report(): void
    {
        $this->assertStringContainsString('No exam marks are entered', ModuleBriefings::build('exam_results', ['groups' => []])['headline']);
        $this->assertStringContainsString('No exam marks are entered', ModuleBriefings::build('exam_weak', ['groups' => []])['headline']);
    }

    public function test_a_subject_is_only_called_weak_when_it_is_low(): void
    {
        $fine = ModuleBriefings::build('exam_weak', ['term_id' => 1, 'low_mark' => 40, 'groups' => [
            ['id' => 1, 'label' => 'Science', 'students' => 11, 'entries' => 11, 'scored' => 11, 'absent' => 0, 'average' => 75.1, 'low' => 0],
            ['id' => 2, 'label' => 'Maths', 'students' => 11, 'entries' => 11, 'scored' => 11, 'absent' => 0, 'average' => 80.0, 'low' => 0],
        ]]);
        $weak = ModuleBriefings::build('exam_weak', ['groups' => [
            ['id' => 1, 'label' => 'Maths', 'students' => 11, 'entries' => 11, 'scored' => 10, 'absent' => 1, 'average' => 42.5, 'low' => 6],
        ]]);

        $this->assertStringContainsString('No subject averages below 50%', $fine['headline']);
        $this->assertStringContainsString('The lowest is Science at 75.1%', $fine['headline']);
        $this->assertStringContainsString('Maths is the weakest subject', $weak['headline']);
        $this->assertStringContainsString('6 of its 10 scored entries are under 40%', $weak['headline']);
    }

    public function test_hostel_occupancy_counts_rooms_and_says_beds_are_not_known(): void
    {
        $spec = ModuleBriefings::build('hostel_occupancy', ['hostels' => [
            ['name' => 'Girls Hostel', 'hostel_type' => 'Girls', 'warden' => 'A B', 'rooms' => 13, 'rooms_occupied' => 5, 'rooms_unoccupied' => 8, 'occupants_allocated' => 9],
            ['name' => 'Boys Hostel', 'rooms' => 4, 'rooms_occupied' => 4, 'rooms_unoccupied' => 0, 'occupants_allocated' => 10],
        ]]);

        $this->assertSame('2 hostels: 9 of 17 rooms are in use, with 19 residents allocated.', $spec['headline']);
        $this->assertSame('Every room in use', $spec['sections'][0]['items'][1]['badge']);
        $this->assertStringContainsString('not beds', $spec['sections'][1]['body']);

        $this->assertStringContainsString('No hostel is set up', ModuleBriefings::build('hostel_occupancy', ['hostels' => []])['headline']);
    }

    public function test_free_rooms_are_grouped_by_hostel_and_do_not_claim_a_bed_is_free(): void
    {
        $spec = ModuleBriefings::build('hostel_space', ['rooms' => [
            ['room_name' => 'G-01', 'floor_name' => 'First', 'hostel_name' => 'Girls Hostel'],
            ['room_name' => 'G-02', 'floor_name' => 'First', 'hostel_name' => 'Girls Hostel'],
            ['room_name' => 'B-01', 'hostel_name' => 'Boys Hostel'],
        ]]);

        $this->assertSame('3 rooms have no one allocated, across 2 hostels.', $spec['headline']);
        $this->assertSame('Girls Hostel', $spec['sections'][0]['items'][0]['title']);
        $this->assertSame('2 rooms', $spec['sections'][0]['items'][0]['badge']);
        $this->assertStringContainsString('may still have a free bed', $spec['sections'][1]['body']);
        $this->assertStringContainsString('Every hostel room has someone', ModuleBriefings::build('hostel_space', ['rooms' => []])['headline']);
    }

    public function test_a_double_booked_teacher_is_reported_with_both_classes(): void
    {
        $spec = ModuleBriefings::build('timetable_clashes', ['conflicts' => [
            ['teacher_name' => 'A Teacher', 'week_day' => 2, 'week_day_name' => 'Tuesday', 'period' => 'Period-1', 'start_time' => '08:00:00', 'end_time' => '08:45:00', 'classes_at_once' => 2, 'classes' => '7 / C | 7 / A', 'subjects' => 'Science'],
            ['teacher_name' => 'A Teacher', 'week_day' => 0, 'week_day_name' => null, 'period' => 'Period-2', 'classes_at_once' => 2, 'classes' => '8 / A | 8 / B'],
        ]]);

        $this->assertStringContainsString('2 periods have a teacher booked into two classes at once', $spec['headline']);
        $this->assertStringContainsString('all for A Teacher', $spec['headline']);
        $this->assertSame('A Teacher · Tuesday Period-1', $spec['sections'][0]['items'][0]['title']);
        $this->assertContains('Booked into 7 / C and 7 / A', $spec['sections'][0]['items'][0]['lines']);
        $this->assertContains('The weekday is not recorded on this booking.', $spec['sections'][0]['items'][1]['lines']);

        $this->assertStringContainsString('No teacher is booked into two classes', ModuleBriefings::build('timetable_clashes', ['conflicts' => []])['headline']);
    }

    public function test_a_class_week_needs_a_class_and_lists_it_by_weekday(): void
    {
        $periods = [
            ['week_day' => 1, 'week_day_name' => 'Monday', 'period' => 'Period-2', 'start_time' => '09:00:00', 'standard_name' => '6', 'division_name' => 'A', 'subject_name' => 'Maths', 'teacher_name' => 'T One'],
            ['week_day' => 1, 'week_day_name' => 'Monday', 'period' => 'Period-1', 'start_time' => '08:00:00', 'standard_name' => '6', 'division_name' => 'A', 'subject_name' => 'Science', 'teacher_name' => 'T Two'],
        ];

        $named = ModuleBriefings::build('timetable_class', ['periods' => $periods], ['standard' => '6']);
        $this->assertSame('Class 6 has 2 periods on its published timetable, across 1 weekday.', $named['headline']);
        $this->assertStringStartsWith('Period-1 (08:00): Science', $named['sections'][0]['items'][0]['lines'][0]);

        $unnamed = ModuleBriefings::build('timetable_class', ['periods' => $periods], []);
        $this->assertStringStartsWith('Tell me which class', $unnamed['headline']);

        $this->assertStringContainsString('No published timetable was found for class 9', ModuleBriefings::build('timetable_class', ['periods' => []], ['standard' => '9'])['headline']);
    }

    public function test_a_teachers_periods_need_a_name(): void
    {
        $periods = [['week_day' => 3, 'week_day_name' => 'Wednesday', 'period' => 'Period-1', 'start_time' => '08:00:00', 'standard_name' => '6', 'division_name' => 'A', 'subject_name' => 'Maths', 'teacher_name' => 'Rahul K']];

        $named = ModuleBriefings::build('timetable_teacher', ['periods' => $periods], ['teacher' => 'Rahul']);
        $this->assertSame('Rahul is scheduled for 1 period a week.', $named['headline']);

        $this->assertStringStartsWith('Tell me which teacher', ModuleBriefings::build('timetable_teacher', ['periods' => $periods], [])['headline']);
        $this->assertStringContainsString('No periods were found', ModuleBriefings::build('timetable_teacher', ['periods' => []], ['teacher' => 'Zed'])['headline']);
    }
}
