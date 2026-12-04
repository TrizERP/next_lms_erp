<?php

namespace Tests\Feature\Dashboard;

use GenTux\Jwt\JwtToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The dashboards over HTTP, as each role: who is refused, who sees names, who is sent to a screen, who sees the Brain's findings.
 *
 * Runs against the development school (tenant 1, year 2022) with tokens minted for the profiles it already has, so a profile that
 * is missing makes its test skip rather than fail. Opening a school-wide dashboard records its figures (that is the feature), so
 * everything runs in a transaction that is rolled back.
 */
class ModuleDashboardEndpointsTest extends TestCase
{
    use DatabaseTransactions;

    private const TENANT = 1;

    private const YEAR = 2022;

    /** Every dashboard endpoint a signed-out caller must be refused. */
    private const ENDPOINTS = [
        'api/module-dashboard/summary',
        'api/fees-dashboard/insights',
        'api/library-dashboard/insights',
        'api/library-dashboard/summary',
        'api/admissions-dashboard/insights',
        'api/students-dashboard/insights',
        'api/hostel-dashboard/summary',
        'api/transportation-dashboard/summary',
    ];

    public function test_every_dashboard_endpoint_refuses_a_request_with_no_token(): void
    {
        foreach (self::ENDPOINTS as $endpoint) {
            $this->postJson($endpoint)->assertStatus(401);
        }
    }

    /** A token for a profile by name, or a skip when this database has no such profile. */
    private function as(string $profile): array
    {
        $id = DB::table('tbluserprofilemaster')->whereRaw('LOWER(name) = ?', [strtolower($profile)])->orderBy('id')->value('id');

        if ($id === null) {
            $this->markTestSkipped("This database has no '{$profile}' profile.");
        }

        $token = app(JwtToken::class)->createToken([
            'id' => 1, 'sub_institute_id' => self::TENANT, 'is_admin' => $id === 1 ? 1 : 0, 'client_id' => 1,
            'user_profile_id' => (int) $id, 'is_student' => false,
        ]);

        return ['Authorization' => 'Bearer '.$token];
    }

    /** @param array<string, string> $headers */
    private function dash(string $endpoint, array $headers, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson($endpoint, $body + ['syear' => self::YEAR, 'term_id' => 1], $headers);
    }

    public function test_the_board_sees_totals_only_and_is_not_sent_anywhere(): void
    {
        $r = $this->dash('api/library-dashboard/insights', $this->as('Trustee'))->assertOk();

        $this->assertSame('board', $r->json('audience.view'));
        $this->assertFalse($r->json('audience.people'));
        $this->assertSame([], $r->json('overdue_books'), 'no borrower names for the board');

        foreach ($r->json('attention') ?? [] as $card) {
            $this->assertArrayNotHasKey('link', $card, 'the board is told what to ask, not sent to a screen');
        }

        foreach ($r->json('intelligence.findings.items') ?? [] as $finding) {
            $this->assertArrayNotHasKey('what', $finding);
            $this->assertArrayNotHasKey('action', $finding);
        }
    }

    public function test_the_board_sees_no_account_names_on_fees(): void
    {
        $r = $this->dash('api/fees-dashboard/insights', $this->as('Trustee'));

        if ($r->status() === 403) {
            $this->markTestSkipped('The board is not given the fees dashboard in this database.');
        }

        $r->assertOk();
        $this->assertFalse($r->json('audience.people'));
        $this->assertSame([], $r->json('top_accounts'), 'no student names on the fees dashboard for the board');
    }

    public function test_leadership_sees_names_and_cards_that_lead_to_a_screen(): void
    {
        $r = $this->dash('api/library-dashboard/insights', $this->as('Admin'))->assertOk();

        $this->assertSame('leadership', $r->json('audience.view'));
        $this->assertTrue($r->json('audience.people'));

        foreach ($r->json('attention') ?? [] as $card) {
            if (isset($card['link'])) {
                $this->assertStringStartsWith('/', $card['link']['href'], 'a link is a path in the web app');
                $this->assertNotSame('', $card['link']['label']);
            }
        }

        $cards = array_filter($r->json('attention') ?? [], static fn (array $c) => stripos($c['title'], 'overdue') !== false);

        foreach ($cards as $card) {
            $this->assertSame('/library/issue_overdue_report', $card['link']['href'] ?? null);
        }
    }

    public function test_the_board_view_of_hostel_and_transport_is_totals_only(): void
    {
        $headers = $this->as('Trustee');

        foreach (['api/hostel-dashboard/summary', 'api/transportation-dashboard/summary'] as $endpoint) {
            $r = $this->dash($endpoint, $headers)->assertOk();

            $this->assertSame('board', $r->json('audience.view'), $endpoint);
            $this->assertFalse($r->json('audience.people'), $endpoint);

            foreach ($r->json('attention') ?? [] as $card) {
                $this->assertArrayNotHasKey('link', $card, $endpoint);
            }
        }
    }

    public function test_the_librarian_has_the_library_desk_but_not_the_fees_dashboard(): void
    {
        $headers = $this->as('Librarian');

        $this->assertSame('desk', $this->dash('api/library-dashboard/insights', $headers)->assertOk()->json('audience.view'));
        $this->dash('api/fees-dashboard/insights', $headers)->assertStatus(403);
    }

    public function test_a_teacher_is_refused_the_fees_dashboard_and_gets_no_school_wide_findings(): void
    {
        $headers = $this->as('Teacher');

        $this->dash('api/fees-dashboard/insights', $headers)->assertStatus(403);

        $r = $this->dash('api/library-dashboard/insights', $headers)->assertOk();
        $this->assertFalse($r->json('audience.people'));
        $this->assertSame([], $r->json('overdue_books'));
        $this->assertNull($r->json('intelligence'), 'a teacher is not shown school-wide findings or comparisons');
    }

    public function test_an_unknown_module_is_not_found_and_a_restricted_one_is_closed_to_other_roles(): void
    {
        $this->dash('api/module-dashboard/summary', $this->as('Admin'), ['module' => 'no-such-module'])->assertStatus(404);

        $r = $this->dash('api/module-dashboard/summary', $this->as('Librarian'), ['module' => 'petty-cash'])->assertOk();
        $this->assertTrue($r->json('restricted') ?? false, 'petty cash is for leadership, the trustee and the accounts clerks only');
        $this->assertNull($r->json('intelligence'));

        $this->assertFalse($this->dash('api/module-dashboard/summary', $this->as('Clerk'), ['module' => 'petty-cash'])->assertOk()->json('restricted') ?? false);
    }

    public function test_the_module_dashboard_answers_for_leadership_with_its_figures_and_comparison(): void
    {
        $r = $this->dash('api/module-dashboard/summary', $this->as('Admin'), ['module' => 'inventory'])->assertOk();

        $this->assertSame('1', (string) $r->json('status'));
        $this->assertSame('leadership', $r->json('audience.view'));
        $this->assertIsArray($r->json('kpis'));

        // The first time figures are recorded there is nothing earlier to compare with, and the answer says so rather than inventing a change.
        $changes = $r->json('intelligence.changes');

        if ($changes !== null) {
            $this->assertArrayHasKey('items', $changes);

            foreach ($changes['items'] as $item) {
                $this->assertContains($item['tone'], ['good', 'bad', 'neutral']);
                $this->assertContains($item['direction'], ['up', 'down', 'flat']);
            }
        }
    }
}
