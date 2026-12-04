<?php

namespace Tests\Unit;

use App\Services\Dashboards\DashboardSnapshots;
use PHPUnit\Framework\TestCase;

/**
 * How a dashboard's figures are turned into numbers and compared with the day before, with invented figures.
 */
class DashboardSnapshotsTest extends TestCase
{
    public function test_only_a_plain_number_is_turned_into_a_number(): void
    {
        $this->assertSame([92.4, 'count'], DashboardSnapshots::parse('92.4'));
        $this->assertSame([1240.0, 'count'], DashboardSnapshots::parse('1,240'));
        $this->assertSame([88.5, 'percent'], DashboardSnapshots::parse('88.5%'));
        $this->assertSame([39700000.0, 'money'], DashboardSnapshots::parse('₹3.97 crore'));
        $this->assertSame([210000.0, 'money'], DashboardSnapshots::parse('₹2.1 lakh'));
        $this->assertSame([45000.0, 'money'], DashboardSnapshots::parse('₹45,000'));

        foreach (['200+', 'All marked', '12 not marked', '—', '', 'Class 6', '3 of 5'] as $text) {
            $this->assertNull(DashboardSnapshots::parse($text), $text);
        }
    }

    public function test_module_figures_are_tracked_by_label_and_a_repeated_label_is_not(): void
    {
        $m = DashboardSnapshots::extract('attendance', [
            ['label' => 'Students under 75%', 'value' => '70', 'hint' => null, 'tone' => 'warning'],
            ['label' => 'Today', 'value' => '12', 'hint' => null, 'tone' => null],
            ['label' => 'Today', 'value' => '9', 'hint' => null, 'tone' => null],
            ['label' => 'Lowest subject', 'value' => 'Maths', 'hint' => null, 'tone' => null],
            ['label' => 'Unreadable', 'value' => null, 'hint' => null, 'tone' => null],
        ]);

        $this->assertSame(['Students under 75%'], array_keys($m));
        $this->assertSame(70.0, $m['Students under 75%']['value']);
        $this->assertSame('down', $m['Students under 75%']['better'], '"under" is worse when it goes up');
    }

    public function test_which_way_is_better_follows_the_label(): void
    {
        $m = DashboardSnapshots::extract('x', [
            ['label' => 'Attendance, last 30 days', 'value' => '95.6%'],
            ['label' => 'Complaints still open', 'value' => '4'],
            ['label' => 'Periods on the timetable', 'value' => '1,200'],
        ]);

        $this->assertSame('up', $m['Attendance, last 30 days']['better']);
        $this->assertSame('down', $m['Complaints still open']['better']);
        $this->assertNull($m['Periods on the timetable']['better'], 'no claim when the label does not say');
    }

    public function test_the_insights_dashboards_send_numbers_under_fixed_keys(): void
    {
        $m = DashboardSnapshots::extract('library', ['overdue' => 14, 'on_loan' => 20, 'titles' => 999, 'due_week' => null]);

        $this->assertSame(['on_loan', 'overdue'], array_keys($m), 'only the tracked keys, and only those with a number');
        $this->assertSame('Books overdue', $m['overdue']['label']);
        $this->assertSame('down', $m['overdue']['better']);
        $this->assertSame('14', $m['overdue']['display']);

        $fees = DashboardSnapshots::extract('fees', ['collected' => 453814.0, 'collection_rate' => 1.1]);
        $this->assertSame('₹4.54 lakh', $fees['collected']['display']);
        $this->assertSame('1.1%', $fees['collection_rate']['display']);
    }

    private function metric(float $value, string $format = 'count', ?string $better = 'down', string $label = 'Books overdue'): array
    {
        return ['label' => $label, 'value' => $value, 'display' => DashboardSnapshots::show($value, $format), 'format' => $format, 'better' => $better];
    }

    public function test_a_figure_that_went_the_wrong_way_is_bad_and_comes_first(): void
    {
        $changes = DashboardSnapshots::compare(
            ['overdue' => $this->metric(17), 'collected' => $this->metric(500000.0, 'money', 'up', 'Fees collected'), 'on_loan' => $this->metric(14, 'count', null, 'On loan')],
            ['overdue' => ['value' => 14.0, 'taken_on' => '2026-12-01'], 'collected' => ['value' => 450000.0, 'taken_on' => '2026-12-01'], 'on_loan' => ['value' => 14.0, 'taken_on' => '2026-12-01']],
            ['overdue' => ['2026-12-01' => 14.0, '2026-12-02' => 17.0]],
            '2026-12-02'
        );

        $this->assertSame('2026-12-01', $changes['since']);
        $first = $changes['items'][0];
        $this->assertSame('Books overdue', $first['label']);
        $this->assertSame('+3', $first['change']);
        $this->assertSame('bad', $first['tone']);
        $this->assertSame('up', $first['direction']);
        $this->assertSame([14.0, 17.0], $first['trend']);

        $byLabel = array_column($changes['items'], null, 'label');
        $this->assertSame('good', $byLabel['Fees collected']['tone']);
        $this->assertSame('+₹50,000', $byLabel['Fees collected']['change']);
        $this->assertSame('No change', $byLabel['On loan']['change']);
        $this->assertSame('neutral', $byLabel['On loan']['tone']);
        $this->assertSame('flat', $byLabel['On loan']['direction']);
    }

    public function test_a_percentage_moves_in_points_and_a_fall_in_a_good_figure_is_bad(): void
    {
        $changes = DashboardSnapshots::compare(
            ['rate' => $this->metric(91.0, 'percent', 'up', 'Attendance')],
            ['rate' => ['value' => 93.5, 'taken_on' => '2026-12-01']],
            [],
            '2026-12-02'
        );

        $this->assertSame('−2.5 pts', $changes['items'][0]['change']);
        $this->assertSame('bad', $changes['items'][0]['tone']);
        $this->assertSame('down', $changes['items'][0]['direction']);
    }

    public function test_with_nothing_earlier_on_file_it_says_tracking_started_today(): void
    {
        $changes = DashboardSnapshots::compare(['overdue' => $this->metric(17)], [], [], '2026-12-02');

        $this->assertSame([], $changes['items']);
        $this->assertNull($changes['since']);
        $this->assertSame('2026-12-02', $changes['started']);
    }

    public function test_a_figure_new_today_is_not_compared_with_nothing(): void
    {
        $changes = DashboardSnapshots::compare(
            ['overdue' => $this->metric(17), 'on_loan' => $this->metric(14, 'count', null, 'On loan')],
            ['overdue' => ['value' => 14.0, 'taken_on' => '2026-12-01']],
            [],
            '2026-12-02'
        );

        $this->assertCount(1, $changes['items']);
    }

    public function test_the_comparison_names_the_day_it_is_against_even_after_a_gap(): void
    {
        $changes = DashboardSnapshots::compare(['overdue' => $this->metric(17)], ['overdue' => ['value' => 14.0, 'taken_on' => '2026-11-29']], [], '2026-12-02');

        $this->assertSame('2026-11-29', $changes['since']);
        $this->assertSame('2026-11-29', $changes['items'][0]['since']);
    }

    public function test_nothing_to_track_is_null(): void
    {
        $this->assertNull(DashboardSnapshots::compare([], [], [], '2026-12-02'));
        $this->assertNull(DashboardSnapshots::changesFor('library', 1, 2022, ['overdue' => 5], ['view' => 'own_classes']), 'a teacher\'s own-classes view is never recorded');
        $this->assertNull(DashboardSnapshots::changesFor('library', 1, 2022, [], ['view' => 'leadership']));
    }
}
