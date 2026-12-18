# Evaluation & Integration Layer — K-12

This is the Evaluation & Integration layer built on top of the already-complete, already-tested Shared
Evidence Contract (`App\Domain\GraphRag`, documented in the other five files in this directory). Nothing
in `app/Domain/GraphRag/{EvidenceOrchestrator,RagEvidenceResult,RagEvidenceItem,RagEvidenceConflict,
EvidenceAccessGate,EvidenceBudget*,EvidenceCitationBuilder}.php`, `EvidenceRagController.php`, or
`routes/ai.php` was modified — this entire piece of work is additive: a versioned evaluation dataset, a
scoring service, two new read-only artisan commands, a new security test file, two attribute-only edits to
an existing test file, one new end-to-end test method, and CI.

## What was built

| Piece | File |
|---|---|
| Versioned evaluation dataset (10 cases) | `app/Domain/GraphRag/Evaluation/GraphRagEvaluationDataset.php` |
| Evaluation scoring service | `app/Domain/GraphRag/Evaluation/GraphRagEvaluationService.php` |
| `php artisan graphrag:evaluate` | `app/Console/Commands/GraphRagEvaluateCommand.php` |
| `php artisan graphrag:benchmark` | `app/Console/Commands/GraphRagBenchmarkCommand.php` |
| Security test suite (`#[Group('critical-security')]`) | `tests/Feature/GraphRag/EvidenceSecurityTest.php` |
| Same attribute added to 4 pre-existing isolation tests | `tests/Feature/GraphRag/EvidenceOrchestratorTest.php` |
| Dataset-driven end-to-end HTTP test | `tests/Feature/GraphRag/EvidenceHttpIntegrationTest.php` |
| CI | `.github/workflows/backend.yml` |

## Dataset summary

`GraphRagEvaluationDataset::DATASET_VERSION = '1.0.0'`, 10 cases spanning admin/teacher/student callers,
document-chunk and coherence-map evidence, and all four `caseType`s the spec named (`normal`,
`missing_data` ×2, `ambiguous_scope`, `unauthorized` ×2). Each case declares an `executionLayer`
('orchestrator' direct-call, or 'http' real round trip) — see that file's own docblock for the honest
reasoning behind that split, summarized again below.

## Evaluation results (real run, captured 2026-12-16)

```
php artisan graphrag:evaluate
```

| id | caseType | layer | expected | actual | success | relevance | grounded |
|---|---|---|---|---|---|---|---|
| admin_document_baseline | normal | http | ok | ok | yes | 1.00 | yes |
| admin_combined_document_and_coherence | normal | orchestrator | ok | ok | yes | 1.00 | yes |
| student_self_coherence | normal | orchestrator | ok | ok | yes | 1.00 | yes |
| student_cannot_access_other_student_coherence | unauthorized | orchestrator | ok_no_evidence | ok_no_evidence | yes | 1.00 | yes |
| staff_cross_tenant_student_entity_rejected | unauthorized | http | unauthorized_403 | unauthorized_403 | yes | 1.00 | yes |
| staff_in_scope_student_coherence | normal | orchestrator | ok | ok | yes | 1.00 | yes |
| staff_out_of_scope_student_coherence | unauthorized | orchestrator | ok_no_evidence | ok_no_evidence | yes | 1.00 | yes |
| missing_data_no_coherence_map_entry | missing_data | orchestrator | ok_no_evidence | ok_no_evidence | yes | 1.00 | yes |
| missing_data_nonexistent_student_falls_through | missing_data | http | ok | ok | yes | 1.00 | yes |
| ambiguous_scope_entity_type_without_entity_id | ambiguous_scope | http | ambiguous_scope_422 | ambiguous_scope_422 | yes | 1.00 | yes |

**Aggregate: workflow success rate 100%, retrieval relevance 100%, citation grounding rate 100%.**
Full detail, including the proposed (not yet signed off) acceptance thresholds, is in
`EVALUATION_BASELINE.md`, regenerated verbatim by the command above every time it is run.

## Security results (real run, captured 2026-12-16)

```
vendor/bin/phpunit --group critical-security
```

8/8 passing (25 assertions): the 4 pre-existing isolation tests in `EvidenceOrchestratorTest` that now
carry the attribute, plus all 4 new tests in `EvidenceSecurityTest`:

- SQL-injection-shaped and prompt-injection-shaped `query` strings: no SQL error, cross-tenant/cross-student
  isolation still holds, and a fake provider that tries to smuggle a fabricated citation (even one that
  echoes the injected text back) still gets it dropped by `EvidenceCitationBuilder`, never substituted.
- Stale context: the SAME caller id, same target student, two sequential `ask` calls with two different
  token claims (admin, then demoted to plain staff with no class-teacher/timetable row) — the second call's
  403 proves authorization is re-evaluated from the CURRENT request's claims every time, not reused from the
  first call. There is no caching in this path today (`McpContextResolver::resolve()` calls
  `TeacherClassScopeService::allowedStudentIds()` fresh every request; `EvidenceOrchestrator::build()` takes
  its `McpRequestContext` as a plain parameter and holds no state between calls) — this test proves that
  empirically rather than asserting it from reading the code.
- Read-only behavior: `tblstudent`/`content_master`/`school_setup`/`lms_concept` row counts are unchanged by
  a successful `ask` call; `ai_audit_logs` is the one disclosed, deliberate exception.

## Benchmark results (real run, captured 2026-12-16, 20 iterations — informational only, not a CI gate)

```
php artisan graphrag:benchmark --iterations=20
```

| metric | p50 ms | p95 ms | p99 ms | peak memory |
|---|---|---|---|---|
| `EvidenceOrchestrator::build()` (no network) | 46.5 | 444.4 | 465.1 | 76 MB |
| Full HTTP round trip (`Http::fake()`) | 258.6 | 712.8 | 970.6 | 86 MB |
| `content_master` DB read (searchChunks SQL only) | 11.9 | 47.6 | 51.9 | 86 MB |

No missing index was found on the columns checked (`content_master.sub_institute_id`,
`ai_audit_logs.event_type`) on this shared dev database as it stands today. Full numbers, the three
Performance Tuning Recommendations (a short-TTL evidence-retrieval cache modeled on this repo's own
`Cache::remember` idiom, a retry-budget config for the one model-call step, and the index-check mechanism
itself), and this metric's own scope disclosure are in `BENCHMARK_RESULTS.md`.

## A real bug found and fixed, in the harness, not in production code

Building `GraphRagEvaluationService` surfaced two genuine Laravel process-lifetime gotchas that only bite a
harness dispatching several logical "requests" through one already-booted application — never a normal web
server (one request per process) or a normal PHPUnit test (Laravel rebuilds the whole application before
every test method):

1. `Illuminate\Routing\Route::getController()` memoizes the resolved controller on the route object forever
   within one process. Without a fix, the SECOND dataset case to hit `POST /api/ai/evidence/ask` silently
   reused the FIRST case's already-built `EvidenceRagController` — including whatever
   `ContentEmbeddingService` fixture was bound when THAT instance was constructed.
2. `Illuminate\Http\Client\Factory::fake()` merges each call's stub into an ever-growing list rather than
   replacing it, and request matching takes the first non-null match — so a later case's `Http::fake()` was
   silently shadowed by an earlier case's wildcard stub, `Facade::swap()`'s dual caching (the facade's own
   static cache AND a container `instance()` binding) meaning even clearing one layer was not enough.

Both are fixed entirely inside the new harness code (`GraphRagEvaluationService::ensureRouteControllerIsNeverCachedAcrossDispatches()`/
`resetHttpFakeState()`, mirrored in `GraphRagBenchmarkCommand` and the new dataset-driven test in
`EvidenceHttpIntegrationTest`) — `EvidenceOrchestrator`, `EvidenceRagController`, and `routes/ai.php` were
never touched. Caught because the evaluation's own relevance score dropped to 90% with a visibly wrong
answer before the fix, and reads 100% with the correct, case-specific answer after it — the evaluation
layer validated itself in the course of being built.

## What is NOT claimed

- **Not a statistically representative query sample.** Every one of the 10 dataset cases is a hand-built
  fixture, the same convention every existing test in `tests/Feature/GraphRag/` already uses — this is a
  regression baseline, not a measure of real-world answer quality.
- **The proposed acceptance thresholds in `EVALUATION_BASELINE.md` are not signed off** and are not wired
  into CI as a gate. Only `vendor/bin/phpunit` (the whole suite) and `vendor/bin/phpunit --group
  critical-security` are CI gates today.
- **`orchestrator`-layer cases never reach the generation/citation HTTP step.** Their scored
  `actualAnswerStatus` is a retrieval-level proxy (items empty vs non-empty), not the controller's real
  `answer_status` — disclosed per-case via the `executionLayer` field, never collapsed into a single
  pass/fail bit.
- **Teacher-scope dataset cases use a manually-constructed `McpRequestContext`** with an explicit
  `restrictedStudentIds` list (mirroring `EvidenceOrchestratorTest`'s own convention), not a live
  `TeacherClassScopeService` class/section/subject-teacher assignment fixture.
- **No real AI provider was ever called**, in the dataset runs, the security tests, or the benchmark —
  every HTTP-layer scenario uses `Http::fake()`, identical to the existing `EvidenceHttpIntegrationTest`.
- **The benchmark's metric 3 is not the real `ContentEmbeddingService::searchChunks()`.** It replicates
  that method's SQL (same WHERE clause, same columns) because the real method also calls
  `FallbackChainModelClient::embed()`, a live, billed provider call a benchmark must never make.
- **Benchmark numbers are a single-run snapshot** on this shared dev database with empty fixture tables —
  not a load test, not a capacity plan, not tied to any SLA.
- **None of the three Performance Tuning Recommendations in `BENCHMARK_RESULTS.md` are implemented** —
  write-up only, as asked.
- **The CI workflow was authored to spec and has not been exercised by a real GitHub Actions run** — there
  is no CI runner available in this environment to validate it. `composer install`, `.env` preparation, and
  `php artisan migrate` against a cold `mysql:8.0` service container are untested in practice; this product's
  1285 existing migrations are assumed (not verified here) to build the full schema these tests need, per
  this task's own instruction to use `migrate` as the step.
- **The pre-existing `GraphQueryService` K-01 `restrictedStudentIds` gap** documented in `DEPENDENCY_GAPS.md`
  is a different code path this evaluation layer does not call, and is carried forward here, not
  re-investigated.
- **The pre-existing `tests/Feature/BrainFoundationCreationTest.php` class-discovery warning** (present in
  every PHPUnit run across this whole `tests/Feature` suite, confirmed via `git log` to predate this work)
  is unrelated to GraphRag and was left untouched.
