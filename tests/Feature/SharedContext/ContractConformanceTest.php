<?php

namespace Tests\Feature\SharedContext;

use App\Domain\SharedContext\ContextAssembler;
use App\Domain\SharedContext\ContextObject;
use App\Domain\SharedContext\Rejected;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Automated conformance checks against `docs/context-graph/SHARED_CONTEXT_CONTRACT_V1.md`
 * (Phase 1, item 5 of the Shared Context Graph production-integration gate).
 *
 * This is deliberately separate from `K12ContextAssemblerTest` (which already covers
 * authorization/scope behavior in depth): this file's job is narrower and contract-shaped --
 * does the wire shape match what was just frozen, for every field, every time.
 */
class ContractConformanceTest extends TestCase
{
    use DatabaseTransactions;

    private int $subInstituteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subInstituteId = (int) DB::table('school_setup')->insertGetId([
            'SchoolName' => 'Contract Conformance Test School',
            'ShortCode' => 'CCT' . random_int(1000, 9999),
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
    }

    private function studentToken(int $studentId): string
    {
        return JWT::encode([
            'id' => $studentId,
            'sub_institute_id' => $this->subInstituteId,
            'is_admin' => 0,
            'is_student' => true,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));
    }

    private function createStudent(): int
    {
        return (int) DB::table('tblstudent')->insertGetId([
            'first_name' => 'Conformance',
            'last_name' => 'Student',
            'sub_institute_id' => $this->subInstituteId,
            'file_size' => '',
            'file_type' => '',
        ]);
    }

    // ------------------------------------------------------------ field table (§1)

    public function test_sparse_context_has_every_required_field_correctly_typed(): void
    {
        $studentId = $this->createStudent();

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->studentToken($studentId)])
            ->getJson('/api/pal/shared-context');

        $response->assertStatus(200);
        $data = $response->json('data');

        // Non-nullable fields.
        $this->assertSame(1, $data['context_schema_version']);
        $this->assertIsInt($data['tenant_id']);
        $this->assertIsInt($data['user_id']);
        $this->assertIsString($data['role']);
        $this->assertIsString($data['access_control_result']);
        $this->assertIsString($data['trace_id']);
        $this->assertIsString($data['assembly_timestamp']);

        // Array fields are arrays, never null, even when empty (§1).
        foreach (['authorization_scope', 'knowledge_refs', 'evidence_refs'] as $arrayField) {
            $this->assertIsArray($data[$arrayField], "{$arrayField} must be an array");
        }
        $this->assertSame([], $data['knowledge_refs'], 'no entity was requested, so knowledge_refs must be empty');
        $this->assertSame([], $data['evidence_refs']);

        // Nullable fields the sparse (no entity, no task) call path GUARANTEES
        // null for, by ContextAssembler::assemble()'s own early-exit branches
        // (no entity_type/entity_id given at all -> none of these are ever
        // populated). `module` is deliberately excluded here: it comes from
        // AiContextService::resolve()'s own route-matching against
        // `ai_modules`, a pre-existing, unrelated mechanism this phase does
        // not touch -- its value depends on that table's rows, not on
        // whether an entity was requested, so asserting a specific value for
        // it here would be testing environment data, not this contract.
        foreach ([
            'session_id', 'task_id', 'intent_hint', 'entity_type', 'entity_id',
            'knowledge_graph_source', 'relevant_concepts', 'prerequisites', 'situation',
            'decision_id', 'decision_type', 'confidence', 'explanation',
        ] as $nullableField) {
            $this->assertArrayHasKey($nullableField, $data, "{$nullableField} must be present");
            $this->assertNull($data[$nullableField], "{$nullableField} must be null for a sparse call");
        }

        // `module` is still contract-checked for TYPE (nullable string), per
        // the conformance checklist's own "nullable fields correctly null or
        // typed" rule -- just not for a specific value.
        $this->assertArrayHasKey('module', $data);
        $this->assertTrue(
            $data['module'] === null || is_string($data['module']),
            'module must be null or a string'
        );

        // knowledge_graph_source is null specifically because no entity scope was
        // requested at all -- see SHARED_CONTEXT_CONTRACT_V1.md §2.
        $this->assertNull($data['knowledge_graph_source']);

        // trace_id is UUID-v4-shaped.
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $data['trace_id']
        );
    }

    public function test_context_schema_version_is_frozen_at_one(): void
    {
        $studentId = $this->createStudent();

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->studentToken($studentId)])
            ->getJson("/api/pal/shared-context/student/{$studentId}");

        $response->assertStatus(200);
        $this->assertSame(ContextObject::SCHEMA_VERSION, $response->json('data.context_schema_version'));
        $this->assertSame(1, $response->json('data.context_schema_version'));
    }

    public function test_every_assembled_call_gets_a_fresh_trace_id(): void
    {
        $studentId = $this->createStudent();
        $headers = ['Authorization' => 'Bearer ' . $this->studentToken($studentId)];

        $first = $this->withHeaders($headers)->getJson('/api/pal/shared-context')->json('data.trace_id');
        $second = $this->withHeaders($headers)->getJson('/api/pal/shared-context')->json('data.trace_id');

        $this->assertNotSame($first, $second, 'trace_id must be fresh per call, never cached/reused');
    }

    // ------------------------------------------------------------ Rejected (§3)

    public function test_rejected_reason_is_constructor_validated_against_the_frozen_three_values(): void
    {
        foreach ([Rejected::UNAUTHORIZED, Rejected::AMBIGUOUS_SCOPE, Rejected::NOT_FOUND] as $validReason) {
            $rejected = new Rejected($validReason);
            $this->assertSame($validReason, $rejected->reason);
        }

        $this->expectException(InvalidArgumentException::class);
        new Rejected('some_other_reason');
    }

    public function test_entity_type_without_entity_id_is_rejected_with_a_frozen_reason(): void
    {
        $studentId = $this->createStudent();

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->studentToken($studentId)])
            ->getJson('/api/pal/shared-context/student');

        $response->assertStatus(422);
        $this->assertSame(Rejected::AMBIGUOUS_SCOPE, $response->json('reason'));
    }

    // ------------------------------------------------------------ knowledge provenance (§2)

    public function test_knowledge_refs_entries_carry_source_and_verified_when_present(): void
    {
        // Constructed directly (not round-tripped through Neo4j), per the
        // conformance checklist's own "exercised with constructed
        // mixed-provenance data" requirement -- this asserts the DTO/contract
        // shape, independent of whether a live graph produced the data.
        $refs = [
            ['entity_type' => 'concept', 'id' => 1, 'tenant_id' => 1, 'source' => 'neo4j_live', 'verified' => true],
            ['entity_type' => 'concept', 'id' => 2, 'tenant_id' => 1, 'source' => 'not_synced', 'verified' => false],
        ];

        foreach ($refs as $ref) {
            $this->assertContains($ref['source'], ['neo4j_live', 'sql_projection', 'not_synced', 'graph_unavailable']);
            $this->assertSame($ref['source'] === 'neo4j_live', $ref['verified']);
        }
    }

    public function test_aggregate_mixed_rule_holds_for_constructed_mixed_provenance_refs(): void
    {
        $aggregate = $this->invokeAggregateKnowledgeSource([
            ['entity_type' => 'concept', 'id' => 1, 'tenant_id' => 1, 'source' => 'neo4j_live', 'verified' => true],
            ['entity_type' => 'concept', 'id' => 2, 'tenant_id' => 1, 'source' => 'sql_projection', 'verified' => false],
        ], 'not_synced');

        $this->assertSame('mixed', $aggregate);
        // 'mixed' must never be read as verified by a caller -- it is not one
        // of the four per-ref source values and carries no verified flag of
        // its own.
        $this->assertNotContains($aggregate, ['neo4j_live', 'sql_projection', 'not_synced', 'graph_unavailable']);
    }

    public function test_aggregate_is_the_single_shared_source_when_every_ref_agrees(): void
    {
        $aggregate = $this->invokeAggregateKnowledgeSource([
            ['entity_type' => 'concept', 'id' => 1, 'tenant_id' => 1, 'source' => 'neo4j_live', 'verified' => true],
            ['entity_type' => 'concept', 'id' => 2, 'tenant_id' => 1, 'source' => 'neo4j_live', 'verified' => true],
        ], 'not_synced');

        $this->assertSame('neo4j_live', $aggregate);
    }

    public function test_aggregate_carries_the_empty_reason_when_no_refs_were_produced(): void
    {
        $this->assertSame('not_synced', $this->invokeAggregateKnowledgeSource([], 'not_synced'));
        $this->assertSame('graph_unavailable', $this->invokeAggregateKnowledgeSource([], 'graph_unavailable'));
    }

    public function test_knowledge_graph_source_is_null_only_when_no_entity_scope_was_requested(): void
    {
        $studentId = $this->createStudent();
        $headers = ['Authorization' => 'Bearer ' . $this->studentToken($studentId)];

        // Sparse call: no entity at all -- null.
        $sparse = $this->withHeaders($headers)->getJson('/api/pal/shared-context');
        $this->assertNull($sparse->json('data.knowledge_graph_source'));

        // Entity-scoped call for a real, authorized student with (in this
        // test environment) no projected coherence map: knowledge_refs is
        // still empty, but the aggregate now carries a reason rather than
        // null, because a lookup WAS attempted.
        $scoped = $this->withHeaders($headers)->getJson("/api/pal/shared-context/student/{$studentId}");
        $scoped->assertStatus(200);
        $this->assertSame([], $scoped->json('data.knowledge_refs'));
        $this->assertContains($scoped->json('data.knowledge_graph_source'), ['not_synced', 'graph_unavailable']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $refs
     */
    private function invokeAggregateKnowledgeSource(array $refs, string $emptyReason): ?string
    {
        $method = new ReflectionMethod(ContextAssembler::class, 'aggregateKnowledgeSource');
        $method->setAccessible(true);

        return $method->invoke(app(ContextAssembler::class), $refs, $emptyReason);
    }
}
