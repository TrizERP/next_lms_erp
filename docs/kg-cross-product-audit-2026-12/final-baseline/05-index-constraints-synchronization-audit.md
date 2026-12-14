# Deliverable 5 of 8 — Index, Constraints and Synchronization Audit

Phase 4 of the audit brief: indexes, constraints, duplicate prevention, idempotent synchronization, batch processing, retry handling, failure recovery, SQL↔Neo4j sync consistency. This document contains the single most urgent material in the whole audit series — §3 and §4 below. Confidence legend as in `01`.

---

## 1. K-12 — Live Neo4j indexes & constraints **[2026-12-08 LIVE]**

`SHOW INDEXES` / `SHOW CONSTRAINTS` run live against `bolt://dev.triz.co.in:7688`.

**Pattern confirmed**: a `UNIQUENESS` constraint exists for essentially every one of the ~116 declared labels, in **two generations side by side** — a legacy natural-key constraint (e.g. `chapter_chId_unique` on `Chapter.chId`, `student_stuId_unique` on `Student.stuId`) and a newer `uid`-based constraint (e.g. `uid_standard` on `Standard.uid`, `uid_task` on `Task.uid`). This matches the architecture's documented migration from natural-key MERGE targets to a uniform `uid` scheme — both generations are live simultaneously, consistent with a mid-migration state rather than a completed cutover. No orphaned/dangling constraint (a constraint referencing a label with zero live nodes) was spot-checked at scale this session.

No index/constraint anomaly was found — every constraint observed is a `BTREE`/`UNIQUENESS` type on a label this audit already expected from `GraphSchema.php`'s declared whitelist. **VERIFIED.**

## 2. G2G — Live Neo4j indexes & constraints **[2026-12-08 LIVE]**

`SHOW INDEXES` / `SHOW CONSTRAINTS` run live against `bolt://dev.triz.co.in:7687`.

**Already-documented constraints, confirmed present**: `g2g_node_uid_unique` (UNIQUE on `:G2gNode(uid)`), `g2g_node_tenant_idx` (`:G2gNode(sub_institute_id)`), `g2g_node_source_idx` (`:G2gNode(source_table, source_pk)`), plus per-label lookup indexes for `Competency`, `Course`, `CrmOpportunity`, `CrmOrganization`, `Framework`, `KasbaItem`, `Person`, `Task`. **VERIFIED — matches the architecture doc's §6 claim exactly.**

**Documented "planned Phase 3" indexes — confirmed NOT yet live**: `g2g_node_name_idx` and label-specific `(sub_institute_id)` indexes for `Person`, `JobRole`, `Department`, `Competency`, `Task`, `CrmLead`, `CrmOrganization`, `CrmOpportunity` do not appear in the live index list. **MISSING, as documented** — the doc correctly frames these as not-yet-built, not a discrepancy.

**New finding this session**: Pipeline A's bare, untagged labels also carry real DB-level `UNIQUENESS` constraints on their business keys — `jobrole_jobRoleId_unique` (JobRole.jobRoleId), `department_deptId_unique`, `organization_orgId_unique`, `student_stuId_unique`, `kasba_kasbaId_unique`, `knowledge_knowledgeId_unique`, `ability_abilityId_unique`, `attitude_attitudeId_unique`, `behaviour_behaviourId_unique`, `skill_name_unique`. This nuances the architecture's framing of Pipeline A as having "no merge-key concept" — it has no `uid` scheme and no tenant stamp, but its MERGE targets are DB-enforced-unique, the same guarantee Pipeline B gets from `g2g_node_uid_unique`, just on a different key. **VERIFIED, not previously documented.** No conflict was found between these per-label constraints and the fact that `:G2gNode`-tagged nodes of the same labels also carry the plain business-key property (e.g. a canonical `:Department:G2gNode` node also has `deptId`) — consistent with `hrms_departments.id` being a single global auto-increment primary key shared across all tenants in SQL (not independently confirmed via schema inspection this session, but is the only explanation consistent with the constraint being live and `ONLINE` with no apparent violation).

Two unlabeled `LOOKUP` indexes (`index_343aff4e`, `index_f7700477`) are Neo4j's standard default token-lookup indexes (all-labels / all-relationship-types) — not a finding.

## 3. Synchronization architecture — idempotency, batching, retry (VERIFIED, both products)

| | K-12 Outbox/Drain | G2G Pipeline B |
|---|---|---|
| Idempotency | Every write a `MERGE` on the label's unique property | `uid = g2g:<Label>:<sub_institute_id>:<pk>`, MERGE-based |
| Batch size | 750 (raised from a lower default 2026-12-01 after a measured throughput test) | 500 (config default) |
| Row claiming | `FOR UPDATE SKIP LOCKED` | `SELECT...FOR UPDATE` claim-and-flip, **no `SKIP LOCKED`** (deliberate MariaDB 10.1 compatibility choice) |
| Retry | Per-row retry to 5 then `FAILED`, interval-based (not exponential backoff) | Exponential backoff `10·2^min(attempts,5)` capped 300s, dead-letter after 5, `--requeue-dead-letters` flag |
| Row selection | "Fair-share" across tables — added after a 26k-row FeeRecord backlog once starved every other table for 40 hours under strict FIFO | — |
| Overlap protection | `withoutOverlapping(5)` — raised after a killed run once held the mutex 24h, silently disabling sync for a day | — |
| Drift detection | `neo4j:reconcile --fix`, scheduled daily 02:30 — compares MariaDB row-by-row against Neo4j rather than trusting pipeline status (explicitly motivated by a real past incident: `sync_log` showed 100% success while a row was absent from Neo4j) | `g2g:graph-reconcile` — read-only SQL-vs-Neo4j count comparison, no scheduled cadence confirmed |

Both are real, already-built, idempotent-by-design tools — confirmed by direct code read and, this session, by actually running both in read-only mode (results in `03-graph-data-validation-report.md`).

**G2G structural test**: `GraphSchemaTest.php` pins exact table names and asserts no sensitive column (`password`/`otp`/`aadhar_no`/etc.) is ever projected to Neo4j — confirmed real, not aspirational.

## 4. SQL↔Neo4j synchronization consistency — CRITICAL, live, both products down right now

This is the most consequential finding in the entire audit series.

### 4.1 K-12 — `neo4j:drain` consumer stopped, confirmed still down **[2026-12-08 LIVE]**

`sync_log` `MAX(processed_at)` across the **entire table, any status, any table** = **2026-12-05 16:43:46** — confirmed identical to the 2026-12-07 finding, meaning the consumer has not resumed in the intervening time. Zero `FAILED` rows exist anywhere, and every stuck row shows `retry_count=0` — proof the consumer never even attempted these rows; it simply stopped running, rather than running and failing.

**Current backlog, re-measured 2026-12-08**:

| Table | PENDING rows |
|---|---|
| `lms_question_mapping` (TAGGED_AS edges) | 13,022 |
| `lms_question_master` | 6,241 |
| `fees_collect` | 1,538 |
| `question_paper` | 817 |
| `attendance_student` | 58 |
| `platform_workflows` | 28 |
| `platform_workflow_run_steps` | 10 |
| `platform_workflow_runs` | 5 |
| `content_master` | 8 |
| (5 smaller tables) | 5 |
| **Total** | **21,732** |

`lms_question_master`'s max id is still **775,556** — unchanged since the 2026-12-07 reading, meaning no new question-authoring activity has occurred since then (the backlog hasn't grown from new rows in the last ~24h, though it also hasn't shrunk).

**Where the chain breaks (established 2026-12-07, re-confirmed consistent 2026-12-08)**: trigger — live and firing. Outbox write — happening continuously. **Consumer — stopped entirely at 2026-12-05 16:43:46, globally, not per-table.** Upstream causes ruled out: no migration touched the affected tables near that date; no bulk-import suppression flag is used anywhere in application code; this database is not a replication replica. **Why** the consumer stopped (OS scheduler stopped invoking `schedule:run`, a crash, or a stuck overlap-mutex outliving its 5-minute cap) is **BLOCKED** — needs host-level cron/Task Scheduler access this audit doesn't have.

### 4.2 G2G — `g2g:graph-drain` consumer also stopped. New finding, not caught in the 2026-12-07 pass. **[2026-12-08 LIVE]**

`g2g_graph_outbox` `MAX(processed_at)` across **all** statuses = **2026-12-04 11:31:42**. Status breakdown: `pending` 691, `done` 206, `processing` 0, `failed` 0, `dead_letter` 0. Zero `FAILED`/`dead_letter` rows, same signature as K-12's outage — the consumer isn't erroring out, it simply isn't running. **650 new rows were created in just the last 24 hours**, all landing as `pending` with nothing processing them. Oldest pending row is ~242,079 seconds old (≈2.8 days), consistent with the 2026-12-04 11:31:42 stoppage.

**This was not flagged by the 2026-12-07 audit pass**, which only identified G-02 ("whether the OS invokes `schedule:run` on this host is unconfirmed") as a theoretical risk. It is now a confirmed, live, actively-worsening outage, parallel to and independent of K-12's.

### 4.3 Why this matters more than any other finding in this audit

Both products' entire Pipeline-B/Outbox-Drain governance story — idempotency, fair-share batching, exponential backoff, dead-lettering, drift detection — assumes the consumer process is actually running. All of that correctness is currently moot on both products: the consumer itself is down, not failing. The existing depth/age alerting (`next_lms_erp/app/Console/Kernel.php:137-156`) is apparently not sufficient on its own, since a 46+ hour (now ~3-4 day) global stoppage wasn't caught before this audit found it on either product — worth checking whether that alert actually fired and nobody acted, or didn't fire at all (itself a gap worth closing). No equivalent alerting was found or checked for G2G's side this session.

**Recoverability**: `php artisan neo4j:reconcile --fix` (K-12) and the equivalent re-enqueue path for G2G are the correct, already-built, idempotent recovery mechanisms — every write either makes is MERGE-based. **Not run this session or the prior one** — this is a live write to a shared dev graph, explicitly out of scope for a read-only audit, and needs sign-off from whoever owns the data per the brief's own BLOCKED-pending-approval instruction.

## 5. Required approvals before any recovery action

- **Restarting/killing a stuck scheduler process, or investigating host-level cron/Task Scheduler state on either host**: needs infra/ops sign-off — this audit has no host-level access.
- **Running `neo4j:reconcile --fix` (K-12) or the equivalent G2G backfill**: needs explicit approval from whoever owns each product's Neo4j data — the tools are safe/idempotent by design, but they are live writes to a shared dev graph, and this audit's mandate was strictly read-only throughout both sessions.

See `07-prioritized-gap-register.md` and `08-final-baseline-report.md` for this finding's severity/urgency ranking and recommended sequencing alongside every other finding in the series.
