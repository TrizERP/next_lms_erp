<?php

namespace Tests\Feature\GraphRag;

use App\Services\PAL\ContentModel\ContentEmbeddingService;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `POST /api/ai/evidence/ask` exercised through the REAL `AiModelClientFactory`
 * / `GeminiClient` (not faked, unlike `EvidenceRagControllerTest`'s
 * `ok_no_evidence`/fail-closed coverage, which never reaches the model at
 * all) — a real `ai_api_keys` row is seeded ( `ai_module`/`model` columns
 * already exist on this shared deployment's own table — see
 * `2026_09_10_000003_add_ai_module_configuration.php`) so
 * `AiConfigurationResolver` resolves a usable configuration, and
 * `Http::fake()` (Laravel's own, existing, supported HTTP-testing
 * mechanism — no provider code, no production behaviour, changed)
 * intercepts the one outbound call `GeminiClient::chatWithKey()` would
 * otherwise make, so the full retrieval → generation → citation-validation
 * pipeline runs for real, deterministically, with no network access and no
 * live credential.
 *
 * `DatabaseTransactions` is load-bearing, same as every other test in this
 * directory — this repo's suite runs against the real, shared dev database
 * (no sqlite override in phpunit.xml). `ContentEmbeddingService` is faked
 * here for the same reason `EvidenceOrchestratorTest` fakes it: its own
 * embedding call is a separate, already-proven concern, kept out of this
 * file so the AI round trip is the only variable.
 */
class EvidenceHttpIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private int $subInstituteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subInstituteId = (int) DB::table('school_setup')->insertGetId([
            'SchoolName' => 'Evidence HTTP Test School',
            'ShortCode' => 'EHT' . random_int(1000, 9999),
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

        // Platform-wide (sub_institute_id = null) credential for the
        // 'evidence_rag' module, resolved regardless of which tenant calls —
        // the same `module_platform` precedence step every other module row
        // on this table already resolves through.
        DB::table('ai_api_keys')->insert([
            'ai_module' => 'evidence_rag',
            'sub_institute_id' => null,
            'status' => 1,
            'api_type' => 'gemini',
            'api_key' => 'test-key-not-real',
            'model' => 'gemini-test-model',
            'created_at' => now(),
            'updated_at' => now(),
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

    private function auth(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    /** A Gemini-shaped response whose text part is the given JSON-encodable payload — exactly what GeminiClient::textFrom() parses (candidates.0.content.parts[].text). */
    private function fakeGeminiJsonResponse(array $payload): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode($payload)]]],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => ['promptTokenCount' => 42, 'candidatesTokenCount' => 13],
        ], 200);
    }

    public function test_a_real_http_round_trip_answers_with_valid_citations(): void
    {
        $this->fakeContent([
            ['content_master_id' => 501, 'title' => 'Fractions Explained', 'chunk_text' => 'A fraction represents part of a whole.', 'score' => 0.81],
        ]);

        // The real evidenceId is a content-hash the test cannot predict in
        // advance, so the fake model response is built AFTER one real
        // retrieval pass, reading the id straight off it — the same thing a
        // real model would be shown in the prompt and asked to cite back.
        $evidence = app(\App\Domain\GraphRag\EvidenceOrchestrator::class)->build($this->subInstituteId, 1, 'fractions');
        $this->assertNotEmpty($evidence->items);
        $realId = $evidence->items[0]->evidenceId;

        Http::fake(['*' => $this->fakeGeminiJsonResponse(['answer' => 'A fraction is part of a whole.', 'evidence_refs' => [$realId]])]);

        $admin = random_int(700000, 799999);

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'fractions'], $this->auth($this->adminToken($admin)))
            ->assertOk()
            ->json();

        $this->assertTrue($body['success']);
        $this->assertSame('ok', $body['data']['answer_status']);
        $this->assertSame('A fraction is part of a whole.', $body['data']['answer']);
        $this->assertCount(1, $body['data']['sources']);
        $this->assertSame($realId, $body['data']['sources'][0]['id']);
        $this->assertArrayHasKey('retrieval_trace_id', $body['data']);

        Http::assertSent(function ($request) use ($realId) {
            return str_contains($request->url(), 'generativelanguage.googleapis.com')
                && str_contains($request->body(), $realId)
                && str_contains($request->body(), 'Fractions Explained');
        });
    }

    public function test_a_fabricated_citation_is_dropped_not_substituted_over_real_http(): void
    {
        $this->fakeContent([
            ['content_master_id' => 501, 'title' => 'Fractions Explained', 'chunk_text' => 'A fraction represents part of a whole.', 'score' => 0.81],
        ]);

        Http::fake(['*' => $this->fakeGeminiJsonResponse(['answer' => 'grounded answer', 'evidence_refs' => ['doc:999-never-shown']])]);

        $admin = random_int(700000, 799999);

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'fractions'], $this->auth($this->adminToken($admin)))
            ->assertOk()
            ->json();

        $this->assertSame('ok', $body['data']['answer_status']);
        $this->assertSame([], $body['data']['sources'], 'a citation naming an id never shown must be dropped, never substituted with "cite everything"');
    }

    public function test_insufficient_evidence_never_calls_the_model_at_all(): void
    {
        $this->fakeContent([]);

        Http::fake();

        $admin = random_int(700000, 799999);

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'no-such-term-anywhere'], $this->auth($this->adminToken($admin)))
            ->assertOk()
            ->json();

        $this->assertSame('ok_no_evidence', $body['data']['answer_status']);
        $this->assertNull($body['data']['answer']);
        Http::assertNothingSent();
    }

    public function test_budget_truncation_survives_the_real_http_round_trip(): void
    {
        $this->fakeContent([
            ['content_master_id' => 1, 'title' => 'Doc One', 'chunk_text' => 'alpha content here', 'score' => 0.9],
            ['content_master_id' => 2, 'title' => 'Doc Two', 'chunk_text' => 'beta content here', 'score' => 0.5],
        ]);

        config(['graph_rag.budgets.max_evidence_items' => 1]);

        // Same two-pass approach: read the real (content-hashed) ids once,
        // then have the fake model try to cite BOTH of them.
        $evidence = app(\App\Domain\GraphRag\EvidenceOrchestrator::class)->build($this->subInstituteId, 1, 'content');
        $this->assertCount(1, $evidence->items, 'the budget must already have trimmed to one item at the orchestrator level');
        $survivingId = $evidence->items[0]->evidenceId;

        Http::fake(['*' => $this->fakeGeminiJsonResponse(['answer' => 'grounded answer', 'evidence_refs' => [$survivingId, 'doc:2:whatevertheotherhashwouldbe']])]);

        $admin = random_int(700000, 799999);

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'content'], $this->auth($this->adminToken($admin)))
            ->assertOk()
            ->json();

        $this->assertSame(1, $body['data']['documents_found']);
        $this->assertTrue($body['data']['truncated']);
        $this->assertContains('max_items_exceeded', $body['data']['truncation_reasons']);
        $this->assertCount(1, $body['data']['sources']);
        $this->assertSame($survivingId, $body['data']['sources'][0]['id']);

        $row = DB::table('ai_audit_logs')->where('event_type', 'evidence.truncated')->where('sub_institute_id', $this->subInstituteId)->first();
        $this->assertNotNull($row, 'the trim must be audited');
    }
}
