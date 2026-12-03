<?php

namespace Tests\Unit;

use App\Services\Dashboards\IntelligenceFeed;
use PHPUnit\Framework\TestCase;

/**
 * What a dashboard says about the Brain's nightly findings, with invented signals: new since yesterday, resolved, how a finding
 * moved, how stale the run is, and who is allowed to see the detail.
 */
class IntelligenceFeedTest extends TestCase
{
    private const NOW = '2026-12-02 09:00:00';

    private function signal(string $rule, string $status, string $created, string $updated, array $meta, string $severity = 'medium'): object
    {
        return (object) [
            'rule_key' => $rule,
            'severity' => $severity,
            'status' => $status,
            'created_date' => $created,
            'updated_date' => $updated,
            'metadata' => json_encode($meta + ['title' => $rule]),
        ];
    }

    public function test_a_finding_raised_since_yesterday_is_new_and_older_ones_are_not(): void
    {
        $rows = [
            $this->signal('mod_library_a', 'reasoned', '2026-12-02 01:05:00', '2026-12-02 01:09:00', ['module' => 'library', 'title' => 'Fresh finding']),
            $this->signal('mod_library_b', 'reasoned', '2026-11-20 01:05:00', '2026-12-02 01:09:00', ['module' => 'library', 'title' => 'Old finding']),
        ];

        $feed = IntelligenceFeed::compose($rows, ['library'], true, self::NOW);

        $this->assertSame(2, $feed['open']);
        $this->assertSame(1, $feed['new_since_yesterday']);
        $this->assertSame('Fresh finding', $feed['items'][0]['title'], 'new ones come first');
        $this->assertTrue($feed['items'][0]['is_new']);
        $this->assertFalse($feed['items'][1]['is_new']);
    }

    public function test_only_the_dashboards_own_module_is_counted(): void
    {
        $rows = [
            $this->signal('mod_hr_a', 'reasoned', '2026-12-02 01:00:00', '2026-12-02 01:00:00', ['module' => 'hr']),
            $this->signal('mod_library_a', 'reasoned', '2026-12-02 01:00:00', '2026-12-02 01:00:00', ['module' => 'library']),
        ];

        $this->assertSame(1, IntelligenceFeed::compose($rows, ['library'], true, self::NOW)['open']);
        $this->assertNull(IntelligenceFeed::compose($rows, ['hostel'], true, self::NOW), 'nothing for a module the run found nothing in');
    }

    public function test_older_fee_rules_without_a_module_name_are_found_by_their_key(): void
    {
        $rows = [$this->signal('fee_collection_drop', 'new', '2026-12-02 01:00:00', '2026-12-02 01:00:00', ['title' => 'Collection fell'])];

        $this->assertSame(1, IntelligenceFeed::compose($rows, ['fees'], true, self::NOW)['open']);
    }

    public function test_resolved_since_yesterday_is_counted_and_not_listed(): void
    {
        $rows = [
            $this->signal('mod_library_a', 'resolved', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library']),
            $this->signal('mod_library_b', 'resolved', '2026-11-01 01:00:00', '2026-11-10 01:00:00', ['module' => 'library']),
            $this->signal('mod_library_c', 'reasoned', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library']),
        ];

        $feed = IntelligenceFeed::compose($rows, ['library'], true, self::NOW);

        $this->assertSame(1, $feed['open']);
        $this->assertSame(1, $feed['resolved_since_yesterday'], 'the one resolved long ago is not "since yesterday"');
        $this->assertCount(1, $feed['items']);
    }

    public function test_how_a_finding_moved_since_it_was_first_raised(): void
    {
        $rows = [
            $this->signal('mod_library_a', 'reasoned', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library', 'affectedCount' => 119, 'firstCount' => 116]),
            $this->signal('mod_library_b', 'reasoned', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library', 'affectedCount' => 10, 'firstCount' => 14]),
            $this->signal('mod_library_c', 'reasoned', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library', 'affectedCount' => 5, 'firstCount' => 5]),
            $this->signal('mod_library_d', 'reasoned', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library']),
        ];

        $feed = IntelligenceFeed::compose($rows, ['library'], true, self::NOW);

        $this->assertSame(1, $feed['worse']);
        $this->assertSame(1, $feed['better']);
        $byTitle = array_column($feed['items'], null, 'title');
        $this->assertSame(3, $byTitle['mod_library_a']['change_since_first_seen']);
        $this->assertSame(-4, $byTitle['mod_library_b']['change_since_first_seen']);
        $this->assertArrayNotHasKey('change_since_first_seen', $byTitle['mod_library_c']);
        $this->assertArrayNotHasKey('change_since_first_seen', $byTitle['mod_library_d'], 'no first count, no claim of movement');
    }

    public function test_a_stale_run_is_called_out_with_its_age(): void
    {
        $rows = [$this->signal('mod_library_a', 'reasoned', '2026-11-20 01:00:00', '2026-11-21 16:16:05', ['module' => 'library'])];

        $feed = IntelligenceFeed::compose($rows, ['library'], true, self::NOW);

        $this->assertTrue($feed['stale']);
        $this->assertSame(10, $feed['age_days']);
        $this->assertSame('2026-11-21', $feed['as_of']);
        $this->assertSame(0, $feed['new_since_yesterday']);
    }

    public function test_the_last_run_is_read_from_every_signal_not_just_this_modules(): void
    {
        $rows = [
            $this->signal('mod_library_a', 'reasoned', '2026-11-01 01:00:00', '2026-11-05 01:00:00', ['module' => 'library']),
            $this->signal('mod_hr_a', 'reasoned', '2026-12-02 01:00:00', '2026-12-02 01:30:00', ['module' => 'hr']),
        ];

        $feed = IntelligenceFeed::compose($rows, ['library'], true, self::NOW);

        $this->assertSame('2026-12-02', $feed['as_of']);
        $this->assertFalse($feed['stale']);
    }

    public function test_what_and_action_are_for_those_who_act_on_a_finding_not_the_board(): void
    {
        $rows = [$this->signal('mod_library_a', 'reasoned', '2026-12-02 01:00:00', '2026-12-02 01:00:00', ['module' => 'library', 'whatHappened' => 'Detail', 'recommendedAction' => 'Do this', 'owner' => 'Librarian'])];

        $detail = IntelligenceFeed::compose($rows, ['library'], true, self::NOW)['items'][0];
        $board = IntelligenceFeed::compose($rows, ['library'], false, self::NOW)['items'][0];

        $this->assertSame('Detail', $detail['what']);
        $this->assertSame('Do this', $detail['action']);
        $this->assertArrayNotHasKey('what', $board);
        $this->assertArrayNotHasKey('action', $board);
    }

    public function test_only_five_are_shown_and_the_rest_are_counted(): void
    {
        $rows = [];

        for ($i = 0; $i < 8; $i++) {
            $rows[] = $this->signal('mod_library_'.$i, 'reasoned', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library', 'affectedCount' => $i]);
        }

        $feed = IntelligenceFeed::compose($rows, ['library'], true, self::NOW);

        $this->assertCount(5, $feed['items']);
        $this->assertSame(3, $feed['more']);
        $this->assertSame(8, $feed['open']);
    }

    public function test_higher_severity_comes_first_among_older_findings(): void
    {
        $rows = [
            $this->signal('mod_library_low', 'reasoned', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library'], 'low'),
            $this->signal('mod_library_high', 'reasoned', '2026-11-01 01:00:00', '2026-12-02 01:00:00', ['module' => 'library'], 'high'),
        ];

        $this->assertSame('mod_library_high', IntelligenceFeed::compose($rows, ['library'], true, self::NOW)['items'][0]['title']);
    }

    public function test_no_signals_is_null_not_an_all_clear(): void
    {
        $this->assertNull(IntelligenceFeed::compose([], ['library'], true, self::NOW));
    }

    public function test_a_module_without_rules_or_a_reader_without_the_view_gets_nothing(): void
    {
        $this->assertNull(IntelligenceFeed::for('petty-cash', 1, 2022, ['view' => 'leadership', 'people' => true]));
        $this->assertNull(IntelligenceFeed::for('library', 1, 2022, ['view' => 'own_classes', 'people' => true]));
        $this->assertNull(IntelligenceFeed::for('library', 1, 2022, ['view' => 'overview', 'people' => false]));
        $this->assertNull(IntelligenceFeed::for('library', 1, 2022, ['view' => 'leadership', 'people' => true, 'allowed' => false]));
    }
}
