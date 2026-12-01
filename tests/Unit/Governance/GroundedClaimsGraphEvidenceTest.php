<?php

namespace Tests\Unit\Governance;

use App\Domain\Governance\GroundedClaims;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The direct unit test for the strict-Neo4j-only governance rule
 * (GroundedClaims::validate()'s $requireGraphEvidence parameter), which is
 * what turns AgentContext::explain(usedKnowledgeGraph: true) from a
 * decorative audit-log flag into an enforced claim — see
 * App\Domain\AI\Explanations\ExplanationBuilder::build() and
 * config/ai_graph_provenance.php.
 */
class GroundedClaimsGraphEvidenceTest extends TestCase
{
    use DatabaseTransactions;

    private int $subInstituteId = 999777666;

    private GroundedClaims $groundedClaims;

    protected function setUp(): void
    {
        parent::setUp();

        $this->groundedClaims = app(GroundedClaims::class);
    }

    private function seedEvidence(string $sourceService, bool $verified = true): int
    {
        $now = now();

        return DB::table('ai_evidence')->insertGetId([
            'kind' => 'test_evidence',
            'subject_entity_key' => 'student',
            'subject_id' => 1,
            'summary' => 'Test evidence row.',
            'source_service' => $sourceService,
            'is_generated' => false,
            'verified' => $verified,
            'sub_institute_id' => $this->subInstituteId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function claimsCiting(int $evidenceId): array
    {
        return [[
            'claim' => 'A test claim.',
            'evidence_ids' => [$evidenceId],
        ]];
    }

    public function test_requireGraphEvidence_false_by_default_never_checks_provenance(): void
    {
        $evidenceId = $this->seedEvidence('Some\\Plain\\SqlDetector');

        $report = $this->groundedClaims->validate($this->claimsCiting($evidenceId), $this->subInstituteId);

        $this->assertTrue($report->passed);
        $this->assertNotContains(GroundedClaims::RULE_GRAPH_EVIDENCE_PRESENT, $report->violationRules());
    }

    public function test_sql_only_evidence_does_not_satisfy_the_graph_evidence_requirement(): void
    {
        config(['ai_graph_provenance.enforce' => false]);
        $evidenceId = $this->seedEvidence('Some\\Plain\\SqlDetector');

        $report = $this->groundedClaims->validate(
            $this->claimsCiting($evidenceId),
            $this->subInstituteId,
            requireGraphEvidence: true
        );

        // enforce=false means this is a warning, not a violation — the
        // explanation still passes, but the gap is on record.
        $this->assertTrue($report->passed);
        $ruleNames = array_column($report->warnings, 'rule');
        $this->assertContains(GroundedClaims::RULE_GRAPH_EVIDENCE_PRESENT, $ruleNames);
    }

    public function test_enforce_true_turns_the_missing_graph_evidence_gap_into_a_hard_violation(): void
    {
        config(['ai_graph_provenance.enforce' => true]);
        $evidenceId = $this->seedEvidence('Some\\Plain\\SqlDetector');

        $report = $this->groundedClaims->validate(
            $this->claimsCiting($evidenceId),
            $this->subInstituteId,
            requireGraphEvidence: true
        );

        $this->assertFalse($report->passed);
        $this->assertContains(GroundedClaims::RULE_GRAPH_EVIDENCE_PRESENT, $report->violationRules());
    }

    public function test_an_exact_registered_graph_backed_service_satisfies_the_requirement(): void
    {
        config(['ai_graph_provenance.enforce' => true]);
        $evidenceId = $this->seedEvidence(\App\Services\Neo4jService::class);

        $report = $this->groundedClaims->validate(
            $this->claimsCiting($evidenceId),
            $this->subInstituteId,
            requireGraphEvidence: true
        );

        $this->assertTrue($report->passed);
        $this->assertNotContains(GroundedClaims::RULE_GRAPH_EVIDENCE_PRESENT, $report->violationRules());
    }

    /**
     * A future module's graph_reasoning class needs no registry edit, as
     * long as it follows this feature's own *GraphReasoningEngine naming
     * convention — this is the forward-compatibility the suffix list buys.
     */
    public function test_a_classname_suffix_match_satisfies_the_requirement_without_a_registry_entry(): void
    {
        config(['ai_graph_provenance.enforce' => true]);
        $evidenceId = $this->seedEvidence('App\\Domain\\KnowledgeGraph\\SomeFutureModule\\SomeFutureModuleGraphReasoningEngine');

        $report = $this->groundedClaims->validate(
            $this->claimsCiting($evidenceId),
            $this->subInstituteId,
            requireGraphEvidence: true
        );

        $this->assertTrue($report->passed);
    }

    /**
     * CompoundingRootBlockerDetector stamps its OWN class name as
     * source_service (EvidenceItem::fromComputation() always does), even
     * though it calls CoherenceMapRepository::rootBlockers() (real Neo4j)
     * internally — this is exactly why graph_backed_detectors exists as a
     * separate, manually-curated registry list.
     */
    public function test_a_registered_graph_backed_detector_satisfies_the_requirement(): void
    {
        config(['ai_graph_provenance.enforce' => true]);
        $evidenceId = $this->seedEvidence(\App\Domain\PAL\CoherenceRisk\CompoundingRootBlockerDetector::class);

        $report = $this->groundedClaims->validate(
            $this->claimsCiting($evidenceId),
            $this->subInstituteId,
            requireGraphEvidence: true
        );

        $this->assertTrue($report->passed);
    }

    public function test_unverified_graph_backed_evidence_is_not_citable_and_so_does_not_satisfy_the_requirement(): void
    {
        config(['ai_graph_provenance.enforce' => true]);
        $evidenceId = $this->seedEvidence(\App\Services\Neo4jService::class, verified: false);

        $report = $this->groundedClaims->validate(
            $this->claimsCiting($evidenceId),
            $this->subInstituteId,
            requireGraphEvidence: true
        );

        $this->assertFalse($report->passed);
        $this->assertContains(GroundedClaims::RULE_GRAPH_EVIDENCE_PRESENT, $report->violationRules());
    }
}
