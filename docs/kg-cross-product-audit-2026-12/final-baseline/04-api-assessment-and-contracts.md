# Deliverable 4 of 8 — Existing API Assessment and API Contracts

Phase 3 of the audit brief: parameterized node lookup, relationship validation, bounded multi-hop traversal, tenant filtering, role-based filtering, safe parameterized Cypher. Consolidates `00`/`01`/`03`/`05`/`06` (2026-12-07). No new live HTTP testing was performed this session (still BLOCKED — see §4). Confidence legend as in `01`.

**Code-level assessment: complete for every KG/CG controller on both backends. Live HTTP testing: not done, explicitly BLOCKED — see §4.**

---

## 1. K-12 API contracts

### 1.1 Centralized Explorer — `GraphBrowserController` / `GraphModuleBrowser`

Routes: `routes/ai.php:482-515`, under `/api/ai/knowledge-graph/browser/*`.

| Property | Status | Evidence |
|---|---|---|
| Parameterized node lookup | **VERIFIED** | `node/{label}/{id}` — label validated via `GraphSchema::assertLabel()` before interpolation; `id` bound as Cypher param |
| Relationship validation | **VERIFIED** | Relationship types validated via `GraphSchema::assertRelationship()`/`knowsLabel()` before interpolation |
| Bounded multi-hop traversal | **VERIFIED** | `path` — shortest-path, depth capped 1–6; `node/{label}/{id}` — `relationship_limit` capped 100 |
| Tenant filtering | **VERIFIED** | `($tenantId IS NULL OR n.sub_institute_id = $tenantId)`, fail-closed since 2026-12-01; `NULL` reachable only via explicit super-admin path |
| Role-based filtering | **VERIFIED** | `TeacherClassScopeService::allowedStudentIds()`, using real `AdministratorCheck` |
| Safe parameterized Cypher | **VERIFIED** | All values bound params; labels/types validated before interpolation (the only place raw interpolation is structurally necessary in Cypher) |

**Method-by-method re-verification (2026-12-07 continuation pass)**: all 11 public actions of `GraphBrowserController`/`GraphModuleBrowser` enumerated individually. Every data-returning action (`graph`, `erpModuleGraph`, `erpSubmoduleGraph`, `search`, `path`, `nodeDetail`) threads both tenant scope and `restrictedStudentIds()`; every metadata-only action (`modules`, `erpModules`, `submodules`, `erpSubmodules`) and the one non-student action (`organizationStaff`) correctly omits the student restriction. The neighbor-expansion side of `graph()` is also confirmed guarded (a 2026-12-01 "round 2" fix closed a prior gap where only the seed node, not its neighbors, was guarded). **Conclusion: no gaps found on this path.**

### 1.2 Decentralized/Ontology path — `OntologyController` / `GraphQueryService` / `EntityResolver`

Routes: `routes/ai.php:467-473`.

| Property | Status | Evidence |
|---|---|---|
| Parameterized node lookup | VERIFIED | Same `GraphSchema` validation discipline |
| Relationship validation | VERIFIED | Same |
| Bounded multi-hop traversal | VERIFIED | `TraversalSpec` (`max_depth` 1–6, `limit` 1–200, hard-enforced) |
| Tenant filtering | VERIFIED | Fail-closed pattern present |
| Role-based filtering | **MISSING** | No `TeacherClassScopeService`-equivalent class-scope narrowing anywhere in `GraphQueryService.php` (982 lines, full-file grep) |
| Safe parameterized Cypher | VERIFIED | Same discipline, except `expandViaGraph()`/`expandIncomingViaGraph()` (raw Cypher helpers, see root-cause note below) |

**Finding K-01 (High, structural — live, not exploited)**: a staff JWT that passes the tenant gate can query any student within the institute via `/api/ai/ontology/resolve` or `/knowledge-graph/query`, while the identical data reached via the centralized Explorer is narrowed to the teacher's own classes.

**Root cause, sharpened by the continuation pass**: not a missing one-line check inside `GraphQueryService`. The shared context object the entire decentralized stack is built on, `App\Services\Mcp\McpRequestContext`, has **no field capable of carrying a restricted-student-id list at all** (its fields: `userId, role, selectedInstituteId, allowedInstituteIds, userProfileId, clientId, academicYear, termId, isAdmin, isStudent`). A fix has to start upstream of `GraphQueryService`.

**Context construction, traced fully**: `McpRequestContext` is built once per request by `McpContextHydrator` → `McpContextResolver::resolve()`, covering all of `/api/ai/*` and `/api/mcp/*`. `GraphBrowserController` and `OntologyController` both extend `AiController` and call the identical `$this->scope($request)` helper — **they receive the same context object**; they diverge only in what each does after receiving it. `GraphBrowserController` additionally computes `restrictedStudentIds()`; `GraphQueryService`/`EntityResolver` don't.

**Second entry point found this round**: `ChatbotController::scope()` builds its own `McpRequestContext` directly from the Laravel session (not JWT, not `McpContextHydrator`), for the live `/chatbot` route. It feeds the same unscoped `EntityResolver::resolve('student', ...)` call via `AskService::resolveCase()`. A fix placed only in the primary middleware path would miss this second entry point entirely.

**Every consumer classified** (314 files reference `McpRequestContext`, classified by mechanism and spot-checked, not individually audited at that count): Bucket A (needs the fix) = `GraphQueryService`, `EntityResolver`. Bucket B (~150-file MCP "Tool" family, `app/Mcp/Tools/*.php`) has the same shape of gap — the pre-existing norm across this tool family, not unique to KG; fixing it is a separate, larger effort out of scope here. Bucket C (7 files already using `TeacherClassScopeService`) — don't need the fix. Bucket D (`ExamAssessmentGraphReasoningEngine`, fixed superadmin context for metadata only) — doesn't need the fix. Bucket E — the conversational/chatbot stack is a second live path to the same gap (§ above). Bucket F (~140 remaining files) — sampled, no generic entity-graph traversal or student-identity ambition found.

**Exact affected methods**: `GraphQueryService.php` — `traverse()` (111), `neighbours()` (193), `expandNode()` (268), `expandIncomingViaGraph()` (352, private), `expandViaSql()` (492, private), `expandViaGraph()` (586, private — **raw Cypher, does not go through the SQL chokepoint at all**), `resolveFromValue()` (793), `loadNode()` (838), `applyScope()` (877, private — the single real chokepoint). `availableRelations()` (239) does not need it. `EntityResolver.php` — `resolve()` (32), `resolveOne()` (75), `applyTenantScope()` (160, private chokepoint). `candidateEntities()` (114) does not need it.

**Recommended architectural fix (not performed)**: add a nullable `?array $restrictedStudentIds = null` field directly to `McpRequestContext`, populated at construction the same way `GraphBrowserController` already does. The constructor's properties are `public readonly` and positional, so this requires zero changes to any of the ~24 existing construction call sites or ~290 read-only consumers. Rejected alternatives: a decorator (more invasive — every affected method type-hints the concrete class, not an interface) and mirroring `GraphModuleBrowser`'s trailing-parameter pattern (would mean changing 2 public signatures, 8 private helpers, and every call site). Implementation order: (1) inject `AdministratorCheck`/`TeacherClassScopeService` into `McpContextResolver`; (2) apply the identical computation inside `ChatbotController::scope()` independently, since it bypasses `McpContextResolver` entirely — **this is the single easiest way for a fix to look complete while still leaking**; (3) enforce inside `GraphQueryService::applyScope()`/`EntityResolver::applyTenantScope()`, gated on a new `EntityDefinition` metadata flag identifying student-identity-bearing entities (no such flag exists today — the only precedent is a hardcoded `in_array` allow-list elsewhere); (4) residual risk, flagged not fixed: `expandViaGraph()`/`expandIncomingViaGraph()` are raw Cypher and don't go through `applyScope()` at all — not exploitable today (the class's own docblock confirms student-reaching edges are all SQL-side until two specific, currently-unscheduled migration phases land) but the fix will silently stop covering that traversal the day those phases ship unless the Cypher-side clause is added at the same time.

### 1.3 Context Graph — `ContextGraphController` / `LearnerContextGraphService`

| Property | Status |
|---|---|
| Tenant/role filtering | **VERIFIED — the most rigorously scoped endpoint found in either product.** Enforced one layer up via `PalApiAuth` middleware: student self-only; staff scoped to assigned classes; institute admins scoped to their institute(s) with CSV multi-institute support; client-admins scoped by `client_id`; multi-client super-admin unrestricted |

**No endpoint found with zero tenant filtering on the K-12 backend.**

---

## 2. G2G API contracts

### 2.1 Pipeline-B-only readers — `GraphBrowserController` / `GraphModuleBrowser`

| Property | Status | Evidence |
|---|---|---|
| Parameterized node lookup | VERIFIED | Every Cypher match is `:G2gNode:<Label>`, never a bare label — explicitly to avoid the confirmed-live duplication (510 untagged `:JobRole` nodes alongside the canonical, fully-synced ones) |
| Bounded multi-hop traversal | VERIFIED | Depth capped 6, node cap 60 |
| Tenant filtering | VERIFIED | `WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId)`, `null` reserved strictly for a genuine platform-owner case |
| Role-based filtering | VERIFIED | Route middleware (`platformright:<capability>,view`), not per-query |
| Safe parameterized Cypher | VERIFIED | Parameterized throughout |

`ContextGraphController` reuses this same discipline. `GraphRagRetriever` (competency-gap/development-plan/mobility explain endpoints) migrated from Pipeline A to Pipeline B on 2026-12-05.

### 2.2 Pipeline-A readers — six-endpoint security matrix (G-01/G-10/G-11)

**Exhaustive search, re-run twice**: confirmed exactly 6 Pipeline-A-reading endpoints exist, no 7th.

| # | Endpoint | Tenant check | Before/after Cypher | Null-safe? | Org scope beyond tenant | Route role gate | Automated test? |
|---|---|---|---|---|---|---|---|
| 1 | `JobRoleGraphController::show()` | `s_user_jobrole` ownership + `deleted_at IS NULL` | Before | Yes | None | **None** — `api.token` only | **No** |
| 2 | `DepartmentGraphController::show()` | `hrms_departments` ownership + `deleted_at IS NULL` | Before | Yes | None | None | **Yes** |
| 3 | `OrganizationGraphController::show()` | Identity check — tenant *is* the org id | Before | Yes | Strongest of the 6 | None | **Yes** |
| 4 | `SkillHeatmapController::drillGraph()` | `hrms_departments` ownership (no `deleted_at` check) | Before + full post-Cypher re-verification | **Not independently null-safe** — see below | Dept-level pre-check; strongest post-check | None | **No** |
| 5 | `MobilityTransferController::departmentSkillImpact()` | Ownership of the transfer row, trusting already-checked dept/user ids | Before | Yes, via trait | **No post-Cypher re-verification**, unlike #4's near-identical query | **None at all** — no route middleware | **No** |
| 6 | `ReportingLineController::graph()` | `tbluser` ownership (no `deleted_at` check) | Before | Yes, same trait | None, by explicit design | **None at all** | **No** |

Only #2 and #3 are covered by `tests/Feature/GraphControllerTenantIsolationTest.php` (sqlite in-memory, stubs `Neo4jService::getClient()` to throw if ever reached for a denied tenant — a real, well-designed test, 4 methods, but only 2 of 6 endpoints). **#1, #4, #5, #6 have zero automated regression test guarding their tenant check at all.**

**Shared-enforcement nuance**: the identity/tenant-id resolution step is actually shared by all 6 (`ResolvesApiIdentity::apiTenantId()` — a request-supplied tenant id is always ignored in favor of the token's real organization). What genuinely drifts is the per-resource **ownership predicate**: 3 of 6 check `deleted_at IS NULL`, 3 don't; only #4 re-verifies Cypher results against tenant afterward. There is **no shared middleware/trait** enforcing any of this — six independent reinventions of the same check, confirmed by direct read of all six controllers.

**Two findings new to the continuation pass**:
1. `SkillHeatmapController`'s tenant check is not independently null-safe — it feeds the resolved tenant id straight into `where('sub_institute_id', $subInstituteId)` with no `!== null` guard (Laravel's query builder special-cases `where($col, null)` to `whereNull($col)`). Not exploitable today because `RequireApiToken` middleware already guarantees a non-null tenant before the controller runs, but this is a single point of failure if that middleware line is ever removed or misconfigured.
2. `drillGraph()` and `departmentSkillImpact()` run near-identical Cypher against the same untagged graph but apply asymmetric trust in the result — only `drillGraph()` re-verifies returned ids against SQL. `departmentSkillImpact()`'s safety today rests entirely on SQL ids being globally unique with no cross-tenant collision, not on the code proving it structurally.

**Missing test scenarios, concrete enough to write directly**: for each of #1/#4/#5/#6 — seed a victim record in tenant B, request it as an authenticated tenant-A caller, assert the identical empty-graph/404 shape as a genuinely-unknown id, and assert `Neo4jService::getClient()` is never reached (the existing test file's stub-throws pattern proves this). For #5/#6 specifically, also add an unauthenticated-caller test, since neither has route middleware.

### 2.3 Dead code, confirmed

`Neo4jService::createRelationship()` builds Cypher via raw string concatenation — the `$params` array it builds alongside is never bound into the query text. Confirmed dead: zero call sites anywhere in the codebase, across two independent passes. Not an active injection path.

### 2.4 Orphaned/unused endpoints

`OrganizationGraphController` and `DepartmentGraphController` have zero frontend callers (exhaustive grep of `g2gv0`). `SkillHeatmapController`'s three routes (`heatmap`, `drill`, `drill-graph`) have no frontend screen at all — API-only.

---

## 3. Cross-product bridge — CP-01 / CP-02

**Expected architecture** (real design, read directly from both repos — not inferred): a three-hop chain. (1) K-12 resolves the corresponding G2G institute via Enterprise Brain's identity-links API (`EbIdentityLinkClient::resolveG2gInstituteId()`). (2) K-12 calls G2G directly (`G2GCompetencyGraphClient`) with an `X-On-Behalf-Of-Institute-Id` header against `/api/competency/library/*` (`CompetencyLibraryController`, guarded by `ResolvesCompetencyContext`). (3) G2G's `RequireServiceToken` middleware authenticates the call as a service account (not a human Sanctum token), checks `service_account_institutes` for authorization, logs the call to `service_account_call_log`.

**Correction to the original (2026-12-07 first-pass) finding**: "G2G has no receiving endpoint at all" was **incorrect** — based on grepping for the literal client class name, not the actual routes it calls. The real endpoint (`/api/competency/library/*`) exists and is live, confirmed via a real unauthenticated HTTP round-trip returning `401 Token not provided`.

**Existing implementation, both sides**: genuine, non-stub, tenant-scoped code on both ends — K-12's two clients have clean `isConfigured()`/`configurationGap()` semantics with no silent empty-success fallback; G2G's `RequireServiceToken`/`ResolvesCompetencyContext` require an explicit per-institute authorization row rather than trusting a claimed institute, and log every call.

**Missing pieces, confirmed live**: `service_accounts`, `service_account_institutes`, `service_account_call_log` — the tables `RequireServiceToken` depends on — do not exist in `hp_erp`'s live database as of the 2026-12-07 pass. Their migrations are dated `2026_12_07_1400xx` and had not been run. `cross_product_organization_links` does not exist as a table anywhere checkable. Neither `G2G_API_TOKEN`/`G2G_API_BASE_URL` nor `EB_API_TOKEN`/`EB_API_BASE_URL` are set.

**Deployment status: actively in progress, not abandoned.** `git status` on both repos (checked 2026-12-07) shows uncommitted modifications to exactly these files plus brand-new untracked models/middleware/commands/tests — a coherent, in-progress "Unified KG Phase 1" change set spanning both repos simultaneously. Peer agent sessions were observed working the adjacent Enterprise Brain side of this exact bridge. **Recommendation, unchanged**: confirm this isn't already owned before treating CP-01/CP-02 as an open task to assign. This audit did not contact anyone to confirm ownership, per its read-only/non-interfering mandate, and did not re-check live state of this specific item on 2026-12-08 — treat the above as current as of 2026-12-07 unless re-verified.

---

## 4. Live HTTP/security testing — BLOCKED

A dedicated check (read-only code/doc search, no login attempts) confirmed: **no standing, authorized test credentials exist for either product.**

- `next_lms_erp`: no seeded demo user has a known plaintext password. `tests/Feature/Pal/ContextGraphControllerTest.php` mints its own bearer JWT with arbitrary role claims for PHPUnit's internal test client — deliberately **not used** for this audit, since minting a token with arbitrary role/tenant claims for no real backing user is functionally equivalent to bypassing authentication, which the brief prohibits. If a repo owner confirms this pattern is an authorized testing method for audit purposes, the exact runnable tests are specified in `03-continuation-report.md` §Priority 4 (`next_lms_erp/docs/kg-cross-product-audit-2026-12/`).
- `hp_erp`: seeded demo accounts use random/unknown/print-once-never-stored passwords by explicit design. No KG/graph-related test exists in this repo's own test suite at all. If credentials were provided, the highest-value tests are specified in the same source document.

No credentials were invented, no passwords were set, no authentication was bypassed, this session or the prior one.
