# Deliverable 1 of 8 — K-12 & G2G Knowledge Graph Architecture Audit

Audit window: 2026-12-07 (prior session) + 2026-12-08 (this session, live-verification continuation). Read-only throughout both sessions — every live check was `SELECT`/`SHOW`/`MATCH`/`RETURN`/`information_schema`; no writes, no migrations, no Neo4j/SQL mutations. This document consolidates `00-architecture-and-module-mapping.md` §0–2 (2026-12-07) with fresh 2026-12-08 live confirmation and is the first of the eight named deliverables in the audit brief. Companion documents: `02-module-node-relationship-mapping.md`, `07-prioritized-gap-register.md`, `08-final-baseline-report.md`.

Confidence legend (used throughout this document series): **VERIFIED** (read the current code or ran a live read-only check and confirmed the claim) · **PARTIALLY VERIFIED** (code/evidence is consistent with the claim but one link wasn't independently confirmed) · **NOT VERIFIED / MISSING** (a doc or prior claim asserts something; current evidence doesn't show it or contradicts it) · **BLOCKED** (verification needs a write operation or access not available read-only).

---

## 0. Cross-Product Summary — read this first

**There is no single Knowledge Graph spanning K-12 and G2G.** They are two fully independent products, each with its own Neo4j instance, same host (`dev.triz.co.in`), different Bolt ports — K-12 on `7688`, G2G on `7687`. **VERIFIED**: `hp_erp/config/neo4j.php:10-13` documents this explicitly; `Neo4jTargetGuard.php` + `Neo4jService.php:14-26` enforce it in code (G2G's only Neo4j client constructor refuses to connect to K-12's port). `hp_erp/.env` carries a dead, unused `NEO4J_LMS_*` block pointed at K-12's port with zero code references (grep-confirmed) — hygiene finding, not an active leak (gap register G-06).

**The one documented cross-product bridge is real code, mid-deployment, not yet functional.** K-12's `G2GCompetencyGraphClient` + `EbIdentityLinkClient` and G2G's `RequireServiceToken` + `ResolvesCompetencyContext` are both genuine, tenant-scoped, non-stub implementations — **VERIFIED** by direct code read and a real unauthenticated HTTP round-trip (`401 Token not provided`, confirming the endpoint and guard both run). But the three MySQL migrations the G2G side depends on (`service_accounts`, `service_account_institutes`, `service_account_call_log`) are dated 2026-12-07 and had not been run on `hp_erp` as of the prior session; no credentials are configured on either side. `git status` on both repos shows uncommitted changes to exactly these files, and peer agent sessions were observed working the adjacent Enterprise Brain side of this same bridge — this reads as active, in-progress work elsewhere, not an abandoned feature (CP-01/CP-02, detailed in `04-api-assessment-and-contracts.md`).

**Both products independently arrived at the same architectural smell**: more than one graph-write pipeline feeds a single Neo4j instance, and the newer, better-governed pipeline coexists with an older, ungoverned one it cannot see or clean up. Systemic pattern, not a one-off bug in either codebase. See §1.4/§2.1 below and the full writer inventory in `02-module-node-relationship-mapping.md`.

**Both products' sync pipelines are confirmed down right now, not just "historically at risk."** This is the single most consequential fact in this audit series and is covered at the top of `07-prioritized-gap-register.md` and `08-final-baseline-report.md` rather than repeated in full here — summary: K-12's `neo4j:drain` consumer has processed nothing since 2026-12-05 16:43:46 (21,732 rows pending as of 2026-12-08); G2G's `g2g:graph-drain` consumer has processed nothing since 2026-12-04 11:31:42 (691 rows pending and growing as of 2026-12-08, confirmed **new this session** — the 2026-12-07 pass did not catch this on the G2G side). Both **VERIFIED** live, 2026-12-08.

**Cross-product identity linkage** (`cross_product_identity_links`, code in sibling repo `hpbrain_backend`, table physically in `hp_erp`'s MySQL schema) links the same real person's SQL row across K-12/G2G/Enterprise Brain by email match. Unrelated to graph sync, out of scope here — noted only so it isn't conflated with the CP-01/CP-02 bridge above.

---

## 1. K-12 (`next_lms_erp` backend + `lms_k12` frontend)

### 1.1 Backend architecture — VERIFIED

Two deliberately separate API layers, plus a third, less-integrated one:

- **Centralized KG**: `App\Domain\KnowledgeGraph\GraphModuleBrowser` (1,517 lines) + `App\Http\Controllers\AI\GraphBrowserController`, routes under `/api/ai/knowledge-graph/browser/*` (`routes/ai.php:482-515`). Pure Neo4j, no SQL fallback. Modules → submodules → live sample graph, plus `search`, `path` (bounded shortest-path, depth capped 1–6), `node/{label}/{id}` (paginated relationships, `relationship_limit` capped 100), `organization/staff-graph`.
- **Decentralized/hybrid KG**: `App\Http\Controllers\AI\OntologyController` (`routes/ai.php:467-473`), backed by `App\Domain\Ontology\OntologyRegistry` (SQL, `ontology_entities`/`ontology_relationships`) + `App\Domain\KnowledgeGraph\GraphQueryService` (982 lines, Neo4j). Bounded via `TraversalSpec` (`max_depth` 1–6, `limit` 1–200, hard-enforced). `OntologyViewResolver` chains on top for module-tab consumption.
- **Context Graph**: `GET /api/pal/context-graph/{learnerId}` → `LearnerContextGraphService` (379 lines). Not primarily a Neo4j service — 3 of its 4 "layers" (User Context, Learning Activities, Historical Trajectory) are plain MySQL; only Layer C ("Prerequisite Graph") hits Neo4j, delegating to `CoherenceMapRepository` — distinct from `app/pal/new/coherence-map`'s parallel MariaDB implementation of a similar question.

### 1.2 Node labels & relationship types — VERIFIED

Authoritative whitelist: `app/Services/Graph/GraphSchema.php:50-313` (`LABELS`, ~116 entries) and `:326-463` (`RELATIONSHIPS`, ~150 types). Both guarded by `assertLabel()`/`assertRelationship()` (`:546-563`), which throw on anything unknown — this is what makes label/relationship-type interpolation into Cypher safe (Neo4j can't parameterize those positions). Family grouping lives in `app/Services/Graph/GraphVocabulary.php:34-237`, with an anti-drift guard (`assertComplete()`) that throws if `GraphSchema` ever gains a label this file hasn't categorized. Full family table and 2026-12-08 live index/constraint confirmation are in `02-module-node-relationship-mapping.md` and `05-index-constraints-synchronization-audit.md`.

### 1.3 SQL source tables & join keys — VERIFIED (curriculum/exam/fees); PARTIALLY VERIFIED (PAL mastery)

Full per-table map (source table → label → join key → stability) is in `02-module-node-relationship-mapping.md`. Headline items:

- `lms_concept` has no `lesson_id` column — `(:Lesson)-[:COVERS]->(:Concept)` can never populate from live data (9 static edges only); `chapter_id → HAS_CONCEPT` is the only working join. **Re-confirmed live 2026-12-08**: 9,041 live `HAS_CONCEPT` edges vs. 9 live `COVERS` edges.
- `content_master` → `chapter_master` is a permanent, confirmed-unrecoverable join gap: 26,155 of 30,787 rows (≈85%) carry a `chapter_id` from a since-renumbered id space with no legacy-id column to recover it (confirmed permanent as of 2026-10-28).
- `pal_concept_mastery`'s `concept_ref_id` column **VERIFIED** to exist (`bigint(20) unsigned`, live `SHOW COLUMNS` check, 2026-12-07) — upgraded from the original "no migration file" concern, though no FK constraint contractually guarantees its target table.

### 1.4 Sync pipelines — VERIFIED architecture; outage detail in `05`/`07`/`08`

- **Outbox/Drain** (`GraphOutbox.php` + `GraphDrain.php`, 914 lines): idempotent (`MERGE` on the label's unique property), batch 750 on the scheduled run, "fair-share" row selection across tables, per-row retry to 5 then `FAILED`, `FOR UPDATE SKIP LOCKED` row claiming. Scheduled `neo4j:drain --limit=750` every minute with `withoutOverlapping(5)`. **Currently not running** — see `07`/`08`.
- **Drift detection**: `neo4j:reconcile --limit=2000 --fix` scheduled daily at 02:30 — compares MariaDB row-by-row against Neo4j rather than trusting pipeline status. Its read-only mode (no `--fix`) was run live this session; results in `03-graph-data-validation-report.md`.
- **Coherence projections** (`CoherenceGraphProjection.php`, 2,139 lines): inline push on every answer + 5-minute safety-net sweep + nightly Kernel closure. Idempotent.
- **Two independent master switches**: `writes_enabled` (legacy writer routes, default **false**) vs. `sync_enabled` (live App\Services\Graph projections, default **true**).
- **At least 9 other mechanisms** can write to this same Neo4j instance beyond Outbox/Drain and Coherence (`neo4j:load`, `neo4j:cypher`, CAI-CORE seeding, framework seeding, `neo4j:copy-lms-pal`, gated legacy helpers, `ULUGraphService`) — full inventory with "still invoked?" verdict for each in `02-module-node-relationship-mapping.md`.

### 1.5 API endpoints, tenant isolation, injection safety — VERIFIED, with findings

- **Centralized Explorer** (`GraphModuleBrowser`): tenant filtering via bound Cypher parameter, fail-closed since the 2026-12-01 fix (`($tenantId IS NULL OR n.sub_institute_id = $tenantId)`, `NULL` reachable only via explicit super-admin path). Role-based filtering via `TeacherClassScopeService::allowedStudentIds()`. Re-verified this round, method-by-method, across all 11 public actions of `GraphBrowserController`/`GraphModuleBrowser` — every data-returning action threads both tenant scope and `restrictedStudentIds()`; every metadata-only action correctly omits it. **Conclusion: the centralized side has no gaps.**
- **Decentralized/Ontology path** (`GraphQueryService`): tenant filtering present (same fail-closed pattern), but **no class-scope narrowing** — a staff JWT that passes the tenant gate can query any student in the institute, while the identical data reached via the centralized Explorer is narrowed to the teacher's own classes. Root cause traced to `McpRequestContext` itself having no field for a restricted-student-id list — not a one-line `GraphQueryService` fix. Full root-cause trace and fix design in `04-api-assessment-and-contracts.md` (K-01).
- **Context Graph** (`LearnerContextGraphService`): the most rigorously tenant/role-scoped endpoint found in either product — enforced via `PalApiAuth` middleware.
- **No endpoint found with zero tenant filtering** on the K-12 backend.

### 1.6 Frontend (`lms_k12`) — VERIFIED

At least 7 differently-backed "graph" features exist, most NOT part of the Neo4j `GraphModuleBrowser` system:

| Feature | Backend | Part of shared Neo4j KG system? |
|---|---|---|
| `/ai/knowledge-graph` (Centralized Explorer) | `GraphModuleBrowser` (Neo4j) | Yes |
| Per-module "Knowledge Graph" tab | `GraphModuleBrowser` first, `ai_ontology_views`/`GraphQueryService` fallback | Yes |
| `/organization-management/knowledge-graph` "Organization graph" tab | Own legacy SQL-backed API | **No** — renders as a second, undeduplicated graph tab alongside the real Explorer tab (gap register K-04) |
| `app/pal/learning-intelligence/knowledge-graph` | MariaDB Coherence Map + PAL ESO engine | No |
| `app/pal/journey/_components/KnowledgeGraphPanel.tsx` | PAL ESO engine only | No |
| `app/pal/new/_components/KnowledgeGraphView.tsx` | New PAL's own extracted prerequisite data, hand-drawn SVG | No |
| `app/enterprise-brain/knowledge/graph` "Graph Explorer" | Enterprise Brain's own SQL foreign-key walker | No |

Shared component library (`app/_components/graph/*`, 16 files) has real dead code (`GraphCanvas.tsx`, `TypeLegend.tsx`, `ModuleCardGrid.tsx`, `StackedModuleCardGrid.tsx` — zero importers, confirmed by grep — gap register K-05). Decentralized tab resolution order (`ModuleKnowledgeGraph.tsx`): try a `GraphSchema` submodule/module label match → fall back to a curated `ai_ontology_views` row (only `teach_learn` has a confirmed curated row).

---

## 2. G2G (`hp_erp` backend + `g2gv0` frontend)

### 2.1 Backend architecture — VERIFIED

**Two parallel graph-write pipelines feed the same Neo4j instance** (`bolt://dev.triz.co.in:7687`):

- **Pipeline A — legacy, event-sourced**: `app/Services/Events/Neo4jProjector.php` (1,196 lines), driven by `g2g_event`/`g2g_event_delivery`. Writes **bare, untagged** nodes (`:JobRole`, `:Department`, `:Person`, `:Competency`, `:KasbaItem`, etc.) — no `:G2gNode` tag, no `uid`, no `sub_institute_id` property. 13 labels, 17 relationship types.
- **Pipeline B — canonical, outbox-based**: `app/Services/Graph/G2gGraphProjector.php` (529 lines), driven by `g2g_graph_outbox` (144 MySQL triggers across 48 tables). Writes `:G2gNode`-tagged nodes with a deterministic `uid` (`g2g:<Label>:<sub_institute_id>:<pk>`) and a real `sub_institute_id` property on every node. `GraphSchema.php` (1,013 lines): 37 node tables + 11 edge tables, 32 labels across 6 families (organization, people, competency, talent, sales_crm_gtm, agentic_ai).

Both are live today; which one a given API reads depends on when that endpoint was built.

**2026-12-08 live addition**: `SHOW CONSTRAINTS` confirms Pipeline A's bare labels also carry real DB-level uniqueness constraints on their business keys (`jobrole_jobRoleId_unique`, `department_deptId_unique`, `organization_orgId_unique`, `student_stuId_unique`, `kasba_kasbaId_unique`, `knowledge_knowledgeId_unique`, `ability_abilityId_unique`, `attitude_attitudeId_unique`, `behaviour_behaviourId_unique`, `skill_name_unique`) — a nuance on the prior framing of Pipeline A as having "no merge-key concept": it has no `uid` scheme, but its MERGE target keys are DB-enforced unique, same as Pipeline B's. Full index/constraint listing in `05-index-constraints-synchronization-audit.md`.

### 2.2 SQL source tables & merge keys — VERIFIED

Full per-table map (37 node tables, 11 edge tables, `uid` scheme, tenant-resolution rules, sensitive-field exclusions) is in `02-module-node-relationship-mapping.md`, sourced from `hp_erp/docs/knowledge-graph-architecture-and-model.md` and cross-checked against `GraphSchema.php` and today's live reconcile run. Pipeline B's `uid` is the real merge key — `GraphSchema::key()` hard-codes every `:G2gNode` merge on `uid`, never a per-label natural key. Pipeline A merges on bare business-key properties (`jobRoleId`, `deptId`, `orgId`, `personId`) with no tenant stamp.

### 2.3 Sync pipelines — VERIFIED architecture; outage detail in `05`/`07`/`08`

| | Pipeline A | Pipeline B |
|---|---|---|
| Trigger | `events:project`, every 5 min | `g2g:graph-drain`, every minute |
| Idempotency | LEFT JOIN against delivery ledger | `SELECT...FOR UPDATE` claim-and-flip, no `SKIP LOCKED` (deliberate MariaDB 10.1 compatibility) |
| Batch size | 500 | 500 (config default) |
| Retry | per-event try/catch | exponential backoff `10·2^min(attempts,5)` capped 300s, dead-letter after 5 |
| Backfill | `graph:catch-up`/`graph:backfill-org-structure` — not scheduled | `g2g:graph-backfill` — resumable, checkpointed, safe-by-default |
| Drift check | — | `g2g:graph-reconcile` — read-only SQL-vs-Neo4j count comparison, run live this session, see `03` |

**Live status, 2026-12-08**: the Pipeline B drain consumer has not processed a row since 2026-12-04 11:31:42 — see `07-prioritized-gap-register.md` for full evidence. This mirrors K-12's already-known K-10 finding and was not caught by the 2026-12-07 pass.

### 2.4 API endpoints, tenant isolation, injection safety — VERIFIED, with findings

**Pipeline-B-only readers (canonical, strongest implementation found across either product)**: `GraphModuleBrowser.php` (776 lines) + `GraphBrowserController.php` — every Cypher match is `:G2gNode:<Label>`, never a bare label. Bounded multi-hop traversal (depth capped 6, node cap 60), parameterized throughout, tenant filtering `WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId)`.

**Pipeline-A readers, still live today — 6 endpoints, not 5**: `JobRoleGraphController`, `DepartmentGraphController`, `OrganizationGraphController`, `SkillHeatmapController::drillGraph()`, `MobilityTransferController::departmentSkillImpact()`, and `ReportingLineController::graph()` (the 6th, found only on the continuation pass — missed by the first controller-name-based search). All six read untagged, non-tenant-stamped nodes; all six now carry an explicit SQL-side ownership re-check — but each was independently reinvented, with no shared middleware/trait, and only 2 of 6 have automated regression tests. Full security matrix in `04-api-assessment-and-contracts.md`.

**Dead code, confirmed**: `Neo4jService::createNode()`/`createRelationship()` — zero call sites anywhere in the codebase, reconfirmed this round.

### 2.5 Frontend (`g2gv0`) — VERIFIED

Mirrors the backend's split: a bespoke "Capability Explorer" component (`cm-taxonomy-ontology.tsx`) hits only `JobRoleGraphController::show()` (Pipeline A) and isn't part of the shared `components/knowledge-graph/` system. The real KG/CG pages (`/ai/knowledge-graph`, `/ai/context-graph`, `/platform-services/decentralized-knowledge-graph`) all read Pipeline B exclusively via `GraphModuleBrowser`. Client transport (`lib/intelligence/client.ts`) never sends a tenant id as a body/query param by design — tenant resolved server-side from the Sanctum token. "Decentralized" KG coverage is real but cosmetically decentralized — the page's own docblock says so.

---

## 3. What this document does not cover

Full node/relationship inventories → `02`. Live data validation (reconcile output, orphan-node attribution) → `03`. API contract details and the security matrix → `04`. Index/constraint listings and sync-outage evidence → `05`. Live path-level tests → `06`. Every finding with severity → `07`. Executive summary and phase coverage → `08`.
