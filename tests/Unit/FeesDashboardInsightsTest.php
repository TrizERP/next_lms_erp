<?php

namespace Tests\Unit;

use App\Services\Fees\FeesDashboardInsights;
use PHPUnit\Framework\TestCase;

/**
 * The Fees dashboard's "what needs attention" rules, with invented figures: nothing is read from a database.
 */
class FeesDashboardInsightsTest extends TestCase
{
    private function position(array $over = []): array
    {
        return $over + [
            'demandAmount' => 40100378.0,
            'collectedAmount' => 453814.0,
            'outstandingAmount' => 39666664.0,
            'collectionRate' => 1.1,
            'defaulterAccounts' => 1383,
            'agingBands' => [['key' => 'beyond', 'label' => 'Over 90 days', 'amount' => 39860377.0]],
        ];
    }

    private function classes(): array
    {
        return [
            ['label' => 'Class 6', 'outstandingAmount' => 6634731.0, 'defaulterAccounts' => 210, 'collectionRate' => 1.0],
            ['label' => 'Class 7', 'outstandingAmount' => 1000000.0, 'defaulterAccounts' => 40, 'collectionRate' => 30.0],
        ];
    }

    private function trend(float $week, float $avg = 7575.97): array
    {
        return ['available' => true, 'days' => [], 'today' => ['amount' => 0, 'receipts' => 0], 'last_7_days' => ['amount' => $week, 'receipts' => 3], 'average_daily' => $avg, 'last_receipt_date' => '2026-11-26'];
    }

    public function test_money_is_written_in_lakh_and_crore(): void
    {
        $this->assertSame('₹3.97 crore', FeesDashboardInsights::rupees(39666664.0));
        $this->assertSame('₹4 crore', FeesDashboardInsights::rupees(40000000.0));
        $this->assertSame('₹4.54 lakh', FeesDashboardInsights::rupees(453814.0));
        $this->assertSame('₹6,100', FeesDashboardInsights::rupees(6100.0));
        $this->assertSame('₹0', FeesDashboardInsights::rupees(0.0));
    }

    public function test_nothing_owed_means_nothing_to_flag(): void
    {
        $this->assertSame([], FeesDashboardInsights::attention($this->position(['outstandingAmount' => 0.0, 'defaulterAccounts' => 0]), $this->classes(), $this->trend(0)));
    }

    public function test_old_dues_class_concentration_slow_week_and_low_rate_are_all_raised_and_ranked(): void
    {
        $items = FeesDashboardInsights::attention($this->position(), $this->classes(), $this->trend(1000.0));

        $this->assertCount(4, $items);
        $this->assertSame($items, array_values(array_slice(array_values($items), 0, 4)));

        $scores = array_column($items, 'score');
        $sorted = $scores;
        rsort($sorted);
        $this->assertSame($sorted, $scores, 'highest score first');

        $titles = implode(' | ', array_column($items, 'title'));
        // The overdue figure (₹3.99 crore) is a little over the net pending (₹3.97 crore); it is never reported as more.
        $this->assertStringContainsString('Almost all of the pending ₹3.97 crore is more than 90 days overdue', $titles);
        $this->assertStringNotContainsString('100.5', implode(' | ', array_column($items, 'detail')));
        $this->assertStringContainsString('Class 6 owes the most', $titles);
        $this->assertStringContainsString('Only ₹1,000 collected in the last 7 days', $titles);
        $this->assertStringContainsString('Only 1.1% of the fees demanded', $titles);

        foreach ($items as $item) {
            $this->assertNotSame('', $item['do']);
            $this->assertNotSame('', $item['figure'], 'each card leads with its number');
            $this->assertNotSame('', $item['figure_label']);
        }

        $byTitle = array_column($items, 'figure', 'title');
        $this->assertSame('₹3.97 crore', $byTitle['Almost all of the pending ₹3.97 crore is more than 90 days overdue']);
        $this->assertSame('1.1%', $byTitle['Only 1.1% of the fees demanded have been collected']);
    }

    public function test_old_dues_that_are_part_of_the_pending_say_how_much(): void
    {
        $position = $this->position(['outstandingAmount' => 1000000.0, 'agingBands' => [['key' => 'beyond', 'label' => 'Over 90 days', 'amount' => 400000.0]], 'collectionRate' => 70.0]);
        $items = FeesDashboardInsights::attention($position, [], $this->trend(60000.0));

        $this->assertSame('₹4 lakh is more than 90 days overdue', $items[0]['title']);
        $this->assertStringContainsString('That is 40% of the ₹10 lakh still pending', $items[0]['detail']);
    }

    public function test_a_healthy_school_is_not_told_it_has_problems(): void
    {
        $position = $this->position([
            'collectedAmount' => 9000000.0, 'outstandingAmount' => 1000000.0, 'collectionRate' => 90.0, 'defaulterAccounts' => 30,
            'agingBands' => [['key' => '0-30', 'label' => '0-30 days', 'amount' => 1000000.0]],
        ]);
        $classes = [['label' => 'Class 6', 'outstandingAmount' => 200000.0, 'defaulterAccounts' => 6, 'collectionRate' => 90.0]];

        $this->assertSame([], FeesDashboardInsights::attention($position, $classes, $this->trend(60000.0)));
    }

    public function test_a_normal_week_is_not_called_slow(): void
    {
        $items = FeesDashboardInsights::attention($this->position(), [], $this->trend(7575.97 * 7 * 0.9));

        $this->assertStringNotContainsString('last 7 days', implode(' | ', array_column($items, 'title')));
    }

    public function test_a_week_with_no_receipts_says_so_and_names_the_last_one(): void
    {
        $items = FeesDashboardInsights::attention($this->position(), [], $this->trend(0.0));
        $slow = array_values(array_filter($items, static fn (array $i) => str_contains($i['title'], 'No fee was collected')))[0] ?? null;

        $this->assertNotNull($slow);
        $this->assertStringContainsString('26 Nov 2026', $slow['detail']);
    }

    public function test_the_trend_totals_today_and_the_week_from_the_daily_figures(): void
    {
        $trend = (new FeesDashboardInsights())->trend(['available' => true, 'averageDailyCollection' => 5000.0, 'dailyTrend' => [
            ['date' => '2026-11-20', 'receipts' => 2, 'amount' => 900.0],
            ['date' => '2026-11-26', 'receipts' => 1, 'amount' => 6100.0],
            ['date' => '2026-11-30', 'receipts' => 3, 'amount' => 4000.0],
        ]], '2026-11-30');

        $this->assertSame(['amount' => 4000.0, 'receipts' => 3], $trend['today']);
        $this->assertSame(['amount' => 10100.0, 'receipts' => 4], $trend['last_7_days']);
        $this->assertSame('2026-11-30', $trend['last_receipt_date']);

        $this->assertFalse((new FeesDashboardInsights())->trend(['available' => false], '2026-11-30')['available']);
    }
}
