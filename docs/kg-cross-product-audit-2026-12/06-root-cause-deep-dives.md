# Final Closure Round — Root-Cause Deep Dives (Priorities 1–3)

Continuation of `03-continuation-report.md` / `05-updated-findings-register.md`. Read-only throughout — every live check was `SELECT`/`SHOW`/`information_schema`/`MATCH`/`RETURN`; no writes, no migrations, no recovery actions executed. See `07-remediation-roadmap.md` for the synthesized priority/sequencing/approvals deliverable this feeds into.

---

## Priority 1 — K-10: Active Question Synchronization Gap

**Headline correction to the prior round's finding**: this is not a trigger failure, and it is not specific to `lms_question_master`. The trigger fires correctly for every new row, confirmed live. The actual break is that **the entire `neo4j:drain` consumer — the scheduled process that reads `sync_log` and writes to Neo4j — has not successfully processed a single row, for *any* table, since 2026-12-05 16:43:46** (confirmed: `MAX(processed_at)` across the whole `sync_log` table, any status, any table, is that exact timestamp; zero `FAILED` rows exist anywhere, which combined with every stuck row showing `retry_count=0` proves the consumer never even attempted them — it simply stopped running, rather than running and failing). `lms_question_master` only looked like the affected table because it had the heaviest write traffic during the outage window, making its backlog the most visible.

### 1. Exact affected SQL source tables — broader than originally reported

| Table | PENDING rows | Last successful drain (`processed_at`) |
|---|---|---|
| `lms_question_mapping` (TAGGED_AS edges) | 13,022 | 2026-12-05 16:43:30 |
| `lms_question_master` | 6,241 | 2026-12-05 16:43:46 |
| `fees_collect` | 1,538 | 2026-12-05 16:43:27 (oldest stuck rows date to 2026-11-23 — a separate, pre-existing partial-starvation issue predating this outage; flagged, not chased further) |
| `question_paper` (`:Assessment`) | 817 | 2026-12-03 12:01:56 |
| `attendance_student` / `platform_workflows` / `platform_workflow_run_steps` / `platform_workflow_runs` / `content_master` | 58 / 28 / 10 / 5 / 8 | all ≤ 2026-12-05 |

### 2. Missing Neo4j node labels and relationships

`BELONGS_TO` (→Chapter) and `ASSESSES` (→Concept) are declared on `lms_question_master`'s entity spec and are built in the *same* `TableGraphProjection::enqueue()` call as the node itself — so the node and both relationships are uniformly missing for all 6,241 rows, not a separate relationship-level failure. (The previously-documented stale-edge defect for already-synced questions is unrelated and already resolved — not re-checked this pass.)

### 3. Where the chain actually breaks

- Trigger: **live and firing** — confirmed via `SHOW CREATE TRIGGER` and a matching `sync_log` row for the newest live question (id 775556, inserted today).
- Outbox write: **happening continuously** — same evidence.
- Consumer: **stopped entirely at 2026-12-05 16:43:46**, globally, not per-table.
- Upstream causes ruled out: no migration touched `lms_question_master` near that date; no bulk-import suppression flag (`@neo4j_sync_off`) is used anywhere in application code; this database is not a replication replica (row-based-replication trigger-skipping doesn't apply here).

**Conclusion**: the break is at the consumer process itself (crashed, the OS-level scheduler stopped invoking `schedule:run`, or a stuck overlap-mutex outliving its 5-minute cap). *Why* the consumer stopped is **BLOCKED** from this environment — it needs host-level access (cron/Task Scheduler state) this audit doesn't have. This is the already-known K-02/G-02 scheduler-invocation risk, now apparently materialized live rather than theoretical.

### 4. Mapping / tenant-filtering ruled out

The affected 6,241 rows have zero nulls on `sub_institute_id`/`chapter_id`/`concept_id`/`standard_id`, all single-tenant — cleaner than the historically-synced baseline just before the gap (which had 3 tenants and some nulls and still synced fine). No data-quality correlation with the gap; this is pure infrastructure stoppage.

### 5. Growth rate — bursty, two distinct phases

Daily new-row counts: 12-01: 16, 12-02: 221, 12-03: 2,912, 12-04: 1,783, 12-05: 229, 12-06: 1,407, 12-07 (partial): 245. Phase 1 (from ~12-03) was a genuine authoring-volume burst the drain was still working through (it kept making progress through part of it, up to 16:43:46 on 12-05). Phase 2, starting at that exact timestamp, is when the consumer stopped and the backlog became open-ended. Expect continued irregular, authoring-driven growth — not a fixed rate — for as long as the consumer stays down.

### 6. Recoverability

`php artisan neo4j:reconcile --fix` is the correct, already-built, safe recovery path — every write it makes is MERGE-based (idempotent), and it builds both the missing node and its declared relationships from the current live row via the same `TableGraphProjection::enqueue()` path a healthy drain would use. Needs `--entity=lms_question_master --limit=7000` (sized above the gap) plus separate runs for `lms_question_mapping` and `question_paper`. **`neo4j:load` is explicitly not recommended for this gap** — it loads from a CSV snapshot (not live MariaDB), has no incremental/range scoping, and whether `lms_question_master`/`question_paper` share the same dual-key risk that makes it refuse three other tables outright was not independently verified.

### Proposed recovery plan (described, not performed)

**Concern A — stop the ongoing break**: confirm with infra/ops whether the host's `schedule:run` cron/Task Scheduler entry is still present and firing, and whether a `neo4j:drain` process is hung/zombied holding the overlap lock past its 5-minute cap; restart/kill as needed; no code change indicated, since trigger/outbox/drain logic are all confirmed correct — this is an operational incident, not a defect.

**Concern B — backfill the existing backlog** (does not happen automatically just from fixing A, and is the explicit, verifiable way to confirm the backlog actually clears rather than assuming the resumed drain will eventually get to it): run `neo4j:reconcile --fix` per table as sized above, then `--relationships --fix` to confirm edge counts, then re-check `sync_log` PENDING counts return to near-zero.

These are independent concerns — fixing A without B leaves today's backlog dark; fixing B without A just recreates the same backlog at the next authoring burst.

---

## Priority 2 — K-01: `McpRequestContext` Trace and Architectural Correction

### 1. Context lifecycle — confirmed, and a key premise corrected

`McpRequestContext` is built **once per request**, by middleware (`McpContextHydrator` → `McpContextResolver::resolve()`), stored on the request, and reused for the whole request lifecycle. This pipeline covers all of `/api/ai/*` and `/api/mcp/*` — i.e., `GraphBrowserController`, `OntologyController`, `AskController`, and every MCP tool.

**Correction to the premise this investigation was asked to test**: "is `$scope` in `GraphBrowserController` a different context object than the one `GraphQueryService` receives?" — **No. It is the identical object**, built by the identical middleware/resolver pipeline. `GraphBrowserController` and `OntologyController` both extend `AiController` and call the same `$this->scope($request)` helper. The centralized and decentralized paths diverge only in what each does *after* receiving the same context — `GraphBrowserController` additionally computes `restrictedStudentIds()` before using it; `GraphQueryService`/`EntityResolver` don't.

**New finding — a second, independent construction site exists**: `ChatbotController::scope()` builds its own `McpRequestContext` directly from the Laravel session (not JWT, not `McpContextHydrator` at all), for a live route (`/chatbot`, session-middleware only). This matters because it feeds into the exact same unscoped `EntityResolver::resolve('student', ...)` call via `AskService::resolveCase()` (see below) — a fix placed only in the primary middleware path would miss this second entry point entirely.

### 2. Every consumer, classified (314 files reference `McpRequestContext`; classified by mechanism and spot-checked rather than individually audited — not tractable at that count)

- **Bucket A — needs the fix**: `GraphQueryService`, `EntityResolver`. (Full method list below.)
- **Bucket B — the ~150-file MCP "Tool" family** (`app/Mcp/Tools/*.php`): has the *same shape* of gap (role+tenant only, no class/teacher narrowing) — confirmed on sampled examples. This is the **pre-existing norm** across this entire tool family, not something unique to the KG; fixing it is a much larger, separate effort outside this task's scope, but it sharpens the overall picture — class-scoped narrowing (`TeacherClassScopeService`) is the *exception* in this codebase (7 files reference it total), not the rule.
- **Bucket C — the 7 files already using `TeacherClassScopeService`**: `GraphBrowserController`, `PalApiAuth` middleware, `StudentActivityReportController`, three PAL Context Graph controllers. These gate at the controller/middleware layer *before* reaching `GraphQueryService`/`EntityResolver`, and where they do call into those classes, it's only for non-student-identity entities via a deliberately self-escalated hardcoded admin context. **Don't need the fix.**
- **Bucket D — `ExamAssessmentGraphReasoningEngine`**: fixed superadmin context for curriculum-metadata lookups only, never individual students. **Doesn't need the fix.**
- **Bucket E — new finding: the conversational/chatbot stack is a second live path to the same gap.** `AskService::resolveCase()` resolves a named student two ways — an MCP tool search (role-gated only, Bucket B) and, on fallback, the exact `EntityResolver::resolve('student', ...)` call this audit already flags. Reached from both `AskController` (goes through the main middleware pipeline) **and** `ChatbotController` (bypasses it entirely, per the new finding in §1).
- **Bucket F — the remaining ~140 files**: sampled pattern is tenant/role/year scoping of domain-specific SQL with no generic entity-graph traversal and no student-identity ambition — reasoned by sampling, not individually confirmed for every file.

### 3. The "parallel construction" question — resolved: there is no parallel construction

The brief asked whether `McpRequestContext` might be built somewhere structurally unable to reach `TeacherClassScopeService`. **Confirmed this does not hold** for the primary construction site: `McpContextResolver::resolve()` already has `$userId` and `$selectedInstituteId` resolved locally, and the raw `is_admin`/`is_student`/`user_profile_id` fields needed to replicate `AdministratorCheck`'s decision, before the final context object is even built — reaching `TeacherClassScopeService::allowedStudentIds($userId, $selectedInstituteId)` from there is trivial, not blocked. It only "holds" for `ChatbotController::scope()` in the sense that nobody has written the call there yet — not because of any structural barrier (the same two inputs are already available at that call site too).

### 4. Exact affected methods

**`GraphQueryService.php`**: `traverse()` (line 111), `neighbours()` (193), `expandNode()` (268), `expandIncomingViaGraph()` (352, private), `expandViaSql()` (492, private), `expandViaGraph()` (586, private — **raw Cypher, does not go through the SQL chokepoint at all**), `resolveFromValue()` (793, private), `loadNode()` (838, private), `applyScope()` (877, private — the single real SQL-side chokepoint). `availableRelations()` (239) does **not** need it — metadata only, no `$context` param.

**`EntityResolver.php`**: `resolve()` (32), `resolveOne()` (75), `applyTenantScope()` (160, private — the single real chokepoint). `candidateEntities()` (114) does **not** need it.

**Metadata gap found**: `EntityDefinition` has no field identifying "this entity's rows are student-identity-bearing." The only existing precedent is a hardcoded `in_array($node->entityKey, ['student','fee_student'], true)` check elsewhere — any real fix needs equivalent metadata (a new `EntityDefinition` flag, or a mirrored hardcoded allow-list), which is a second, distinct piece of work from adding the context field itself.

### 5. Recommended architectural correction

**Add a nullable `?array $restrictedStudentIds = null` field directly to `McpRequestContext`** (option a), populated at construction the same way `GraphBrowserController` already does it. Rejected the decorator approach (b) — every affected method already type-hints the concrete class directly, not an interface, so a decorator is *more* invasive, not less. Rejected mirroring `GraphModuleBrowser`'s separate trailing-parameter pattern (c) — that would mean changing 2 public signatures plus 8 private helpers plus every call site, versus (a)'s zero signature changes (every chokepoint already has `$context` in scope). The constructor's properties are `public readonly` and positional, so a new trailing defaulted parameter requires zero changes to any of the ~24 existing construction call sites or the ~290 read-only consumers.

**Concrete implementation steps** (described, not performed): (1) inject `AdministratorCheck`/`TeacherClassScopeService` into `McpContextResolver` and compute the restriction before constructing the final context — covers `/api/ai/*` and `/api/mcp/*`; (2) apply the identical computation independently inside `ChatbotController::scope()`, since it bypasses `McpContextResolver` entirely — **this is the single easiest way for a fix to look complete while still leaking**, confirmed not previously flagged; (3) add the actual enforcement inside `GraphQueryService::applyScope()` and `EntityResolver::applyTenantScope()`, gated on the new `EntityDefinition` metadata; (4) **residual risk, flagged not fixed**: `GraphQueryService::expandViaGraph()`/`expandIncomingViaGraph()` are raw Cypher and don't go through `applyScope()` at all — not exploitable today because the class's own docblock confirms student-reaching edges are all SQL-side until two specific, currently-unscheduled migration phases land, but the fix will silently stop covering that traversal the day those phases ship unless the equivalent Cypher-side clause is added at the same time. Recommend a docblock note now, pointing back at this.

---

## Priority 3 — G-01: Six-Endpoint Security Matrix

Re-ran the exhaustive search from prior rounds; **confirmed the count is still exactly 6** — no 7th Pipeline-A-reading endpoint exists.

| # | Endpoint | Tenant check (where/how) | Before/after Cypher | Null-safe? | Org scope beyond tenant | Route role gate |
|---|---|---|---|---|---|---|
| 1 | `JobRoleGraphController::show()` | `s_user_jobrole` ownership + `deleted_at IS NULL` | Before | **Yes**, explicit `!== null` guard | None — any tenant member reads the whole job role | **None** — `api.token` only |
| 2 | `DepartmentGraphController::show()` | `hrms_departments` ownership + `deleted_at IS NULL` | Before | **Yes** | None | **None** |
| 3 | `OrganizationGraphController::show()` | Identity check — tenant *is* the org id | Before | **Yes** | Strongest of the 6 — can only ever request one's own org | **None** |
| 4 | `SkillHeatmapController::drillGraph()` | `hrms_departments` ownership (no `deleted_at` check) | Before, **plus** a full post-Cypher re-verification of every returned id | **New finding: not independently null-safe** — see below | Dept-level pre-check; strongest post-check of the 6 | **None** |
| 5 | `MobilityTransferController::departmentSkillImpact()` | Ownership of the *transfer row*, trusting its already-tenant-checked department/user ids | Before | Yes, via a trait that returns an error response on failure | **No post-Cypher re-verification at all**, unlike #4's near-identical query | **None at all** — no middleware on the route; enforced purely in-controller |
| 6 | `ReportingLineController::graph()` | `tbluser` ownership (no `deleted_at` check) | Before | Yes, same trait pattern as #5 | None, by explicit design ("a health figure, not a secret") | **None at all** — same as #5 |

**Shared-enforcement nuance, sharper than prior rounds**: the *identity/tenant-id resolution* step is actually shared by all 6 (`ResolvesApiIdentity::apiTenantId()`, with #5/#6 reaching it via a thin wrapper) — a request-supplied tenant id is always ignored in favor of the token's real organization. What genuinely drifts is the **per-resource ownership predicate**: 3 of 6 check `deleted_at IS NULL`, 3 don't; only #4 re-verifies Cypher results against tenant afterward.

**Existing test coverage**: `tests/Feature/GraphControllerTenantIsolationTest.php` covers **#2 and #3 only**, across 4 test methods (cross-tenant-same-as-unknown-id shape, parameter-can't-override-token, unauthenticated-401). **#1, #4, #5, #6 have zero automated tests anywhere in the repo** — confirmed by grep across all of `tests/` for every relevant controller/route name.

**Missing test scenarios, concrete enough to write directly**: for each of #1/#4/#5/#6 — seed a victim record in tenant B, request it as an authenticated tenant-A caller, assert the identical empty-graph/404 shape as a genuinely-unknown id, and assert `Neo4jService::getClient()` is never reached (the existing test file's stub-throws pattern proves this, not just that the JSON happens to be empty). For #5 and #6 specifically, also add an unauthenticated-caller test — since neither has route middleware, these are the *only* thing that would catch a future regression removing the in-controller check.

**Two new findings beyond all prior rounds**:
1. **`SkillHeatmapController`'s tenant check is not independently null-safe.** It feeds the resolved tenant id straight into `where('sub_institute_id', $subInstituteId)` with no `!== null` guard (unlike #1/#2/#3). Laravel's query builder special-cases `where($col, null)` to `whereNull($col)` — so if the tenant ever resolved to `null` here, the query would accidentally match every row with no tenant rather than matching nothing. Not exploitable today because the route's `RequireApiToken` middleware already guarantees a non-null tenant before the controller runs — but this makes it a single point of failure (remove or misconfigure that one middleware line in a future refactor, and this silently becomes an accidental-pass rather than fail-closed).
2. **`drillGraph()` and `departmentSkillImpact()` run near-identical Cypher against the same untagged graph but apply asymmetric trust in the result.** `drillGraph()` re-verifies every returned id against SQL before use, with its own docblock explaining why ("the graph has no sub_institute_id to filter on"). `departmentSkillImpact()` — built from the same template, per its own route comments — has no equivalent re-verification; its safety today rests entirely on SQL ids being globally unique with no cross-tenant collision in this schema, not on the code proving it structurally. Limited blast radius (response is aggregate counts only, no names) but a real, concrete instance of "pattern drift between independent implementations."
