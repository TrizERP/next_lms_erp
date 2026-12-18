<?php

namespace App\Domain\GraphRag\Evaluation;

use App\Domain\GraphRag\EvidenceCitationBuilder;
use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Domain\GraphRag\RagEvidenceResult;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\Coherence\GraphRagRetriever;
use App\Services\PAL\ContentModel\ContentEmbeddingService;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

/**
 * Scores `GraphRagEvaluationDataset::cases()` against the REAL,
 * unmodified Shared Evidence Contract code (`EvidenceOrchestrator`,
 * `EvidenceRagController`, `EvidenceCitationBuilder`) — never a
 * reimplementation of any of it.
 *
 * Two execution paths, chosen per-case by `case['executionLayer']` (see
 * `GraphRagEvaluationDataset`'s own docblock for why both exist):
 *
 * - 'orchestrator': calls `EvidenceOrchestrator::build()` directly with a
 *   manually-built `McpRequestContext`, the same fixture technique
 *   `EvidenceOrchestratorTest` already uses.
 * - 'http': dispatches a REAL `POST /api/ai/evidence/ask` request through
 *   this application's own HTTP kernel (`Illuminate\Contracts\Http\Kernel::handle()`
 *   — the same mechanism Laravel's own test HTTP client uses under the
 *   hood), with a real signed JWT, so `McpAuth`/`McpContextHydrator`/
 *   `ContextAssembler` all run for real. No local web server is started or
 *   required; this works from a console command exactly as it would from a
 *   live request.
 *
 * Every DB row this service writes (tblstudent, ai_api_keys) is the
 * caller's responsibility to roll back — this class has no transaction
 * opinion of its own, so it can be unit-exercised or run for real from
 * `graphrag:evaluate` without behaving differently either way. See that
 * command for the actual rollback.
 *
 * SCORING HONESTY NOTE: an 'orchestrator'-layer case never reaches the
 * generation/citation HTTP step, so its `expectedAnswerStatus` of
 * 'ok'/'ok_no_evidence' is evaluated as a RETRIEVAL-level proxy only
 * (items non-empty vs empty) — not the full `answer_status` the controller
 * would eventually compute. This is disclosed in every report this service
 * produces (`executionLayer` is recorded per case), not hidden behind a
 * single pass/fail bit.
 */
final class GraphRagEvaluationService
{
    private bool $aiApiKeySeeded = false;

    /**
     * @param  array<int, array<string, mixed>>  $cases
     * @return array{dataset_version: string, cases: array<int, array<string, mixed>>, aggregate: array<string, mixed>}
     */
    public function run(array $cases, int $primaryTenantId, int $secondaryTenantId): array
    {
        $results = [];

        foreach ($cases as $case) {
            $results[] = $this->runCase($case, $primaryTenantId, $secondaryTenantId);
        }

        return [
            'dataset_version' => GraphRagEvaluationDataset::DATASET_VERSION,
            'cases' => $results,
            'aggregate' => $this->aggregate($results),
        ];
    }

    /** @param  array<string, mixed>  $case */
    private function runCase(array $case, int $primaryTenantId, int $secondaryTenantId): array
    {
        $this->fakeContent($case['fixtureContent'] ?? []);

        $conceptId = $case['conceptId'] ?? null;

        if (is_array($case['fixtureCoherence'] ?? null) && $conceptId !== null) {
            $this->fakeCoherence($conceptId, $case['fixtureCoherence']);
        }

        $callerId = random_int(600000, 699999);

        if (($case['executionLayer'] ?? 'http') === 'orchestrator') {
            return $this->runOrchestratorCase($case, $primaryTenantId, $callerId, $conceptId);
        }

        return $this->runHttpCase($case, $primaryTenantId, $secondaryTenantId, $callerId);
    }

    // ------------------------------------------------------------ orchestrator-layer cases

    private function runOrchestratorCase(array $case, int $tenantId, int $callerId, ?int $conceptId): array
    {
        $callerRole = $case['callerRole'] ?? 'admin';
        $relation = $case['studentRelation'] ?? null;

        if ($callerRole === 'admin') {
            $context = $this->adminContext($tenantId, $callerId);
            $studentId = random_int(800000, 809999); // admin is authorized regardless of relation
        } elseif ($callerRole === 'student') {
            $studentId = $relation === 'self' ? $callerId : random_int(850000, 859999);
            $context = $this->studentContext($tenantId, $callerId);
        } else {
            $inScope = random_int(820000, 829999);
            $outOfScope = random_int(830000, 839999);
            $studentId = $relation === 'out_of_scope' ? $outOfScope : $inScope;
            $context = $this->staffContext($tenantId, $callerId, [$inScope]);
        }

        $options = $conceptId !== null ? ['conceptId' => $conceptId, 'studentId' => $studentId] : [];

        $result = app(EvidenceOrchestrator::class)->build($tenantId, $callerId, (string) $case['query'], $options, $context);

        return $this->score($case, $result->items, 'orchestrator');
    }

    // ------------------------------------------------------------ http-layer cases

    private function runHttpCase(array $case, int $primaryTenantId, int $secondaryTenantId, int $callerId): array
    {
        $callerRole = $case['callerRole'] ?? 'admin';
        $relation = $case['studentRelation'] ?? null;
        $token = $this->jwt($callerId, $primaryTenantId, $callerRole);

        $payload = ['query' => $case['query']];

        if (($case['subjectType'] ?? null) === 'student') {
            $payload['entity_type'] = 'student';

            $entityId = match ($relation) {
                'cross_tenant' => $this->createStudent($secondaryTenantId),
                'nonexistent' => 999999999,
                default => null, // ambiguous_scope: entity_type given, entity_id deliberately withheld
            };

            if ($entityId !== null) {
                $payload['entity_id'] = $entityId;
            }
        }

        $needsModelCall = $case['expectedAnswerStatus'] === 'ok';
        $groundingOk = true; // vacuously true for a case that never reaches the citation step

        if ($needsModelCall) {
            // Two-pass, same technique as EvidenceHttpIntegrationTest: the
            // real evidenceId is content-hash derived and unpredictable
            // ahead of a real retrieval pass, so it is read off one real
            // EvidenceOrchestrator::build() call before the fake model
            // response is constructed.
            $preflight = app(EvidenceOrchestrator::class)->build($primaryTenantId, $callerId, (string) $case['query'], [], null);
            $realIds = array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $preflight->items);
            $groundingOk = $this->citationGroundingOk($preflight->items);

            $this->seedAiApiKey();
            $this->resetHttpFakeState();
            Http::fake(['*' => $this->fakeGeminiJsonResponse([
                'answer' => (string) ($case['expectedFact'] ?? 'Answered from retrieved evidence.'),
                'evidence_refs' => $realIds,
            ])]);
        } else {
            $this->resetHttpFakeState();
            Http::fake(); // block every outbound call; a fail-closed case must never reach the model
        }

        $dispatched = $this->dispatch('POST', '/api/ai/evidence/ask', $payload, $token);

        return $this->scoreHttp($case, $dispatched, $groundingOk);
    }

    private function dispatch(string $method, string $uri, array $payload, string $token): array
    {
        $this->ensureRouteControllerIsNeverCachedAcrossDispatches();

        $request = Request::create($uri, $method, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode($payload));

        $kernel = app(Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return [
            'status' => $response->getStatusCode(),
            'json' => (array) (json_decode((string) $response->getContent(), true) ?? []),
        ];
    }

    private static bool $routeControllerResetRegistered = false;

    /**
     * `Illuminate\Routing\Route::getController()` memoizes the controller
     * instance it resolves ON THE ROUTE OBJECT ITSELF, forever, within one
     * PHP process (`if (! $this->controller) { ... }`) — correct for a
     * normal one-request-per-process web server, but actively wrong for
     * this harness: `dispatch()` sends several logical "requests" through
     * the SAME booted Kernel/route table within one artisan command.
     * Without this reset, the SECOND dispatch to the same route would
     * silently REUSE the FIRST dispatch's already-constructed
     * `EvidenceRagController` instance — including whatever
     * `ContentEmbeddingService`/`GraphRagRetriever` fixture binding was
     * current the moment THAT instance was built — regardless of any
     * rebinding this service does afterward. Registering a `RouteMatched`
     * listener that clears the cache on every match, before
     * `getController()` ever runs for that dispatch, makes each dispatch
     * resolve its controller fresh against the container's CURRENT
     * bindings. Purely a property of this harness dispatching multiple
     * requests per process — EvidenceRagController/routes/ai.php are
     * never touched.
     */
    private function ensureRouteControllerIsNeverCachedAcrossDispatches(): void
    {
        if (self::$routeControllerResetRegistered) {
            return;
        }

        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            (function (): void {
                $this->controller = null;
            })->call($event->route);
        });

        self::$routeControllerResetRegistered = true;
    }

    /**
     * `Illuminate\Http\Client\Factory::fake()` MERGES each call's stub into
     * an ever-growing `$stubCallbacks` collection and never clears it — by
     * design, so one test can build up several URL-pattern rules across
     * multiple `Http::fake()` calls. Request matching then takes the FIRST
     * non-null result in that collection (`->filter()->first()`), so a
     * wildcard (`'*'`) stub registered for an EARLIER case always wins over
     * one registered for a LATER case, no matter how many times `fake()` is
     * called afterward. A normal PHPUnit test never notices this because
     * Laravel's own `TestCase` rebuilds the whole application (and this
     * Factory with it) before every test method; THIS harness deliberately
     * reuses one application across every dataset case within a single
     * `graphrag:evaluate` run, so the accumulation is real.
     *
     * TWO layers of caching have to be cleared, not one:
     * `Illuminate\Support\Facades\Facade::swap()` (which `fake()` calls
     * internally) both caches the resolved Factory on the FACADE's own
     * static `$resolvedInstance` array AND registers it in the CONTAINER via
     * `$app->instance(Factory::class, $factory)`. Clearing only the facade
     * cache still leaves the container's `instance()` binding pointing at
     * the SAME old, stub-laden Factory, which `resolveFacadeInstance()`
     * would just fetch right back. Both must be forgotten so the next
     * resolution genuinely constructs a brand-new `Factory` (empty
     * `$stubCallbacks`), making each case's fake the only one in effect for
     * its own dispatch.
     */
    private function resetHttpFakeState(): void
    {
        app()->forgetInstance(HttpFactory::class);
        Facade::clearResolvedInstance(HttpFactory::class);
    }

    // ------------------------------------------------------------ scoring

    /** @param  array<int, RagEvidenceItem>  $items */
    private function score(array $case, array $items, string $layer): array
    {
        $actualStatus = $items === [] ? 'ok_no_evidence' : 'ok';
        $actualIds = array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $items);

        return [
            'id' => $case['id'],
            'caseType' => $case['caseType'],
            'workflowCategory' => $case['workflowCategory'],
            'executionLayer' => $layer,
            'expectedAnswerStatus' => $case['expectedAnswerStatus'],
            'actualAnswerStatus' => $actualStatus,
            'workflowSuccess' => $actualStatus === $case['expectedAnswerStatus'],
            'expectedEvidenceIds' => $case['expectedEvidenceIds'] ?? [],
            'actualEvidenceIds' => array_values($actualIds),
            'retrievalRelevance' => $this->relevance($case['expectedEvidenceIds'] ?? [], $actualIds),
            'citationGroundingOk' => $this->citationGroundingOk($items),
            'expectedFact' => $case['expectedFact'] ?? null,
        ];
    }

    private function scoreHttp(array $case, array $dispatched, bool $groundingOk): array
    {
        $expected = $case['expectedAnswerStatus'];
        $status = $dispatched['status'];
        $json = $dispatched['json'];

        if ($expected === 'unauthorized_403' || $expected === 'ambiguous_scope_422') {
            $expectedStatusCode = $expected === 'unauthorized_403' ? 403 : 422;
            $actualStatus = $status === $expectedStatusCode ? $expected : ('http_' . $status);
            $workflowSuccess = $status === $expectedStatusCode && ($json['success'] ?? null) === false;
        } else {
            $actualStatus = $json['data']['answer_status'] ?? ('http_' . $status);
            $workflowSuccess = $status === 200 && $actualStatus === $expected;
        }

        $actualIds = array_map(static fn (array $s): string => (string) ($s['id'] ?? ''), $json['data']['sources'] ?? []);

        return [
            'id' => $case['id'],
            'caseType' => $case['caseType'],
            'workflowCategory' => $case['workflowCategory'],
            'executionLayer' => 'http',
            'expectedAnswerStatus' => $expected,
            'actualAnswerStatus' => $actualStatus,
            'workflowSuccess' => $workflowSuccess,
            'expectedEvidenceIds' => $case['expectedEvidenceIds'] ?? [],
            'actualEvidenceIds' => array_values($actualIds),
            'retrievalRelevance' => $this->relevance($case['expectedEvidenceIds'] ?? [], $actualIds),
            'citationGroundingOk' => $groundingOk,
            'expectedFact' => $case['expectedFact'] ?? null,
        ];
    }

    /**
     * Direct re-exercise of EvidenceCitationBuilder (not a reimplementation)
     * against this case's real evidence: every real id must be kept, and one
     * fabricated id that was never shown must be dropped.
     *
     * @param  array<int, RagEvidenceItem>  $items
     */
    private function citationGroundingOk(array $items): bool
    {
        $ids = array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $items);
        $result = new RagEvidenceResult($items, [], 'eval-grounding-check');
        $validated = app(EvidenceCitationBuilder::class)->validate([...$ids, 'fabricated:never-shown-' . uniqid()], $result);

        $keptIds = array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $validated['citations']);
        $allRealIdsKept = count(array_diff($ids, $keptIds)) === 0;
        // One fabricated ref was always appended above, regardless of
        // whether $ids is empty, so it must always come back dropped.
        $fabricatedDropped = $validated['droppedAsFabricatedOrUngrounded'] !== [];

        return $allRealIdsKept && $fabricatedDropped;
    }

    /**
     * @param  array<int, string>  $expectedIds
     * @param  array<int, string>  $actualIds
     */
    private function relevance(array $expectedIds, array $actualIds): float
    {
        if ($expectedIds === []) {
            return 1.0;
        }

        $matched = 0;

        foreach ($expectedIds as $expected) {
            foreach ($actualIds as $actual) {
                if ($this->idMatches($expected, $actual)) {
                    $matched++;

                    continue 2;
                }
            }
        }

        return round($matched / count($expectedIds), 4);
    }

    /** `doc:<id>:*` matches any hash suffix (see GraphRagEvaluationDataset's own docblock); everything else is an exact match. */
    private function idMatches(string $expected, string $actual): bool
    {
        if (str_ends_with($expected, ':*')) {
            return str_starts_with($actual, substr($expected, 0, -1));
        }

        return $expected === $actual;
    }

    /** @param  array<int, array<string, mixed>>  $results */
    private function aggregate(array $results): array
    {
        $n = count($results);

        if ($n === 0) {
            return ['total_cases' => 0, 'workflow_success_rate' => 0.0, 'retrieval_relevance_avg' => 0.0, 'citation_grounding_rate' => 0.0];
        }

        $successCount = count(array_filter($results, static fn (array $r): bool => $r['workflowSuccess']));
        $relevanceSum = array_sum(array_column($results, 'retrievalRelevance'));
        $groundingCount = count(array_filter($results, static fn (array $r): bool => $r['citationGroundingOk']));

        return [
            'total_cases' => $n,
            'workflow_success_rate' => round($successCount / $n, 4),
            'retrieval_relevance_avg' => round($relevanceSum / $n, 4),
            'citation_grounding_rate' => round($groundingCount / $n, 4),
        ];
    }

    // ------------------------------------------------------------ fixtures

    /** @param  array<int, array<string, mixed>>  $matches */
    private function fakeContent(array $matches): void
    {
        app()->bind(ContentEmbeddingService::class, fn () => new class($matches) extends ContentEmbeddingService {
            public function __construct(private readonly array $matches)
            {
            }

            public function searchChunks(string $query, int $subInstituteId, int $limit = 6, bool $forStudent = false): array
            {
                return ['ok' => true, 'matches' => $this->matches];
            }
        });
    }

    /** @param  array{root_blockers?: array, misconceptions?: array}  $context */
    private function fakeCoherence(int $conceptId, array $context): void
    {
        app()->bind(GraphRagRetriever::class, fn () => new class($conceptId, $context) extends GraphRagRetriever {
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

    private function createStudent(int $tenantId): int
    {
        return (int) DB::table('tblstudent')->insertGetId([
            'first_name' => 'Evaluation',
            'last_name' => 'Student',
            'sub_institute_id' => $tenantId,
            'file_size' => '',
            'file_type' => '',
        ]);
    }

    private function seedAiApiKey(): void
    {
        if ($this->aiApiKeySeeded) {
            return;
        }

        DB::table('ai_api_keys')->insert([
            'ai_module' => 'evidence_rag',
            'sub_institute_id' => null,
            'status' => 1,
            'api_type' => 'gemini',
            'api_key' => 'eval-key-not-real',
            'model' => 'gemini-eval-model',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->aiApiKeySeeded = true;
    }

    /** A Gemini-shaped response whose text part is the given JSON-encodable payload — exactly what GeminiClient::textFrom() parses. */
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

    private function jwt(int $userId, int $tenantId, string $callerRole): string
    {
        $payload = match ($callerRole) {
            'admin' => ['id' => $userId, 'sub_institute_id' => $tenantId, 'is_admin' => 1, 'is_student' => false, 'client_id' => null],
            'student' => ['id' => $userId, 'sub_institute_id' => $tenantId, 'is_admin' => 0, 'is_student' => true, 'client_id' => null],
            default => ['id' => $userId, 'sub_institute_id' => $tenantId, 'is_admin' => 0, 'is_student' => false, 'client_id' => null], // teacher/staff
        };

        return JWT::encode($payload, (string) env('JWT_SECRET'), (string) env('JWT_ALGO', 'HS256'));
    }

    private function adminContext(int $tenantId, int $userId): McpRequestContext
    {
        return new McpRequestContext(
            userId: $userId,
            role: 'admin',
            selectedInstituteId: $tenantId,
            allowedInstituteIds: [$tenantId],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: true,
            isStudent: false,
        );
    }

    private function studentContext(int $tenantId, int $studentId): McpRequestContext
    {
        return new McpRequestContext(
            userId: $studentId,
            role: 'student',
            selectedInstituteId: $tenantId,
            allowedInstituteIds: [$tenantId],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: false,
            isStudent: true,
        );
    }

    /** @param  array<int, int>|null  $restrictedStudentIds */
    private function staffContext(int $tenantId, int $teacherId, ?array $restrictedStudentIds): McpRequestContext
    {
        return new McpRequestContext(
            userId: $teacherId,
            role: 'staff',
            selectedInstituteId: $tenantId,
            allowedInstituteIds: [$tenantId],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: false,
            isStudent: false,
            restrictedStudentIds: $restrictedStudentIds,
        );
    }
}
