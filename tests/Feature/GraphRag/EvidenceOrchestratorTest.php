<?php

namespace Tests\Feature\GraphRag;

use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\Coherence\GraphRagRetriever;
use App\Services\PAL\ContentModel\ContentEmbeddingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * K-12's Evidence Orchestrator — wraps the existing, unmodified
 * `ContentEmbeddingService`/`GraphRagRetriever` into the shared
 * `RagEvidenceItem` contract. Both services are rebound here as anonymous
 * subclasses overriding their one public entry point (neither is `final`),
 * so this suite exercises EvidenceOrchestrator's own mapping, dedup,
 * student-scope authorization, access-gate and budget wiring against a
 * KNOWN retrieval result, never real embeddings/Neo4j.
 *
 * This repo's test suite runs against the real, shared dev database (no
 * sqlite override in phpunit.xml — see K12ContextAssemblerTest's own
 * docblock) — `DatabaseTransactions` is load-bearing here, not a style
 * choice: every row this test writes (including the real `ai_audit_logs`
 * table every other AiAuditLogger caller already uses) must roll back.
 */
class EvidenceOrchestratorTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = random_int(900000, 999999);
    }

    /** @param array<int, array<string, mixed>> $matches */
    private function fakeContent(array $matches): void
    {
        $this->app->bind(ContentEmbeddingService::class, fn () => new class($matches) extends ContentEmbeddingService {
            public function __construct(private readonly array $matches)
            {
            }

            public function searchChunks(string $query, int $subInstituteId, int $limit = 6, bool $forStudent = false): array
            {
                return ['ok' => true, 'matches' => $this->matches];
            }
        });
    }

    /** @param array{root_blockers?: array, misconceptions?: array} $context */
    private function fakeCoherence(int $conceptId, array $context): void
    {
        $this->app->bind(GraphRagRetriever::class, fn () => new class($conceptId, $context) extends GraphRagRetriever {
            public function __construct(private readonly int $conceptId, private readonly array $context)
            {
            }

            public function contextFor(int $studentId, int $conceptId, int $subInstituteId): array
            {
                if ($conceptId !== $this->conceptId) {
                    return ['concept_id' => $conceptId, 'blocked' => false, 'root_blockers' => [], 'assessing_questions' => [], 'teaching_content' => [], 'misconceptions' => []];
                }

                return [
                    'concept_id' => $conceptId,
                    'blocked' => true,
                    'root_blockers' => $this->context['root_blockers'] ?? [],
                    'assessing_questions' => [],
                    'teaching_content' => [],
                    'misconceptions' => $this->context['misconceptions'] ?? [],
                ];
            }
        });
    }

    private function orchestrator(): EvidenceOrchestrator
    {
        return $this->app->make(EvidenceOrchestrator::class);
    }

    private function adminContext(): McpRequestContext
    {
        return new McpRequestContext(
            userId: random_int(700000, 799999),
            role: 'admin',
            selectedInstituteId: $this->tenant,
            allowedInstituteIds: [$this->tenant],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: true,
            isStudent: false,
        );
    }

    private function studentContext(int $studentId): McpRequestContext
    {
        return new McpRequestContext(
            userId: $studentId,
            role: 'student',
            selectedInstituteId: $this->tenant,
            allowedInstituteIds: [$this->tenant],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: false,
            isStudent: true,
        );
    }

    private function staffContext(int $teacherId, ?array $restrictedStudentIds): McpRequestContext
    {
        return new McpRequestContext(
            userId: $teacherId,
            role: 'staff',
            selectedInstituteId: $this->tenant,
            allowedInstituteIds: [$this->tenant],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: false,
            isStudent: false,
            restrictedStudentIds: $restrictedStudentIds,
        );
    }

    public function test_document_and_coherence_evidence_are_combined_for_an_authorized_admin(): void
    {
        $this->fakeContent([
            ['content_master_id' => 501, 'title' => 'Fractions Explained', 'chunk_text' => 'A fraction represents part of a whole.', 'score' => 0.81],
        ]);
        $this->fakeCoherence(77, [
            'root_blockers' => [
                ['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1],
            ],
            'misconceptions' => [
                ['id' => 5, 'description' => 'Students think the denominator grows when the fraction grows.'],
            ],
        ]);

        $studentId = random_int(800000, 899999);
        $result = $this->orchestrator()->build(
            $this->tenant,
            $studentId,
            'fractions',
            ['conceptId' => 77, 'studentId' => $studentId],
            $this->studentContext($studentId),
        );

        $byType = [];

        foreach ($result->items as $item) {
            $byType[$item->evidenceType][] = $item;
        }

        $this->assertCount(1, $byType['document_chunk'] ?? []);
        $this->assertCount(2, $byType['graph_fact'] ?? []);

        $doc = $byType['document_chunk'][0];
        $this->assertSame('501', $doc->documentId);
        $this->assertSame('content_master', $doc->sourceType);
        $this->assertSame(0.81, $doc->relevanceScore);
        $this->assertStringContainsString('Fractions Explained', $doc->evidenceContent);

        $blocker = null;
        $misconception = null;

        foreach ($byType['graph_fact'] as $item) {
            if ($item->provenanceMetadata['original_type'] === 'ConceptBlocker') {
                $blocker = $item;
            } elseif ($item->provenanceMetadata['original_type'] === 'Misconception') {
                $misconception = $item;
            }
        }

        $this->assertNotNull($blocker);
        $this->assertSame('graph:ConceptBlocker:77:10', $blocker->evidenceId);
        $this->assertNotNull($blocker->graphPath);
        $this->assertSame('Concept', $blocker->graphPath['origin']['label']);
        $this->assertSame('gates', $blocker->graphPath['steps'][1]['relationship']);

        $this->assertNotNull($misconception);
        $this->assertSame('graph:Misconception:77:5', $misconception->evidenceId);
        $this->assertStringContainsString('denominator', $misconception->evidenceContent);
    }

    #[Group('critical-security')]
    public function test_a_student_cannot_retrieve_coherence_evidence_for_another_student(): void
    {
        $this->fakeContent([]);
        $this->fakeCoherence(77, [
            'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
        ]);

        $caller = random_int(800000, 849999);
        $otherStudent = random_int(850000, 899999);

        $result = $this->orchestrator()->build(
            $this->tenant,
            $caller,
            'q',
            ['conceptId' => 77, 'studentId' => $otherStudent],
            $this->studentContext($caller),
        );

        $this->assertSame([], $result->items, 'a student must never retrieve coherence evidence about a different student');
    }

    public function test_a_student_can_retrieve_their_own_coherence_evidence(): void
    {
        $this->fakeContent([]);
        $this->fakeCoherence(77, [
            'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
        ]);

        $studentId = random_int(800000, 899999);

        $result = $this->orchestrator()->build(
            $this->tenant,
            $studentId,
            'q',
            ['conceptId' => 77, 'studentId' => $studentId],
            $this->studentContext($studentId),
        );

        $this->assertCount(1, $result->items);
    }

    #[Group('critical-security')]
    public function test_staff_is_restricted_to_their_own_allowed_student_ids(): void
    {
        $this->fakeContent([]);
        $this->fakeCoherence(77, [
            'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
        ]);

        $teacherId = random_int(600000, 699999);
        $inScope = random_int(800000, 849999);
        $outOfScope = random_int(850000, 899999);

        $denied = $this->orchestrator()->build(
            $this->tenant,
            $teacherId,
            'q',
            ['conceptId' => 77, 'studentId' => $outOfScope],
            $this->staffContext($teacherId, [$inScope]),
        );
        $this->assertSame([], $denied->items);

        $allowed = $this->orchestrator()->build(
            $this->tenant,
            $teacherId,
            'q',
            ['conceptId' => 77, 'studentId' => $inScope],
            $this->staffContext($teacherId, [$inScope]),
        );
        $this->assertCount(1, $allowed->items);
    }

    #[Group('critical-security')]
    public function test_an_empty_restricted_student_ids_list_means_reaches_nobody(): void
    {
        $this->fakeContent([]);
        $this->fakeCoherence(77, [
            'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
        ]);

        $teacherId = random_int(600000, 699999);
        $someStudent = random_int(800000, 899999);

        $result = $this->orchestrator()->build(
            $this->tenant,
            $teacherId,
            'q',
            ['conceptId' => 77, 'studentId' => $someStudent],
            $this->staffContext($teacherId, []),
        );

        $this->assertSame([], $result->items, 'an empty restrictedStudentIds array must deny, not be treated as unrestricted');
    }

    #[Group('critical-security')]
    public function test_with_no_context_at_all_coherence_evidence_is_never_retrieved(): void
    {
        $this->fakeContent([]);

        $calls = 0;
        $this->app->bind(GraphRagRetriever::class, function () use (&$calls) {
            return new class($calls) extends GraphRagRetriever {
                public function __construct(private int &$calls)
                {
                }

                public function contextFor(int $studentId, int $conceptId, int $subInstituteId): array
                {
                    $this->calls++;

                    return ['concept_id' => $conceptId, 'blocked' => false, 'root_blockers' => [], 'assessing_questions' => [], 'teaching_content' => [], 'misconceptions' => []];
                }
            };
        });

        $studentId = random_int(800000, 899999);
        $this->orchestrator()->build($this->tenant, $studentId, 'q', ['conceptId' => 77, 'studentId' => $studentId], null);

        $this->assertSame(0, $calls, 'fail closed: no McpRequestContext means coherence evidence is skipped entirely');
    }

    public function test_an_evidence_retrieved_audit_row_is_written(): void
    {
        $this->fakeContent([
            ['content_master_id' => 1, 'title' => 'A', 'chunk_text' => 'text', 'score' => 0.5],
        ]);

        $result = $this->orchestrator()->build($this->tenant, random_int(800000, 899999), 'a', [], $this->adminContext());

        $row = DB::table('ai_audit_logs')
            ->where('event_type', AiAuditLogger::EVIDENCE_RETRIEVED)
            ->where('sub_institute_id', $this->tenant)
            ->first();

        $this->assertNotNull($row);

        $payload = json_decode((string) $row->payload, true);
        $this->assertSame($result->retrievalTraceId, $payload['trace_id']);
        $this->assertSame(1, $payload['evidence_count']);
    }

    public function test_a_tiny_item_budget_trims_the_result_and_flags_truncation(): void
    {
        $this->fakeContent([
            ['content_master_id' => 1, 'title' => 'A', 'chunk_text' => 'text one', 'score' => 0.9],
            ['content_master_id' => 2, 'title' => 'B', 'chunk_text' => 'text two', 'score' => 0.5],
        ]);

        config(['graph_rag.budgets.max_evidence_items' => 1]);

        $result = $this->orchestrator()->build($this->tenant, random_int(800000, 899999), 'a', [], $this->adminContext());

        $this->assertTrue($result->truncated);
        $this->assertContains('max_items_exceeded', $result->truncationReasons);
        $this->assertCount(1, $result->items);

        $row = DB::table('ai_audit_logs')
            ->where('event_type', AiAuditLogger::EVIDENCE_TRUNCATED)
            ->where('related_type', 'RagEvidenceResult')
            ->first();

        $this->assertNotNull($row, 'a truncation must write its own evidence.truncated audit row');
    }

    public function test_under_the_default_budget_nothing_is_truncated(): void
    {
        $this->fakeContent([
            ['content_master_id' => 1, 'title' => 'A', 'chunk_text' => 'text', 'score' => 0.5],
        ]);

        $result = $this->orchestrator()->build($this->tenant, random_int(800000, 899999), 'a', [], $this->adminContext());

        $this->assertFalse($result->truncated);
        $this->assertSame([], $result->truncationReasons);
    }
}
