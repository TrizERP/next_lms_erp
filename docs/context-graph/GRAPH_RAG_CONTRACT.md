# Graph/RAG Integration Point (informational — not a redesign)

**Status: documentation only.** `App\Domain\AI\Evidence\EvidenceItem` and `EvidenceStore` are
**unmodified** by this work. This note describes how they *could* optionally consume a `ContextObject`'s
`knowledgeRefs`/`relevantConcepts` later, to scope retrieval — nothing here is wired up, and nothing here
proposes changing either class's current behavior or callers.

## Why this is worth writing down now

`ContextAssembler::assemble()` (`app/Domain/SharedContext/ContextAssembler.php`) already produces, for a
`student` entity, a bounded, tenant-scoped, reference-only list of concept ids (`knowledgeRefs`) and their
names (`relevantConcepts`), read from `ContextGraphResolver::forSubject()`'s existing output — the same
coherence-map data `LearnerContextGraphService` already assembles, not a new read. `RAG_GRAPHRAG_INTEGRATION.md`
(Phase 6 of this initiative) already audited this estate's RAG/GraphRAG surface and found prompt-injection
defense solid and citation handling adequate for K-12. The one thing that audit did not need to cover —
because `ContextObject` didn't exist yet — is whether a future retrieval step could use it to *narrow* what
it reads, rather than reading a whole subject's evidence.

## The integration point, precisely

`EvidenceStore::forSubject(string $subjectEntityKey, int|string $subjectId, McpRequestContext $context, ?string $kind = null, int $limit = 50): array`
already takes a `$kind` filter and a `$limit`. A caller that already has a `ContextObject` for the same
subject could, **optionally, additively**:

1. Pass `$context->knowledgeRefs`' concept ids as an additional filter if/when `ai_evidence` ever gains a
   concept-level column (it does not today — evidence is keyed on `subject_entity_key`/`subject_id`, not
   concept). Until then, there is nothing to filter by at the evidence-store layer, and this row is purely
   speculative.
2. Use `$context->relevantConcepts`/`prerequisites` (names, not ids) to narrow a *prompt*, not a database
   query — e.g. an evidence-grounded answer that only discusses the concepts `ContextObject` already says
   are in scope for this task, rather than every concept in the subject. This is a prompt-construction
   choice made by whatever calls `EvidenceStore::forSubject()` today (outside this class), not a change to
   `EvidenceStore` itself.
3. Use `$context->accessControlResult`/`$context->authorizationScope` as a cheap pre-check before even
   calling `EvidenceStore` — if `ContextAssembler` already rejected the scope, there is no reason for a
   caller to attempt a RAG read at all. This is the one use that requires no change anywhere: a caller
   checks `Rejected` first, same as it should already be doing.

## Why not implemented now

- No `ai_evidence` schema change is in scope anywhere in this initiative (`SHARED_CONTEXT_MODEL.md` §7.4:
  "No changes proposed to ... existing RAG/GraphRAG behavior"). Adding a concept-level filter column would
  be exactly that kind of change, and is explicitly out of scope without its own separate approval.
- `EvidenceStore`/`EvidenceItem` have existing callers today (`AgentContext`, `RecommendationDrafter`, the
  explanation pipeline per `RAG_GRAPHRAG_INTEGRATION.md`) that this work must not alter behavior for —
  `CONTEXT_LAYER_DESIGN.md` §1 lists `EventRecorder`/`AiAuditLogger`/etc. as classes that "keep their
  names, their call sites, their tables," and the same caution applies here even though `EvidenceStore`
  isn't named explicitly in that list.
- `ContextObject`'s `knowledgeRefs` is intentionally bounded (50 refs, `ContextAssembler::REF_LIMIT`) and
  references-only (entity key + id + tenant, per `SHARED_CONTEXT_MODEL.md` §2.4's explicit design
  decision) — exactly the shape a future retrieval-scoping consumer would want, which is why this note
  exists now, before any such consumer is written, rather than being discovered later as a mismatch.

## If this is picked up later

Whoever wires this should re-read `RAG_GRAPHRAG_INTEGRATION.md` first (the 9-property audit) and confirm
the 2 properties it logged as needing follow-up (EB's citation-verification wiring; G2G's
`GraphRagRetriever` structural tenant fix) are unaffected — this K-12-only, read-only addition does not
touch either. Any actual code change to `EvidenceItem`/`EvidenceStore` to support concept-level filtering
would itself need the schema-change approval `SHARED_CONTEXT_MODEL.md` §7 reserves for Gate 3+-style
sign-off, same as this initiative's other additive-column proposals.
