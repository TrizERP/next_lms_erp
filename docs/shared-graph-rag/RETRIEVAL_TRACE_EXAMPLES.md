# Retrieval Trace Examples — K-12

Real output, from actual `EvidenceOrchestrator::build()` and `POST /api/ai/evidence/ask` calls against seeded fixtures on this product's own shared dev database (via `DatabaseTransactions`, rolled back after each run — never production data, never hand-typed). Mirrors `hpbrain_backend`'s own `docs/shared-graph-rag/RETRIEVAL_TRACE_EXAMPLES.md` structure.

## A learning insight: curriculum content + coherence-map evidence

From `tests/Feature/GraphRag/EvidenceOrchestratorTest.php::test_document_and_coherence_evidence_are_combined_for_an_authorized_admin`: one curriculum document (real cosine-similarity match, `ContentEmbeddingService::searchChunks()`) plus a prerequisite-concept blocker and a known misconception from the PAL coherence map.

```json
{
    "items": [
        {
            "evidence_id": "doc:501:175d8df7a74b",
            "evidence_type": "document_chunk",
            "product_id": "k12",
            "tenant_id": 981714,
            "source_type": "content_master",
            "source_id": "501",
            "document_id": "501",
            "document_chunk_id": null,
            "graph_path": null,
            "evidence_content": "Fractions Explained. A fraction represents part of a whole.",
            "relevance_score": 0.81,
            "retrieval_method": "semantic",
            "authorization_checks_performed": ["tenant_scope"],
            "provenance_metadata": { "original_id": "501", "original_type": "ContentMaster", "title": "Fractions Explained" }
        },
        {
            "evidence_id": "graph:ConceptBlocker:77:10",
            "evidence_type": "graph_fact",
            "product_id": "k12",
            "tenant_id": 981714,
            "source_type": "GraphRagRetriever::contextFor",
            "source_id": "10",
            "graph_node_ids": ["77", "10"],
            "graph_path": {
                "origin": { "label": "Concept", "id": "77" },
                "steps": [
                    { "step": 0, "label": "Concept", "id": "77", "relationship": null },
                    { "step": 1, "label": "Concept", "id": "10", "relationship": "gates" }
                ]
            },
            "evidence_content": "Concept #77 is blocked by prerequisite concept \"Basic Division\" (mastery 0.20, gate 0.60, depth 1).",
            "relevance_score": 1,
            "retrieval_method": "graph_traversal",
            "authorization_checks_performed": ["tenant_scope"],
            "provenance_metadata": { "original_id": "10", "original_type": "ConceptBlocker", "concept_id": 77 }
        },
        {
            "evidence_id": "graph:Misconception:77:5",
            "evidence_type": "graph_fact",
            "product_id": "k12",
            "tenant_id": 981714,
            "source_type": "GraphRagRetriever::contextFor",
            "source_id": "5",
            "graph_path": null,
            "evidence_content": "Known misconception for concept #77: Students think the denominator grows when the fraction grows.",
            "relevance_score": 1,
            "retrieval_method": "graph_traversal",
            "authorization_checks_performed": ["tenant_scope"],
            "provenance_metadata": { "original_id": "5", "original_type": "Misconception", "concept_id": 77 }
        }
    ],
    "conflicts": [],
    "retrieval_trace_id": "b4c9d014-34c7-47b2-b25d-fcb023b458c9",
    "truncated": false,
    "truncation_reasons": []
}
```

Notes on what this shows honestly: `document_chunk`'s `relevance_score` (`0.81`) is a REAL cosine-similarity score — `ContentEmbeddingService` is genuinely embedding-backed, unlike the sibling products' keyword-only document search. `document_chunk_id` is `null` and `evidence_id`'s suffix is a content hash (`175d8df7a74b`) — no stable per-chunk id exists in this schema (the embedding JSON column holds positional chunks with no row id of their own), so the hash is a stable-within-this-request identity, never a claim of a real stored chunk id. `graph_path` is populated for the `ConceptBlocker` item (a genuine two-step walk) and left `null` for the `Misconception` item — it is a direct per-concept fact lookup, not a graph walk, so a path would be fabricated.

## Student-scope authorization (the K-01-style gap this initiative closed)

From `tests/Feature/GraphRag/EvidenceOrchestratorTest.php`:

- `test_a_student_cannot_retrieve_coherence_evidence_for_another_student`: `items: []`
- `test_a_student_can_retrieve_their_own_coherence_evidence`: `items` has 1 entry
- `test_staff_is_restricted_to_their_own_allowed_student_ids`: denied for an out-of-scope student, allowed for an in-scope one (both against the same `TeacherClassScopeService::allowedStudentIds()` real computation)
- `test_an_empty_restricted_student_ids_list_means_reaches_nobody`: `items: []` even though the student exists and the concept has real blocker data — proving an empty array is treated as "reaches nobody," never "unrestricted"
- `test_with_no_context_at_all_coherence_evidence_is_never_retrieved`: `GraphRagRetriever::contextFor()` call count = `0` — fail closed, never even attempted

## A truncated result (budget enforcement)

From `test_a_tiny_item_budget_trims_the_result_and_flags_truncation` — two documents, `GRAPH_RAG_MAX_EVIDENCE_ITEMS=1`:

```json
{ "truncated": true, "truncation_reasons": ["max_items_exceeded"] }
```
