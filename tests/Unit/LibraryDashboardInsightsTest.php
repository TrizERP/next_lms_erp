<?php

namespace Tests\Unit;

use App\Services\Library\LibraryDashboardInsights;
use PHPUnit\Framework\TestCase;

/**
 * The Library dashboard's rules, with invented figures: nothing is read from a database.
 */
class LibraryDashboardInsightsTest extends TestCase
{
    private function kpis(array $over = []): array
    {
        return $over + ['on_loan' => 14, 'overdue' => 14, 'due_week' => 0, 'longest_late' => 91, 'issued_30' => 0, 'issued_prev_30' => 0, 'returned_30' => 0];
    }

    public function test_overdue_books_lead_with_the_count_and_the_longest(): void
    {
        $items = LibraryDashboardInsights::attention($this->kpis());

        $this->assertSame('14 books are overdue', $items[0]['title']);
        $this->assertSame('All of the 14 on loan are past due, the longest by 91 days.', $items[0]['detail']);
        $this->assertSame('danger', $items[0]['tone']);
        $this->assertSame('14', $items[0]['figure']);
        $this->assertSame('Chase the longest-overdue books first.', $items[0]['do']);
    }

    public function test_one_overdue_book_is_worded_in_the_singular_and_a_mild_case_is_a_warning(): void
    {
        $one = LibraryDashboardInsights::attention($this->kpis(['on_loan' => 30, 'overdue' => 1, 'longest_late' => 4]));

        $this->assertSame('1 book is overdue', $one[0]['title']);
        $this->assertSame('1 of the 30 on loan is past due, the longest by 4 days.', $one[0]['detail']);
        $this->assertSame('warning', $one[0]['tone']);
    }

    public function test_nothing_overdue_and_nothing_due_raises_nothing(): void
    {
        $this->assertSame([], LibraryDashboardInsights::attention($this->kpis(['on_loan' => 5, 'overdue' => 0, 'longest_late' => null])));
    }

    public function test_books_falling_due_soon_are_a_reminder_not_an_alarm(): void
    {
        $items = LibraryDashboardInsights::attention($this->kpis(['overdue' => 0, 'longest_late' => null, 'due_week' => 6]));

        $this->assertSame('6 books fall due in the next 7 days', $items[0]['title']);
        $this->assertSame('neutral', $items[0]['tone']);
    }

    public function test_a_collapse_in_borrowing_is_flagged_only_when_there_was_borrowing_to_collapse(): void
    {
        $fell = LibraryDashboardInsights::attention($this->kpis(['overdue' => 0, 'longest_late' => null, 'issued_30' => 3, 'issued_prev_30' => 20]));
        $this->assertSame('Borrowing has fallen by more than half', $fell[0]['title']);
        $this->assertSame('3 books were issued in the last 30 days, against 20 in the 30 days before.', $fell[0]['detail']);

        $none = LibraryDashboardInsights::attention($this->kpis(['overdue' => 0, 'longest_late' => null, 'issued_30' => 0, 'issued_prev_30' => 20]));
        $this->assertSame('No book was issued in the last 30 days', $none[0]['title']);

        $quiet = LibraryDashboardInsights::attention($this->kpis(['overdue' => 0, 'longest_late' => null, 'issued_30' => 0, 'issued_prev_30' => 4]));
        $this->assertSame([], $quiet, 'a school that never borrowed much is not told borrowing collapsed');
    }

    public function test_items_are_ranked_highest_score_first(): void
    {
        $items = LibraryDashboardInsights::attention($this->kpis(['due_week' => 3, 'issued_30' => 1, 'issued_prev_30' => 30]));

        $scores = array_column($items, 'score');
        $sorted = $scores;
        rsort($sorted);

        $this->assertSame($sorted, $scores);
        $this->assertSame('14 books are overdue', $items[0]['title']);
        $this->assertLessThanOrEqual(4, count($items));
    }

    public function test_the_ageing_bands_are_in_the_order_a_librarian_chases_by(): void
    {
        $bands = LibraryDashboardInsights::ageing(['late_1_7' => 1, 'late_8_30' => 2, 'late_31_60' => 6, 'late_61_plus' => 8]);

        $this->assertSame(['1–7 days late', '8–30 days', '31–60 days', 'Over 60 days'], array_column($bands, 'label'));
        $this->assertSame([1, 2, 6, 8], array_column($bands, 'count'));
        $this->assertSame([0, 0, 0, 0], array_column(LibraryDashboardInsights::ageing([]), 'count'));
    }

    public function test_the_chart_has_six_months_ending_this_one_with_quiet_months_as_zero(): void
    {
        $months = LibraryDashboardInsights::series(['2026-08' => 27, '2026-07' => '23'], ['2026-08' => 21], '2026-11-30');

        $this->assertSame(['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'], array_column($months, 'month'));
        $this->assertSame('Jun 2026', $months[0]['label']);
        $this->assertSame([0, 23, 27, 0, 0, 0], array_column($months, 'issued'));
        $this->assertSame([0, 0, 21, 0, 0, 0], array_column($months, 'returned'));
    }
}
