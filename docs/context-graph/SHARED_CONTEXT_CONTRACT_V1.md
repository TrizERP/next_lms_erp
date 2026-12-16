# Shared Context Contract — v1 (frozen)

**Status: FROZEN.** This is the published, versioned contract for K-12's `ContextObject` /
`Rejected` / `ContextAssemblyContract`, per `CONTEXT_LAYER_DESIGN.md` §5 and
`SHARED_CONTEXT_MODEL.md` §8. Field **semantics** are frozen across all three products
(K-12, G2G, Enterprise Brain); JSON **casing** stays native per product. K-12 already ships
snake_case (confirmed against `ContextObject::toArray()` and every existing test asserting
against `data.*` paths) — this document uses that casing throughout.

Versioning per `SHARED_CONTEXT_MODEL.md` §8: `context_schema_version` starts at `1`,
additive-only going forward (new optional fields only; existing fields are never removed or
renamed without a version bump). A consumer written against v1 never breaks when v2 adds a
field.

## 1. `ContextObject` field table

| Field | Type | Nullable | Caller-supplied or server-resolved | Notes |
|---|---|---|---|---|
| `context_schema_version` | int | no | server (constant) | Frozen at `1` for this document. |
| `tenant_id` | int | no | server-verified | From the already-verified `pal_auth` scope, never raw request input. |
| `user_id` | int | no | server-verified | Same source as `tenant_id`. |
| `session_id` | string | yes | caller-supplied (hint) | Descriptive only; never used for authorization. |
| `task_id` | string | yes | caller-supplied, re-validated | Must resolve to a real, tenant-scoped `ai_recommendations` row to populate the decision-context fields below; otherwise those fields stay null/empty. |
| `intent_hint` | string | yes | caller-supplied (hint) | Descriptive only; never used for authorization. |
| `role` | string | no | server-resolved | Native role (`student`/`teacher`/`admin`/…), preferring a `tbluserprofilemaster` profile name over `pal_auth`'s coarse role when resolvable. |
| `role_category` | string | yes | server-resolved | Normalized: `learner`\|`educator`\|`admin`\|`staff`. Null is never produced for a resolved role in K-12 today (every native role maps to one of the four) — documented here as nullable only because the shared schema allows it generally ("null when unmapped, never guessed"). |
| `module` | string | yes | server-resolved | From `AiContextService::resolve()`; null when no `ai_modules` row matches this route (honest, not fabricated — see `K12_IMPLEMENTATION.md`). |
| `authorization_scope` | array | no (never null) | server-computed | Empty array, not null, when there is nothing to report. |
| `entity_type` | string | yes | caller-supplied, re-authorized | Re-checked inside `ContextAssembler::assemble()`, never trusted from `$scope`. |
| `entity_id` | int\|string | yes | caller-supplied, re-authorized | Same re-authorization as `entity_type`. |
| `knowledge_refs` | array | no (never null) | server-computed | See §2 below — references only, never a copied subgraph. |
| `knowledge_graph_source` | string | yes | server-computed, **advisory only** | See §2 below. |
| `relevant_concepts` | array | yes | server-computed | **K-12 extension**, not part of the frozen core. `{id, name}` pairs, concept nodes in scope. Null (not `[]`) when no entity was requested or no map is projected. |
| `prerequisites` | array | yes | server-computed | **K-12 extension**, not part of the frozen core. `{id, name}` pairs, unmet root-blocker concepts. Null under the same conditions as `relevant_concepts`. |
| `situation` | string | yes | server-computed | Short human-readable note (e.g. "2 root prerequisite blocker(s) detected"); null when there is nothing to say. |
| `decision_id` | string | yes | server-resolved from `task_id` | Null unless `task_id` resolved to a real recommendation. |
| `decision_type` | string | yes | server-resolved | From `DecisionGate::historyFor()`'s latest decision, when one exists. |
| `evidence_refs` | array | no (never null) | server-computed | References into `ai_evidence`, bounded by `ContextAssembler::REF_LIMIT` (50). |
| `confidence` | float | yes | server-resolved | K-12 has no uniformly-calibrated confidence field; null unless `ai_recommendations.confidence` is set for the resolved decision. Never defaulted to a fake number. |
| `explanation` | string | yes | server-resolved | Latest decision's reason, falling back to the recommendation's own rationale. |
| `trace_id` | string (UUID v4) | no | server-generated | Fresh per call — never reused, never cached. |
| `assembly_timestamp` | string (ISO 8601) | no | server-generated | `now()->toIso8601String()` at assembly time. |
| `access_control_result` | string | no | server-computed | One of `granted:self`\|`granted:admin`\|`granted:teacher_scope`\|`granted:tenant_scope`\|`granted:no_entity_scope`. Never a boolean — carries *why* access was granted, for audit readability. |

## 2. Knowledge-graph provenance (Phase 1 addition)

Per-reference provenance, never a single field describing every reference uniformly:

```jsonc
"knowledge_refs": [
  { "entity_type": "concept", "id": 4821, "tenant_id": 1, "source": "neo4j_live", "verified": true }
]
```

- `source` is one of `neo4j_live` \| `sql_projection` \| `not_synced` \| `graph_unavailable`.
  **K-12 is Neo4j-only** — there is no SQL-projection fallback here, unlike Enterprise Brain —
  so in practice K-12 only ever produces `neo4j_live` (a ref that made it into `knowledge_refs`
  at all) or, at the aggregate level only (see below), `not_synced`/`graph_unavailable`.
  `sql_projection` is implemented in the vocabulary for cross-product contract consistency with
  G2G/Enterprise Brain, which do have a SQL-projection path; K-12 never emits it.
- `verified` is `true` **only** when `source === 'neo4j_live'`. This is a per-reference fact,
  never inferred from the aggregate field below.

**Note on the ref field name**: this table's entry is named `id`, not `entity_id`, inside each
`knowledge_refs`/`evidence_refs` element. The **shared, cross-product semantic name** for this
field is `entity_id` (see `SHARED_CONTEXT_MODEL.md` §2.4's `{entity_type, entity_id, tenant_id,
source, verified}` shape). K-12's shipped implementation predates this document and uses `id`;
this is a documented deviation, not a silent one — renaming it now would be a breaking change
to a contract that, per the Phase 0 audit, already has zero real consumers, but renaming
without being asked to is outside this phase's scope (behavior-preserving over cosmetic
alignment). A future version bump may rename it with a documented migration note.

`knowledge_graph_source` (top-level, aggregate, **advisory only — never authoritative**):

- `null` — no knowledge-graph lookup was attempted (the sparse/no-entity-scope call shape).
- the single shared `source` value — every ref (if any) agrees.
- `'mixed'` — the per-ref sources disagree. **`'mixed'` must never be read as verified.**
  Verification is only ever a per-ref fact (`knowledge_refs[i].verified`); a caller that needs
  to know whether specific data is verified reads the per-ref flag, never this aggregate.
- `'not_synced'` or `'graph_unavailable'` — an entity-scoped lookup WAS attempted and
  authorized, but produced zero references (K-12's realistic empty case, since there is no
  SQL-projection fallback to populate a ref from either). These two are never collapsed:
  `'not_synced'` means a clean Neo4j read genuinely found no projected map yet;
  `'graph_unavailable'` means the read itself threw (Neo4j unreachable, timeout, etc.) and was
  caught — see `LearnerContextGraphService::build()`'s `knowledge_graph.unavailable_reason` and
  `ContextAssembler::knowledgeFromResult()`/`aggregateKnowledgeSource()`.

## 3. `Rejected`

`Rejected.reason` is frozen to exactly one of:

- `unauthorized` — the caller is a known, resolvable identity but is not permitted to see this
  scope (cross-tenant, cross-student, out-of-class-scope, non-student entity denial, etc.).
- `ambiguous_scope` — `entity_type` was given without `entity_id`, or vice versa.
- `not_found` — the named entity does not resolve at all, **or** resolves to an unknown tenant.
  Deliberately indistinguishable from "exists but you can't see it" from the caller's point of
  view where that distinction would otherwise leak a record's existence (same no-403-vs-404
  discipline `PalApiAuth`/`ContextGraphController` already apply elsewhere in this codebase).

`App\Domain\SharedContext\Rejected`'s constructor already validates its `$reason` against
exactly these three values, throwing `InvalidArgumentException` for anything else — this
predates this document (see the class's own docblock); no guard needed to be added.

## 4. `ContextAssemblyContract`

```php
interface ContextAssemblyContract
{
    public function assemble(array $scope, array $hints = []): ContextObject|Rejected;
    public function historyFor(string $decisionId, array $scope = []): array;
}
```

`historyFor()`'s `$scope` parameter is an intentional, documented deviation from
`CONTEXT_LAYER_DESIGN.md` §5's literal `historyFor(decisionId)` — see the interface's own
docblock and `K12_IMPLEMENTATION.md` for the full reasoning (the real callee,
`DecisionGate::historyFor()`, requires a tenant-scoped context to enforce isolation).

## 5. Fail-closed rule for callers

Any caller that receives `Rejected(reason: unauthorized)` or `Rejected(reason: ambiguous_scope)`
must reject outright — it must never silently fall back to a broader, still-answerable request.
Only `Rejected(reason: not_found)` may fall through to whatever that caller's own baseline
(no-context) behavior already is. This is the rule `App\Domain\AI\Agents\AgentContext::
sharedContextFor()`'s callers (e.g. the `AcademicRiskAgent` pilot, see `K12_IMPLEMENTATION.md`)
apply at their own call sites — the contract itself does not enforce this (it cannot know a
caller's baseline behavior), so this is a calling convention, not a runtime guard.

## 6. Conformance

Automated in `tests/Feature/SharedContext/ContractConformanceTest.php`: every required field
present and correctly typed; nullable fields correctly null or typed; `context_schema_version
=== 1`; `Rejected`'s reason validated against exactly the three values in §3; each
`knowledge_refs[i].source` one of the four frozen values with `verified` correctly derived;
the `'mixed'` rule exercised with constructed mixed-provenance data; `trace_id` UUID-v4-shaped;
array fields are arrays (never null) even when empty.
