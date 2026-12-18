<?php

namespace App\Console\Commands;

use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Services\Mcp\McpRequestContext;
use App\Services\PAL\Coherence\GraphRagRetriever;
use App\Services\PAL\ContentModel\ContentEmbeddingService;
use Firebase\JWT\JWT;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Informational performance benchmark for the Shared Evidence Contract —
 * NEVER a CI gate (see this command's own "not a CI gate" line in its
 * output and in `BENCHMARK_RESULTS.md`). Times three things with
 * `hrtime(true)`:
 *
 * 1. `EvidenceOrchestrator::build()` in isolation (fake `ContentEmbeddingService`/
 *    `GraphRagRetriever`, same fixture technique every test in this
 *    directory already uses — no network call, so this measures the
 *    orchestrator's own mapping/dedup/access-gate/budget-enforcement work).
 * 2. The full HTTP round trip through `POST /api/ai/evidence/ask`, dispatched
 *    via this application's own HTTP kernel (same technique
 *    `GraphRagEvaluationService` uses), with `Http::fake()` standing in for
 *    the AI provider — so this measures everything EXCEPT a real provider's
 *    network latency, which is this command's own, disclosed scope.
 * 3. The DB-bound read `ContentEmbeddingService::searchChunks()` performs
 *    against `content_master` (same WHERE clause, same columns). This is
 *    NOT the full real method — `searchChunks()` also calls
 *    `FallbackChainModelClient::embed()`, a live, billed provider call this
 *    benchmark must never make — so only its SQL is replicated and timed
 *    here, which is exactly the part a missing index would show up in.
 *
 *   php artisan graphrag:benchmark
 *   php artisan graphrag:benchmark --iterations=200
 */
class GraphRagBenchmarkCommand extends Command
{
    protected $signature = 'graphrag:benchmark {--iterations=50 : How many timed iterations per metric}';

    protected $description = 'Informational p50/p95/p99 latency benchmark for the Shared Evidence Contract (NOT a CI gate)';

    private int $tenantId = 0;

    public function handle(): int
    {
        $iterations = (int) $this->option('iterations');

        if ($iterations < 1) {
            $this->error('--iterations must be a positive integer.');

            return self::INVALID;
        }

        $report = null;

        DB::beginTransaction();

        try {
            $this->tenantId = (int) DB::table('school_setup')->insertGetId([
                'SchoolName' => 'GraphRag Benchmark',
                'ShortCode' => 'GRB' . random_int(1000, 9999),
                'ContactPerson' => 'Benchmark Harness',
                'Mobile' => '9999999999',
                'Email' => 'graphrag-bench@example.com',
                'ReceiptHeader' => 'Bench',
                'ReceiptAddress' => 'Bench',
                'FeeEmail' => 'graphrag-bench@example.com',
                'ReceiptContact' => '9999999999',
                'SortOrder' => '1',
                'Logo' => '',
                'created_at' => now(),
            ]);

            DB::table('ai_api_keys')->insert([
                'ai_module' => 'evidence_rag',
                'sub_institute_id' => null,
                'status' => 1,
                'api_type' => 'gemini',
                'api_key' => 'bench-key-not-real',
                'model' => 'gemini-bench-model',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $report = [
                'iterations' => $iterations,
                'orchestrator' => $this->benchmarkOrchestrator($iterations),
                'http_round_trip' => $this->benchmarkHttpRoundTrip($iterations),
                'content_search_db_read' => $this->benchmarkContentSearchDbRead($iterations),
                'missing_index_findings' => $this->checkIndexes(),
            ];
        } catch (Throwable $exception) {
            DB::rollBack();
            $this->error('Benchmark run failed: ' . $exception->getMessage());
            report($exception);

            return self::FAILURE;
        }

        DB::rollBack();

        $this->render($report);
        $this->writeBenchmarkDoc($report);
        $this->info('Wrote docs/shared-graph-rag/BENCHMARK_RESULTS.md');

        return self::SUCCESS;
    }

    // ------------------------------------------------------------ metric 1

    private function benchmarkOrchestrator(int $iterations): array
    {
        $this->fakeContent([
            ['content_master_id' => 501, 'title' => 'Fractions Explained', 'chunk_text' => 'A fraction represents part of a whole.', 'score' => 0.81],
        ]);
        $this->fakeCoherence(77, [
            'root_blockers' => [['id' => 10, 'name' => 'Basic Division', 'mastery' => 0.2, 'gate' => 0.6, 'depth' => 1]],
            'misconceptions' => [['id' => 5, 'description' => 'Students think the denominator grows when the fraction grows.']],
        ]);

        $context = $this->adminContext($this->tenantId, random_int(700000, 799999));
        $orchestrator = app(EvidenceOrchestrator::class);
        $studentId = random_int(800000, 809999);

        $times = $this->timeN($iterations, function () use ($orchestrator, $studentId, $context): void {
            $orchestrator->build($this->tenantId, random_int(1, 999999), 'fractions', ['conceptId' => 77, 'studentId' => $studentId], $context);
        });

        return $this->summarize($times);
    }

    // ------------------------------------------------------------ metric 2

    private function benchmarkHttpRoundTrip(int $iterations): array
    {
        $this->fakeContent([
            ['content_master_id' => 501, 'title' => 'Fractions Explained', 'chunk_text' => 'A fraction represents part of a whole.', 'score' => 0.81],
        ]);

        $preflight = app(EvidenceOrchestrator::class)->build($this->tenantId, 1, 'fractions', [], null);
        $realId = $preflight->items[0]->evidenceId ?? 'doc:501:unknown';

        // See GraphRagEvaluationService::resetHttpFakeState() for the full
        // explanation: Facade::swap() (which fake() calls internally) both
        // caches the resolved Factory on the facade's own static array AND
        // registers it in the container via $app->instance(...) -- both
        // must be forgotten, or the next resolution just fetches the SAME
        // old, stub-laden Factory back. Forces a brand-new Factory (empty
        // stub list) so this is the only fake in effect, regardless of what
        // any earlier metric in this same process registered.
        app()->forgetInstance(HttpFactory::class);
        Facade::clearResolvedInstance(HttpFactory::class);
        Http::fake(['*' => Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode(['answer' => 'A fraction is part of a whole.', 'evidence_refs' => [$realId]])]]],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => ['promptTokenCount' => 42, 'candidatesTokenCount' => 13],
        ], 200)]);

        $token = JWT::encode([
            'id' => random_int(700000, 799999),
            'sub_institute_id' => $this->tenantId,
            'is_admin' => 1,
            'is_student' => false,
            'client_id' => null,
        ], (string) env('JWT_SECRET'), (string) env('JWT_ALGO', 'HS256'));

        $kernel = app(Kernel::class);
        $this->ensureRouteControllerIsNeverCachedAcrossDispatches();

        $times = $this->timeN($iterations, function () use ($kernel, $token): void {
            $request = Request::create('/api/ai/evidence/ask', 'POST', [], [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE' => 'application/json',
            ], (string) json_encode(['query' => 'fractions']));

            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
        });

        return $this->summarize($times);
    }

    /**
     * See `GraphRagEvaluationService::ensureRouteControllerIsNeverCachedAcrossDispatches()`
     * for the full explanation — `Illuminate\Routing\Route::getController()`
     * memoizes the controller forever within one process, which would
     * otherwise make every iteration after the first silently skip
     * re-resolving `EvidenceRagController`'s dependency graph, understating
     * real per-request controller-construction cost.
     */
    private function ensureRouteControllerIsNeverCachedAcrossDispatches(): void
    {
        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            (function (): void {
                $this->controller = null;
            })->call($event->route);
        });
    }

    // ------------------------------------------------------------ metric 3

    private function benchmarkContentSearchDbRead(int $iterations): array
    {
        $times = $this->timeN($iterations, function (): void {
            // Same WHERE clause and columns as
            // ContentEmbeddingService::searchChunks() — see this command's
            // own docblock for why the real method (which also calls a
            // live, billed embed() provider call) is not run directly here.
            DB::table('content_master')
                ->where('sub_institute_id', $this->tenantId)
                ->whereNotNull('embedding')
                ->select(['id', 'title', 'embedding'])
                ->limit(500)
                ->get();
        });

        return $this->summarize($times);
    }

    /** @return array<int, string> */
    private function checkIndexes(): array
    {
        $findings = [];

        try {
            $indexes = DB::select('SHOW INDEX FROM content_master');
            $indexedColumns = array_map(static fn ($row): string => strtolower((string) $row->Column_name), $indexes);

            if (! in_array('sub_institute_id', $indexedColumns, true)) {
                $findings[] = 'content_master.sub_institute_id has no index (checked via SHOW INDEX) — '
                    . 'ContentEmbeddingService::searchChunks() filters every call on this column; a full table '
                    . 'scan is likely as content_master grows.';
            }
        } catch (Throwable $exception) {
            $findings[] = 'Could not run SHOW INDEX FROM content_master: ' . $exception->getMessage();
        }

        try {
            $indexes = DB::select('SHOW INDEX FROM ai_audit_logs');
            $indexedColumns = array_map(static fn ($row): string => strtolower((string) $row->Column_name), $indexes);

            if (! in_array('event_type', $indexedColumns, true)) {
                $findings[] = 'ai_audit_logs.event_type has no index — every EvidenceOrchestrator/EvidenceRagController '
                    . 'audit write is a plain insert (cheap), but this suite\'s own tests (and any future audit query '
                    . 'tooling) filter reads on this column.';
            }
        } catch (Throwable $exception) {
            $findings[] = 'Could not run SHOW INDEX FROM ai_audit_logs: ' . $exception->getMessage();
        }

        return $findings === [] ? ['No missing index found on the columns this benchmark checked.'] : $findings;
    }

    // ------------------------------------------------------------ timing helpers

    /** @return array<int, float> elapsed milliseconds, one per iteration */
    private function timeN(int $iterations, callable $run): array
    {
        $times = [];

        for ($i = 0; $i < $iterations; $i++) {
            $start = hrtime(true);
            $run();
            $times[] = (hrtime(true) - $start) / 1_000_000; // ns -> ms
        }

        sort($times);

        return $times;
    }

    private function summarize(array $sortedMs): array
    {
        return [
            'p50_ms' => round($this->percentile($sortedMs, 50), 3),
            'p95_ms' => round($this->percentile($sortedMs, 95), 3),
            'p99_ms' => round($this->percentile($sortedMs, 99), 3),
            'min_ms' => round($sortedMs[0] ?? 0.0, 3),
            'max_ms' => round($sortedMs[count($sortedMs) - 1] ?? 0.0, 3),
            'peak_memory_bytes' => memory_get_peak_usage(true),
        ];
    }

    private function percentile(array $sortedMs, float $p): float
    {
        $n = count($sortedMs);

        if ($n === 0) {
            return 0.0;
        }

        $index = max(0, min($n - 1, (int) ceil($p / 100 * $n) - 1));

        return $sortedMs[$index];
    }

    // ------------------------------------------------------------ fixtures (same technique as GraphRagEvaluationService)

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

    // ------------------------------------------------------------ reporting

    private function render(array $report): void
    {
        $this->info(sprintf('GraphRag benchmark — %d iterations per metric (informational only, not a CI gate)', $report['iterations']));
        $this->newLine();

        $this->table(
            ['metric', 'p50 ms', 'p95 ms', 'p99 ms', 'min ms', 'max ms', 'peak memory'],
            [
                $this->row('EvidenceOrchestrator::build()', $report['orchestrator']),
                $this->row('HTTP round trip (Http::fake())', $report['http_round_trip']),
                $this->row('content_master DB read (searchChunks SQL)', $report['content_search_db_read']),
            ],
        );

        $this->newLine();
        $this->line('Index check:');

        foreach ($report['missing_index_findings'] as $finding) {
            $this->line('  - ' . $finding);
        }
    }

    private function row(string $label, array $metric): array
    {
        return [
            $label,
            $metric['p50_ms'],
            $metric['p95_ms'],
            $metric['p99_ms'],
            $metric['min_ms'],
            $metric['max_ms'],
            number_format($metric['peak_memory_bytes'] / 1024 / 1024, 2) . ' MB',
        ];
    }

    private function writeBenchmarkDoc(array $report): void
    {
        $lines = [];
        $lines[] = '# Benchmark Results — K-12';
        $lines[] = '';
        $lines[] = '**Informational only — NOT a CI gate.** Generated by `php artisan graphrag:benchmark` at ' . now()->toIso8601String() . ',';
        $lines[] = sprintf('%d iterations per metric. All fixture rows this run wrote were rolled back (same convention as', $report['iterations']);
        $lines[] = '`graphrag:evaluate` — see that command\'s own docblock).';
        $lines[] = '';
        $lines[] = '## Metrics';
        $lines[] = '';
        $lines[] = '| metric | p50 ms | p95 ms | p99 ms | min ms | max ms | peak memory |';
        $lines[] = '|---|---|---|---|---|---|---|';
        $lines[] = $this->docRow('EvidenceOrchestrator::build() (fake ContentEmbeddingService/GraphRagRetriever, no network)', $report['orchestrator']);
        $lines[] = $this->docRow('Full HTTP round trip via POST /api/ai/evidence/ask (Http::fake() stands in for the AI provider)', $report['http_round_trip']);
        $lines[] = $this->docRow('content_master DB read ContentEmbeddingService::searchChunks() performs (SQL only — see note below)', $report['content_search_db_read']);
        $lines[] = '';
        $lines[] = '## Missing-index findings (checked via `SHOW INDEX`, not assumed)';
        $lines[] = '';

        foreach ($report['missing_index_findings'] as $finding) {
            $lines[] = '- ' . $finding;
        }

        $lines[] = '';
        $lines[] = '## Performance Tuning Recommendations';
        $lines[] = '';
        $lines[] = '**Write-up only — none of this is implemented by this change**, per this initiative\'s "purely additive, do not touch';
        $lines[] = 'existing retrieval/evidence/graph code" constraint and the request to keep this a proposal, not a new dependency.';
        $lines[] = '';
        $lines[] = '### 1. A short-TTL cache for evidence retrieval';
        $lines[] = '';
        $lines[] = 'This codebase already has a working file-cache idiom to model this on — `ImageSearchService::briefs()`';
        $lines[] = '(`app/Services/ImageLibrary/ImageSearchService.php`) does `Cache::remember(\'image_library.briefs.v1\', 600, $load)`';
        $lines[] = 'against the default `CACHE_DRIVER=file` store (see `.env`/`config/cache.php`). The same shape applied to';
        $lines[] = '`EvidenceOrchestrator::build()` would be:';
        $lines[] = '';
        $lines[] = '```php';
        $lines[] = '$cacheKey = sprintf(\'graph_rag.evidence.%d.%s.%s\', $tenantId, sha1($query), $options[\'studentId\'] ?? \'none\');';
        $lines[] = 'return Cache::remember($cacheKey, 30, fn () => $this->buildUncached(...));';
        $lines[] = '```';
        $lines[] = '';
        $lines[] = '**Never cache `authorizationScope`/`role`/`restrictedStudentIds`** — only the already-authorized retrieval RESULT,';
        $lines[] = 'keyed by tenant + query + subject, with a short TTL (seconds, not minutes). This is the exact principle';
        $lines[] = '`ContextAssembler`\'s own "CACHING GUARDRAIL" docblock already states for the sibling `ContextObject` cache this';
        $lines[] = 'codebase has not built yet either: "`authorizationScope`/`role`/`roleCategory` must NEVER be cached — always';
        $lines[] = 'resolved fresh from the current request\'s verified identity... That is what keeps a revoked permission from ever';
        $lines[] = 'surviving in a stale, reused context." A cached `RagEvidenceResult` is safe to reuse across two callers only if';
        $lines[] = 'the authorization check that gated it is re-run fresh every time, never read from the same cache entry.';
        $lines[] = '';
        $lines[] = '### 2. A retry budget for the one model-call step';
        $lines[] = '';
        $lines[] = '`EvidenceRagController::ask()` makes exactly one model call (`$client->json(...)`, via `AiModelClientFactory`\'s';
        $lines[] = '`FallbackChainModelClient`). Today a transient failure on that call falls through to this controller\'s existing';
        $lines[] = '`ai_response_not_json`/exception-handling paths rather than a bounded retry. A `graph_rag.budgets.model_call_retries`';
        $lines[] = 'config value (default 0, i.e. today\'s behavior unchanged) consumed by that one call site — never a blanket retry';
        $lines[] = 'wrapper around the whole request — would let an operator opt into e.g. one retry on a 5xx/timeout without changing';
        $lines[] = 'the provider-fallback chain `AiModelClientFactory` already owns.';
        $lines[] = '';
        $lines[] = '### 3. Flagged index gaps';
        $lines[] = '';
        $lines[] = 'See "Missing-index findings" above — carried here verbatim, not re-derived.';
        $lines[] = '';
        $lines[] = '## What is NOT claimed';
        $lines[] = '';
        $lines[] = '- Metric 3 times the DB-bound read `ContentEmbeddingService::searchChunks()` issues, replicated with the same';
        $lines[] = '  WHERE clause and columns — never the full real method, which also calls';
        $lines[] = '  `FallbackChainModelClient::embed()`, a live, billed AI provider call this benchmark must never make.';
        $lines[] = '- These numbers are a snapshot of this run, on this shared dev database, with throwaway empty `content_master`';
        $lines[] = '  fixture rows — not a load test, not a production capacity plan, and not tied to any SLA.';
        $lines[] = '- None of the three "Performance Tuning Recommendations" above are implemented by this change.';
        $lines[] = '';

        file_put_contents(base_path('docs/shared-graph-rag/BENCHMARK_RESULTS.md'), implode("\n", $lines));
    }

    private function docRow(string $label, array $metric): string
    {
        return sprintf(
            '| %s | %s | %s | %s | %s | %s | %s MB |',
            $label,
            $metric['p50_ms'],
            $metric['p95_ms'],
            $metric['p99_ms'],
            $metric['min_ms'],
            $metric['max_ms'],
            number_format($metric['peak_memory_bytes'] / 1024 / 1024, 2),
        );
    }
}
