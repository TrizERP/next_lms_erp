<?php

namespace Tests\Unit;

use App\Domain\AI\Lifecycle\Flows\ModuleBriefingFlow;
use App\Services\Mcp\ModuleBriefings;
use App\Services\Mcp\OfficeBriefings;
use App\Services\Mcp\OperationsBriefings;
use PHPUnit\Framework\TestCase;

/**
 * The Inventory, Library, Transportation and office-module answers, with invented figures: what each says, what it will not
 * claim, and that every suggested question finds its own topic on its own module.
 */
class OperationsOfficeBriefingsTest extends TestCase
{
    private const TODAY = '2026-12-01';

    public function test_every_suggested_question_finds_its_own_topic_on_its_own_module(): void
    {
        foreach ([OperationsBriefings::TOPICS, OfficeBriefings::TOPICS] as $topics) {
            foreach ($topics as $topic => [$module, $tool, $question]) {
                $this->assertSame($topic, ModuleBriefingFlow::topicFor($question, $module), "$module: $question");
                $this->assertArrayHasKey($topic, ModuleBriefings::TOPICS);
                $this->assertSame($tool, ModuleBriefings::TOPICS[$topic][1]);
            }
        }
    }

    public function test_a_question_the_resolver_moves_to_visitor_management_is_still_answered(): void
    {
        $this->assertSame('vis_meet', ModuleBriefingFlow::topicFor('Which members of staff were visitors here to meet?', 'visitor_management'));
    }

    public function test_the_variants_of_one_chip_are_one_topic(): void
    {
        $this->assertSame('inv_low', ModuleBriefingFlow::topicFor('Which items are at or below their recorded reorder level?', 'inventory'));
        $this->assertSame('lib_overdue', ModuleBriefingFlow::topicFor('Which books are overdue?', 'library'));
        $this->assertSame('tr_over_vehicles', ModuleBriefingFlow::topicFor('Which buses have more students assigned than seats?', 'transportation'));
        $this->assertNull(ModuleBriefingFlow::topicFor('Tell me a joke', 'library'));
    }

    public function test_the_month_and_week_a_question_asks_about_come_from_today(): void
    {
        $this->assertSame(['from_date' => '2026-12-01', 'to_date' => '2026-12-01', 'limit' => 200], OperationsBriefings::arguments('lib_month', 'x', self::TODAY));
        $this->assertSame('2026-11-30', OfficeBriefings::arguments('fd_week', 'x', self::TODAY)['from_date'], 'this week starts on the Monday');
        $this->assertSame('2026-12-01', OfficeBriefings::arguments('pc_month', 'x', self::TODAY)['from_date']);
        $this->assertSame(['limit' => 1], OperationsBriefings::arguments('lib_copies', 'How many copies do we hold of this title?', self::TODAY));
        $this->assertSame(['search_text' => 'Malgudi Days', 'limit' => 10], OperationsBriefings::arguments('lib_copies', 'How many copies do we hold of Malgudi Days?', self::TODAY));
    }

    // ---- Inventory -------------------------------------------------------------------------------------------------

    public function test_low_stock_lists_the_shortest_first_and_says_what_it_cannot_tell(): void
    {
        $spec = OperationsBriefings::build('inv_low', ['at_or_below_minimum' => 2, 'items' => [
            ['title' => 'Switch', 'recorded_stock' => 2, 'minimum_stock' => 2, 'category' => 'IT'],
            ['title' => 'Chalk', 'recorded_stock' => 0, 'minimum_stock' => 10, 'category' => 'Stationery'],
        ]]);

        $this->assertSame('2 items are at or below the recorded minimum stock.', $spec['headline']);
        $this->assertSame('Chalk', $spec['sections'][0]['items'][0]['title']);
        $this->assertSame('Out of stock', $spec['sections'][0]['items'][0]['badge']);
        $this->assertSame('At minimum', $spec['sections'][0]['items'][1]['badge']);
        $this->assertStringContainsString('no minimum recorded is never flagged', $spec['sections'][1]['body']);

        $this->assertSame('No item is at or below its recorded minimum stock.', OperationsBriefings::build('inv_low', ['at_or_below_minimum' => 0, 'items' => []])['headline']);
    }

    public function test_a_purchase_order_is_pending_only_when_no_decision_is_recorded(): void
    {
        $spec = OperationsBriefings::build('inv_po_pending', ['count' => 3, 'purchase_orders' => [
            ['po_number' => 'PO-1', 'vendor' => 'Acme', 'item' => 'Desk', 'line_amount' => 1000, 'approval_status' => null, 'approved_on' => null, 'raised_on' => '2026-10-01 10:00:00'],
            ['po_number' => 'PO-1', 'vendor' => 'Acme', 'item' => 'Chair', 'line_amount' => 500, 'approval_status' => null, 'approved_on' => null, 'raised_on' => '2026-10-01 10:00:00'],
            ['po_number' => 'PO-2', 'vendor' => 'Beta', 'item' => 'Lamp', 'line_amount' => 200, 'approval_status' => 1, 'approved_on' => '2026-10-05', 'raised_on' => '2026-10-02 10:00:00'],
        ]], [], [], self::TODAY);

        $this->assertSame('2 purchase order lines have no approval decision recorded, across 1 order.', $spec['headline']);
        $this->assertSame('Order PO-1', $spec['sections'][0]['items'][0]['title']);
        $this->assertSame('61 days waiting', $spec['sections'][0]['items'][0]['badge']);
        $this->assertStringContainsString('₹1,500', $spec['sections'][0]['items'][0]['lines'][0]);

        $none = OperationsBriefings::build('inv_po_pending', ['count' => 1, 'purchase_orders' => [['po_number' => 'PO-2', 'approval_status' => 1, 'approved_on' => '2026-10-05']]]);
        $this->assertStringContainsString('has an approval decision recorded', $none['headline']);
    }

    public function test_requisitions_waiting_come_oldest_first_with_how_long(): void
    {
        $spec = OperationsBriefings::build('inv_req_waiting', ['no_approval_date_recorded' => 2, 'requisitions' => [
            ['requisition_no' => 'R2', 'item' => 'Net', 'status' => 'PENDING', 'approved_on' => null, 'requisition_date' => '2026-11-01 09:00:00', 'quantity_requested' => 5, 'unit' => 'Nos', 'requested_by' => 'A B'],
            ['requisition_no' => 'R1', 'item' => 'Ball', 'status' => 'ON HOLD', 'approved_on' => null, 'requisition_date' => '2026-09-01 09:00:00', 'quantity_requested' => 2, 'unit' => 'Nos', 'requested_by' => 'C D'],
            ['requisition_no' => 'R0', 'item' => 'Bat', 'status' => 'APPROVED', 'approved_on' => '2026-08-01', 'requisition_date' => '2026-08-01 09:00:00'],
        ]], [], [], self::TODAY);

        $this->assertSame('2 requisitions are waiting for an approval date, the oldest raised 91 days ago.', $spec['headline']);
        $this->assertSame('Requisition R1 · Ball', $spec['sections'][0]['items'][0]['title']);
        $this->assertCount(2, $spec['sections'][0]['items'], 'an approved one is not listed');
    }

    public function test_stock_movement_is_this_months_requests_and_orders_and_never_claims_a_ledger(): void
    {
        $busy = OperationsBriefings::build('inv_movement', ['requisitions' => [
            ['requisition_date' => '2026-12-01 09:00:00', 'quantity_requested' => 10, 'quantity_approved' => 8],
            ['requisition_date' => '2026-11-20 09:00:00', 'quantity_requested' => 99, 'quantity_approved' => 99],
        ]], [], ['orders' => ['purchase_orders' => [['raised_on' => '2026-12-01 10:00:00', 'line_amount' => 150000]]]], self::TODAY);

        $this->assertStringContainsString('1 requisition (10 units requested, 8 approved) and 1 purchase order line worth ₹1.5 lakh', $busy['headline']);
        $this->assertStringContainsString('not stock issued or received', $busy['sections'][1]['body']);

        $quiet = OperationsBriefings::build('inv_movement', ['requisitions' => [['requisition_date' => '2026-10-03 09:00:00']]], [], ['orders' => ['purchase_orders' => [['raised_on' => '2026-09-27 10:00:00']]]], self::TODAY);
        $this->assertSame('Nothing was requested or ordered in December 2026 so far.', $quiet['headline']);
        $this->assertStringContainsString('latest requisition was raised on 3 Oct 2026', $quiet['sections'][1]['body']);
    }

    // ---- Library ---------------------------------------------------------------------------------------------------

    public function test_overdue_books_come_longest_first_and_a_partial_list_does_not_claim_the_longest(): void
    {
        $loans = [
            ['book_title' => 'Short', 'student_name' => 'A', 'due_on' => '2026-11-20', 'overdue' => true, 'days_past_due' => 9],
            ['book_title' => 'Long', 'student_name' => 'B', 'due_on' => '2026-09-01', 'overdue' => true, 'days_past_due' => 91],
            ['book_title' => 'Fine', 'student_name' => 'C', 'due_on' => '2026-12-20', 'overdue' => false, 'days_past_due' => 0],
        ];

        $all = OperationsBriefings::build('lib_overdue', ['overdue' => 2, 'loans' => $loans]);
        $this->assertSame('2 books are overdue; the longest is 91 days late.', $all['headline']);
        $this->assertSame(['Long', 'Short'], array_column($all['sections'][0]['items'], 'title'));

        $partial = OperationsBriefings::build('lib_overdue', ['overdue' => 40, 'loans' => $loans]);
        $this->assertStringContainsString('the longest listed is 91 days late', $partial['headline']);
        $this->assertSame('No book is overdue.', OperationsBriefings::build('lib_overdue', ['overdue' => 0, 'loans' => []])['headline']);
    }

    public function test_books_on_loan_and_the_month_say_what_they_count(): void
    {
        $this->assertSame('14 books are currently on loan, all of them overdue.', OperationsBriefings::build('lib_on_loan', ['currently_out' => 14, 'overdue' => 14])['headline']);
        $this->assertSame('No book is on loan right now.', OperationsBriefings::build('lib_on_loan', ['currently_out' => 0, 'overdue' => 0])['headline']);

        $month = OperationsBriefings::build('lib_month', ['count' => 2, 'overdue' => 1, 'loans' => [['returned' => true], ['returned' => false]]], [], [], self::TODAY);
        $this->assertSame('2 books were issued in December 2026, 1 of them already returned.', $month['headline']);
        $this->assertSame('No book was issued in December 2026 so far.', OperationsBriefings::build('lib_month', ['count' => 0, 'loans' => []], [], [], self::TODAY)['headline']);
    }

    public function test_copies_need_a_title_and_report_what_matches(): void
    {
        $this->assertStringStartsWith('Tell me the title', OperationsBriefings::build('lib_copies', ['titles' => []])['headline']);

        $spec = OperationsBriefings::build('lib_copies', ['titles' => [['title' => 'Malgudi Days', 'author' => 'R K', 'copies' => 3, 'copies_currently_on_loan' => 1]]], ['search_text' => 'Malgudi']);
        $this->assertSame('1 title matches for "Malgudi": 3 copies held, 1 on loan.', $spec['headline']);
        $this->assertStringContainsString('No title matching "Zed"', OperationsBriefings::build('lib_copies', ['titles' => []], ['search_text' => 'Zed'])['headline']);

        $this->assertSame('Malgudi Days', OperationsBriefings::titleIn('How many copies do we hold of Malgudi Days?'));
        $this->assertNull(OperationsBriefings::titleIn('How many copies do we hold of this title?'));
    }

    public function test_the_most_borrowed_title_is_counted_and_a_partial_count_says_so(): void
    {
        $loans = array_merge(array_fill(0, 3, ['book_title' => 'Malgudi Days']), [['book_title' => 'Atlas']]);

        $all = OperationsBriefings::build('lib_top', ['count' => 4, 'loans' => $loans]);
        $this->assertSame('"Malgudi Days" is borrowed most, 3 times this academic year.', $all['headline']);
        $this->assertStringContainsString('every loan recorded', $all['sections'][1]['body']);

        $partial = OperationsBriefings::build('lib_top', ['count' => 500, 'loans' => $loans]);
        $this->assertStringContainsString('among the loans listed', $partial['headline']);
        $this->assertStringContainsString('not every loan of the year', $partial['sections'][1]['body']);
    }

    // ---- Transportation --------------------------------------------------------------------------------------------

    public function test_transport_usage_over_capacity_and_stops(): void
    {
        $routes = ['count' => 2, 'routes' => [
            ['route_name' => 'Adajan', 'stop_count' => 2, 'vehicle_count' => 1, 'scheduled_from' => '05:00', 'stops' => [['stop_name' => 'Pal', 'pickup_time' => '07:00', 'drop_time' => '12:30'], ['stop_name' => 'Katargam', 'pickup_time' => '07:15']]],
            ['route_name' => 'Navsari', 'stop_count' => 1, 'vehicle_count' => 1, 'stops' => [['stop_name' => 'Navsari']]],
        ]];
        $vehicles = ['count' => 2, 'vehicles' => [
            ['title' => 'BUS-1', 'sitting_capacity' => 3, 'students_assigned_morning' => 5, 'students_assigned_afternoon' => 4, 'over_capacity' => true, 'routes' => ['Adajan']],
            ['title' => 'BUS-2', 'sitting_capacity' => 40, 'students_assigned_morning' => 10, 'students_assigned_afternoon' => 10, 'over_capacity' => false, 'routes' => ['Navsari']],
        ]];

        $usage = OperationsBriefings::build('tr_usage', $routes, [], ['assignments' => ['count' => 151], 'vehicles' => $vehicles]);
        $this->assertSame('2 routes carry 151 students on 2 vehicles.', $usage['headline']);
        $this->assertSame('43', $usage['sections'][0]['pairs']['Seats on all vehicles']);

        $over = OperationsBriefings::build('tr_over_vehicles', $vehicles);
        $this->assertSame('1 vehicle carries more students than seats: BUS-1.', $over['headline']);
        $this->assertSame('BUS-1', $over['sections'][0]['items'][0]['title'], 'the fullest first');

        $overRoutes = OperationsBriefings::build('tr_over_routes', $vehicles);
        $this->assertSame('1 route is over capacity because of an overfull vehicle.', $overRoutes['headline']);
        $this->assertSame('Adajan', $overRoutes['sections'][0]['items'][0]['title']);

        $fine = $vehicles;
        $fine['vehicles'][0]['over_capacity'] = false;
        $this->assertStringStartsWith('No route is over capacity', OperationsBriefings::build('tr_over_routes', $fine)['headline']);
        $this->assertStringStartsWith('No bus carries more students than seats', OperationsBriefings::build('tr_over_vehicles', $fine)['headline']);

        $stops = OperationsBriefings::build('tr_stops', $routes);
        $this->assertSame('2 routes call at 3 stops in all.', $stops['headline']);
        $this->assertSame('Pal · pickup 07:00 · drop 12:30', $stops['sections'][0]['items'][0]['lines'][0]);

        $this->assertSame('151 students are assigned to transport this academic year.', OperationsBriefings::build('tr_students', ['count' => 151])['headline']);
    }

    // ---- Office modules --------------------------------------------------------------------------------------------

    public function test_complaints_open_total_and_group(): void
    {
        $open = OfficeBriefings::build('cmp_open', ['open' => 2, 'complaints' => [
            ['title' => 'New', 'days_since_raised' => 5, 'raised_by' => 'A', 'complaint_date' => '2026-11-26'],
            ['title' => 'Old', 'days_since_raised' => 82, 'raised_by' => 'B', 'complaint_date' => '2026-09-10', 'status' => 'Pending'],
        ]]);
        $this->assertSame('2 complaints are still open, the oldest raised 82 days ago.', $open['headline']);
        $this->assertSame('Old', $open['sections'][0]['items'][0]['title']);
        $this->assertSame('danger', $open['sections'][0]['items'][0]['tone']);

        $this->assertSame('9 complaints were raised this academic year: 6 still open and 3 closed.', OfficeBriefings::build('cmp_total', ['count' => 9, 'open' => 6, 'closed' => 3])['headline']);
        $this->assertSame('No complaint is assigned to a group: all 9 are unassigned.', OfficeBriefings::build('cmp_group', ['count' => 9, 'by_assigned_group' => [['user_group_id' => null, 'complaints' => 9]]])['headline']);

        $groups = OfficeBriefings::build('cmp_group', ['count' => 10, 'by_assigned_group' => [['user_group_id' => 4, 'complaints' => 2], ['user_group_id' => 7, 'complaints' => 6], ['user_group_id' => null, 'complaints' => 2]]]);
        $this->assertSame('Group 7 has the most complaints assigned to it: 6 complaints.', $groups['headline']);
        $this->assertStringContainsString('2 complaints are not assigned', $groups['sections'][1]['body']);
    }

    public function test_a_circular_is_one_circular_however_many_classes_it_went_to(): void
    {
        $rows = [];

        foreach (['6 A', '6 B', '7 A'] as $i => $class) {
            [$std, $div] = explode(' ', $class);
            $rows[] = ['circular_id' => 30 + $i, 'title' => 'Sports Day', 'circular_date' => '2026-08-13', 'circular_type' => 'Event', 'standard_name' => $std, 'division_name' => $div];
        }

        $rows[] = ['circular_id' => 40, 'title' => 'Holiday', 'circular_date' => '2026-07-01', 'circular_type' => 'Notice', 'standard_name' => '6', 'division_name' => 'A'];
        $p = ['circulars' => $rows, 'count' => 4, 'distinct_circulars' => 2];

        $year = OfficeBriefings::build('circ_year', $p);
        $this->assertSame('2 circulars were published this academic year, the latest on 13 Aug 2026.', $year['headline']);
        $this->assertStringContainsString('sent to 3 class sections', $year['sections'][0]['items'][0]['lines'][0]);

        $last = OfficeBriefings::build('circ_last', $p);
        $this->assertSame('"Sports Day" (13 Aug 2026) went to 3 class sections.', $last['headline']);
        $this->assertSame('6 A, 6 B, 7 A', $last['sections'][0]['body']);

        $this->assertSame('2 circulars were published across 2 types.', OfficeBriefings::build('circ_types', $p)['headline']);
    }

    public function test_front_desk_and_visitors_are_honest_about_what_they_cannot_say(): void
    {
        $this->assertStringContainsString('holds visits, not enquiries', OfficeBriefings::build('fd_enquiries', [])['headline']);
        $this->assertStringContainsString('Admissions module', OfficeBriefings::build('fd_enquiries', [])['sections'][0]['body']);
        $this->assertSame('Nobody was recorded at the front desk today.', OfficeBriefings::build('fd_today', ['count' => 0])['headline']);
        $this->assertSame('Every front desk visit has an exit time recorded.', OfficeBriefings::build('fd_noexit', ['no_exit_recorded' => 0, 'visits' => []])['headline']);

        $noExit = OfficeBriefings::build('fd_noexit', ['no_exit_recorded' => 1, 'count' => 2, 'visits' => [['visitor_type' => 'Parent', 'title' => 'x', 'date' => '2026-11-26', 'exit_recorded' => true], ['visitor_type' => 'Vendor', 'title' => 'y', 'date' => '2026-11-27', 'exit_recorded' => false]]]);
        $this->assertSame('1 front desk visit has no exit time recorded.', $noExit['headline']);
        $this->assertCount(1, $noExit['sections'][0]['items']);

        $meet = OfficeBriefings::build('fd_meet', ['count' => 3, 'visits' => [['to_meet' => '1002'], ['to_meet' => '1002'], ['to_meet' => 'Ms Shah']]]);
        $this->assertSame('Visitors came to meet 2 staff members; "Staff member 1002" most often (2 visits).', $meet['headline'], 'a bare id is said as an id, not as a name');
    }

    public function test_visitor_types_do_not_rank_an_unrecorded_type(): void
    {
        $spec = OfficeBriefings::build('vis_types', ['count' => 5, 'visits' => [['visitor_type' => ''], ['visitor_type' => ''], ['visitor_type' => 'Parent'], ['visitor_type' => 'Parent'], ['visitor_type' => 'Vendor']]]);
        $this->assertSame('"Parent" visitors come most often, 2 visits; 2 visits have no type recorded.', $spec['headline']);

        $none = OfficeBriefings::build('vis_types', ['count' => 2, 'visits' => [['visitor_type' => ''], ['visitor_type' => null]]]);
        $this->assertStringContainsString('no type can be ranked', $none['headline']);
    }

    public function test_petty_cash_heads_months_and_missing_bills(): void
    {
        $p = ['count' => 29, 'total_amount' => 15621, 'without_bill' => 25, 'by_head' => [['head' => 'Sports', 'amount' => 770, 'transactions' => 3], ['head' => 'English', 'amount' => 4051, 'transactions' => 5]]];

        $this->assertSame('English accounts for the most petty cash: ₹4,051 of ₹15,621 (25.9%).', OfficeBriefings::build('pc_heads', $p)['headline']);
        $this->assertStringContainsString('most of it on English', OfficeBriefings::build('pc_month', $p, [], [], self::TODAY)['headline']);
        $this->assertSame('No petty cash has been spent in December 2026 so far.', OfficeBriefings::build('pc_month', ['count' => 0], [], [], self::TODAY)['headline']);

        $nobill = OfficeBriefings::build('pc_nobill', ['without_bill' => 2, 'transactions' => [
            ['head' => 'Sports', 'amount' => 770, 'bill_attached' => false, 'recorded_on' => '2026-10-02', 'entered_by' => 'A', 'description' => 'Net'],
            ['head' => 'English', 'amount' => 100, 'bill_attached' => true],
        ]]);
        $this->assertSame('2 spends have no bill attached.', $nobill['headline']);
        $this->assertCount(1, $nobill['sections'][0]['items']);
    }

    public function test_ptm_the_last_meeting_and_unmarked_bookings(): void
    {
        $meetings = ['meetings' => [
            ['title' => 'Old', 'ptm_date' => '2026-08-10', 'students_booked' => 1, 'attended' => 1, 'did_not_attend' => 0, 'attendance_not_recorded' => 0],
            ['title' => 'Latest', 'ptm_date' => '2026-11-10', 'students_booked' => 12, 'attended' => 9, 'did_not_attend' => 1, 'attendance_not_recorded' => 2],
            ['title' => 'Next', 'ptm_date' => '2026-12-20', 'students_booked' => 3, 'attended' => 0, 'did_not_attend' => 0, 'attendance_not_recorded' => 3],
        ]];

        $last = OfficeBriefings::build('ptm_last', $meetings, [], [], self::TODAY);
        $this->assertSame('"Latest" (10 Nov 2026): 12 families booked, 9 attended, and attendance is not recorded for 2.', $last['headline'], 'the last meeting already held, not the next');
        $this->assertSame('1 meeting is still to come, of 3 set up this year.', OfficeBriefings::build('ptm_meetings', $meetings, [], [], self::TODAY)['headline']);
        $this->assertSame('Every PTM booking has its attendance recorded.', OfficeBriefings::build('ptm_unmarked', ['attendance_not_recorded' => 0, 'bookings' => []])['headline']);
    }

    public function test_consents_waiting_total_and_accountable(): void
    {
        $consents = ['count' => 3, 'awaiting_decision' => 2, 'consents' => [
            ['title' => 'Trip', 'student_name' => 'A', 'standard_name' => '6', 'division_name' => 'A', 'consent_date' => '2026-10-01', 'decision_recorded' => false, 'accountable_status' => 'Accountable'],
            ['title' => 'Photo', 'decision_recorded' => true, 'accountable_status' => 'Not accountable'],
            ['title' => 'Fee', 'decision_recorded' => false, 'accountable_status' => 'accountable', 'amount' => 500],
        ]];

        $this->assertSame('2 consents have no decision recorded yet.', OfficeBriefings::build('con_waiting', $consents)['headline']);
        $this->assertCount(2, OfficeBriefings::build('con_waiting', $consents)['sections'][0]['items']);
        $this->assertSame('2 consents are marked accountable.', OfficeBriefings::build('con_accountable', $consents)['headline'], '"Not accountable" is not accountable');
        $this->assertSame('3 consents were raised this academic year: 2 awaiting a decision and 1 decided.', OfficeBriefings::build('con_total', ['count' => 3, 'awaiting_decision' => 2, 'decision_recorded' => 1])['headline']);
    }

    public function test_the_inward_register_says_when_a_register_is_not_available(): void
    {
        $dispatch = OfficeBriefings::build('io_dispatch', []);
        $this->assertStringContainsString('outward (dispatch) register is not available', $dispatch['headline']);

        $week = OfficeBriefings::build('io_week', ['count' => 0, 'records' => []]);
        $this->assertSame('Nothing was received in the inward register this week.', $week['headline']);
        $this->assertStringContainsString('Only the inward register', $week['sections'][0]['body']);

        $gap = OfficeBriefings::build('io_nolocation', ['missing_file_location' => 2, 'records' => [
            ['title' => 'Recent', 'days_since_received' => 3, 'inward_date' => '2026-11-28', 'place' => 'Office'],
            ['title' => 'Oldest', 'days_since_received' => 2417, 'inward_date' => '2020-04-18', 'place' => 'Academic'],
        ]]);
        $this->assertSame('2 inward records have no file location recorded.', $gap['headline']);
        $this->assertSame('Oldest', $gap['sections'][0]['items'][0]['title']);
        $this->assertSame('2,417 days', $gap['sections'][0]['items'][0]['badge']);
        $this->assertStringContainsString('scan or attachment', OfficeBriefings::build('io_noscan', ['missing_attachment' => 5, 'records' => []])['headline']);
    }
}
