<?php

namespace Tests\Unit;

use App\Services\Dashboards\AttentionLinks;
use PHPUnit\Framework\TestCase;

/**
 * Which screen an attention card points at, by what the card says; no link where none is meant.
 */
class AttentionLinksTest extends TestCase
{
    private function card(string $title): array
    {
        return ['title' => $title, 'detail' => 'd', 'do' => 'x', 'tone' => 'warning'];
    }

    public function test_a_card_points_at_the_screen_it_is_about_for_a_reader_who_acts(): void
    {
        $out = AttentionLinks::apply('library', [$this->card('14 books are overdue'), $this->card('Borrowing has fallen by more than half')], ['mode' => 'act']);

        $this->assertSame(['label' => 'Open the overdue report', 'href' => '/library/issue_overdue_report'], $out[0]['link']);
        $this->assertSame('/library/report', $out[1]['link']['href']);
    }

    public function test_the_first_matching_rule_wins_and_narrower_comes_first(): void
    {
        $fees = AttentionLinks::apply('fees', [$this->card('Only ₹1.2 lakh collected in the last 7 days'), $this->card('Only 1.1% of the fees demanded have been collected')], ['mode' => 'act']);

        $this->assertSame('/fees/collect', $fees[0]['link']['href']);
        $this->assertSame('/fees/reports', $fees[1]['link']['href']);

        $adm = AttentionLinks::apply('admissions', [$this->card('3 families are past their follow-up date'), $this->card('Only 12% of enquiries have registered')], ['mode' => 'act']);
        $this->assertSame('/admissions/admission_followUp', $adm[0]['link']['href']);
        $this->assertSame('/admissions/admission_registration', $adm[1]['link']['href']);
    }

    public function test_a_reader_who_is_told_what_to_ask_is_not_sent_to_a_screen(): void
    {
        $out = AttentionLinks::apply('library', [$this->card('14 books are overdue')], ['mode' => 'ask']);

        $this->assertArrayNotHasKey('link', $out[0]);
    }

    public function test_no_match_and_no_screen_mean_no_link(): void
    {
        $this->assertArrayNotHasKey('link', AttentionLinks::apply('library', [$this->card('Something unrelated')], ['mode' => 'act'])[0]);
        $this->assertArrayNotHasKey('link', AttentionLinks::apply('petty-cash', [$this->card('3 expenses have no bill attached')], ['mode' => 'act'])[0], 'a module with no screen of its own in the web app');
        $this->assertArrayNotHasKey('link', AttentionLinks::apply('students', [$this->card('Class 6 is the largest, with 90 students')], ['mode' => 'act'])[0]);
    }

    public function test_a_link_already_on_a_card_is_kept(): void
    {
        $card = $this->card('14 books are overdue') + ['link' => ['label' => 'Mine', 'href' => '/mine']];

        $this->assertSame('/mine', AttentionLinks::apply('library', [$card], ['mode' => 'act'])[0]['link']['href']);
    }
}
