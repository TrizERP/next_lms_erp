<?php

namespace App\Console\Commands;

use App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset;
use App\Domain\GraphRag\Evaluation\GraphRagEvaluationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs `GraphRagEvaluationDataset::cases()` against the real Shared
 * Evidence Contract pipeline (`GraphRagEvaluationService`) and writes
 * `docs/shared-graph-rag/EVALUATION_BASELINE.md`.
 *
 *   php artisan graphrag:evaluate
 *   php artisan graphrag:evaluate --tenant=41      run against an existing institute instead of a throwaway fixture one
 *   php artisan graphrag:evaluate --format=json
 *
 * DATABASE HYGIENE — load-bearing, not incidental. This product's
 * `phpunit.xml` has no sqlite override and this command runs against the
 * same real, shared dev database (see `docs/shared-graph-rag/TEST_RESULTS.md`).
 * A console command gets no `DatabaseTransactions` trait to rely on, so this
 * command opens its own transaction around every fixture write this run
 * makes (a throwaway tenant when `--tenant` is not given, the secondary
 * cross-tenant student, the platform-wide `ai_api_keys` row, every
 * `ai_audit_logs` row the real pipeline writes along the way) and ALWAYS
 * rolls it back in a `finally` — the report is built from data read back
 * inside the transaction, before the rollback discards it, so the written
 * markdown reflects a real run even though nothing it wrote survives.
 */
class GraphRagEvaluateCommand extends Command
{
    protected $signature = 'graphrag:evaluate
        {--tenant= : Run against this existing institute id instead of a throwaway fixture tenant}
        {--format=table : table or json}';

    protected $description = 'Score the Shared Evidence Contract against the versioned GraphRag evaluation dataset (read-only; all fixture rows are rolled back)';

    public function handle(GraphRagEvaluationService $service): int
    {
        $format = (string) $this->option('format');

        if (! in_array($format, ['table', 'json'], true)) {
            $this->error('--format must be table or json.');

            return self::INVALID;
        }

        $tenantOption = $this->option('tenant');

        if ($tenantOption !== null && preg_match('/^[1-9][0-9]*$/D', (string) $tenantOption) !== 1) {
            $this->error('--tenant must be a positive integer.');

            return self::INVALID;
        }

        $report = null;

        DB::beginTransaction();

        try {
            $primaryTenantId = $tenantOption !== null
                ? (int) $tenantOption
                : $this->createTenant('GraphRag Eval Primary');

            $secondaryTenantId = $this->createTenant('GraphRag Eval Secondary');

            $report = $service->run(GraphRagEvaluationDataset::cases(), $primaryTenantId, $secondaryTenantId);
        } catch (Throwable $exception) {
            $this->error('Evaluation run failed: ' . $exception->getMessage());

            DB::rollBack();

            report($exception);

            return self::FAILURE;
        }

        DB::rollBack();

        $this->render($report, $format);
        $this->writeBaselineDoc($report);

        $this->info(sprintf(
            'Wrote docs/shared-graph-rag/EVALUATION_BASELINE.md (%d cases, %.0f%% workflow success).',
            $report['aggregate']['total_cases'],
            $report['aggregate']['workflow_success_rate'] * 100,
        ));

        return self::SUCCESS;
    }

    private function createTenant(string $label): int
    {
        return (int) DB::table('school_setup')->insertGetId([
            'SchoolName' => $label,
            'ShortCode' => 'GRE' . random_int(1000, 9999),
            'ContactPerson' => 'Evaluation Harness',
            'Mobile' => '9999999999',
            'Email' => 'graphrag-eval@example.com',
            'ReceiptHeader' => 'Eval',
            'ReceiptAddress' => 'Eval',
            'FeeEmail' => 'graphrag-eval@example.com',
            'ReceiptContact' => '9999999999',
            'SortOrder' => '1',
            'Logo' => '',
            'created_at' => now(),
        ]);
    }

    private function render(array $report, string $format): void
    {
        if ($format === 'json') {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return;
        }

        $this->info(sprintf('GraphRag evaluation dataset v%s — %d cases', $report['dataset_version'], $report['aggregate']['total_cases']));

        $this->table(
            ['id', 'type', 'layer', 'expected', 'actual', 'success', 'relevance', 'grounded'],
            array_map(static fn (array $c): array => [
                $c['id'],
                $c['caseType'],
                $c['executionLayer'],
                $c['expectedAnswerStatus'],
                $c['actualAnswerStatus'],
                $c['workflowSuccess'] ? 'yes' : 'NO',
                $c['retrievalRelevance'],
                $c['citationGroundingOk'] ? 'yes' : 'NO',
            ], $report['cases']),
        );

        $this->newLine();
        $agg = $report['aggregate'];
        $this->line(sprintf(
            'Aggregate: workflow_success_rate=%.2f%%  retrieval_relevance_avg=%.2f%%  citation_grounding_rate=%.2f%%',
            $agg['workflow_success_rate'] * 100,
            $agg['retrieval_relevance_avg'] * 100,
            $agg['citation_grounding_rate'] * 100,
        ));
    }

    private function writeBaselineDoc(array $report): void
    {
        $agg = $report['aggregate'];
        $lines = [];

        $lines[] = '# Evaluation Baseline — K-12';
        $lines[] = '';
        $lines[] = 'Generated by `php artisan graphrag:evaluate` against the real `EvidenceOrchestrator`/`EvidenceRagController`';
        $lines[] = 'pipeline (not a reimplementation — see `GraphRagEvaluationService`\'s own docblock). All fixture rows this run';
        $lines[] = 'wrote (a throwaway tenant unless `--tenant` was given, a cross-tenant student, the `ai_api_keys` row, and every';
        $lines[] = '`ai_audit_logs` row the real pipeline wrote) were rolled back in one transaction after this report was built —';
        $lines[] = 'see this command\'s own docblock. Generated at ' . now()->toIso8601String() . '.';
        $lines[] = '';
        $lines[] = '## Dataset';
        $lines[] = '';
        $lines[] = sprintf('`App\\Domain\\GraphRag\\Evaluation\\GraphRagEvaluationDataset::DATASET_VERSION` = `%s`, %d cases.', $report['dataset_version'], $agg['total_cases']);
        $lines[] = '';
        $lines[] = '## Per-case results';
        $lines[] = '';
        $lines[] = '| id | caseType | workflowCategory | executionLayer | expected | actual | workflowSuccess | retrievalRelevance | citationGroundingOk |';
        $lines[] = '|---|---|---|---|---|---|---|---|---|';

        foreach ($report['cases'] as $case) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s | %s | %.2f | %s |',
                $case['id'],
                $case['caseType'],
                $case['workflowCategory'],
                $case['executionLayer'],
                $case['expectedAnswerStatus'],
                $case['actualAnswerStatus'],
                $case['workflowSuccess'] ? 'yes' : '**NO**',
                $case['retrievalRelevance'],
                $case['citationGroundingOk'] ? 'yes' : '**NO**',
            );
        }

        $lines[] = '';
        $lines[] = '## Aggregate scores';
        $lines[] = '';
        $lines[] = sprintf('- Workflow success rate: **%.2f%%** (%d/%d cases matched their expected answer status)', $agg['workflow_success_rate'] * 100, (int) round($agg['workflow_success_rate'] * $agg['total_cases']), $agg['total_cases']);
        $lines[] = sprintf('- Retrieval relevance (avg over cases with a non-empty expectation): **%.2f%%**', $agg['retrieval_relevance_avg'] * 100);
        $lines[] = sprintf('- Citation grounding rate (real ids kept, one fabricated id dropped, per case): **%.2f%%**', $agg['citation_grounding_rate'] * 100);
        $lines[] = '';
        $lines[] = '## Proposed acceptance thresholds (pending team sign-off)';
        $lines[] = '';
        $lines[] = 'Not a CI gate today — proposed starting points only, to be revisited once this evaluation has run against';
        $lines[] = 'more than this one fixed fixture dataset:';
        $lines[] = '';
        $lines[] = '- Workflow success rate >= 95% (a single misclassified fail-closed case is a release blocker; this dataset is small enough that one miss moves the number a lot, so the raw count matters more than the percentage at this size).';
        $lines[] = '- Retrieval relevance average >= 90%.';
        $lines[] = '- Citation grounding rate == 100% (a dropped-fabrication failure here is a direct hallucination-safety regression, not a tunable quality metric).';
        $lines[] = '';
        $lines[] = '## What is NOT claimed';
        $lines[] = '';
        $lines[] = '- This is not a statistically representative sample of real queries — every case is a hand-built fixture (see';
        $lines[] = '  `GraphRagEvaluationDataset`\'s own docblock), the same convention every existing test in `tests/Feature/GraphRag/`';
        $lines[] = '  already uses.';
        $lines[] = '- `orchestrator`-layer cases never reach the generation/citation HTTP step; their `actualAnswerStatus` is a';
        $lines[] = '  retrieval-level proxy (items empty vs non-empty), not the controller\'s real `answer_status`. Which layer ran is';
        $lines[] = '  recorded per case above, never hidden behind one pass/fail bit.';
        $lines[] = '- No real AI provider was called — `http`-layer cases that reach the model step use `Http::fake()`, identical to';
        $lines[] = '  `EvidenceHttpIntegrationTest`.';
        $lines[] = '- Teacher-scope cases use a manually-constructed `McpRequestContext` with an explicit `restrictedStudentIds` list,';
        $lines[] = '  not a live `TeacherClassScopeService` class/section/subject-teacher assignment fixture — see';
        $lines[] = '  `GraphRagEvaluationDataset`\'s own docblock for why.';
        $lines[] = '- The pre-existing `GraphQueryService` K-01 `restrictedStudentIds` gap documented in `DEPENDENCY_GAPS.md` is a';
        $lines[] = '  different code path this evaluation does not call, and is not re-investigated here.';
        $lines[] = '';

        file_put_contents(base_path('docs/shared-graph-rag/EVALUATION_BASELINE.md'), implode("\n", $lines));
    }
}
