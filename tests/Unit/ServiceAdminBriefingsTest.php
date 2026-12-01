<?php

namespace Tests\Unit;

use App\Domain\AI\Lifecycle\Flows\ModuleBriefingFlow;
use App\Services\Mcp\AdminBriefings;
use App\Services\Mcp\ModuleBriefings;
use App\Services\Mcp\ServiceBriefings;
use PHPUnit\Framework\TestCase;

/**
 * The student-service, staff-work and administration module answers, with invented figures: what each says, what it will not
 * claim, and that every suggested question finds its own topic on its own module.
 */
class ServiceAdminBriefingsTest extends TestCase
{
    private const TODAY = '2026-12-01';

    /** Every text the spec shows, flattened, so a test can look for a word anywhere in the answer. */
    private function words(array $spec): string
    {
        return strtolower(json_encode($spec, JSON_UNESCAPED_UNICODE));
    }

    public function test_every_suggested_question_finds_its_own_topic_on_its_own_module(): void
    {
        foreach ([ServiceBriefings::TOPICS, AdminBriefings::TOPICS] as $topics) {
            foreach ($topics as $topic => [$module, $tool, $question]) {
                $this->assertSame($topic, ModuleBriefingFlow::topicFor($question, $module), "$module: $question");
                $this->assertArrayHasKey($topic, ModuleBriefings::TOPICS);
                $this->assertSame($tool, ModuleBriefings::TOPICS[$topic][1]);
            }
        }
    }

    public function test_a_question_off_the_page_is_not_taken(): void
    {
        $this->assertNull(ModuleBriefingFlow::topicFor('Tell me a joke', 'student_medical'));
        $this->assertNull(ModuleBriefingFlow::topicFor('Tell me a joke', 'sqaa'));
    }

    public function test_the_arguments_asked_of_each_tool_stay_inside_what_the_tool_accepts(): void
    {
        $cap = ['limit' => 200];

        foreach (ServiceBriefings::TOPICS as $topic => $_) {
            $a = ServiceBriefings::arguments($topic, 'x', self::TODAY, 7);
            $this->assertLessThanOrEqual($cap['limit'], $a['limit'] ?? 1, $topic);
            $this->assertArrayNotHasKey('person', $a, $topic);
            $this->assertArrayNotHasKey('class', $a, $topic);
        }

        foreach (AdminBriefings::TOPICS as $topic => $_) {
            $a = AdminBriefings::arguments($topic, 'x', self::TODAY);
            $this->assertLessThanOrEqual(300, $a['limit'] ?? 1, $topic);
        }

        $this->assertSame(7, ServiceBriefings::arguments('eng_low', 'x', self::TODAY, 7)['standard_id']);
        $this->assertArrayNotHasKey('standard_id', ServiceBriefings::arguments('eng_low', 'x', self::TODAY));
        $this->assertSame('2026-12-01', ServiceBriefings::arguments('med_month', 'x', self::TODAY)['from_date']);
    }

    public function test_a_person_is_named_only_when_the_sentence_names_one(): void
    {
        $this->assertSame('Rahul Shah', ServiceBriefings::personIn('What tasks are assigned to Rahul Shah?'));
        $this->assertNull(ServiceBriefings::personIn('What tasks are assigned to this person?'));
        $this->assertNull(ServiceBriefings::personIn('Which tasks are overdue?'));
    }

    // ---- Student medical -------------------------------------------------------------------------------------------

    public function test_open_infirmary_cases_come_oldest_first_and_say_no_clinical_detail_is_shown(): void
    {
        $spec = ServiceBriefings::build('med_open', ['open_cases' => 2, 'clinical_detail_included' => false, 'visits' => [
            ['student_name' => 'Asha', 'standard_name' => '6', 'division_name' => 'A', 'case_no' => '12', 'visit_date' => '2026-11-30'],
            ['student_name' => 'Bhavin', 'standard_name' => '7', 'division_name' => 'B', 'case_no' => '9', 'visit_date' => '2026-11-01'],
        ]], [], [], self::TODAY);

        $this->assertStringContainsString('2 infirmary cases are still open', $spec['headline']);
        $this->assertSame('Bhavin', $spec['sections'][0]['items'][0]['title']);
        $this->assertStringContainsString('not shown', $this->words($spec));
    }

    public function test_no_open_case_is_said_plainly(): void
    {
        $this->assertSame('No infirmary case is open.', ServiceBriefings::build('med_open', ['open_cases' => 0, 'visits' => []])['headline']);
    }

    public function test_vaccinations_are_counted_by_type(): void
    {
        $spec = ServiceBriefings::build('med_vacc', ['count' => 3, 'vaccinations' => [
            ['vaccination_type' => 'MMR'], ['vaccination_type' => 'MMR'], ['vaccination_type' => 'Polio'],
        ]]);

        $this->assertStringContainsString('3 vaccinations were recorded', $spec['headline']);
        $this->assertSame('MMR', $spec['sections'][0]['items'][0]['title']);
    }

    public function test_a_month_with_no_visit_names_the_month(): void
    {
        $this->assertStringContainsString('December 2026', ServiceBriefings::build('med_month', ['count' => 0, 'visits' => []], [], [], self::TODAY)['headline']);
    }

    // ---- Tasks -----------------------------------------------------------------------------------------------------

    public function test_overdue_tasks_are_ranked_by_how_late_they_are(): void
    {
        $spec = ServiceBriefings::build('task_overdue', ['count' => 2, 'tasks' => [
            ['title' => 'A', 'assigned_to' => 'Meera', 'days_past_date' => 4, 'task_date' => '2026-11-27'],
            ['title' => 'B', 'assigned_to' => 'Nikhil', 'days_past_date' => 40, 'task_date' => '2026-10-22'],
        ]]);

        $this->assertStringContainsString('2 tasks are overdue', $spec['headline']);
        $this->assertStringContainsString('longest is 40 days', $spec['headline']);
        $this->assertSame('B', $spec['sections'][0]['items'][0]['title']);
        $this->assertSame('danger', $spec['sections'][0]['items'][0]['tone']);
    }

    public function test_a_partial_list_says_the_longest_is_the_longest_listed(): void
    {
        $spec = ServiceBriefings::build('task_overdue', ['count' => 30, 'tasks' => [['title' => 'A', 'days_past_date' => 4]]]);

        $this->assertStringContainsString('longest listed is 4 days', $spec['headline']);
    }

    public function test_tasks_of_a_named_person_are_only_theirs(): void
    {
        $p = ['count' => 3, 'tasks' => [
            ['title' => 'Budget', 'assigned_to' => 'Rahul Shah', 'status_normalised' => 'open', 'overdue' => true, 'days_past_date' => 5],
            ['title' => 'Roster', 'assigned_to' => 'Rahul Shah', 'status_normalised' => 'complete'],
            ['title' => 'Other', 'assigned_to' => 'Meera Patel', 'status_normalised' => 'open'],
        ]];

        $spec = ServiceBriefings::build('task_person', $p, ['person' => 'Rahul']);

        $this->assertStringContainsString('2 tasks: 1 open (1 overdue) and 1 complete', $spec['headline']);
        $this->assertStringNotContainsString('meera', $this->words($spec));
    }

    public function test_with_no_one_named_the_open_tasks_are_shown_by_person(): void
    {
        $spec = ServiceBriefings::build('task_person', ['count' => 3, 'tasks' => [
            ['title' => 'a', 'assigned_to' => 'Meera Patel', 'status_normalised' => 'open', 'overdue' => true],
            ['title' => 'b', 'assigned_to' => 'Meera Patel', 'status_normalised' => 'open'],
            ['title' => 'c', 'assigned_to' => 'Rahul Shah', 'status_normalised' => 'complete'],
        ]]);

        $this->assertStringContainsString('2 tasks are open across 1 person', $spec['headline']);
        $this->assertSame('Meera Patel', $spec['sections'][0]['items'][0]['title']);
    }

    public function test_a_named_person_with_no_tasks_is_not_invented(): void
    {
        $spec = ServiceBriefings::build('task_person', ['count' => 1, 'tasks' => [['title' => 'x', 'assigned_to' => 'Meera']]], ['person' => 'Zubin']);

        $this->assertStringContainsString('No task assigned to anyone matching "Zubin"', $spec['headline']);
    }

    public function test_task_status_counts_come_from_the_tool(): void
    {
        $this->assertStringContainsString('7 tasks are complete and 34 are still open (34 of them overdue)', ServiceBriefings::build('task_status', ['count' => 41, 'complete' => 7, 'open' => 34, 'overdue' => 34])['headline']);
    }

    // ---- Parent communication --------------------------------------------------------------------------------------

    public function test_unanswered_messages_come_oldest_first_without_their_text(): void
    {
        $spec = ServiceBriefings::build('pcm_unanswered', ['unanswered' => 2, 'messages' => [
            ['student_name' => 'Asha', 'title' => 'Fee', 'received_on' => '2026-11-30', 'days_since_received' => 1, 'message' => 'SECRET BODY'],
            ['student_name' => 'Bhavin', 'title' => 'Bus', 'received_on' => '2026-11-20', 'days_since_received' => 11],
        ]]);

        $this->assertStringContainsString('2 messages from parents have not been answered', $spec['headline']);
        $this->assertStringContainsString('11 days', $spec['headline']);
        $this->assertSame('Bhavin', $spec['sections'][0]['items'][0]['title']);
        $this->assertStringNotContainsString('secret body', $this->words($spec));
    }

    public function test_the_oldest_message_is_named_with_its_age(): void
    {
        $spec = ServiceBriefings::build('pcm_oldest', ['unanswered' => 1, 'messages' => [['student_name' => 'Bhavin', 'title' => 'Bus', 'received_on' => '2026-11-20']]], [], [], self::TODAY);

        $this->assertStringContainsString('Bhavin', $spec['headline']);
        $this->assertStringContainsString('11 days ago', $spec['headline']);
    }

    public function test_an_empty_inbox_is_said_not_padded(): void
    {
        $this->assertSame('Every message from a parent has been answered.', ServiceBriefings::build('pcm_unanswered', ['unanswered' => 0, 'messages' => []])['headline']);
        $this->assertSame('No message is waiting for a reply.', ServiceBriefings::build('pcm_oldest', ['unanswered' => 0, 'messages' => []])['headline']);
    }

    // ---- Certificates and requests ---------------------------------------------------------------------------------

    public function test_issued_certificates_are_counted_by_type(): void
    {
        $spec = ServiceBriefings::build('cert_issued', ['count' => 3, 'by_type' => ['Bonafide' => 3], 'certificates' => [
            ['certificate_type' => 'Bonafide', 'student_name' => 'Asha', 'certificate_number' => '7', 'issued_on' => '2026-11-02'],
        ]]);

        $this->assertStringContainsString('3 certificates were issued this academic year: 3 Bonafide', $spec['headline']);
    }

    public function test_transfer_certificates_are_found_by_type_and_the_term_is_not_pretended(): void
    {
        $none = ServiceBriefings::build('cert_tc', ['count' => 1, 'certificates' => [['certificate_type' => 'Bonafide']]]);
        $this->assertStringContainsString('No transfer certificate has been issued this academic year', $none['headline']);
        $this->assertStringContainsString('not the term', $this->words($none));

        $some = ServiceBriefings::build('cert_tc', ['count' => 2, 'certificates' => [['certificate_type' => 'Transfer Certificate'], ['certificate_type' => 'Bonafide']]]);
        $this->assertStringContainsString('1 transfer certificate was issued', $some['headline']);
    }

    public function test_no_certificate_template_is_said_plainly(): void
    {
        $this->assertStringContainsString('cannot issue any certificate', ServiceBriefings::build('cert_types', ['templates' => []])['headline']);
    }

    public function test_pending_requests_come_oldest_first(): void
    {
        $spec = ServiceBriefings::build('sr_pending', ['by_status' => ['Pending' => 2], 'requests' => [
            ['request_title' => 'Leave', 'student_name' => 'Asha', 'raised_on' => '2026-11-29'],
            ['request_title' => 'Bonafide', 'student_name' => 'Bhavin', 'raised_on' => '2026-10-01'],
        ]], [], [], self::TODAY);

        $this->assertStringContainsString('2 student requests are still pending', $spec['headline']);
        $this->assertSame('Bonafide', $spec['sections'][0]['items'][0]['title']);
    }

    public function test_decided_requests_say_both_numbers(): void
    {
        $this->assertStringContainsString('7 student requests were approved and 3 rejected', ServiceBriefings::build('sr_decided', ['by_status' => ['Approved' => 7, 'Rejected' => 3, 'Pending' => 1], 'requests' => []])['headline']);
        $this->assertStringContainsString('No student request has been approved or rejected', ServiceBriefings::build('sr_decided', ['by_status' => ['Pending' => 1], 'requests' => []])['headline']);
    }

    // ---- ID cards --------------------------------------------------------------------------------------------------

    public function test_missing_photos_are_counted_over_the_students_listed_and_say_so(): void
    {
        $spec = ServiceBriefings::build('sic_photo', ['count' => 3000, 'students' => [
            ['student_name' => 'A', 'missing_fields' => ['photo']],
            ['student_name' => 'B', 'missing_fields' => ['roll number']],
        ]]);

        $this->assertStringContainsString('1 of the 2 students listed (of 3,000 in all) have no photo', $spec['headline']);
        $this->assertStringContainsString('name a class', $this->words($spec));
    }

    public function test_a_named_class_is_counted_completely(): void
    {
        $spec = ServiceBriefings::build('sic_ready', ['count' => 2, 'card_ready' => 1, 'students' => [
            ['student_name' => 'A', 'missing_fields' => []],
            ['student_name' => 'B', 'missing_fields' => ['photo']],
        ]], ['class' => 'Class 6']);

        $this->assertStringContainsString('1 of the 2 students in Class 6 have a card ready', $spec['headline']);
        $this->assertStringNotContainsString('in all', $spec['headline']);
    }

    public function test_a_class_called_just_a_number_reads_as_class_and_a_full_name_is_kept(): void
    {
        $p = ['total_flagged' => 0, 'threshold_percent' => 60, 'window_days' => 30, 'students' => []];

        $this->assertStringContainsString('No student in Class 6 is below', ServiceBriefings::build('eng_class', $p, ['class' => '6'])['headline']);
        $this->assertStringContainsString('No student in CBSE-8 is below', ServiceBriefings::build('eng_class', $p, ['class' => 'CBSE-8'])['headline']);
    }

    public function test_staff_cards_use_the_totals_the_tool_gives(): void
    {
        $this->assertStringContainsString('126 of 316 staff cards are ready to print; 190 are missing something', ServiceBriefings::build('uic_ready', ['count' => 316, 'card_ready' => 126, 'missing_something' => 190])['headline']);
    }

    public function test_staff_without_an_employee_number_are_found_among_those_listed(): void
    {
        $spec = ServiceBriefings::build('uic_empno', ['count' => 316, 'users' => [
            ['user_name' => 'A', 'employee_no' => '1001'],
            ['user_name' => 'B', 'employee_no' => ''],
        ]]);

        $this->assertStringContainsString('1 staff member has no employee number recorded among the first 2 listed', $spec['headline']);
    }

    // ---- Interactions and engagement -------------------------------------------------------------------------------

    public function test_an_empty_interaction_log_says_what_it_means(): void
    {
        $spec = ServiceBriefings::build('int_followups', ['open_follow_up_count' => 0]);

        $this->assertSame('No follow-up is open.', $spec['headline']);
    }

    public function test_interactions_are_summarised_by_type(): void
    {
        $spec = ServiceBriefings::build('int_month', ['total' => 5, 'by_type' => ['call' => 3, 'meeting' => 2]]);

        $this->assertStringContainsString('5 interactions were logged', $spec['headline']);
        $this->assertSame('Call', $spec['sections'][0]['items'][0]['title']);
    }

    public function test_low_engagement_names_the_line_and_the_window(): void
    {
        $spec = ServiceBriefings::build('eng_low', ['total_flagged' => 2, 'threshold_percent' => 60, 'window_days' => 30, 'students' => [
            ['student_name' => 'A', 'attendance' => 40.0, 'homework' => 55.5],
        ]]);

        $this->assertStringContainsString('2 students are below the 60% engagement line over the last 30 days', $spec['headline']);
        $this->assertStringContainsString('attendance 40%', $this->words($spec));
    }

    public function test_engagement_for_no_named_class_falls_back_to_the_school_and_asks_for_a_class(): void
    {
        $spec = ServiceBriefings::build('eng_class', ['total_flagged' => 2, 'threshold_percent' => 60, 'window_days' => 30, 'students' => []]);

        $this->assertStringContainsString('Name a class', $spec['headline']);
    }

    // ---- SQAA ------------------------------------------------------------------------------------------------------

    public function test_evidence_against_slots_is_counted_and_missing_is_not_named_one_by_one(): void
    {
        $p = ['document_slots_defined' => 100, 'evidence_rows_recorded' => 20, 'evidence_with_a_file' => 5, 'evidence' => []];

        $this->assertStringContainsString('Evidence is recorded for 20 of the 100 document slots, and 5 of those have a file attached', AdminBriefings::build('sq_slots', $p)['headline']);

        $missing = AdminBriefings::build('sq_missing', $p);
        $this->assertStringContainsString('80 of the 100 document slots have no evidence recorded, and 15 more have a row but no file', $missing['headline']);
        $this->assertStringContainsString('cannot name the missing documents', $this->words($missing));
    }

    public function test_rows_marked_available_without_a_file_are_listed(): void
    {
        $spec = AdminBriefings::build('sq_nofile', ['evidence' => [
            ['title' => 'Fire NOC', 'marked_available' => true, 'file_attached' => false, 'document_slot' => 'Safety'],
            ['title' => 'Audit', 'marked_available' => true, 'file_attached' => true],
            ['title' => 'Draft', 'marked_available' => false, 'file_attached' => false],
        ]]);

        $this->assertStringContainsString('1 evidence row is marked available but has no file attached', $spec['headline']);
        $this->assertSame('Fire NOC', $spec['sections'][0]['items'][0]['title']);
    }

    public function test_unmet_standards_are_not_invented(): void
    {
        $spec = AdminBriefings::build('sq_unmet', ['document_slots_defined' => 100, 'evidence_rows_recorded' => 20, 'evidence_with_a_file' => 5], [], ['criteria' => ['count' => 0]]);

        $this->assertStringContainsString('does not record whether a quality standard is met', $spec['headline']);
    }

    public function test_the_compliance_position_says_what_it_does_not_measure(): void
    {
        $spec = AdminBriefings::build('sq_position', ['document_slots_defined' => 200, 'evidence_rows_recorded' => 50, 'evidence_with_a_file' => 10], [], ['criteria' => ['count' => 3]]);

        $this->assertStringContainsString('10 of 200 document slots (5%) have a file attached', $spec['headline']);
        $this->assertStringContainsString('not whether each standard is met', $this->words($spec));
    }

    // ---- Mobile apps -----------------------------------------------------------------------------------------------

    public function test_tiles_switched_off_are_grouped_by_section(): void
    {
        $spec = AdminBriefings::build('ma_off', ['app_label' => 'Parent app', 'tiles_disabled' => 2, 'tiles_enabled' => 1, 'tiles' => [
            ['section' => 'Fees', 'label' => 'Pay', 'enabled' => false],
            ['section' => 'Fees', 'label' => 'Receipts', 'enabled' => false],
            ['section' => 'Exam', 'label' => 'Marks', 'enabled' => true],
        ]]);

        $this->assertStringContainsString('2 of 3 tiles on the Parent app home screen are switched off', $spec['headline']);
        $this->assertSame('Fees', $spec['sections'][0]['items'][0]['title']);
    }

    public function test_the_sections_one_app_has_and_the_other_does_not(): void
    {
        $spec = AdminBriefings::build('ma_diff', ['apps' => [
            ['app' => 'teacher', 'sections' => [['section' => 'Attendance'], ['section' => 'Fees']]],
            ['app' => 'parent', 'sections' => [['section' => 'Fees'], ['section' => 'Notices']]],
        ]]);

        $this->assertStringContainsString('The teacher app has 1 section the parent app does not: Attendance', $spec['headline']);
        $this->assertStringContainsString('notices', $this->words($spec));
    }

    // ---- Class teachers and the teacher report ---------------------------------------------------------------------

    public function test_classes_without_a_class_teacher_are_named_biggest_first(): void
    {
        $spec = AdminBriefings::build('ct_none', ['count' => 3, 'classes' => [
            ['standard_name' => '6', 'division_name' => 'A', 'students' => 30, 'class_teachers' => ['Meera']],
            ['standard_name' => '7', 'division_name' => 'B', 'students' => 20, 'class_teachers' => []],
            ['standard_name' => '8', 'division_name' => 'A', 'students' => 40, 'class_teachers' => []],
        ]]);

        $this->assertStringContainsString('2 of 3 classes have no class teacher assigned, covering 60 students', $spec['headline']);
        $this->assertSame('8 A', $spec['sections'][0]['items'][0]['title']);
    }

    public function test_when_every_class_has_one_it_says_so(): void
    {
        $this->assertSame('Every one of the 1 classes has a class teacher assigned.', AdminBriefings::build('ct_none', ['count' => 1, 'classes' => [['class_teachers' => ['Meera']]]])['headline']);
    }

    public function test_the_class_teacher_summary_finds_a_teacher_with_several_classes(): void
    {
        $spec = AdminBriefings::build('ct_summary', ['count' => 3, 'with_class_teacher' => 3, 'classes' => [
            ['class_teachers' => ['Meera']], ['class_teachers' => ['Meera']], ['class_teachers' => ['Rahul']],
        ]]);

        $this->assertStringContainsString('3 of 3 classes have a class teacher', $spec['headline']);
        $this->assertStringContainsString('meera', $this->words($spec));
    }

    public function test_absence_and_cover_are_not_claimed_from_an_activity_report(): void
    {
        $p = ['count' => 12, 'with_activity' => 0, 'without_activity' => 12, 'teachers' => []];

        $this->assertStringContainsString('cannot say who was absent', AdminBriefings::build('tdr_absent', $p)['headline']);
        $this->assertStringContainsString('cannot say which went uncovered', AdminBriefings::build('tdr_uncovered', $p)['headline']);
        $this->assertStringContainsString('not the same as being absent', $this->words(AdminBriefings::build('tdr_today', $p, [], [], self::TODAY)));
    }

    public function test_the_day_summary_names_those_with_no_activity(): void
    {
        $spec = AdminBriefings::build('tdr_today', ['date' => '2026-12-01', 'count' => 2, 'with_activity' => 1, 'without_activity' => 1, 'teachers' => [
            ['teacher_name' => 'Meera', 'tasks' => 3, 'tasks_done' => 2, 'any_activity' => true],
            ['teacher_name' => 'Rahul', 'tasks' => 0, 'tasks_done' => 0, 'any_activity' => false],
        ]], [], [], self::TODAY);

        $this->assertStringContainsString('1 of 2 teachers recorded any activity on 1 Dec 2026; 1 recorded none', $spec['headline']);
        $this->assertSame('Rahul', $spec['sections'][1]['items'][0]['title']);
    }

    // ---- Document templates ----------------------------------------------------------------------------------------

    public function test_drafts_are_found_by_status(): void
    {
        $p = ['templates' => [
            ['name' => 'Bonafide', 'status' => 'published', 'merge_fields' => ['name']],
            ['name' => 'Fee letter', 'status' => 'draft', 'merge_fields' => ['name', 'amount']],
        ]];

        $this->assertStringContainsString('1 template is still a draft', AdminBriefings::build('dt_drafts', $p)['headline']);
        $this->assertStringContainsString('No template is still a draft', AdminBriefings::build('dt_drafts', ['templates' => [$p['templates'][0]]])['headline']);
    }

    public function test_merge_fields_are_those_of_the_named_template_only(): void
    {
        $p = ['templates' => [
            ['name' => 'Bonafide', 'merge_fields' => ['student_name']],
            ['name' => 'Fee letter', 'merge_fields' => ['student_name', 'amount']],
        ]];

        $named = AdminBriefings::build('dt_fields', $p, ['template' => 'Fee letter']);
        $this->assertStringContainsString('"Fee letter" pulls in 2 merge fields', $named['headline']);
        $this->assertStringNotContainsString('bonafide', $this->words($named));

        $this->assertStringContainsString('No template named "Report"', AdminBriefings::build('dt_fields', $p, ['template' => 'Report'])['headline']);
        $this->assertStringContainsString('Name a template', AdminBriefings::build('dt_fields', $p)['headline']);
    }
}
