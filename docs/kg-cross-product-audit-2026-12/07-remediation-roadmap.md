# K-12 & G2G Knowledge Graph — Final Remediation Roadmap

Final deliverable of the audit series (`00`–`06`). Read-only throughout this entire round — no code, config, SQL, Neo4j, or migration changes; no synchronization executed; no UI changes. Every item below distinguishes **verified fact**, **assumption/hypothesis**, and **blocked investigation** explicitly.

---

## Priority 4 — CP-01: Cross-Product Bridge Deployment Status and Owner

**Deployment status: actively in progress, not abandoned, not yet functional.** Confirmed this round via `git status` on both repos: `next_lms_erp` has uncommitted modifications to `G2GCompetencyGraphClient.php`/`CapabilityLibraryController.php`/`BrainAuthenticate.php`/`config/services.php` plus a brand-new untracked `EbIdentityLinkClient.php` and two new test files. `hp_erp` has uncommitted modifications to `ResolvesCompetencyContext.php`/`Neo4jProjector.php`/`G2gGraphProjector.php`/`bootstrap/app.php`/`routes/api.php`/the architecture doc, plus brand-new untracked `ServiceAccount`/`ServiceAccountInstitute` models, `ServiceAccountTokenResolver`, `RequireServiceToken` middleware, `ServiceAccountIssueCommand`, the three pending migrations, and two new test files. This is a coherent, in-progress "Unified KG Phase 1" change set spanning both repos simultaneously, sitting live in the exact working directories this audit reads from.

**Owner: not confirmed by name, but strongly evidenced to be active elsewhere on this machine right now.** `ListAgents` shows two peer sessions already running against the related `hpbrain_backend` (Enterprise Brain) repo — the third leg of this exact bridge (K-12 ↔ EB ↔ G2G) — one currently busy, one idle, both started within the last 1–2 hours. Per explicit instruction, this audit did **not** contact either session or anyone else to confirm ownership directly — this is an inference from timestamps and working-directory state, not a confirmed fact. **Recommendation: before anyone treats CP-01/CP-02 as an open task to assign, check whether this in-progress work already has it covered.**

**What's real on each side** (unchanged from the prior round's findings, restated here for the roadmap): K-12's two typed HTTP clients are well-built with clean unconfigured-state handling. G2G's receiving-side authorization (`RequireServiceToken` + `ResolvesCompetencyContext`, a service-account model requiring an explicit per-institute authorization row) is genuine, tenant-scoped, non-stub code. The three migrations creating its required tables are dated today and have not been run on this `hp_erp` database; `cross_product_organization_links` doesn't exist as a table anywhere checkable; no credentials are configured on either side.

---

## Priority 5 — Final Remediation Roadmap

### 1. Confirmed root causes

| ID | Finding | Root cause |
|---|---|---|
| K-10 | 21,000+ rows across 5+ tables stuck `PENDING` since 2026-12-05 16:43:46 | **CONFIRMED**: the `neo4j:drain` consumer stopped running entirely (globally, not per-table); trigger and outbox-write are both confirmed healthy. Why the consumer stopped is BLOCKED (host-level access needed). |
| K-08 | ~37,000 "dark" nodes, originally treated as one issue | **CONFIRMED, three separate causes**: `:Result` (32,258) — recoverable, tenant derivable via an existing `:Student` bridge, historical backfill never ran; `:JobRole` (3,832) — non-issue, faithfully mirrors SQL data that never had a tenant; a further slice — deliberately-untenanted reference data miscounted by an overly broad diagnostic query. |
| G-09 | ~42,500 orphan Neo4j nodes (`:Signal`/`:Evidence`/`:Case`) | **CONFIRMED**: belong to a third product, Enterprise Brain, sharing `hp_erp`'s MySQL schema, code not present in this environment. Exact SQL-vs-Neo4j count-reconciliation cause is BLOCKED (needs that repo). |
| K-01 | Decentralized KG path lacks teacher/class-scope narrowing | **CONFIRMED**: `McpRequestContext` has no field for it; `GraphQueryService`/`EntityResolver` are the two classes needing the fix; a second entry point (`ChatbotController`) independently reaches the same gap. |
| G-01/G-10 | Legacy (Pipeline-A) tenant checks reinvented per-controller | **CONFIRMED**: 6 independent implementations (not 5), all currently correct, but 4 of the 6 (#1, #4, #5, #6) have zero test coverage protecting that correctness going forward — only #2/#3 are tested, and no shared enforcement layer exists for any of them. |
| CP-01/CP-02 | Cross-product bridge non-functional | **CONFIRMED**: real code on both sides, missing database migrations (dated today, not yet run), missing credentials, missing an EB-side organization-identity-mapping table — and apparently already being actively worked on elsewhere. |

### 2. Unresolved investigation items

- **K-10**: why the `neo4j:drain` consumer process itself stopped (OS scheduler, crash, or stuck mutex) — requires host-level/infra access this audit doesn't have.
- **G-09**: the exact cause of the 5-SQL-row vs. 25,783-Neo4j-node count mismatch for `hpbrain_signals`/`:Signal` — requires the `hp-enterprise-brain` repository, not present in this environment.
- **K-09**: K-12's own unattributed orphan set (`AiAgent`/`AiCapability`/`ProductDomain`) was identified but not investigated to the depth G-09 received — same investigative approach (property sampling, relationship traversal, string-match against known SQL tables) is the recommended next step.
- **G-12**: the narrow, 2-of-5-sampled finding that canonical G2G nodes sometimes have relationship edges reaching into untagged legacy data — not quantified at scale.
- **CP-01/CP-02**: who specifically owns the in-progress bridge work and on what timeline — inferred from timestamps/peer sessions, not confirmed directly (and this audit was instructed not to ask).
- **Priority 4 of the second round (API/security live HTTP testing)**: remains BLOCKED — no authorized test credentials exist for either product; the exact blocked test list is in `03-continuation-report.md`.

### 3. Security-critical remediation

1. **K-01** — add the `restrictedStudentIds` field to `McpRequestContext`, wire it at both construction sites (`McpContextResolver` *and* `ChatbotController::scope()` — missing the second makes the fix look complete while leaking), enforce it in `GraphQueryService::applyScope()`/`EntityResolver::applyTenantScope()` gated on new student-entity metadata. Note the residual Neo4j-traversal-side gap for when currently-unscheduled migration phases eventually land.
2. **G-01 structural fix** — extract the six independently-reinvented SQL-ownership checks into one shared middleware/trait, so a 7th future Pipeline-A endpoint inherits the check instead of reinventing it an unlucky-7th time.
3. **G-01 test coverage** — add the four missing regression tests (endpoints #1, #4, #5, #6), following the exact pattern and scenarios detailed in `06-root-cause-deep-dives.md` §Priority 3 — this is cheap, concrete, and closes the single biggest "this could silently regress" risk found in either product.
4. **`SkillHeatmapController` null-safety** — add the explicit `!== null` guard before the tenant-scoped query, removing the single-point-of-failure dependency on route middleware alone.
5. **`departmentSkillImpact()` parity** — add the same post-Cypher tenant re-verification `drillGraph()` already has, closing the asymmetric-trust gap between two near-identical readers.

### 4. Data recovery requirements

1. **K-10 backfill**: `neo4j:reconcile --entity=lms_question_master --limit=<sized to current gap> --fix`, then the same for `lms_question_mapping` and `question_paper`, then `--relationships --fix` to confirm edge counts. Already-built, safe, idempotent tool — not run this pass per instruction.
2. **K-08 `:Result` backfill**: re-derive tenant via the already-existing `:Student` bridge or `question_paper_id` for the 32,258 affected nodes, and correct `ResultGraphProjection.php`'s docblock, which currently and incorrectly asserts this is unfixable.
3. **K-08 `:JobRole`**: no recovery needed or possible — confirmed non-issue.
4. Recommend excluding deliberately-untenanted reference labels (`Framework`, `Occupation`, `Degree`, reference `Exam`) from any future "tenant coverage" diagnostic, so they stop being miscounted as leaked/dark data the way they were in the original K-08 finding.

### 5. Synchronization reliability improvements

1. **Resolve the live K-10 outage first** (Priority 5, item 9 below has the sequencing) — this is the one finding in the entire audit series that gets worse every day it's left alone.
2. The existing outbox-depth-and-age alert (`Kernel.php:137-156`) is apparently not sufficient on its own, since a 46+ hour global stoppage wasn't caught before this audit found it — worth checking whether that alert actually fired and nobody acted, or whether it didn't fire at all (which would itself be a gap worth closing).
3. Both products share the identical open question — whether the OS-level `schedule:run` invocation is actually configured and running on the host serving each application (K-02 for K-12, G-02 for G2G) — this should be confirmed directly with infra/ops rather than inferred again from code, since this audit's inference tools (code reading, `sync_log` timestamps) have now been pushed as far as they can go without that access.
4. Consider a process-level healthcheck/supervisor for the `neo4j:drain` consumer specifically (not just the depth/age alert on the queue it drains), since this incident shows the consumer itself silently stopping is the actual failure mode, not merely falling behind.

### 6. API and integration improvements

1. **Cross-product bridge (CP-01/CP-02)**: once ownership is confirmed (see Priority 4 above), the concrete remaining dependency chain is: run the 3 pending `hp_erp` migrations → create a real `service_accounts` row + `service_account_institutes` authorization row → issue that account a token, placed in `next_lms_erp`'s `G2G_API_TOKEN` → build/confirm EB's identity-links endpoint and populate real organization-mapping data → issue an EB credential, placed as `EB_API_TOKEN`. None of this was performed; listed here only as the order, per the "do not build the bridge" instruction.
2. G2G's six legacy endpoints have no role-level authorization gate at all (only tenant-ownership) — worth a product decision on whether that's intentional (any authenticated tenant member should see this data) or should gain an explicit permission check, independent of the structural shared-trait fix in item 3.2 above.

### 7. Dependencies and ownership

- **K-10's root cause (why the consumer stopped)**: depends on infra/ops, host-level access — not resolvable from either application's own code or database.
- **CP-01/CP-02**: appears to already be owned by work in progress elsewhere (see Priority 4) — depends on confirming that, not on assigning it fresh.
- **Everything else** (K-01, G-01 structural fix + tests, K-08/K-10 data backfills, the two G-01 hygiene fixes): purely application-level, no external dependency — these can be scheduled and implemented independently of the two items above.

### 8. Risk and priority matrix

| Finding | Severity | Urgency | Why |
|---|---|---|---|
| K-10 (sync consumer down) | **Critical** | **Immediate** | Live, actively growing, affects 5+ tables and compounds daily; also a canary for a deeper operational gap (the alert that should have caught this) |
| K-01 (decentralized KG exposure) | High | High | Live, structural, exposes individual student records beyond intended scope today |
| G-01/G-10 (legacy endpoint pattern) | High (structural) / Medium (current exploit) | Medium | No live exploit found, but a real, already-recurred pattern with 4 of 6 endpoints uncovered by tests |
| K-08 `:Result` backfill | Medium | Low-Medium | Historical, bounded, recoverable whenever convenient — not growing |
| G-12 (canonical→legacy edge leakage) | Low-Medium | Low | Narrow, unquantified, no confirmed live consumer trusts the broken assumption yet |
| CP-01/CP-02 (bridge) | Informational | Low (for this audit) | Apparently already being actively worked on; this audit's job is to not duplicate it |
| G-09 (Enterprise Brain orphans) | Informational | Low | Correctly attributed, no exposure through G2G's own governed surfaces |
| K-09 (unattributed K-12 orphans) | Unknown | Low-Medium | Not yet investigated to G-09's depth — recommend doing so before calling it closed |
| Hygiene items (dead code, stale comments, unused config) | Low | Low | Carry forward from `01-gap-register.md`, unchanged |

### 9. Recommended implementation sequence

1. **Get the K-10 consumer running again** (infra/ops action — restart/diagnose the scheduler or hung process).
2. **Backfill K-10's accumulated backlog** via `neo4j:reconcile --fix`, per table, then verify.
3. **Confirm whether CP-01/CP-02 is already owned** by the in-progress work found this round, before scheduling any bridge-related work.
4. **Implement the K-01 fix** (both construction sites, the enforcement chokepoints, the entity metadata) — this is the clearest live security-relevant gap with a fully-traced, low-risk fix design already in hand.
5. **Extract G-01's shared enforcement trait and add the 4 missing tests** — cheap, concrete, closes the "silently regresses a 7th time" risk.
6. **Fix the two G-01 hygiene items** (`SkillHeatmapController` null-guard, `departmentSkillImpact()` post-check parity).
7. **Decide on and perform the K-08 `:Result` backfill** — bounded, not urgent, but currently real data is dark.
8. **Investigate K-09 to G-09's depth**, and quantify G-12 at scale, before closing either out.
9. **Everything in `01-gap-register.md` not already addressed above** (dead code removal, stale comments, unused config) — lowest priority, no urgency.

### 10. Required approvals before any destructive or database-changing action

- **Restarting/killing the stuck scheduler process or investigating host-level cron/Task Scheduler state (K-10, item 1 above)**: needs infra/ops sign-off — this audit has no host-level access and shouldn't be the one deciding how that's resolved.
- **Running `neo4j:reconcile --fix` for the K-10 backfill**: needs explicit approval from whoever owns the K-12 Neo4j data — even though the tool is safe/idempotent by design, it is a live write to the shared dev graph and this audit's mandate was strictly read-only throughout.
- **The K-08 `:Result` tenant backfill**: same — needs sign-off from the data owner before any write, plus a decision on whether the ~32,258-row scale is worth doing in one pass or incrementally.
- **The `McpRequestContext`/`GraphQueryService`/`EntityResolver` code change (K-01 fix)**: needs normal code-review/PR approval — flagged here only because it touches a security-relevant boundary, so it should not be merged without that review regardless of how low-risk the design appears.
- **The G-01 shared-trait extraction**: same — normal review, flagged because it touches all 6 legacy endpoints at once.
- **Any step in the cross-product bridge's dependency chain** (running hp_erp's 3 pending migrations, creating a service account, issuing credentials): needs approval from whoever owns that in-progress work (see Priority 4) — this audit explicitly did not attempt or recommend doing any of it unilaterally.
- **Contacting the peer sessions/team about bridge ownership**: per this round's explicit instruction, not done; the user was asked directly and declined for now — revisit if the roadmap above needs that confirmed rather than inferred.
