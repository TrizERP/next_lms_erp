# K-12 & G2G Knowledge Graph — Architecture Audit & Module-Wise Mapping

Audit date: 2026-12-07. Read-only code audit (no writes, no migrations, no live-DB mutation). Method: direct code reading by four parallel research passes (K-12 backend, K-12 frontend, G2G backend, G2G frontend), cross-checked against existing internal audit docs rather than trusting them. Every claim below is tagged VERIFIED / PARTIALLY VERIFIED / NOT VERIFIED / MISSING / BLOCKED and cites `file:line`. This is Phase 1 + Phase 6 deliverables #1–#2 of the audit brief.

This is one of a set of documents. See also `01-gap-register.md` (prioritized findings with severity) and `02-baseline-report.md` (executive summary, phase coverage, what's still outstanding).

---

## 0. Cross-Product Summary (read this first)

**There is no single Knowledge Graph spanning K-12 and G2G.** They are two fully independent products, each with its own Neo4j instance, on the same host (`dev.triz.co.in`) but different Bolt ports — K-12 on `7688`, G2G on `7687`. VERIFIED: `hp_erp/config/neo4j.php:10-13` documents this explicitly, and `hp_erp/app/Services/Graph/Neo4jTargetGuard.php` + `Neo4jService.php:14-26` enforce it in code (G2G's only Neo4j client constructor refuses to connect to K-12's port). `hp_erp/.env` has a dead, unused `NEO4J_LMS_*` config block pointed at K-12's port — zero code references anywhere (grep-confirmed) — a hygiene finding, not an active leak.

**The one documented cross-product bridge doesn't work on either end.** `next_lms_erp`'s `App\Services\Integrations\G2GCompetencyGraphClient` has no configured credentials (`G2G_API_BASE_URL`/`G2G_API_TOKEN` unset). VERIFIED (new, this pass): `hp_erp` has **no receiving endpoint at all** for it — repo-wide grep for `G2GCompetencyGraphClient`/`CompetencyGraphClient`/`g2g-competency` returns zero matches. The bridge is unbuilt on the receiving side, not just unconfigured on the calling side.

**Both products independently arrived at the same architectural smell**: two (or three) parallel graph-write pipelines feeding one Neo4j instance, where one pipeline is cleanly tenant-scoped and the other(s) are not. See §1 and §2 below. This is a systemic pattern across both codebases, not a one-off bug in either.

**Both products share an unresolved deployment-layer risk**: whether the OS actually invokes the Laravel scheduler (`schedule:run`) that drives graph sync is historically uncertain on K-12 and, per a code comment dated today (2026-12-07) in `hp_erp/routes/console.php:134-138`, explicitly unconfirmed on G2G too.

**Cross-product identity linkage** (`cross_product_identity_links`, code in sibling repo `hpbrain_backend`, table physically in `hp_erp`'s MySQL schema) is unrelated to graph sync — it links the same real person's SQL row across K-12/G2G/Enterprise Brain by email match. Out of scope for this KG-specific audit; noted only so it isn't conflated with the graph bridge above.

---

## 1. K-12 (`next_lms_erp` backend + `lms_k12` frontend)

### 1.1 Backend architecture — VERIFIED

Two deliberately separate API layers, plus a third, less-integrated one:

- **Centralized KG**: `App\Domain\KnowledgeGraph\GraphModuleBrowser` (1,517 lines) + `App\Http\Controllers\AI\GraphBrowserController`, routes under `/api/ai/knowledge-graph/browser/*` (`routes/ai.php:482-515`). Pure Neo4j, no SQL fallback. Modules → submodules → live sample graph, plus `search`, `path` (bounded shortest-path, depth capped 1–6), `node/{label}/{id}` (paginated relationships, `relationship_limit` capped 100), `organization/staff-graph`.
- **Decentralized/hybrid KG**: `App\Http\Controllers\AI\OntologyController` (`routes/ai.php:467-473`), backed by `App\Domain\Ontology\OntologyRegistry` (SQL, `ontology_entities`/`ontology_relationships`) + `App\Domain\KnowledgeGraph\GraphQueryService` (982 lines, Neo4j). Bounded via `TraversalSpec` (`max_depth` 1–6, `limit` 1–200, hard-enforced). `OntologyViewResolver` chains on top for module-tab consumption.
- **Context Graph**: `GET /api/pal/context-graph/{learnerId}` → `LearnerContextGraphService` (379 lines). **Correction to its own docblock**: this is NOT primarily a Neo4j service — 3 of its 4 "layers" (User Context, Learning Activities, Historical Trajectory) are plain MySQL. Only Layer C ("Prerequisite Graph") hits Neo4j, by delegating to `CoherenceMapRepository`, which is the same Neo4j-backed Coherence Map API referenced elsewhere in the codebase's history — distinct from `app/pal/new/coherence-map`'s parallel **MariaDB** implementation of a similar question (two "coherence APIs," as previously known).

### 1.2 Node labels & relationship types — VERIFIED

Authoritative whitelist: `app/Services/Graph/GraphSchema.php:50-313` (`LABELS`, ~116 entries) and `:326-463` (`RELATIONSHIPS`, ~150 types). Both guarded by `assertLabel()`/`assertRelationship()` (`:546-563`), which throw on anything unknown — this is what makes label/relationship-type interpolation into Cypher safe (Neo4j can't parameterize those positions). Family grouping: `app/Services/Graph/GraphVocabulary.php:34-237`, with an anti-drift guard (`assertComplete()`, `:226-236`) that throws if `GraphSchema` ever gains a label this file hasn't categorized.

| Family | Representative labels | Purpose |
|---|---|---|
| organization | Institute, Division, Department, Role, GradeScheme | Tenant/org structure |
| people | Staff (Teacher is dead/unused) | HR persons |
| student | StuDetail, Student, AttendanceRecord | Learner identity + live attendance (added 2026-11-27) |
| academic | Standard, Subject, Chapter, Concept, Curriculum, Unit, Lesson, Topic, Content, LearningContent, TeachingResource, AcademicYear, Period | Curriculum hierarchy. Misconception/CompetencyStandards/ChapterStandardMap are dead/unsourced. |
| assessment | Assessment, Result, Question, Examination, Grade, CoScholasticArea | Exams/results/questions |
| hr_ops | leave/payroll/shift labels | Staff-operational records |
| operations | library, transport, hostel, inventory, front-desk, circulars | ERP ops |
| finance | FeeHead…FeeRecord/FeePayment | Two generations: one-off CSV ingest (`authoritative:false`) vs. live-synced FeeRecord/FeePayment (added 2026-11-03) |
| skills | O*NET/SQAA/skill-taxonomy | K-12's own skills graph — explicitly distinct from G2G's Competency graph on the other Neo4j server (`GraphSchema.php:264-285`) |
| platform | calendar/task/workflow/gamification, WorkflowChain/Run/RunStep (added 2026-11-24) | Cross-cutting |

Note: `GraphVocabulary` has **no `intelligence` family** — Signal/Evidence/Case/Recommendation/Decision live over MySQL in `app/Brain/Intelligence`, not in Neo4j.

### 1.3 SQL source tables & join keys — VERIFIED (curriculum/exam/fees); PARTIALLY VERIFIED (PAL mastery)

Authoritative map: `config/neo4j.php:118+` (`projections`), trigger-watched tables at `:264-299`.

| Domain | SQL table | Neo4j label | Join key | Stability |
|---|---|---|---|---|
| Chapter | `chapter_master` | `:Chapter` | `id`→`chId` | OK |
| Concept | `lms_concept` | `:Concept` | `id`→`conceptId` | **No `lesson_id` column exists** — `(:Lesson)-[:COVERS]->(:Concept)` can never populate; `chapter_id`→`HAS_CONCEPT` is the only edge that actually works (1,372 live HAS_CONCEPT vs. 9 COVERS). Consistent with prior finding that `concept_id` is dead elsewhere in this table's usage. |
| Curriculum | `lms_curriculum` | `:Curriculum` | `id`→`curriculumId` | OK |
| Unit | `lms_units` | `:Unit` | `id`→`unitId` via `curriculum_id` | OK |
| Lesson | `lms_lesson_plan` | `:Lesson` | `id`→`lessonId`, year-scoped | Older ingest script referenced a non-existent `curriculum_name` column; current spec fixed |
| Assessment | `question_paper` | `:Assessment` | `id`→`assId` | No `concept_id` column — `ASSESSES` cannot originate here |
| Question | `lms_question_master` | `:Question` | `id`→`qId` | `concept_id`/`chapter_id` are the real ASSESSES/BELONGS_TO source |
| Fees (schedule) | `fees_breackoff` | `:FeeRecord` | row `id`, hangs off `:Standard` | **No `student_id` column at all** — per-standard/section/month demand schedule, not a per-student payment |
| Fees (payment) | `fees_collect` | `:FeePayment` | `student_id` FK | `is_deleted` cancellation flag was unwatched until 2026-11-24 — cancelled receipts stayed live in the graph until that fix |
| PAL mastery | `pal_concept_mastery` | `(:StuDetail)-[:HAS_MASTERY]->(:Concept)` | `learner_id`→sdId, `concept_ref_id`→conceptId | **PARTIALLY VERIFIED** — table has no migration file, so the `concept_ref_id`→`lms_concept.id` FK assumption wasn't independently confirmed against a live schema dump |

**Live, currently-unrecoverable join trap (new finding, VERIFIED)**: `content_master` has 30,787 rows; only 4,632 currently resolve to a live `chapter_master` row via `chapter_id`. The rest are pre-2022 content tagged against a chapter-id space that was renumbered, with no legacy-id column to reconstruct the mapping — confirmed permanent as of 2026-10-28. `content_master` is deliberately NOT labelled `:Content`/`:LearningContent` (both already exist from a different id space) — it gets its own `:TeachingResource` label specifically to avoid a silent double-key collision.

### 1.4 Sync pipelines — VERIFIED

- **Outbox/Drain** (`GraphOutbox.php` + `GraphDrain.php`, 914 lines): idempotent (every write a `MERGE` on the label's unique property), default batch 500 (raised to 750 on the scheduled run, 2026-12-01, after a measured throughput test), "fair-share" row selection across tables (added after a 26k-row FeeRecord backlog starved every other table for 40 hours under strict FIFO), per-row retry up to 5 then `FAILED` (interval-based retry every minute, not exponential backoff), `FOR UPDATE SKIP LOCKED` row claiming so one bad payload can't poison a batch. Scheduled `neo4j:drain --limit=750` every minute with `withoutOverlapping(5)` — raised from a shorter default after a killed run once held the mutex for 24h and silently disabled sync for a day.
- **Drift detection**: `neo4j:reconcile --limit=2000 --fix` daily at 02:30 — compares MariaDB row-by-row against Neo4j rather than trusting pipeline status, explicitly motivated by a real past incident where `sync_log` showed 100% success while a row was nonetheless absent from Neo4j.
- **Coherence projections** (`CoherenceGraphProjection.php`, 2,139 lines): inline push on every answer + a 5-minute safety-net sweep (catches what inline missed) + a **nightly Kernel closure** (not the `pal:coherence-sync` artisan command, which has no schedule entry at all — a correction to how this pipeline is sometimes described) that enumerates every (tenant, standard, subject) scope and calls the individual projector methods directly. Idempotent — a clean scope costs one read and writes nothing.
- **Two independent master switches**: `writes_enabled` (legacy writer routes, default **false**) vs. `sync_enabled` (live App\Services\Graph projections, default **true**) — deliberately separate so one can't accidentally re-enable the other.

### 1.5 API endpoints, tenant isolation, injection safety — VERIFIED, with findings

- **Centralized Explorer** (`GraphModuleBrowser`): tenant filtering via a bound Cypher parameter checked against `sub_institute_id`. **Historical leak, now fixed 2026-12-01**: previously used `(n.sub_institute_id = $tenantId OR n.sub_institute_id IS NULL)`, which let any untagged node leak to every tenant — live-confirmed 1,362 real cross-tenant edges existed under the old rule. Rewritten to `($tenantId IS NULL OR n.sub_institute_id = $tenantId)`, where `NULL` is reachable only via an explicit upstream super-admin decision, never a default. Role-based filtering via `TeacherClassScopeService::allowedStudentIds()`, using the real `AdministratorCheck` (not the broken raw `is_admin` flag). Injection-safe: labels/relationship types validated via `GraphSchema::assertLabel()`/`knowsLabel()` before interpolation; all values are bound Cypher params.
- **Decentralized/Ontology path** (`GraphQueryService`): tenant filtering present (same fail-closed pattern). **Gap found (VERIFIED by full-file grep)**: no `TeacherClassScopeService`-equivalent class-scope narrowing anywhere in this 982-line file. **This means the same data is more exposed through the decentralized KG tab than through the centralized Explorer for the identical staff JWT** — a real inconsistency between the "two parallel KG UIs," not just a documentation gap.
- **Context Graph** (`LearnerContextGraphService`/`ContextGraphController`): the most rigorously tenant/role-scoped endpoint found in this audit — enforced one layer up via `PalApiAuth` middleware (student self-only; staff scoped to assigned classes; institute admins scoped to their institute(s) with CSV multi-institute support; client-admins scoped by client_id; multi-client super-admin unrestricted).
- **No endpoint found with zero tenant filtering** on the K-12 backend.

### 1.6 Frontend (`lms_k12`) — VERIFIED

There are **at least 7 differently-backed "graph" features** in this frontend, most of which are NOT part of the Neo4j `GraphModuleBrowser` system the brief describes:

| Feature | Backend | Part of shared Neo4j KG system? |
|---|---|---|
| `/ai/knowledge-graph` (Centralized Explorer) | `GraphModuleBrowser` (Neo4j) | Yes |
| Per-module "Knowledge Graph" tab (`ModuleKnowledgeGraph.tsx`) | `GraphModuleBrowser` first, `ai_ontology_views`/`GraphQueryService` fallback | Yes |
| `/organization-management/knowledge-graph` "Organization graph" tab | Its own legacy SQL-backed API (`_lib/knowledge-graph-api.ts`, `/api/organization-management/knowledge-graph`) | **No** — and it renders as a SECOND graph tab side-by-side with the real Explorer tab on the same page, undeduplicated |
| `app/pal/learning-intelligence/knowledge-graph` | MariaDB Coherence Map + PAL ESO engine | No |
| `app/pal/journey/_components/KnowledgeGraphPanel.tsx` | PAL ESO engine only | No |
| `app/pal/new/_components/KnowledgeGraphView.tsx` | New PAL's own extracted prerequisite data, hand-drawn SVG | No |
| `app/enterprise-brain/knowledge/graph` "Graph Explorer" | Enterprise Brain's own SQL foreign-key walker | No |

The shared component library (`app/_components/graph/*`, 16 files) has real dead code: `GraphCanvas.tsx`, `TypeLegend.tsx`, `ModuleCardGrid.tsx`, `StackedModuleCardGrid.tsx` have **zero importers anywhere in the repo** (confirmed by grep) despite their own header comments claiming they're still the live renderer used by `ModuleKnowledgeGraph.tsx`. The actual live renderer for both the centralized Explorer and the per-module tab is `GraphBubbleCanvas.tsx`, which replaced `GraphCanvas.tsx` in a follow-up commit four minutes after it was created (2026-11-05). This stale-comment pattern recurs twice more (`GraphDetailPanel.tsx`, `GraphPathFinder.tsx` — see gap register).

Decentralized tab resolution order (`ModuleKnowledgeGraph.tsx`): try a `GraphSchema` submodule/module label match first (same live Neo4j data as the centralized Explorer, just scoped) → only if no match at all, fall back to a curated `ai_ontology_views` row. **Only one module (`teach_learn`) has a confirmed, curated ontology-view row** (`curriculum-structure`, seeded 2026-11-19). Whether the submodule-match path actually succeeds for most of the ~62 seeded modules was not independently confirmed — that depends on live backend data (`GraphModuleBrowser`/`ModuleGraphMapper`) not inspectable from the frontend repo alone.

---

## 2. G2G (`hp_erp` backend + `g2gv0` frontend)

### 2.1 Backend architecture — VERIFIED

**Two parallel graph-write pipelines feed the same Neo4j instance** (`bolt://dev.triz.co.in:7687`):

- **Pipeline A — legacy, event-sourced**: `app/Services/Events/Neo4jProjector.php` (1,196 lines), driven by `g2g_event`/`g2g_event_delivery`. Writes **bare, untagged** nodes (`:JobRole`, `:Department`, `:Person`, `:Competency`, `:KasbaItem`, etc.) — no `:G2gNode` tag, no `uid`, **no `sub_institute_id` property on any node**. Vocabulary: `GraphVocabulary.php:21-283` (13 labels, 17 relationship types, each with a provenance clause naming the writer method). Its own docblock disclaims an older `REQUIRES_SKILL/KNOWLEDGE/ABILITY/BEHAVIOUR/ATTITUDE` ontology as coming from "a load process nobody can find or reproduce."
- **Pipeline B — canonical, outbox-based**: `app/Services/Graph/G2gGraphProjector.php` (529 lines), driven by `g2g_graph_outbox` (144 MySQL triggers across 48 tables). Writes `:G2gNode`-tagged nodes with a deterministic `uid` (`g2g:<Label>:<sub_institute_id>:<pk>`) and a real `sub_institute_id` property on every node. `GraphSchema.php` (1,013 lines) is the declared single source of truth: 37 node tables + 11 edge tables, 32 distinct labels across 6 families (organization, people, competency, talent, sales_crm_gtm, agentic_ai). Structural integrity is covered by a real test (`GraphSchemaTest.php`) pinning exact table names and asserting no sensitive column (password/otp/aadhar_no) is ever projected.

Both are live today; which one a given API reads depends entirely on when that endpoint was built (see §2.4).

### 2.2 SQL source tables & merge keys — VERIFIED

Pipeline B's `uid` scheme is the real merge key (`GraphSchema::key()` hard-codes every `:G2gNode` merges on `uid`, never a per-label natural key). Tenant resolution prefers the outbox row's own captured `sub_institute_id`, falls back to the row's column, and — after a self-flagged bug fix — returns `null` (skipping the write) rather than casting a genuinely-null tenant to `0`, which would have produced a bogus shared node. Two special-cased tables need parent-row tenant resolution (`org_details`, `s_mobility_talent_pool_members`, which has no `sub_institute_id` column at all).

Pipeline A has no `uid`/merge-key concept — it merges on bare business-key properties (`jobRoleId`, `deptId`, `orgId`, `personId`) with no tenant stamp at all.

### 2.3 Sync pipelines — VERIFIED

| | Pipeline A | Pipeline B |
|---|---|---|
| Trigger | `events:project`, scheduled every 5 min | `g2g:graph-drain`, scheduled every minute |
| Idempotency | LEFT JOIN against delivery ledger, skips delivered events | `SELECT...FOR UPDATE` claim-and-flip, no `SKIP LOCKED` (deliberate MariaDB 10.1 compatibility choice) |
| Batch size | 500 | 500 (config default) |
| Retry | per-event try/catch, one bad event doesn't halt the batch | exponential backoff `10·2^min(attempts,5)` capped 300s, dead-letters after 5 attempts, `--requeue-dead-letters` flag |
| Backfill | `graph:catch-up`/`graph:backfill-org-structure` — **not scheduled anywhere**, manual tools superseded by `events:project` | `g2g:graph-backfill` — resumable, checkpointed, safe-by-default (no writes without `--execute` + explicit `--table`), retries forever (no dead-letter, deliberately different from drain) |
| Drift check | — | `g2g:graph-reconcile` — read-only SQL-vs-Neo4j **count** comparison only, explicitly not an entity-level diff |

**Critical operational gap (VERIFIED, dated today)**: `routes/console.php:134-138` carries a comment, dated 2026-12-07, admitting there is no confirmed OS-level cron/Task Scheduler entry invoking `schedule:run` for this application at all — the drain schedule entry "is inert... until that infrastructure is confirmed or created." This is the G2G-side mirror of the same class of gap already known on K-12.

The outbox-writing side (144 triggers) is real, not aspirational — codified in a migration that captures the exact live trigger bodies via `SHOW CREATE TRIGGER`, gated by a session kill-switch (`@g2g_graph_sync_off`).

### 2.4 API endpoints, tenant isolation, injection safety — VERIFIED, with findings

**Pipeline-B-only readers (canonical, strongest implementation found across either product)**: `GraphModuleBrowser.php` (776 lines) + `GraphBrowserController.php` — every Cypher match is `:G2gNode:<Label>`, never a bare label, explicitly to avoid the confirmed-live duplication ("510 untagged `:JobRole` nodes alongside the canonical, fully-synced ones"). Bounded multi-hop traversal (depth capped 6, node cap 60), parameterized throughout, tenant filtering `WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId)` with `null` reserved strictly for a genuine platform-owner case, role-based filtering via route middleware (`platformright:<capability>,view`) rather than per-query. `ContextGraphController` reuses this same discipline rather than reimplementing it. `GraphRagRetriever` (used by competency-gap/development-plan/mobility explain endpoints) was migrated from Pipeline A to Pipeline B on 2026-12-05.

**Pipeline-A readers, still live today**: `JobRoleGraphController`, `DepartmentGraphController`, `OrganizationGraphController`, `SkillHeatmapController::drillGraph()`, `MobilityTransferController::departmentSkillImpact()` — five endpoints reading untagged, non-tenant-stamped nodes. All five **now** carry an explicit SQL-side tenant ownership re-check before any Cypher runs — but each was independently retrofitted after originally shipping with **no tenant check at all** (confirmed via near-identical "EXPLICIT TENANT CHECK, ADDED" docblocks on each). **No shared middleware/trait enforces this** — it is a per-controller discipline, meaning a new endpoint added against Pipeline A tomorrow has no structural guard against repeating the same mistake a fourth time. This is a real, structural gap, even though no currently-live instance of it was found.

**Dead code, confirmed**: `Neo4jService::createRelationship()` builds Cypher via raw string concatenation (the `$params` it builds alongside is never bound into the query) — but has **zero call sites anywhere in the codebase** (grep-confirmed both passes). Not an active injection path.

**Orphaned/unused endpoints (VERIFIED by exhaustive frontend grep)**: `OrganizationGraphController` and `DepartmentGraphController` have zero frontend callers. `SkillHeatmapController`'s three routes have no frontend screen at all — API-only.

### 2.5 Frontend (`g2gv0`) — VERIFIED

Mirrors the backend's split exactly: a **bespoke "Capability Explorer"** component (`cm-taxonomy-ontology.tsx`) is a third, independent reader hitting only `JobRoleGraphController::show()` (Pipeline A) — it isn't part of the shared `components/knowledge-graph/` system at all (no shared imports). The real KG/CG pages (`/ai/knowledge-graph`, `/ai/context-graph`, `/platform-services/decentralized-knowledge-graph`) all read Pipeline B exclusively via `GraphModuleBrowser`.

Tenant-isolation hygiene on the client is solid: the transport layer (`lib/intelligence/client.ts`) never sends a tenant id as a body/query param by design (its own header comment: "a fallback tenant id is how one organisation's console ends up showing another organisation's rows") — tenant is resolved server-side from the Sanctum token only. Traversal bounds sent by the client are clamped server-side regardless of what's requested.

"Decentralized" KG coverage is **real but cosmetically decentralized** — `decentralized-knowledge-graph/page.tsx` calls the identical functions as the centralized explorer and lets the viewer pick any of the 6 families; the only genuine addition is a sync-health panel. The page's own docblock is honest about this ("one engine, two screens... replicated here identically on purpose").

Frontend role-gating: none at the page level (`ProtectedLayout` checks only authentication) — by explicit design, since the real gate is the backend's `platformright` middleware. Effect: an unauthorized signed-in user can open the page shell but every data fetch fails with a generic error state rather than a dedicated "no access" message (UX gap, not a security gap — no data leaks).

---

## 3. Confidence legend used throughout this audit

- **VERIFIED** — read the current code directly and confirmed the claim.
- **PARTIALLY VERIFIED** — code is consistent with the claim but something (usually live DB/API access) wasn't independently confirmed in this pass.
- **NOT VERIFIED / MISSING** — a doc or prior claim asserts something; current code either doesn't show it or contradicts it.
- **BLOCKED** — verification requires a write operation or access not available read-only; flagged for explicit approval rather than attempted.

See `01-gap-register.md` for every finding ranked by severity, and `02-baseline-report.md` for phase-by-phase completion status and what remains beyond this pass.
