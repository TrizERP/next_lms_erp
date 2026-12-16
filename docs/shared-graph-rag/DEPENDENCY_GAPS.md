# Dependency Gaps — K-12

Honest statuses only — nothing here is marked COMPLETE without code, test, and (where applicable) live-HTTP evidence.

## What is genuinely COMPLETE

- Shared Evidence Contract (`RagEvidenceItem`/`RagEvidenceResult`/`RagEvidenceConflict`), `EvidenceOrchestrator` (wrapping unmodified `ContentEmbeddingService`/`GraphRagRetriever`), `EvidenceCitationBuilder`, `EvidenceAccessGate`, `EvidenceBudget*` — implemented, unit- and integration-tested.
- `POST /api/ai/evidence/ask`, wired through `ContextAssembler` (fail-closed) and `AiModelClientFactory` (the real provider-control layer).
- A genuine authorization gap closed: `GraphRagRetriever::contextFor()` had no caller-scope check of its own; `EvidenceOrchestrator` now performs self/admin/teacher-scope authorization before ever calling it for a named student — see `SECURITY_AND_PERMISSION_VALIDATION.md`.
- Full HTTP round-trip verification with a deterministic test provider (`Http::fake()`, no production provider code touched) — `EvidenceHttpIntegrationTest`, 4 tests.
- 28/28 tests passing in `tests/Feature/GraphRag/` (100 assertions), run against this product's real shared dev database via `DatabaseTransactions` with verified zero leftover rows. See `TEST_RESULTS.md`.

## What is explicitly NOT done, and why

| Gap | Status | Why not addressed |
|---|---|---|
| A live role-category rule in `EvidenceAccessGate` | **NOT SHIPPED — audited, found unnecessary today** | `ContentEmbeddingService`'s student/staff content split plus the new student-scope authorization already cover the identifiable sensitivity. |
| `GraphQueryService`'s own K-01 gap (decentralized ontology path) | **PRE-EXISTING, UNRELATED, NOT TOUCHED** | `GraphQueryService::expandIncomingViaGraph()`/`expandViaGraph()` carry their own `NOT YET ENFORCED HERE: McpRequestContext::$restrictedStudentIds (K-01)` docblock comments — a separate, already-documented gap in a different code path this initiative does not call. |
| Keyword-only `DocumentSearchService` as an alternative to `ContentEmbeddingService` | **NOT WIRED** | `EvidenceOrchestrator` uses only the embedding-backed `ContentEmbeddingService::searchChunks()` for document evidence — a deliberate choice (real relevance scores, consistent with the sibling products' retrieval quality), not an oversight. |
| A live AI provider round trip (real Gemini, not `Http::fake()`) | **NOT EXERCISED, DELIBERATELY** | Same reasoning as G2G's `DEPENDENCY_GAPS.md` — a deterministic test provider is what was asked for; the HTTP-layer wiring itself (`AiModelClientFactory`, `AiConfigurationResolver`, `GeminiClient`) is real and unmodified. |
| Cross-product (G2G/EB) evidence in one answer | **NOT IMPLEMENTED, OUT OF SCOPE** | Each product's Evidence Contract is hand-copied and in-process, per `docs/context-graph/CONTEXT_LAYER_DESIGN.md`'s own precedent. |

## Test-infrastructure note (disclosed, not a code gap)

This product's `phpunit.xml` has no sqlite override — the suite runs against the real, shared dev database. All new tests use `DatabaseTransactions` and seed with `random_int()`-ranged ids; verified via direct queries after each run that zero rows (`ai_api_keys`, `school_setup`) were left behind.
