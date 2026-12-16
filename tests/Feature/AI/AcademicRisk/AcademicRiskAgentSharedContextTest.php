<?php

namespace Tests\Feature\AI\AcademicRisk;

use App\Domain\AI\Agents\AgentRunner;
use App\Domain\AI\Evidence\EvidenceItem;
use App\Domain\AI\Signals\DetectedSignal;
use App\Domain\AI\Signals\DetectorCoverage;
use App\Domain\K12\AcademicRisk\AssessmentDeclineDetector;
use App\Domain\K12\AcademicRisk\AttendanceRiskDetector;
use App\Domain\K12\AcademicRisk\MissedAssignmentDetector;
use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\SharedContext\ContextObject;
use App\Domain\SharedContext\Rejected;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 3 pilot: `AcademicRiskAgent` is the ONE agent wired to
 * `AgentContext::sharedContextFor()` (see docs/context-graph/K12_IMPLEMENTATION.md).
 * This proves the agent now reads a ContextObject/Rejected for its subject, and that
 * the fail-closed rule (SHARED_CONTEXT_CONTRACT_V1.md §5) is honored: an
 * `unauthorized`/`ambiguous_scope` result abstains the case entirely, never falling
 * back to "proceed as if nothing had been asked."
 *
 * The two real detectors not under test (AssessmentDeclineDetector,
 * AttendanceRiskDetector) are left completely real -- they naturally find nothing for
 * a freshly-created sentinel student with no assessment/attendance rows, which is
 * exactly the existing, unchanged behavior this test relies on. Only
 * MissedAssignmentDetector is swapped for a deterministic fake, so exactly one signal
 * fires without needing to seed real homework/assignment fixture data.
 */
class AcademicRiskAgentSharedContextTest extends TestCase
{
    use DatabaseTransactions;

    private const AGENT_KEY = 'k12_academic_risk';

    private int $subInstituteId;

    private int $adminId;

    private int $studentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subInstituteId = (int) DB::table('school_setup')->insertGetId([
            'SchoolName' => 'Academic Risk Pilot Test School',
            'ShortCode' => 'ARP' . random_int(1000, 9999),
            'ContactPerson' => 'Test Contact',
            'Mobile' => '9999999999',
            'Email' => 'test@example.com',
            'ReceiptHeader' => 'Test',
            'ReceiptAddress' => 'Test',
            'FeeEmail' => 'test@example.com',
            'ReceiptContact' => '9999999999',
            'SortOrder' => '1',
            'Logo' => '',
            'created_at' => now(),
        ]);

        $this->adminId = random_int(700000, 799999);

        $this->studentId = (int) DB::table('tblstudent')->insertGetId([
            'first_name' => 'RiskPilot',
            'last_name' => 'Student',
            'sub_institute_id' => $this->subInstituteId,
            'file_size' => '',
            'file_type' => '',
        ]);

        // One deterministic signal, regardless of what real homework/assessment/
        // attendance data does or doesn't exist for this sentinel student --
        // this test is about the shared-context wiring, not detector accuracy.
        $this->app->bind(MissedAssignmentDetector::class, function () {
            return new class extends MissedAssignmentDetector {
                public function __construct()
                {
                    // Deliberately skips the parent constructor -- this fake
                    // never touches StudentScope/ThresholdRegistry.
                }

                public function detect(McpRequestContext $context, ?array $subjectIds = null, int $limit = 100): array
                {
                    $studentId = $subjectIds[0] ?? null;

                    if ($studentId === null) {
                        return [];
                    }

                    return [new DetectedSignal(
                        signalKey: self::KEY,
                        subjectEntityKey: 'student',
                        subjectId: $studentId,
                        score: 0.9,
                        severity: 'critical',
                        evidence: [
                            new EvidenceItem(
                                kind: 'assignment_missed',
                                subjectEntityKey: 'student',
                                subjectId: $studentId,
                                summary: 'Fake evidence for the shared-context pilot test.',
                                verified: true,
                            ),
                        ],
                        components: ['missed' => 3, 'assigned' => 5],
                        confidence: 0.8,
                        subjectLabel: 'RiskPilot Student',
                    )];
                }

                public function coverage(): ?DetectorCoverage
                {
                    return null;
                }
            };
        });
    }

    private function adminScope(): McpRequestContext
    {
        return new McpRequestContext(
            userId: $this->adminId,
            role: 'admin',
            selectedInstituteId: $this->subInstituteId,
            allowedInstituteIds: [$this->subInstituteId],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: true,
            isStudent: false,
        );
    }

    public function test_the_agent_enriches_its_output_with_a_real_shared_context_on_success(): void
    {
        $run = app(AgentRunner::class)->run(self::AGENT_KEY, $this->adminScope(), [
            'subject_id' => $this->studentId,
        ]);

        $this->assertNotSame('rejected', $run['status']);

        $cases = $run['result']['cases'] ?? [];
        $this->assertNotEmpty($cases, 'expected a case to be opened for the sentinel student');

        $case = $cases[0];
        $this->assertSame($this->studentId, $case['student_id']);
        $this->assertArrayHasKey('shared_context', $case);
        $this->assertIsArray($case['shared_context']);
        // admin -> admin role_category, per ContextAssembler::normalizeRoleCategory().
        $this->assertSame('admin', $case['shared_context']['role_category']);
    }

    public function test_the_agent_abstains_the_case_when_shared_context_is_rejected_unauthorized(): void
    {
        // Rebind BEFORE AgentRunner is first resolved in this test, so its
        // own singleton construction captures this fake.
        $this->app->bind(ContextAssemblyContract::class, function () {
            return new class implements ContextAssemblyContract {
                public function assemble(array $scope, array $hints = []): ContextObject|Rejected
                {
                    return new Rejected(Rejected::UNAUTHORIZED);
                }

                public function historyFor(string $decisionId, array $scope = []): array
                {
                    return [];
                }
            };
        });

        $run = app(AgentRunner::class)->run(self::AGENT_KEY, $this->adminScope(), [
            'subject_id' => $this->studentId,
        ]);

        $this->assertSame([], $run['result']['cases'] ?? null, 'an unauthorized shared-context result must abstain the case entirely');
        $this->assertSame(0, $run['result']['students_at_risk'] ?? null);
    }

    public function test_the_agent_proceeds_normally_when_shared_context_is_not_found(): void
    {
        $this->app->bind(ContextAssemblyContract::class, function () {
            return new class implements ContextAssemblyContract {
                public function assemble(array $scope, array $hints = []): ContextObject|Rejected
                {
                    return new Rejected(Rejected::NOT_FOUND);
                }

                public function historyFor(string $decisionId, array $scope = []): array
                {
                    return [];
                }
            };
        });

        $run = app(AgentRunner::class)->run(self::AGENT_KEY, $this->adminScope(), [
            'subject_id' => $this->studentId,
        ]);

        $cases = $run['result']['cases'] ?? [];
        $this->assertNotEmpty($cases, 'not_found must proceed normally, same as a baseline no-context run');
        $this->assertNull($cases[0]['shared_context'], 'no ContextObject was available, so shared_context stays null');
    }
}
