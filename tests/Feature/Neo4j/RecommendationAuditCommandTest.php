<?php

namespace Tests\Feature\Neo4j;

use Tests\TestCase;

/**
 * neo4j:recommendation-audit is the reusable Phase G validator — these
 * tests prove it runs clean for every currently-registered module.
 *
 * pal was the one real, pre-existing gap this command correctly surfaced
 * (zero test coverage for PalNextBestActionResolver/
 * PalRecommendationIntelligenceController) — fixed in a follow-up pass by
 * adding tests/Feature/AI/Pal/*. If a future module introduces a genuine
 * gap, add a test here asserting exitCode(1) + the specific missing-check
 * text, the way this file used to for pal — don't just delete coverage
 * when a module goes from failing to clean.
 */
class RecommendationAuditCommandTest extends TestCase
{
    public function test_fees_is_clean(): void
    {
        $this->artisan('neo4j:recommendation-audit', ['module' => 'fees'])
            ->assertExitCode(0);
    }

    public function test_exam_assessment_is_clean(): void
    {
        $this->artisan('neo4j:recommendation-audit', ['module' => 'exam_assessment'])
            ->assertExitCode(0);
    }

    public function test_curriculum_planning_is_clean(): void
    {
        $this->artisan('neo4j:recommendation-audit', ['module' => 'curriculum_planning'])
            ->assertExitCode(0);
    }

    public function test_engagement_is_clean(): void
    {
        $this->artisan('neo4j:recommendation-audit', ['module' => 'engagement'])
            ->assertExitCode(0);
    }

    public function test_pal_is_clean(): void
    {
        $this->artisan('neo4j:recommendation-audit', ['module' => 'pal'])
            ->assertExitCode(0);
    }

    public function test_running_with_no_module_argument_checks_all_of_them_and_is_clean(): void
    {
        $this->artisan('neo4j:recommendation-audit')
            ->expectsOutputToContain('All checked modules are clean.')
            ->assertExitCode(0);
    }

    public function test_an_unknown_module_is_reported_clearly(): void
    {
        $this->artisan('neo4j:recommendation-audit', ['module' => 'not_a_real_module'])
            ->assertExitCode(1);
    }
}
