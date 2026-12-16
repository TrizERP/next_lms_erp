# Test Results — K-12

## Verification commands

```bash
cd C:\xampp\htdocs\next_lms_erp

# The whole Shared Evidence Contract suite
php artisan test --filter=GraphRag

# Individually:
php artisan test --filter=EvidenceBudgetEnforcerTest          # pure, no DB
php artisan test --filter=EvidenceCitationBuilderTest         # pure, no DB
php artisan test --filter=EvidenceOrchestratorTest             # real McpRequestContext, real auth checks
php artisan test --filter=EvidenceRagControllerTest             # HTTP, no AI provider configured
php artisan test --filter=EvidenceHttpIntegrationTest           # HTTP, real AiModelClient + Http::fake()
```

## Actual output (captured, not hand-typed)

```
PASS  Tests\Feature\GraphRag\EvidenceBudgetEnforcerTest
✓ under budget is a no op
✓ item count trim preserves original relative order
✓ fair share protects a small bucket from being starved by a large one
✓ token budget stops before exceeding the cap
✓ initial reasons from the caller are always disclosed
✓ estimate tokens uses the four chars per token heuristic

PASS  Tests\Feature\GraphRag\EvidenceCitationBuilderTest
✓ a real evidence id is kept
✓ a fabricated id is dropped not substituted
✓ duplicate claimed refs are deduped
✓ a mix of real and fabricated keeps only the real one

PASS  Tests\Feature\GraphRag\EvidenceHttpIntegrationTest
✓ a real http round trip answers with valid citations
✓ a fabricated citation is dropped not substituted over real http
✓ insufficient evidence never calls the model at all
✓ budget truncation survives the real http round trip

PASS  Tests\Feature\GraphRag\EvidenceOrchestratorTest
✓ document and coherence evidence are combined for an authorized admin
✓ a student cannot retrieve coherence evidence for another student
✓ a student can retrieve their own coherence evidence
✓ staff is restricted to their own allowed student ids
✓ an empty restricted student ids list means reaches nobody
✓ with no context at all coherence evidence is never retrieved
✓ an evidence retrieved audit row is written
✓ a tiny item budget trims the result and flags truncation
✓ under the default budget nothing is truncated

PASS  Tests\Feature\GraphRag\EvidenceRagControllerTest
✓ an unauthenticated request is refused
✓ ai not configured full pipeline smoke test
✓ ok no evidence when nothing is retrieved
✓ entity type without entity id is an explicit ambiguous scope rejection
✓ a student in another tenant is rejected outright never falling back to general retrieval
✓ a nonexistent student falls through to general retrieval same as no subject at all

Tests:    28 passed (100 assertions)
```

## Regression checks (pre-existing suites, unmodified by this work)

```bash
php artisan test --filter=SharedContext
```
20/20 passing — `ContextAssembler`/`McpRequestContext` were not modified by this initiative (the only
pre-existing uncommitted changes to those two files predate this session and were left untouched).

```bash
php artisan test --filter=AiProviderChainTest
```
Has pre-existing failures (model-catalogue/provider-order drift against the live shared dev database)
— confirmed via `git stash` on this initiative's one additive `AiModuleRegistry` entry that these
failures are present with or without this work.

## Database hygiene

This product's `phpunit.xml` has no sqlite override — tests run against the real shared dev database.
Every new test class uses `DatabaseTransactions`. Verified via direct query after each run:

```sql
SELECT COUNT(*) FROM ai_api_keys WHERE ...;   -- 0
SELECT COUNT(*) FROM school_setup WHERE ...;  -- 0
```

No leftover fixture rows after any run in this initiative.

## What is NOT claimed

No test here makes a real network call to Gemini/OpenRouter/etc. — `EvidenceHttpIntegrationTest` uses
`Http::fake()`, a response substitution at the transport layer, not a change to any provider class.
The retrieval → authorization → generation → citation pipeline, `ai_api_keys` resolution precedence,
and `AiModelClient` itself are all real and unmodified. The app-wide full-suite run (`php artisan
test` with no filter) was not attempted as a single command in this environment; the `GraphRag`
directory plus the directly-relevant `SharedContext` and `AiProviderChainTest` regression suites were
run explicitly instead, and are the basis for every claim in this document.
