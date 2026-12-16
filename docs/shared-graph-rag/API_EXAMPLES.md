# API Examples — K-12

`POST /api/ai/evidence/ask`, behind the same `McpAuth`/`McpRateLimit`/`McpContextHydrator` stack every `/api/ai/*` route uses. Real captures from `tests/Feature/GraphRag/EvidenceHttpIntegrationTest.php`, run through the REAL `AiModelClientFactory`/`GeminiClient` with `Http::fake()` intercepting the one outbound call (no provider code changed).

## Request

```json
{ "query": "fractions" }
```

## Response — evidence found and validly cited

From `test_a_real_http_round_trip_answers_with_valid_citations`:

```json
{
    "success": true,
    "message": "Answered from retrieved evidence.",
    "data": {
        "query": "fractions",
        "documents_found": 1,
        "answer": "A fraction is part of a whole.",
        "answer_status": "ok",
        "sources": [
            { "id": "doc:501:175d8df7a74b", "type": "ContentMaster", "score": 0.81, "excerpt": "Fractions Explained. A fraction represents part of a whole." }
        ],
        "truncated": false,
        "truncation_reasons": [],
        "conflicts": [],
        "retrieval_trace_id": "bf5472cd-cc88-4619-ba30-7b2b04fdcf32"
    },
    "errors": null
}
```

Verified via `Http::assertSent()` that the actual outbound request body contained the real (content-hashed) evidence id and the document's title — the model was genuinely shown this evidence.

## Response — a fabricated citation is dropped, not substituted

From `test_a_fabricated_citation_is_dropped_not_substituted_over_real_http`:

```json
{ "answer_status": "ok", "sources": [] }
```

## Response — insufficient evidence (no model call made)

From `test_insufficient_evidence_never_calls_the_model_at_all`, confirmed via `Http::assertNothingSent()`:

```json
{ "query": "no-such-term-anywhere", "documents_found": 0, "answer": null, "answer_status": "ok_no_evidence" }
```

## Response — budget truncation before generation

From `test_budget_truncation_survives_the_real_http_round_trip` — two documents, `GRAPH_RAG_MAX_EVIDENCE_ITEMS=1`; the (faked) model tried to cite both the surviving id and a trimmed-away one:

```json
{ "documents_found": 1, "truncated": true, "truncation_reasons": ["max_items_exceeded"], "sources": [{ "...": "only the surviving item's id" }] }
```

## Response — ambiguous/unauthorized subject (fail-closed)

From `EvidenceRagControllerTest`:

```json
// entity_type without entity_id → HTTP 422
{ "success": false, "message": "entity_type and entity_id must both be given, or neither.", "data": null, "errors": null }

// a student in another tenant, caller is staff (not admin — see SECURITY_AND_PERMISSION_VALIDATION.md §1) → HTTP 403
{ "success": false, "message": "You do not have access to this subject.", "data": null, "errors": null }
```
