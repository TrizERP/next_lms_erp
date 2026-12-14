# Updated Findings Register — Continuation Audit

This is the primary continuation deliverable: every finding from `01-gap-register.md`, re-investigated where this round's scope covered it, plus every new finding discovered this round. Each entry carries: **Root cause**, **Evidence**, **Affected modules/records**, **Impact**, **Confidence**, **Remediation**, **Remaining validation**. Confidence follows the brief's taxonomy: **CONFIRMED** (traced an actual record/data path end-to-end), **PARTIALLY VERIFIED** (strong direct evidence, one link in the chain not independently traced), **HYPOTHESIS** (plausible, hasn't been directly evidenced), **NOT VERIFIED / UNKNOWN** (genuinely open), **BLOCKED** (verification needs access this audit doesn't have). Findings not re-investigated this round are marked **UNCHANGED** and carry their original confidence forward unmodified.

---

## K-08 — The "~37,000 dark nodes" (MAJOR REVISION)

**Original claim**: after the 2026-12-01 tenant-leak fix, ~37,000 untagged legacy nodes became invisible to every normal tenant-scoped query, treated as one undifferentiated mass.

**Root cause — now CONFIRMED to be three different situations, not one:**

1. **`:Result` (32,258 of 149,057 total) — recoverable, not permanent.** Source table `lms_online_exam` has no `sub_institute_id` column at all, and the live `ResultGraphProjection.php` docblock (lines 38-43) explicitly claims these nodes are permanent orphans because "they have no `HAS_RESULT` edge from any `:Student` whatsoever, so there is nothing to derive a tenant from." A live, end-to-end trace of 10 real dark `:Result` nodes (resultId 145894–145916, all from `lms_online_exam` rows created 2025-09-23) directly contradicts this: all 10 underlying students have a valid `sub_institute_id=72` in `tblstudent`/`tblstudent_enrollment`, the `:Student` node that should bridge them **already exists live in the graph** with the matching tenant, and the tenant is independently re-derivable a third way via `question_paper_id` (all 5 referenced `question_paper` rows are also tenant 72). `sync_log` has zero entries for any of the 10 under `table_name='Result'`, and overall only 7,288 of 149,057 live `:Result` nodes were ever touched by the live Outbox pipeline — ~95% came from the one-time `neo4j:load` bulk CSV import, which never created the `HAS_RESULT` edge or ran a tenant backfill for these specific rows.
2. **`:JobRole` (3,832 of 5,805 total) — a faithful mirror of upstream data, not a graph-layer bug.** Source table `s_jobrole` (K-12's own generic career/skills catalog, confirmed distinct from G2G's unrelated `JobRole` label) has `sub_institute_id` genuinely `NULL` for exactly 3,832 rows and `0` for exactly 1,973 — and the live Neo4j distribution matches this exactly, row for row. This label was only ever populated by a one-time CSV ingest and has no live sync at all today.
3. **A meaningful but unquantified slice of the original ~37,000 was never tenant data in the first place.** `Framework`, `Occupation`, `Degree`, and the CAI-CORE variant of `Exam` are deliberately untenanted reference/seed content (career-guidance taxonomies), written by one-off manual commands (`cai:seed-graph`, `pal:seed-framework-graph`) that were never meant to carry a `sub_institute_id`. `GraphSchema.php` explicitly documents this exclusion for `:Framework` on purpose. These were swept into the original K-08 count only because the diagnostic query was a blanket `WHERE sub_institute_id IS NULL`, with no distinction between "should have a tenant and doesn't" and "was never tenant data to begin with."

**Evidence**: `ResultGraphProjection.php:38-43` (claim) vs. live Cypher/SQL trace of 10 sampled resultIds (contradiction); `sync_log` row counts for `table_name='Result'` (7,288) vs. live `:Result` total (149,057); `config/neo4j_graph.php:3905` (`lms_online_exam` registry entry, itself predicting only "21 orphans"); `s_jobrole` live `SHOW COLUMNS` + exact-match row counts by tenant-null-state; `GraphSchema.php:264-275` (Framework exclusion-by-design).

**Affected modules/records**: Exam/Assessment results reporting (K-12 LMS) for ~32,258 historical result records across an unknown number of real students, all currently invisible to any tenant-scoped query or report that reads the graph rather than SQL directly. Career-guidance/skills-taxonomy features are unaffected (working as designed).

**Impact**: Data-integrity, not security — no leak risk (the opposite problem: real data is dark, not over-exposed). Any KG-backed feature that reports on historical exam results for tenant 72 (and likely other tenants affected the same way — not exhaustively checked beyond the 10-row sample) will undercount. Severity: **Medium** (bounded, historical, not actively growing, recoverable).

**Remediation (not performed — audit only)**: For `:Result`: re-run tenant derivation via the already-existing `:Student` bridge or the `question_paper_id` path for the ~32,258 affected nodes; correct `ResultGraphProjection.php`'s docblock, which currently asserts this is unfixable. For `:JobRole`: none needed — this is correctly reflecting upstream SQL data quality. For `Framework`/`Occupation`/`Degree`/reference-`Exam`: no fix needed; recommend excluding these labels from any future "tenant coverage" diagnostic so they stop being miscounted as leaked/dark data.

**Remaining validation**: The 10-row `:Result` sample is 10/32,258 (0.03%) — strong enough to overturn the docblock's "no safe fix" claim, but a full backfill should re-verify tenant derivability across the whole 32,258, not assume uniform recoverability from this sample alone. Whether other tenants besides 72 are affected the same way was not checked.

---

## G-09 — The ~42,500 orphan nodes (`:Signal`/`:Evidence`/`:Case`) (MAJOR REVISION — RESOLVED)

**Original claim**: ~42,500 untagged Neo4j nodes in G2G's graph with no identifiable writer anywhere in current application code.

**Root cause — CONFIRMED.** These belong to a third product, **Enterprise Brain** (`hp-enterprise-brain`, internal product code `"eb"`), which shares `hp_erp`'s own MySQL database under an `hpbrain_*` table prefix, but whose own codebase is not checked out anywhere on this filesystem (only `next_lms_erp`, `hp_erp`, `he_erp`, `hp_frontend` exist under `C:\xampp\htdocs`).

**Evidence (seven independent, convergent points):**
1. `hp_erp`'s own code states outright that it doesn't write these tables: `app/Http/Controllers/AI/CapabilityController.php:81-95` — "Those are written by a different application and this one cannot add to them."
2. The other application's own internal id leaked into a live column value: `hpbrain_ai_executions.product = 'eb'` on all 35 live rows.
3. A live `hpbrain_evidence` row's `provenance` JSON names the source repo and a developer's local filesystem path verbatim: `"sourceRef":"C:\Users\omshivay\Desktop\ADK\hp-enterprise-brain\storage\app\ingestion\..."`.
4. `next_lms_erp`'s own `app/Brain/Intelligence/SignalWriter.php:11` independently confirms the lineage: "Ported from `hp-enterprise-brain/app/Domain/Signals/OperationalSignalWriter.php`" — i.e. K-12's parallel MySQL-only Signal/Evidence/Case domain is a port of the exact same original codebase.
5. Verbatim content matches between live Neo4j nodes and live `hp_erp` SQL rows, not just schema similarity: a Neo4j `:Case` node's `tenantId`/`title` match a live `hpbrain_cases` row exactly, same tenant, same title, same auto-generated description text; `:Signal`/`:Evidence` nodes' `source` property (`"erp.data_quality"`, `"sunrise-school-enterprise-brain-dataset"`) match live `hpbrain_evidence`/`hpbrain_signals` rows' own source tags.
6. Graph relationship shape matches SQL foreign-key shape exactly: Neo4j `Signal-[supported_by]->Evidence` / `Signal-[opened_case]->Case` / `Case-[has_hypothesis]->Hypothesis` / `Signal-[led_to]->Recommendation` ↔ SQL `hpbrain_cases.signal_id`/`resolved_hypothesis_id`, `hpbrain_evidence.signal_id`, `hpbrain_reasoning_steps.case_id`/`signal_id`.
7. No `INSERT` into any `hpbrain_*` table exists anywhere in `hp_erp`'s `app/` tree (grep-confirmed) — `hp_erp` only reads these tables (plus one `UPDATE` on `hpbrain_recommendations.status`), consistent with "a different application writes the rest."

**Affected modules/records**: None of `hp_erp`'s or `next_lms_erp`'s own KG/CG features — this data was never part of either product's governed graph and nothing currently reads it through a governed path.

**Impact**: Reclassified from "unmanaged orphan risk" to "correctly attributed, cross-product data-sharing pattern." No security impact — these nodes use their own tenant convention (`tenantId`, real small-integer tenants 1–22 plus synthetic demo tenants ≥1,000,000) and are never queried by any `G2gGraphProjector`/`GraphModuleBrowser` path, so there's no cross-tenant exposure through G2G's own governed surfaces. Residual **data-integrity question, not resolved**: live counts don't reconcile — `hpbrain_signals` has only 5 live SQL rows (all tenant 22, a seeder-tagged demo set) against 25,783 live `:Signal` Neo4j nodes. The most likely explanation is that `hpbrain_signals` was pruned/reset to a small curated set at some point while Neo4j retained an older, un-resynced snapshot, and `hpbrain_evidence` (which has no FK, so wasn't cascade-deleted) kept most of its historical rows — but this is **HYPOTHESIS**, not confirmed, and can't be resolved further without access to the `hp-enterprise-brain` repository itself.

**Confidence**: **CONFIRMED** (origin/attribution). **BLOCKED** (exact count-reconciliation cause — requires the `hp-enterprise-brain` codebase, not present in this environment).

**Remediation (not performed — audit only)**: Update `G2gGraphProjector.php`'s disclaimer-comment list (currently names only `:Content`, `:Ability`, `:Skill`, `:Knowledge`, `:Misconception`, legacy `:Student`) to include `:Signal`/`:Evidence`/`:Case`/`:Hypothesis`/`:Recommendation` and name Enterprise Brain explicitly, so the next reader doesn't have to re-derive this. Flag the SQL-vs-Neo4j count drift to whoever owns `hp-enterprise-brain` for a real reconciliation.

**Remaining validation**: The exact cause of the 5-vs-25,783 count drift on `hpbrain_signals`/`:Signal` requires the `hp-enterprise-brain` repository and is explicitly out of reach of this audit.

---

## K-09 (NEW) — K-12's structural twin of G-09: unattributed `AiAgent`/`AiCapability`/`ProductDomain` orphans

**Root cause**: **NOT VERIFIED / UNKNOWN.** Unlike G-09, this was not cracked this round. Live nodes exist with rich, clearly-intentional properties (e.g. `AiAgent` nodes named "k12_academic_risk", "k12_fees" — reading like a governance/capability meta-graph for the platform's own AI agents) but no writer was found anywhere in `app/`, `config/neo4j_graph.php`, or `database/neo4j/`.

**Evidence**: Live Cypher confirms existence and property richness; exhaustive code/config search found zero writers.

**Affected modules/records**: Unknown — depends on whether anything currently reads these nodes (not checked this round).

**Impact**: Unknown pending attribution. Listed primarily so it isn't mistaken for "already investigated and found clean" — it has the same shape as G-09 before that was cracked, and the same investigative approach (property sampling, relationship-traversal to find connected real entities, checking for a verbatim string match against a live SQL table somewhere in this codebase or a sibling one) is the recommended next step.

**Confidence**: NOT VERIFIED (origin).

**Remediation**: None — identify the origin first.

**Remaining validation**: Full origin investigation, same depth as G-09's, not yet performed.

---

## K-10 (NEW) — Live, currently-active sync gap: 6,241 unsynced `lms_question_master` rows

**Root cause**: **CONFIRMED.** None of the 3 newest `lms_question_master` rows (ids 775,554–775,556) exist in Neo4j. `sync_log` has zero entries for them, and the maximum `record_id` ever logged for `table_name='Question'` is 769,315 — a confirmed gap of 6,241 rows (ids 769,316–775,556). The last `Question`-specific `sync_log` entry is dated **2026-12-05 16:43:46**, while the pipeline's overall latest entry (any table) is **2026-12-07 14:51:52** — today. The drain pipeline is demonstrably alive and processing other tables right now; something has stopped generating outbox events specifically for `lms_question_master` inserts for roughly the last two days.

**Evidence**: Live `sync_log` MAX(record_id) query, live Neo4j existence check on the 3 newest rows, timestamp comparison across tables.

**Affected modules/records**: Any KG-backed feature that reads `:Question` nodes (exam/assessment authoring, question-bank browsing via the graph, ASSESSES-relationship features) is missing the most recent 6,241 questions and growing.

**Impact**: **This is the most urgent new finding in this round** — unlike every other data-integrity finding in this audit, it is a live, ongoing, worsening gap, not a historical/legacy one. Severity: **High**.

**Confidence**: CONFIRMED (existence and scope of the gap). NOT VERIFIED (root cause of *why* the trigger/outbox stopped firing for this one table specifically two days ago — not investigated further this round; most likely candidates are a trigger definition drift, a migration that silently altered the watched-column list, or an application code path that started bulk-inserting new questions in a way that bypasses whatever normally fires the outbox event, but none of these was confirmed).

**Remediation (not performed — audit only)**: Identify why `lms_question_master`'s outbox trigger(s) stopped firing around 2026-12-05, backfill the 6,241-row gap once fixed. This is time-sensitive relative to every other finding in this audit — the gap grows every day it's unaddressed.

**Remaining validation**: Root cause of the trigger/outbox stoppage itself.

---

## K-01 (REVISED) — Decentralized KG path lacks teacher/class-scope narrowing

**Root cause, sharpened**: not a missing check inside `GraphQueryService.php` — the shared context object the entire decentralized stack is built on, `App\Services\Mcp\McpRequestContext`, has no field capable of carrying a restricted-student/class-id list at all (its fields: `userId, role, selectedInstituteId, allowedInstituteIds, userProfileId, clientId, academicYear, termId, isAdmin, isStudent`). A fix cannot be a one-line addition to `GraphQueryService` — it has to start upstream, by extending `McpRequestContext` itself.

**Evidence**: Full method-by-method read of `GraphQueryService.php`'s 4 public methods (`traverse`, `neighbours`, `expandNode`, `availableRelations`) — all tenant-fail-closed via `applyScope()`, none with any role/class narrowing; `McpRequestContext.php:10-20` field list read directly. `App\Domain\Ontology\EntityResolver.php` was also checked (the task asked for it): it is **pure SQL, zero Neo4j queries** — a correction to how this class should be categorized — using the identical tenant-only, no-class-narrowing pattern (`applyTenantScope()`).

**Affected modules/records**: Any student record reachable via `/api/ai/ontology/resolve`, `/api/ai/knowledge-graph/query`, or any per-module decentralized KG tab that falls through to the `ai_ontology_views` path, for any staff user in the institute — not scoped to their own classes the way the centralized Explorer scopes the same data.

**Impact**: Unchanged from original — **High**, structural rather than exploited (no indication this is being actively abused, but the exposure is real and live).

**Confirmation of the centralized side's correctness**: `GraphBrowserController`/`GraphModuleBrowser`'s 11 public actions were enumerated individually this round (not just spot-checked). Every data-returning action (`graph`, `erpModuleGraph`, `erpSubmoduleGraph`, `search`, `path`, `nodeDetail`) correctly threads both tenant scope and `restrictedStudentIds()`; every metadata-only action (`modules`, `erpModules`, `submodules`, `erpSubmodules`) and the one non-student-domain action (`organizationStaff`) correctly omits the student restriction because it doesn't apply. The neighbor-expansion side of `graph()` was also confirmed guarded (a 2026-12-01 "round 2" fix closed a prior gap where only the seed node, not its neighbors, was guarded). **Conclusion: the centralized side has no gaps at all** — this round upgrades that claim from "no endpoint found with zero tenant filtering" (the original pass's framing) to full per-method confirmation including class-scope, not just tenant scope.

**Confidence**: CONFIRMED (both the gap's existence and its true root cause).

**Remediation (not performed — audit only)**: Add a restricted-student/class-id field to `McpRequestContext`, populate it the same way `GraphBrowserController::restrictedStudentIds()` does, and thread it through `GraphQueryService`'s `applyScope()`/`EntityResolver`'s `applyTenantScope()` — or explicitly document that the decentralized path is intentionally broader in scope than the centralized one, if that's a deliberate product decision rather than an oversight.

**Remaining validation**: None beyond what a live HTTP test (Priority 4, currently blocked) would add — the code-level picture is now complete.

---

## G-01 / G-10 (REVISED + NEW) — Legacy Pipeline-A tenant checks: structural risk confirmed to have already recurred, plus a test-coverage gap

**G-10 (NEW): a 6th live Pipeline-A reader exists.** `app/Http/Controllers/Api/Org/ReportingLineController.php::graph()` (`GET /api/reporting-line/graph/{userId}`) runs bare, untagged Cypher against Pipeline A's convention — missed by the first pass's controller-name-based search. It is, on direct read, correctly tenant-guarded (pre-checks ownership before any Cypher runs, plus the write path structurally prevents any cross-tenant edge from existing) — **not a live vulnerability**. But its existence is direct, concrete confirmation of G-01's abstract structural warning: this is the SAME inline check, independently reinvented a 6th time, rather than inherited from any shared trait or middleware.

**G-11 (NEW): test-coverage gap.** `tests/Feature/GraphControllerTenantIsolationTest.php` is a real, well-designed test (sqlite in-memory, stubs `Neo4jService::getClient()` to throw if ever reached for a denied tenant) — but it covers only **2 of the 6** live Pipeline-A endpoints (`DepartmentGraphController`, `OrganizationGraphController`). `JobRoleGraphController`, `SkillHeatmapController::drillGraph()`, `MobilityTransferController::departmentSkillImpact()`, and `ReportingLineController::graph()` have **no automated regression test** guarding their tenant check at all — a future refactor could silently reintroduce the pre-fix gap on any of those four with nothing to catch it.

**Evidence**: Exhaustive repo-wide grep for `Neo4jProjector|Neo4jService::getClient()|bare MATCH` confirmed no 7th reader exists; direct read of `ReportingLineController.php`'s tenant-check code; direct read of the one existing test file's coverage.

**Affected modules/records**: G2G's organization-chart/reporting-line feature (6th endpoint); the regression-safety of all 4 untested endpoints going forward.

**Impact**: G-10 itself: Medium (confirms a real but currently-safe pattern). G-11: Medium (no current exposure, but materially raises the odds a future change silently reintroduces one, with no test to catch it).

**Confidence**: CONFIRMED (both).

**Remediation (not performed — audit only)**: Extract the per-controller SQL-ownership check into one shared middleware/trait (unchanged recommendation from the original G-01, now with a concrete 6th instance as motivation); extend `GraphControllerTenantIsolationTest.php`'s pattern to the 4 uncovered endpoints.

**Remaining validation**: None — this is code-level complete.

---

## G-12 (NEW) — Canonical nodes are not fully isolated from legacy data at the relationship level

**Root cause**: **PARTIALLY VERIFIED, narrow sample.** A live sample of 5 canonical Pipeline-B records found 2 of 5 had an edge reaching into untagged (Pipeline A) territory despite the root node itself being fully canonical: a canonical `:G2gNode:JobRole`'s `REQUIRES_SKILL` edge points at a bare, untagged `:Skill` node; a canonical `:G2gNode:Organization` receives an incoming `BELONGS_TO_ORG` edge from a bare, untagged `:JobRole` node. This means `G2gGraphProjector`'s relationship-creation step appears to sometimes resolve a relationship's *other* endpoint against the canonical id space even when that endpoint itself was never canonically written.

**Evidence**: Live Cypher on the 5-record Priority 3 validation sample (2 of 5 affected).

**Affected modules/records**: Any feature walking relationships off a canonical `:G2gNode` that assumes everything reached by a hop is also canonical/tenant-stamped.

**Impact**: Low-Medium — narrow, not quantified at scale. The practical risk is a consumer that trusts "I started from a `:G2gNode`, so everything I traverse to is also tenant-safe" without re-checking, which this finding shows is not a safe assumption.

**Confidence**: PARTIALLY VERIFIED — 2/5 sample, not run at scale.

**Remediation**: None performed. Suggested follow-up query for whoever picks this up: `MATCH (:G2gNode)-[r]-(m) WHERE NOT m:G2gNode RETURN type(r), labels(m), count(*)` to quantify how widespread this is before deciding whether it needs fixing.

**Remaining validation**: Full-scale quantification via the query above — not run this pass for time.

---

## CP-01 / CP-02 (REVISED + NEW) — Cross-product bridge: corrected and expanded

**Correction to the original finding**: the claim that "G2G has no receiving endpoint at all" was **incorrect**. It was based on grepping `hp_erp` for the literal client class name string (`G2GCompetencyGraphClient`), not for the actual API routes that client calls. The real receiving endpoint, `/api/competency/library/*` (`CompetencyLibraryController`), **does exist and is live** — confirmed via a real, documented unauthenticated HTTP round-trip that returned `401 Token not provided`, i.e. the endpoint and its auth guard both actually run.

**CP-02 (NEW) — the bridge is mid-deployment, not abandoned.** Full architecture, implementation status, and dependency chain are detailed in `03-continuation-report.md`'s Priority 5 section. Summary: K-12's two calling-side clients (`G2GCompetencyGraphClient`, `EbIdentityLinkClient`) are fully built with clean unconfigured-state handling. G2G's receiving-side authorization (`RequireServiceToken` + `ResolvesCompetencyContext`, a service-account model requiring an explicit per-institute authorization row, not a trusted claim) is real, tenant-scoped, non-stub code. But the three migrations creating the tables that code depends on (`service_accounts`, `service_account_institutes`, `service_account_call_log`) are dated **2026-12-07 — today** — and have not been run on this `hp_erp` database. `cross_product_organization_links` (the institute-to-institute identity mapping EB is meant to expose) doesn't exist as a table anywhere checkable from this environment. No credentials are configured on either side (`G2G_API_TOKEN`/`G2G_API_BASE_URL`/`EB_API_TOKEN`/`EB_API_BASE_URL` all unset).

**Evidence**: `G2GCompetencyGraphClient.php` + `EbIdentityLinkClient.php` (full read), `RequireServiceToken.php` + `ResolvesCompetencyContext.php` (full read), live `SHOW TABLES`/migration-file-date check on `hp_erp`.

**Impact**: Informational — correctly describes a real, in-progress piece of work rather than a dead feature. The timing (migrations dated today, a docblock referencing another party's work "today") strongly suggests active, concurrent provisioning elsewhere.

**Confidence**: CONFIRMED (architecture and current state). The *reason* it's mid-deployment (i.e., who is doing this work and on what timeline) is **UNKNOWN** to this audit — reasonably inferred from timestamps, not confirmed by asking anyone.

**Remediation**: None performed, per the brief's explicit "do not build the bridge" instruction. See `03-continuation-report.md` for the exact unresolved-dependency order if/when this is picked up.

**Remaining validation**: Whether this work is already owned and in progress elsewhere should be confirmed with the team before anyone treats CP-01/CP-02 as a fresh, unassigned task.

---

## Findings not re-investigated this round (UNCHANGED from `01-gap-register.md`)

K-02 (scheduler dependency), K-03 (`content_master` join trap), K-04 (duplicate Org-graph tabs), K-05 (dead frontend graph components), K-06 (`GraphPathFinder` unused depth param), K-07/K-07b (`pal_concept_mastery` schema — already closed), G-02 (scheduler dependency), G-03 (orphaned `Organization`/`DepartmentGraphController` — note: still orphaned from `g2gv0`'s perspective; this round did not re-check for a non-frontend caller beyond what the original pass covered), G-04 (`SkillHeatmapController` no UI), G-05 (doc self-contradiction), G-06 (dead `NEO4J_LMS_*` config — this round found its K-12-side counterpart, `neo4j.targets.lms_pal`, actually is live and used by `neo4j:copy-lms-pal`, worth a cross-reference note but not a change to G-06 itself), G-07 (dead `createRelationship()` — reconfirmed dead again this round as a side effect of other checks), G-08 (stale comment in `CommandCenterController`). All carry forward at their original confidence and severity.

## New additions beyond this register, found incidentally

- K-11 (ULU `:Concept` dual-key risk — latent, zero live footprint) and K-12/K-13 (CAI-CORE/framework-seed `GraphSchema` bypass; `writes_enabled`-gated legacy writers with a composite-vs-single-key mismatch) are detailed in `04-pipeline-writer-inventory.md` rather than repeated here in full field-by-field form, since they are primarily pipeline-inventory findings (Priority 2) rather than Priority-1-style root-cause investigations. Both are **Low** severity (dormant/gated, no live footprint) but worth folding into any future consolidation work alongside this register's other findings.
