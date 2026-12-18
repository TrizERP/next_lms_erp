<?php

namespace Tests\Feature\GraphRag;

use App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset;
use App\Services\PAL\ContentModel\ContentEmbeddingService;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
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

    /**
     * Runs `GraphRagEvaluationDataset::cases()`'s `missing_data`/`ambiguous_scope`
     * cases end-to-end over this REAL HTTP round trip — the same
     * `AiModelClientFactory`/`GeminiClient` + `Http::fake()` pattern every
     * other test in this file already uses, driven by the dataset instead
     * of a one-off inline fixture. Only the 'http'-executionLayer cases are
     * included here on purpose: the dataset's one 'orchestrator'-layer
     * `missing_data` case deliberately never reaches this HTTP boundary at
     * all (see `GraphRagEvaluationDataset`'s own docblock) and is exercised
     * directly against `EvidenceOrchestrator` elsewhere
     * (`EvidenceOrchestratorTest`/`GraphRagEvaluationService`).
     *
     * `GraphRagEvaluationService` is not used here deliberately — this
     * class's `setUp()` already seeds its own platform-wide `ai_api_keys`
     * row, and running the service's own lazy-seeding against the same
     * module/tenant would risk a second, ambiguous row. This test re-derives
     * each case's HTTP payload directly from the dataset instead, the same
     * case-shape fields `GraphRagEvaluationService::runHttpCase()` reads.
     *
     * TWO PROCESS-LIFETIME GOTCHAS, fixed the same way
     * `GraphRagEvaluationService` fixes them (see that class's own
     * docblocks for the full explanation), because this test — like that
     * service — dispatches MULTIPLE logical "requests" through the SAME
     * booted application within one test method, which a normal
     * one-request-per-test method never does:
     * (1) `Illuminate\Routing\Route::getController()` memoizes the resolved
     *     controller on the route object forever within one process, so the
     *     second case's dispatch would otherwise silently reuse the first
     *     case's already-built `EvidenceRagController` (and whatever
     *     `ContentEmbeddingService` fixture was current then).
     * (2) `Illuminate\Http\Client\Factory::fake()` merges into an
     *     ever-growing stub list rather than replacing it, and resolution
     *     takes the FIRST non-null match — so a later case's `Http::fake()`
     *     would otherwise be silently shadowed by an earlier case's
     *     wildcard stub. `Facade::swap()` (which `fake()` calls internally)
     *     caches the resolved Factory both on the facade's own static array
     *     AND in the container via `$app->instance(...)`, so both have to
     *     be forgotten before each `Http::fake()` call below, or the next
     *     resolution just fetches the SAME old, stub-laden Factory back.
     */
    public function test_dataset_missing_data_and_ambiguous_scope_cases_run_end_to_end_over_real_http(): void
    {
        $cases = array_values(array_filter(
            GraphRagEvaluationDataset::cases(),
            static fn (array $c): bool => in_array($c['caseType'], ['missing_data', 'ambiguous_scope'], true) && $c['executionLayer'] === 'http',
        ));

        $this->assertNotEmpty($cases, 'the dataset must contain at least one http-layer missing_data/ambiguous_scope case');

        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            (function (): void {
                $this->controller = null;
            })->call($event->route);
        });

        foreach ($cases as $case) {
            $this->fakeContent($case['fixtureContent']);

            $payload = ['query' => $case['query']];

            if (($case['subjectType'] ?? null) === 'student') {
                $payload['entity_type'] = 'student';

                $entityId = match ($case['studentRelation'] ?? null) {
                    'nonexistent' => 999999999,
                    default => null, // ambiguous_scope: entity_type given, entity_id deliberately withheld
                };

                if ($entityId !== null) {
                    $payload['entity_id'] = $entityId;
                }
            }

            $admin = random_int(700000, 799999);
            $expected = $case['expectedAnswerStatus'];

            if ($expected === 'ok') {
                // Two-pass, same technique the rest of this file uses: read
                // the real (content-hashed) evidence id off one direct
                // EvidenceOrchestrator::build() call before the fake model
                // response is constructed.
                $preflight = app(\App\Domain\GraphRag\EvidenceOrchestrator::class)->build($this->subInstituteId, $admin, (string) $case['query'], [], null);
                $realIds = array_map(static fn ($i): string => $i->evidenceId, $preflight->items);

                app()->forgetInstance(HttpFactory::class);
                Facade::clearResolvedInstance(HttpFactory::class);
                Http::fake(['*' => $this->fakeGeminiJsonResponse(['answer' => (string) $case['expectedFact'], 'evidence_refs' => $realIds])]);

                $body = $this->postJson('/api/ai/evidence/ask', $payload, $this->auth($this->adminToken($admin)))
                    ->assertOk()
                    ->json();

                $this->assertSame('ok', $body['data']['answer_status'], "dataset case '{$case['id']}' expected answer_status=ok");

                continue;
            }

            app()->forgetInstance(HttpFactory::class);
            Facade::clearResolvedInstance(HttpFactory::class);
            Http::fake(); // block every outbound call for a fail-closed case

            if ($expected === 'ambiguous_scope_422') {
                $this->postJson('/api/ai/evidence/ask', $payload, $this->auth($this->adminToken($admin)))
                    ->assertStatus(422)
                    ->assertJson(['success' => false]);

                Http::assertNothingSent();

                continue;
            }

            // expected === 'ok_no_evidence' for any case not already handled above.
            $body = $this->postJson('/api/ai/evidence/ask', $payload, $this->auth($this->adminToken($admin)))
                ->assertOk()
                ->json();

            $this->assertSame('ok_no_evidence', $body['data']['answer_status'], "dataset case '{$case['id']}' expected answer_status=ok_no_evidence");
            Http::assertNothingSent();
        }
    }
}
