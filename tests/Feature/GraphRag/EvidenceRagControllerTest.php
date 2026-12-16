<?php

namespace Tests\Feature\GraphRag;

use App\Services\PAL\ContentModel\ContentEmbeddingService;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `POST /api/ai/evidence/ask` — the Shared Evidence Contract's HTTP face in
 * K-12. Schema/auth fixture modeled directly on `K12ContextAssemblerTest`
 * (same `DatabaseTransactions` + hand-built JWT pattern against the real,
 * shared dev database — no sqlite override exists in this repo's
 * phpunit.xml). `ContentEmbeddingService` is rebound to a fake throughout,
 * so no test here depends on whether a real AI provider happens to be
 * configured on this shared deployment right now.
 */
class EvidenceRagControllerTest extends TestCase
{
    use DatabaseTransactions;

    private int $subInstituteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subInstituteId = (int) DB::table('school_setup')->insertGetId([
            'SchoolName' => 'Evidence RAG Test School',
            'ShortCode' => 'ERT' . random_int(1000, 9999),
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

    private function createStudent(int $tenant): int
    {
        return (int) DB::table('tblstudent')->insertGetId([
            'first_name' => 'Evidence',
            'last_name' => 'Student',
            'sub_institute_id' => $tenant,
            'file_size' => '',
            'file_type' => '',
        ]);
    }

    private function adminToken(int $adminId): string
    {
        return JWT::encode([
            'id' => $adminId,
            'sub_institute_id' => $this->subInstituteId,
            'is_admin' => 1,
            'is_student' => false,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));
    }

    /**
     * NOT admin: `ContextAssembler::authorizeStudentAccess()` grants admin
     * unconditional access at that step — the tenant check for admin only
     * happens later, inside the graph resolver, which collapses a
     * cross-tenant student into `not_found`, not `unauthorized`. Staff is
     * the role whose cross-tenant check is explicit (`denied:cross_tenant`
     * → `UNAUTHORIZED`), per that method's own branches.
     */
    private function staffToken(int $staffId): string
    {
        return JWT::encode([
            'id' => $staffId,
            'sub_institute_id' => $this->subInstituteId,
            'is_admin' => 0,
            'is_student' => false,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));
    }

    private function auth(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    public function test_an_unauthenticated_request_is_refused(): void
    {
        $this->postJson('/api/ai/evidence/ask', ['query' => 'anything'])->assertStatus(401);
    }

    public function test_ok_no_evidence_when_nothing_is_retrieved(): void
    {
        $this->fakeContent([]);

        $admin = random_int(700000, 799999);

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'no-such-term-anywhere-zzz'], $this->auth($this->adminToken($admin)))
            ->assertOk()
            ->json();

        $this->assertTrue($body['success']);
        $this->assertSame('ok_no_evidence', $body['data']['answer_status']);
        $this->assertSame(0, $body['data']['documents_found']);
        $this->assertSame([], $body['data']['sources']);
        $this->assertArrayHasKey('truncated', $body['data']);
    }

    public function test_entity_type_without_entity_id_is_an_explicit_ambiguous_scope_rejection(): void
    {
        $this->fakeContent([]);

        $admin = random_int(700000, 799999);

        $body = $this->postJson('/api/ai/evidence/ask', [
            'query' => 'anything',
            'entity_type' => 'student',
        ], $this->auth($this->adminToken($admin)))
            ->assertStatus(422)
            ->json();

        $this->assertFalse($body['success']);
    }

    public function test_a_student_in_another_tenant_is_rejected_outright_never_falling_back_to_general_retrieval(): void
    {
        $this->fakeContent([
            ['content_master_id' => 1, 'title' => 'Should never be reached', 'chunk_text' => 'x', 'score' => 0.9],
        ]);

        $staff = random_int(600000, 699999);

        $otherTenant = (int) DB::table('school_setup')->insertGetId([
            'SchoolName' => 'Other Tenant School',
            'ShortCode' => 'OTS' . random_int(1000, 9999),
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
        $foreignStudent = $this->createStudent($otherTenant);

        $this->postJson('/api/ai/evidence/ask', [
            'query' => 'anything',
            'entity_type' => 'student',
            'entity_id' => $foreignStudent,
        ], $this->auth($this->staffToken($staff)))
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_a_nonexistent_student_falls_through_to_general_retrieval_same_as_no_subject_at_all(): void
    {
        $this->fakeContent([
            ['content_master_id' => 1, 'title' => 'Doc', 'chunk_text' => 'x', 'score' => 0.9],
        ]);

        $admin = random_int(700000, 799999);
        $token = $this->auth($this->adminToken($admin));

        $withBadSubject = $this->postJson('/api/ai/evidence/ask', [
            'query' => 'anything',
            'entity_type' => 'student',
            'entity_id' => 999999999,
        ], $token)->assertOk()->json();

        $withNoSubject = $this->postJson('/api/ai/evidence/ask', [
            'query' => 'anything',
        ], $token)->assertOk()->json();

        $this->assertSame($withNoSubject['data']['documents_found'], $withBadSubject['data']['documents_found']);
        $this->assertNotSame('unauthorized_entity', $withBadSubject['data']['answer_status'] ?? null);
        $this->assertNotSame('ambiguous_scope', $withBadSubject['data']['answer_status'] ?? null);
    }
}
