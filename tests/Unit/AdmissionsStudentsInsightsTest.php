<?php

namespace Tests\Unit;

use App\Services\Admissions\AdmissionsDashboardInsights;
use App\Services\Students\StudentsDashboardInsights;
use PHPUnit\Framework\TestCase;

/**
 * The Admissions and Students dashboards' rules, with invented figures: nothing is read from a database.
 */
class AdmissionsStudentsInsightsTest extends TestCase
{
    private function adm(array $over = []): array
    {
        return $over + ['enquiries' => 86, 'applications' => 0, 'registrations' => 26, 'overdue_followups' => 0, 'oldest_overdue' => null, 'no_followup' => 0, 'new_30' => 21, 'new_prev_30' => 16];
    }

    public function test_overdue_follow_ups_lead_and_say_the_oldest(): void
    {
        $items = AdmissionsDashboardInsights::attention($this->adm(['overdue_followups' => 50, 'oldest_overdue' => 173]));

        $this->assertSame('50 families are past their follow-up date', $items[0]['title']);
        $this->assertStringContainsString('the oldest is 173 days overdue', $items[0]['detail']);
        $this->assertSame('danger', $items[0]['tone']);
        $this->assertSame('Call these families, oldest first.', $items[0]['do']);
        $this->assertSame('50', $items[0]['figure']);

        $one = AdmissionsDashboardInsights::attention($this->adm(['overdue_followups' => 1, 'oldest_overdue' => 3]));
        $this->assertSame('1 family is past its follow-up date', $one[0]['title']);
        $this->assertSame('warning', $one[0]['tone']);
    }

    public function test_an_enquiry_with_no_follow_up_date_is_raised_and_a_quiet_school_is_left_alone(): void
    {
        $this->assertSame('1 enquiry has no follow-up date', AdmissionsDashboardInsights::attention($this->adm(['no_followup' => 1]))[0]['title']);
        $this->assertSame([], AdmissionsDashboardInsights::attention($this->adm()));
    }

    public function test_low_conversion_and_a_collapse_in_new_enquiries_are_flagged_only_with_enough_to_judge_by(): void
    {
        $low = AdmissionsDashboardInsights::attention($this->adm(['enquiries' => 100, 'registrations' => 5]));
        $this->assertSame('Only 5% of enquiries have registered', $low[0]['title']);

        $few = AdmissionsDashboardInsights::attention($this->adm(['enquiries' => 10, 'registrations' => 0]));
        $this->assertSame([], $few, 'ten enquiries are too few to call a conversion rate low');

        $fell = AdmissionsDashboardInsights::attention($this->adm(['new_30' => 2, 'new_prev_30' => 20]));
        $this->assertSame('New enquiries have fallen by more than half', $fell[0]['title']);
        $this->assertSame('No new enquiry in the last 30 days', AdmissionsDashboardInsights::attention($this->adm(['new_30' => 0, 'new_prev_30' => 20]))[0]['title']);
        $this->assertSame([], AdmissionsDashboardInsights::attention($this->adm(['new_30' => 0, 'new_prev_30' => 4])));
    }

    public function test_items_are_ranked_and_capped(): void
    {
        $items = AdmissionsDashboardInsights::attention($this->adm(['enquiries' => 100, 'registrations' => 3, 'overdue_followups' => 12, 'oldest_overdue' => 30, 'no_followup' => 4, 'new_30' => 1, 'new_prev_30' => 30]));

        $scores = array_column($items, 'score');
        $sorted = $scores;
        rsort($sorted);

        $this->assertSame($sorted, $scores);
        $this->assertLessThanOrEqual(4, count($items));
        $this->assertStringContainsString('past their follow-up date', $items[0]['title']);
    }

    public function test_the_funnel_has_no_applications_step_when_the_school_records_none(): void
    {
        $without = AdmissionsDashboardInsights::funnel(['enquiries' => 86, 'applications' => 0, 'registrations' => 26]);
        $this->assertSame(['Enquiries', 'Registrations'], array_column($without, 'label'));
        $this->assertSame(30.2, $without[1]['kept']);

        $with = AdmissionsDashboardInsights::funnel(['enquiries' => 100, 'applications' => 40, 'registrations' => 10]);
        $this->assertSame(['Enquiries', 'Applications', 'Registrations'], array_column($with, 'label'));
        $this->assertSame([null, 40.0, 25.0], array_column($with, 'kept'));
    }

    public function test_the_enquiry_chart_has_six_months_ending_this_one(): void
    {
        $months = AdmissionsDashboardInsights::series(['2026-08' => 16, '2026-06' => '15'], '2026-11-30');

        $this->assertSame(['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'], array_column($months, 'month'));
        $this->assertSame([15, 0, 16, 0, 0, 0], array_column($months, 'enquiries'));
    }

    public function test_gender_written_four_ways_is_two_groups(): void
    {
        $mix = StudentsDashboardInsights::genderMix([
            ['label' => 'M', 'total' => 1795], ['label' => 'F', 'total' => 1621], ['label' => 'Male', 'total' => 6], ['label' => 'Female', 'total' => 5], ['label' => 'Unspecified', 'total' => 2],
        ]);

        $this->assertSame([['label' => 'Male', 'total' => 1801], ['label' => 'Female', 'total' => 1626], ['label' => 'Unspecified', 'total' => 2]], $mix);
    }

    public function test_students_who_left_are_reported_with_the_commonest_reason_or_honestly_without_one(): void
    {
        $k = ['students' => 970, 'left' => 30, 'average_class' => 100.0];

        $with = StudentsDashboardInsights::attention($k, [], [['label' => 'Shifted to another city', 'total' => 12], ['label' => 'Fees', 'total' => 3]]);
        $this->assertSame('30 students have left this year', $with[0]['title']);
        $this->assertStringContainsString('"Shifted to another city" (12)', $with[0]['detail']);
        $this->assertStringContainsString('3%', $with[0]['detail']);
        $this->assertSame('warning', $with[0]['tone']);

        $without = StudentsDashboardInsights::attention($k, [], [['label' => 'No reason recorded', 'total' => 30]]);
        $this->assertStringContainsString('the school cannot tell why', $without[0]['detail']);
        $this->assertSame('Record why each student leaves, so the pattern can be seen.', $without[0]['do']);

        $one = StudentsDashboardInsights::attention(['students' => 999, 'left' => 1, 'average_class' => 100.0], [], []);
        $this->assertSame('1 student has left this year', $one[0]['title']);
        $this->assertSame('neutral', $one[0]['tone']);

        $this->assertSame([], StudentsDashboardInsights::attention(['students' => 100, 'left' => 0, 'average_class' => null], [], []));
    }

    public function test_the_largest_and_smallest_class_are_flagged_only_when_they_really_stand_out(): void
    {
        $classes = [['label' => '6', 'total' => 100], ['label' => '7', 'total' => 160], ['label' => '8', 'total' => 100], ['label' => '9', 'total' => 40]];
        $items = StudentsDashboardInsights::attention(['students' => 400, 'left' => 0, 'average_class' => 100.0], $classes, []);

        $titles = implode(' | ', array_column($items, 'title'));
        $this->assertStringContainsString('Class 7 is the largest, with 160 students', $titles);
        $this->assertStringContainsString('Class 9 has only 40 students', $titles);

        $even = [['label' => '6', 'total' => 100], ['label' => '7', 'total' => 104], ['label' => '8', 'total' => 98]];
        $this->assertSame([], StudentsDashboardInsights::attention(['students' => 302, 'left' => 0, 'average_class' => 100.7], $even, []));

        $two = [['label' => '6', 'total' => 100], ['label' => '7', 'total' => 300]];
        $this->assertSame([], StudentsDashboardInsights::attention(['students' => 400, 'left' => 0, 'average_class' => 200.0], $two, []), 'two classes are too few to call one an outlier');
    }
}
