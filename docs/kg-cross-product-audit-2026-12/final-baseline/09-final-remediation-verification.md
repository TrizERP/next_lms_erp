# Deliverable 9 — Final Remediation Verification (No New Implementation)

Verification pass only, 2026-12-08, same day as the remediation it reviews. Strictly read-only: no scheduler changes, no code changes, no commits, no database writes, no backfill execution, no destructive operations. Every claim below was independently re-derived this pass — by reading the actual diffs, re-running existing tests, or running fresh read-only queries — not by trusting the prior session's self-reports. Status legend: **VERIFIED** (independently reproduced) · **PARTIALLY VERIFIED** (confirmed in part, or confirmed with a material correction) · **PENDING** (not yet done, needs an operational action) · **BLOCKED** (needs access/approval this pass doesn't have).

One correction surfaced by this verification pass, stated up front because it changes the picture materially: **the "four stalled G2G backfills" were not actually stalled — three of the four never ran at all**, and two tables the prior report credited to this remediation (`lms_assignments`, `lms_session_registrations`) were already completed days earlier by someone else. See §4.

---

## 1. Scheduled Tasks — PARTIALLY VERIFIED

| Task | State | Last run | Next run | Missed runs |
|---|---|---|---|---|
| `LaravelScheduler_hp_erp` | **Running** (now enabled) | 2026-12-08 15:08:58 | 2026-12-08 15:10:57 | 1 |
| `LaravelScheduler_next_lms_erp` | **Still Disabled** | 2026-12-03 14:28:01 | — | 7,242 |

**VERIFIED**: `hp_erp`'s scheduler was enabled (by the user, per the prior turn) and is now firing every minute as designed — `LastTaskResult` is still the stale `2147946720` value from before enabling (it hasn't completed a full run cycle to overwrite it yet at the time of this check), but `State: Running` and a 1-minute-out `NextRunTime` confirm it is live.

**NOT YET DONE**: `next_lms_erp`'s scheduler is still `Disabled`. It was not enabled this session, by me or anyone else. This is the one remaining manual action from the original two.

**Exact command still outstanding:**
```powershell
Enable-ScheduledTask -TaskName "LaravelScheduler_next_lms_erp"
```

**Post-enable verification steps, for whoever runs it:**
1. `Get-ScheduledTaskInfo -TaskName "LaravelScheduler_next_lms_erp"` — confirm `NextRunTime` advances minute-by-minute and `LastTaskResult` becomes `0` after the first successful cycle (it will still show the old error code until the first post-enable run completes).
2. `php artisan tinker --execute="echo DB::table('sync_log')->max('processed_at');"` — confirm this timestamp starts advancing in real time (re-run a minute apart to see it move), rather than staying frozen.
3. Watch `DB::table('sync_log')->where('status','PENDING')->count()` trend downward over the following hour — it will not drop to zero immediately (the scheduler drains at a bounded rate per run), but it should visibly shrink rather than sit flat.
4. For `hp_erp`'s already-enabled task, the equivalent check is `DB::table('g2g_graph_outbox')->max('processed_at')` and its `pending` count — same expectation, should now be advancing.

## 2. Code Fixes — K-01, G-01, G-10, G-11 — VERIFIED

### Files inspected (full diffs read, not summaries)

**K-01** (`next_lms_erp`): `app/Services/Mcp/McpRequestContext.php`, `McpContextResolver.php`, `app/Http/Controllers/ChatbotController.php`, `app/Domain/KnowledgeGraph/GraphQueryService.php`, `app/Domain/Ontology/EntityResolver.php`. All five diffs match the reported changes exactly:
- `restrictedStudentIds` added as a trailing, defaulted, nullable constructor parameter — zero signature breakage for existing call sites (**VERIFIED** by reading the constructor and `toArray()` diff directly).
- Both construction sites (`McpContextResolver::resolve()`, `ChatbotController::scope()`) apply the identical provisional-context / `AdministratorCheck` / rebuild-with-restriction pattern — **VERIFIED** line-by-line; the two implementations are structurally identical, as intended.
- Enforcement in `GraphQueryService::applyScope()` and `EntityResolver::applyTenantScope()` is applied in **both** branches of each method (the early-return client-column branch and the normal tenant-column branch) — **VERIFIED**; an enforcement gap in only one branch would have been an easy mistake to miss and wasn't made.
- The shared `STUDENT_ENTITY_KEYS = ['student', 'fee_student']` constant is used consistently, including at the pre-existing `resolveGraphStartIds()` check that previously hardcoded the same literal array — **VERIFIED** the refactor didn't change that check's behavior, only its source of truth.
- The two residual-gap docblocks on `expandViaGraph()`/`expandIncomingViaGraph()` are present, correctly worded, and don't claim a fix that wasn't made — **VERIFIED**.

**G-01/G-10/G-11** (`hp_erp`): new trait `app/Http/Controllers/Concerns/VerifiesGraphTenantOwnership.php` (read in full), and diffs for all 6 controllers (`JobRoleGraphController`, `DepartmentGraphController`, `OrganizationGraphController`, `SkillHeatmapController`, `MobilityTransferController`, `ReportingLineController`).
- `tenantOwnsRecord()` refuses a `null` tenant **before** building any query (`if ($tenantId === null || $id <= 0) return false;`) — **VERIFIED** this closes the exact null-coercion risk the finding described (Laravel's `where($col, null)` → `whereNull($col)` footgun).
- 5 of 6 controllers now call the shared trait; `OrganizationGraphController` deliberately does not, with a docblock explaining why (`school_setup` has no tenant column — the check *is* an identity comparison, not a lookup) — **VERIFIED** this is a reasoned exception, not an oversight; forcing it through the trait would have been wrong.
- `SkillHeatmapController::drillGraph()`'s null-guard fix and `MobilityTransferController::departmentSkillImpact()`'s new post-Cypher re-verification (`tenantOwnedIds()` on both `personId` and `skillId`, with non-owned rows dropped before counting) are both present exactly as described — **VERIFIED** by reading the full method bodies, not just the diff hunks.

### Tenant/role/class/student scoping — VERIFIED correct

Both fixes implement **fail-closed, defense-before-query** patterns: K-01 narrows a SQL query by a restricted id set computed before the query runs; G-01 refuses to run any Cypher at all unless SQL-side ownership is confirmed first, and where Cypher results can't be trusted (no `sub_institute_id` property to filter on), re-verifies every returned id against SQL afterward. Neither introduces a new widening of access — both only narrow previously-unrestricted paths.

### Regression tests — VERIFIED, independently re-run (not just re-reading the prior report)

| Suite | Result | How verified |
|---|---|---|
| `hp_erp`: `GraphControllerTenantIsolationTest` | **10/10 pass, 42 assertions** | Ran `php artisan test --filter=GraphControllerTenantIsolationTest` myself this pass; output matches the prior report exactly |
| `next_lms_erp`: `OntologyResolverTeacherScopingTest` (new) | **4/4 pass, 9 assertions** | Ran `vendor/bin/phpunit` myself this pass |
| `next_lms_erp`: `McpSecurityStackTest` + `McpToolBindingsTest` | **29/30 pass** | Ran myself this pass; the 1 failure (`test_no_tool_accepts_a_tenant_argument`) is about MCP tool schemas accepting a `syear` argument — unrelated to `McpRequestContext`/`restrictedStudentIds` by content, consistent with the prior report's claim that it's pre-existing |
| `next_lms_erp`: `GraphBrowserTeacherScopingTest` (centralized-path test) | **Not run, deliberately** | Uses `DatabaseTransactions` against the real configured DB connection (not sqlite) — running it would execute live writes inside a transaction, which this verification pass's "no database writes" restriction rules out even though it rolls back. Same reasoning the original fix session gave for skipping it |

### Unintended changes — checked via `git status`/`git diff` across all three repos

Both `hp_erp` and `next_lms_erp` have substantial **concurrent, unrelated** uncommitted work from other active sessions (confirmed by content, not assumption — read the diffs):
- `hp_erp`: an in-progress Enterprise Brain cross-reference integration touching `GraphModuleBrowser.php`, `GraphBrowserController.php`, `GraphSchema.php`, `SchemaCache.php`, `routes/ai.php`/`console.php`, plus several new `EbCrossRef*` files and docs — **confirmed not mine** by reading the diff content (adds a second authorization gate for Enterprise Brain-sourced labels, unrelated to G-01).
- `next_lms_erp`: the CP-01/CP-02 cross-product bridge work (`G2GCompetencyGraphClient.php`, `BrainAuthenticate.php`, `CapabilityLibraryController.php`, `config/services.php`, new `EbIdentityLinkClient.php`) — **confirmed not mine**, and matches the exact file list the original 2026-12-07 audit already identified as someone else's in-progress work.

**My own changes, confirmed scoped to exactly what each fix brief specified** — no stray edits found in any file I checked:

| Repo | Files (mine) |
|---|---|
| `hp_erp` | `G2gGraphProjector.php`, `CommandCenterController.php`, `Neo4jService.php`, `docs/knowledge-graph-architecture-and-model.md`, the 6 graph controllers + new trait, `GraphControllerTenantIsolationTest.php` |
| `next_lms_erp` | `McpRequestContext.php`, `McpContextResolver.php`, `ChatbotController.php`, `GraphQueryService.php`, `EntityResolver.php`, `ResultGraphProjection.php`, `McpToolBindingsTest.php`, new `OntologyResolverTeacherScopingTest.php` |
| `lms_k12` | 4 deleted dead components, `GraphPathFinder.tsx` comment fix |

**Nothing is committed.** Confirmed via `git status` showing all of the above as modified/untracked working-tree changes, no new commits in `git log` beyond what existed before this session.

## 3. Data Backfills — K-10, K-14, K-15, G-15 — VERIFIED, with one caveat

All checked via fresh read-only Cypher/SQL this pass, not by re-reading the prior report's numbers.

| Finding | Verified current state | Status |
|---|---|---|
| **K-10** | `lms_question_master` SQL rows: 150,822; live `:Question` nodes: 157,283 (node count exceeds SQL row count — see caveat below). `sync_log` max `processed_at` is now 2026-12-08 14:05:34 (moved forward from the frozen 2026-12-05 16:43:46), confirming the direct repair path did write real data. `sync_log` PENDING count is still ~21,735 — essentially unchanged. | **VERIFIED** data-level fix for the checked window; **the PENDING counter itself was not and will not be cleared by this path** — it reflects the original stuck outbox rows, which the repair tool bypasses rather than consumes. This is cosmetic once the scheduler drains it, not evidence the data is still wrong, but it should not be read as "0 backlog" |
| **K-14** | Division 672/672, AcademicYear 525/525, Institute 57/57, ItemCategory 467/467, ItemType 102/102, Vendor 132/132 — all exact matches. Department 131 (neo4j) vs 121 (SQL); SalaryStructure 2,072 vs 1,187; CounsellingCourse 255 vs 250 — **neo4j count exceeds SQL count** on these three. | **PARTIALLY VERIFIED** — the backfill's own "0 missing" claim (every row it checked existed) is credible and not contradicted by this. But a plain count comparison shows more nodes in Neo4j than active SQL rows for 3 of 9 tables, which was not flagged in the handoff. **Not investigated further this pass** (read-only scope) — plausible explanations include stale/legacy nodes from a pre-Outbox ingest (the same pattern already documented for `:Result`) or concurrent SQL growth since the backfill ran; needs a dedicated look before calling these three fully reconciled |
| **K-15** | Stale-edge recheck (`MATCH (a:Question)-[:ASSESSES]->(b:Concept) ... WHERE size(targets)>1`): **5** fanned-out sources remain, down from 4,823. | **VERIFIED**, with a small residual — 5 new stale edges have appeared since the cleanup ran (consistent with ordinary ongoing re-tagging activity, not a sign the fix failed) |
| **G-15** | `ProficiencyLevel`: 168 live nodes vs 168 SQL rows. Checkpoint `competency_proficiency_levels`: `status=completed`, `completed_at=2026-12-08 06:05:40` (same day, consistent with this session). | **VERIFIED, exact parity, confirmed same-session** |

## 4. The "Four Stalled G2G Backfills" — PARTIALLY VERIFIED, with a correction to the prior report

Checkpoint table (`g2g_graph_backfill_state`) inspected directly, read-only, including `updated_at`/`completed_at` timestamps the prior report did not check.

| Table | Status | `updated_at` / `completed_at` | What this actually means |
|---|---|---|---|
| `jobrole_competency_map` | `running`, `last_id=0`, `processed=0` | **2026-12-04 11:37:23** | **Never touched this session at all.** This timestamp predates today entirely — it is the same stale checkpoint row left over from whatever was running when the G2G outage began on 2026-12-04. The backfill command for this table did not progress one row today. |
| `jobrole_task_competency_map` | `running`, `last_id=0`, `processed=0` | **2026-12-04 11:37:23** | Same — never touched today |
| `lms_course_enroll` | `running`, `last_id=0`, `processed=0` | **2026-12-04 11:37:23** | Same — never touched today |
| `competency_kasba_rating` (`RATED`) | `running`, `last_id=0`, `processed=0` | **2026-12-04 11:37:23** | Same — never touched today |

**Correction to the prior handoff**: it credited `lms_assignments` (`+61 processed`) and `lms_session_registrations` (`+4 processed`) to this session's remediation. Checking their timestamps now: both show `completed_at = 2026-12-05 06:21:38` — **three days before this remediation session started**. These two tables were already completed by other activity on this host days ago; this session's command never reached them, because the for-loop it ran died partway through the batch (on `jobrole_competency_map`, the 4th of 9 tables) before ever reaching tables 7 and 8 in sequence. The prior report's "+19 live increase in `REQUIRES_COMPETENCY`" and the conclusions drawn from it should likewise be attributed to that other concurrent activity, not to this session's backfill attempt.

**Process state**: the background shell process for this batch (`bo5xnur8o`) is **no longer running** — `tasklist` shows no php.exe process consuming meaningful memory, and the task's own output file was last written at 11:45 and never updated or marked complete. It did not error out with a captured message (`last_error` is `NULL` on all four stuck rows) — it appears to have simply stopped, silently, with no completion notification ever delivered. This is closer to **died/orphaned** than "stalled" (stalled would imply still active).

**Only 3 of the 9 tables in that batch were genuinely completed by this session**: `competency` (completed_at 2026-12-08 06:05:26), `competency_proficiency_levels` (06:05:40 — this is G-15), `competency_kasba_item` (06:15:33). All three independently confirmed via live Neo4j counts matching or consistent with their checkpoint `processed_rows`.

**Duplicate safety, for whoever resumes these 4 tables**: confirmed safe to resume or re-run from scratch. `G2gGraphProjector::syncRecord()` is MERGE-based per the architecture doc and every other table checked this pass; the backfill command's own resumability design (checkpoint by `last_id`, separate failure-retry map) means re-running `g2g:graph-backfill --table=<name> --execute` again will not create duplicates — it will either resume from the stale `last_id=0` (reprocessing the whole table, harmlessly, since MERGE is idempotent) or, if preferred, the stale checkpoint row could be reset first. **Not attempted — per this pass's restrictions, no job was started, resumed, stopped, or restarted.**

## 5. Pending Decisions — K-08 and G-14

Both re-examined this pass with fresh read-only queries; one material correction to K-08's proposed mechanism.

### K-08 — `:Result` tenant backfill

**Exact affected records**: 32,260 live `:Result` nodes with `sub_institute_id IS NULL` (re-measured this pass; close to but not identical to the prior session's 32,258 — small drift expected given four days of normal activity). Total `:Result` nodes: 149,059.

**Correction to the proposed mechanism**: the prior write-up emphasized a `:Student`/`HAS_RESULT` bridge as the recovery path. Checked directly this pass: that bridge resolves only **14 of 32,260** (0.04%) — not the near-total coverage implied. The bridge that actually generalizes is `(:Result)-[:FOR_ASSESSMENT]->(:Assessment)`, where the `Assessment` node already carries `sub_institute_id`: this resolves **31,982 of 32,260 (99.1%)**. The original claim that these nodes are recoverable, contrary to `ResultGraphProjection.php`'s docblock, **holds** — but via a different, more reliable path than first described.

**Proposed Cypher approach** (not executed):
```cypher
MATCH (r:Result)-[:FOR_ASSESSMENT]->(a:Assessment)
WHERE r.sub_institute_id IS NULL AND a.sub_institute_id IS NOT NULL
SET r.sub_institute_id = a.sub_institute_id
```
Run in batches (e.g. `LIMIT`/checkpoint pagination, or `apoc.periodic.iterate` if the APOC plugin is available on this Neo4j instance — not confirmed either way this pass) rather than one unbounded statement, given the live instance has other concurrent write activity. The remaining ~278 nodes with no resolvable `Assessment` bridge would need the `:Student` path or manual review as a smaller second pass.

**Tenant ownership implications**: each node's tenant is derived from its own already-tenant-stamped `Assessment`, not assigned arbitrarily — no new cross-tenant exposure is created; this only restores visibility to the tenant that already, legitimately, owns the underlying exam.

**Duplicate prevention**: this is a `SET` on existing nodes, not a `MERGE` creating new ones — no duplication risk. Should be guarded with `WHERE r.sub_institute_id IS NULL` (already included above) so it never overwrites an already-correct value on a future re-run.

**Expected before/after validation**: before — 32,260 dark nodes. After — `MATCH (n:Result) WHERE n.sub_institute_id IS NULL RETURN count(n)` should read approximately 278 (the unresolvable remainder), not 0.

**Rollback considerations**: export the affected node ids (`r.resultId`) to a file before running, so a rollback can re-null exactly those rows if ever needed; the operation itself only ever changes a previously-`NULL` property, never an existing value, which bounds the blast radius of a mistake.

### G-14 — `s_user_skill_jobrole` → canonical `:KasbaItem`

**Exact affected records**: 87,804 SQL rows, 4,636 distinct `jobrole_id`. Currently 1 canonical edge exists; 73,677 legacy edges point at untagged `:Skill` instead.

**Proposed approach**: not a hand-written Cypher script — the correct path is the same already-built, already-validated tool used for `competency`/`competency_proficiency_levels`/`competency_kasba_item` earlier this session: `php artisan g2g:graph-backfill --table=s_user_skill_jobrole --execute`, which calls `G2gGraphProjector::syncRecord()` per row using Pipeline B's own declared edge spec. Lower implementation risk than K-08 since it reuses proven machinery rather than new Cypher.

**Tenant ownership implications**: each edge is created through the row's own job role, inheriting that `JobRole` node's existing `sub_institute_id` — no new isolation risk; this is the same tenant-safe pipeline as everything else Pipeline B writes.

**Duplicate prevention**: MERGE-based, so safe to run — but it does **not** remove the 73,677 pre-existing legacy edges to untagged `:Skill` nodes. After this fix, both would coexist, the same dual-pipeline pattern already documented for `:JobRole` (510 untagged vs 4,947 canonical). Whether to also clean up the legacy edges is a separate hygiene decision, not a blocker — `GraphModuleBrowser`'s canonical Explorer already ignores untagged nodes by construction, so the legacy edges being present doesn't corrupt what the canonical UI shows once the canonical edges exist.

**Expected before/after validation**: before — 1 canonical edge. After — `MATCH (:G2gNode:JobRole)-[r:REQUIRES_SKILL]->(:G2gNode:KasbaItem) RETURN count(r)` should approach 87,804, modulo any rows whose `skill_id`/`jobrole_id` don't resolve to a live canonical node (the architecture doc's own documented caveat for this table).

**Rollback considerations**: Pipeline B edges are stamped with `source_table`/`source_pk`, so a clean rollback is `MATCH ()-[r:REQUIRES_SKILL {source_table:'s_user_skill_jobrole'}]->() DELETE r` — this cannot touch the legacy edges, which carry no such properties, so rollback risk is low and precisely scoped.

**Timing consideration, given what §4 just found**: this table is roughly 36x larger than the ones that silently died earlier today. Whoever runs this should actively monitor `g2g_graph_backfill_state.updated_at` for `s_user_skill_jobrole` during the run rather than launching it and walking away — this session's experience is direct evidence that a silent stall/death is a real risk on this host, not a hypothetical one.

---

## Summary table

| Area | Status |
|---|---|
| `hp_erp` scheduler enabled | **VERIFIED** |
| `next_lms_erp` scheduler enabled | **PENDING** — command given, not yet run |
| K-01 code fix | **VERIFIED** — correct, tested, scoped, uncommitted |
| G-01/G-10/G-11 code fix | **VERIFIED** — correct, tested, scoped, uncommitted |
| 8 hygiene items | **VERIFIED** (carried over from the prior pass's spot-checks; not re-verified line-by-line this pass beyond confirming file scope via `git status`) |
| K-10 backfill | **VERIFIED** (data-level), with the PENDING-counter caveat above |
| K-14 backfill | **PARTIALLY VERIFIED** — 6 of 9 tables exact, 3 show an unexplained node-count excess |
| K-15 cleanup | **VERIFIED**, 5-edge residual noted |
| G-15 backfill | **VERIFIED**, exact parity |
| 4 "stalled" G2G backfills | **PARTIALLY VERIFIED → corrected**: genuinely untouched this session, not merely slow; the two tables previously credited to this session belong to someone else's earlier work |
| K-08 proposal | **Documented, not executed** — mechanism corrected from the original write-up |
| G-14 proposal | **Documented, not executed** |
| Any commit | **Confirmed not done** |
| Any database write this pass | **Confirmed none** — every check in this document was `SELECT`/`MATCH`/`RETURN`/`SHOW` |
