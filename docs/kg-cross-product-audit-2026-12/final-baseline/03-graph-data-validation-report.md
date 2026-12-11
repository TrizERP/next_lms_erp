# Deliverable 3 of 8 — Graph Data Validation Report

Phase 2 of the audit brief: node identity/uniqueness, relationship direction/cardinality, duplicates, orphans, missing nodes/relationships, tenant leakage. Consolidates `01-gap-register.md` / `05-updated-findings-register.md` (2026-12-07) with fresh live reconcile runs (2026-12-08, this session, read-only — `neo4j:reconcile` and `g2g:graph-reconcile`, both run without `--fix`). Confidence legend as in `01`.

**Scope honesty, stated up front, per the brief's "never report an untested feature as working" instruction**: this is targeted, evidence-backed validation across the specific tables/labels checked, not an exhaustive entity-level diff of every one of K-12's ~116 or G2G's 32 labels. Both products' own reconcile tooling was run live this session, which is a real upgrade from "spot-check" toward "systematic" for the tables each tool covers — but `g2g:graph-reconcile`'s own on-screen limitation notice is accurate and repeated here: **matching counts do not prove entity-level correctness or freshness.** A table showing "counts match" could still have wrong rows and missing rows cancelling out.

---

## 1. K-12 — Node-level validation **[2026-12-08 LIVE]**

`php artisan neo4j:reconcile --limit=3000` (no `--fix`), checking the newest 3,000 rows per table against live Neo4j presence (both uid-keyed and legacy-keyed conventions checked, per the command's own documented dual-check logic).

**Clean (0 missing) on 42 of 58 checked tables** — including `tblstudent`→StuDetail, `tblstudent_enrollment`→Student, `chapter_master`→Chapter, `lms_concept`→Concept, `lms_curriculum`→Curriculum, `lms_units`→Unit, `lms_lesson_plan`→Lesson, all exam/CoScholastic reference tables, `fees_breackoff`→FeeRecord, `s_users_skills`→Competency.

**Drift found (16 tables)** — two different causes, both real:

| Table | Label | Checked | Missing | Likely cause |
|---|---|---|---|---|
| `lms_question_master` | Question | 3,000 | **3,000 (100%)** | Active outage — see `07` K-10 |
| `question_paper` | Assessment | 3,000 | 831 | Active outage |
| `fees_collect` | FeePayment | 3,000 | 26 | Active outage |
| `attendance_student` | AttendanceRecord | 3,000 | 58 | Active outage |
| `content_master` | TeachingResource | 3,000 | 8 | Active outage |
| `platform_workflows` | WorkflowChain | 34 | 28 | Active outage |
| `platform_workflow_runs` | WorkflowRun | 9 | 5 | Active outage |
| `platform_workflow_run_steps` | WorkflowRunStep | 19 | 10 | Active outage |
| `lms_online_exam` | Result | 3,000 | 2 | Small residual, consistent with known historical `:Result` backfill gap (K-08) |
| `employee_salary_structures` | SalaryStructure | 1,187 | 26 | **Not in the sync_log PENDING list — a separate, previously-undocumented drift, not explained by the current outage** |
| `counselling_course` | CounsellingCourse | 250 | 5 | Same — undocumented, pre-existing drift |
| `division` | Division | 672 | 180 (27%) | Same — undocumented, pre-existing drift |
| `academic_year` | AcademicYear | 525 | 107 (20%) | Same — undocumented, pre-existing drift |
| `hrms_departments` | Department | 121 | 17 (14%) | Same — undocumented, pre-existing drift |
| `school_setup` | Institute | 57 | 1 | Same — undocumented, pre-existing drift |
| `inventory_item_category_master` | ItemCategory | 467 | 378 (81%) | Same — undocumented, pre-existing drift |
| `inventory_item_type` | ItemType | 102 | 96 (94%) | Same — undocumented, pre-existing drift |
| `inventory_vendor_master` | Vendor | 132 | 86 (65%) | Same — undocumented, pre-existing drift |

**New finding, this session**: the second group (SalaryStructure, CounsellingCourse, Division, AcademicYear, Department, Institute, ItemCategory, ItemType, Vendor — 9 tables, 896 rows) is **not** part of the `sync_log` PENDING backlog the current K-10 outage produces — these tables show no PENDING rows in `sync_log` at all. This means these specific gaps predate the current outage and are a separate, previously-uncatalogued drift pattern, most likely from before Outbox/Drain existed in its current form or from a sync path that doesn't log to `sync_log` at all for these tables. **NOT VERIFIED** — root cause not investigated further this pass; flagged as a new gap-register item (K-14) rather than assumed to be outage-related.

Total: **4,864 rows missing from the graph** across the 3,000-row-per-table sample window (not a full-table count for large tables — see `07`/`08` for the separate, exact `sync_log` PENDING total of 21,732, which IS an exact full count for the outage-affected tables specifically).

## 2. K-12 — Relationship-level validation **[2026-12-08 LIVE]**

`php artisan neo4j:reconcile --relationships` (no `--fix`). **20 of 30 K-12-defined edge types are actively maintained by the live sync** as of today; the other 10 are explicitly documented "NO SOURCE" cases (column/table doesn't exist — by design, not a defect) rather than silent gaps.

**Stale-edge finding, materially worse than previously documented**: the command's stale-edge check (source node has >1 target for a relationship type that should be single-valued; MariaDB's current value disagrees with the extra target(s)) found:

| Edge | Fanned-out sources | Stale edges | Prior documented count (2026-09-28) |
|---|---|---|---|
| `(Question)-[:BELONGS_TO]->(Chapter)` | 37,689 | 10 | 7,143 (resolved since) |
| `(Question)-[:ASSESSES]->(Concept)` | 4,828 | **4,823** | 283 |

The `ASSESSES` stale-edge count grew from 283 (documented, resolved-looking) to 4,823 live today — a 17x increase. **VERIFIED live, 2026-12-08.** This is report-only by the tool (no `--fix` was run); the edges are not deleted. **NOT VERIFIED**: whether this growth happened gradually or in a burst, and whether it's connected to the same root cause as the current drain outage (plausible — `previousTarget()`-based stale-edge prevention depends on the same `TableGraphProjection::enqueue()` path that the outage has stopped running, so a re-tagging event during the outage window would produce exactly this kind of unprevented duplicate). Flagged as gap-register K-15.

## 3. G2G — Node-level validation **[2026-12-08 LIVE]**

`php artisan g2g:graph-reconcile` (read-only by design — the command has no `--fix` option at all). Full table in `02-module-node-relationship-mapping.md` §B.1. Summary: **36 of 37 node tables compared, overall node coverage 99.8%** (124,463 SQL active rows vs. 124,272 live `:G2gNode` count across the same tables). Two real gaps:

- `competency` → `:Competency:G2gNode`: 244/267, 91.4% — 23 rows never synced.
- `competency_proficiency_levels` → `:ProficiencyLevel:G2gNode`: **0/168, 0%** — the tool's own "missing labels" check flags this explicitly: zero nodes of this label exist in Neo4j at all, not even unstamped legacy ones. The architecture doc (`hp_erp/docs/knowledge-graph-architecture-and-model.md` §4.2, row #16) documents this as already implemented with a live `HAS_PROFICIENCY_LEVEL` relationship. **Live data contradicts the doc.** New finding this session, not caught 2026-12-07.

## 4. G2G — Relationship-level validation **[2026-12-08 LIVE]**

Full table in `02` §B.2. Initial headline from the first reconcile pass read **`(JobRole)-[:REQUIRES_SKILL]->(KasbaItem)` has zero live relationships against 87,804 active `s_user_skill_jobrole` SQL rows — 100% missing.** A follow-up live check this session found that framing **wrong — corrected below.**

**Correction, same session**: `g2g:graph-reconcile` only counts relationships stamped with `{source_table: 's_user_skill_jobrole'}` — Pipeline B's convention. A direct, untagged Cypher query (`MATCH (a:G2gNode:JobRole)-[r:REQUIRES_SKILL]->(b) ...`) found **73,677 live `REQUIRES_SKILL` edges** from canonical `:G2gNode:JobRole` nodes — but pointing at **untagged, legacy `:Skill` nodes** (Pipeline A's vocabulary), not canonical `:KasbaItem` nodes. These edges carry no properties at all (no `source_table`/`source_pk`), consistent with Pipeline A's edge-writing style, which is why the reconcile tool — correctly, per its own documented design — didn't count them. Only **1** `REQUIRES_SKILL` edge exists anywhere pointing at a canonical `:KasbaItem(kasbaType:'skill')` node; `s_user_skill_jobrole` has 87,804 rows across 4,636 distinct `jobrole_id`s, roughly matching the volume of legacy edges found (73,677 — some gap remains, not fully reconciled to the row level).

**Real finding, restated accurately**: this is not a sync failure — the relationship is live and has real data behind it. It is a **pipeline-routing/architecture-drift finding**, the same class as G-01 and the documented `:JobRole` 510-vs-4,947 duplication: Pipeline A still owns `REQUIRES_SKILL` end to end (writing it directly onto the canonical `JobRole` node, since its projector matches by label regardless of the `:G2gNode` tag), while Pipeline B's `GraphSchema.php`-declared version of this same edge (meant to connect to canonical `:KasbaItem`) has essentially never been implemented — 1 edge exists, likely a one-off test write, not a real pipeline.

**Concrete user-facing impact, more precise than the original framing**: `GraphModuleBrowser` (the canonical Explorer backing `/ai/knowledge-graph`) deliberately matches only `:G2gNode:<Label>` patterns, "explicitly to avoid the confirmed-live duplication" (per `01-kg-architecture-audit.md` §2.4). Since these 73,677 edges target bare `:Skill` nodes with no `:G2gNode` tag, **the canonical Explorer UI shows zero skill requirements for any job role today**, even though the underlying data is fully populated via the legacy path. A user looking at "what skills does this job role require" through the governed, documented KG system sees an empty result for a question the graph can actually answer — just not through the path that question is supposed to use. Re-categorized as **G-14** in `07-prioritized-gap-register.md`, severity unchanged (High) but reason changed from "data missing" to "data exists, wrong pipeline, invisible through the canonical reader."

`(Person)-[:RATED]->(KasbaItem)` is genuinely, not just apparently, mostly missing: a full endpoint-tagging breakdown found only 24 live `RATED` edges anywhere (4 canonical→legacy, 20 canonical→canonical) against 1,790 SQL rows — no hidden legacy-vocabulary explanation the way `REQUIRES_SKILL` had. This one **is** a real sync gap, as originally stated. Four smaller edge tables (`HAS_KASBA_ITEM`, `REQUIRES_COMPETENCY`, `EXERCISES_COMPETENCY`, `ENROLLED_IN`, `ASSIGNED_LEARNING`, `ATTENDED`) show missing counts in the dozens-to-hundreds range, not re-investigated for a hidden legacy-pipeline explanation this session — treat as genuine gaps unless/until checked the same way `REQUIRES_SKILL` was.

## 4a. G-12 — canonical→legacy edge leakage, quantified at scale **[2026-12-08 LIVE]**

The prior session's G-12 finding (2-of-5 sample, not quantified) was run at full scale this session: `MATCH (:G2gNode)-[r]-(m) WHERE NOT m:G2gNode RETURN type(r), labels(m), count(*)`.

**Total: 78,005 edges** from a canonical `:G2gNode` into untagged legacy territory. Breakdown: `REQUIRES_SKILL`→`Skill` 73,677 (the finding above — the overwhelming majority of this total); `REQUIRES_BEHAVIOUR`/`REQUIRES_KNOWLEDGE`/`REQUIRES_ABILITY`/`REQUIRES_ATTITUTE` [sic — live typo in the relationship type itself, not a transcription error here] → `Behaviour`/`Knowledge`/`Ability`/`Attitude`, 984 each; `IS_IN_DEPT`→`Department` 163; `BELONGS_TO_ORG`→`JobRole` 149; `BELONGS_TO_ORG`→`Department` 63; `HAS_PARENT`→`Department` 5; `REQUIRES_COMPETENCY`→`JobRole` 4; `RATED`→`KasbaItem` 4; `DEVELOPS`→`Course` 3; `IS_IN_DEPT`→`JobRole` 1.

**Important scope note**: `REQUIRES_BEHAVIOUR`/`KNOWLEDGE`/`ABILITY`/`ATTITUTE` are not in Pipeline B's declared edge vocabulary at all (`02-module-node-relationship-mapping.md` §B.2 lists no such types) — these are purely Pipeline A's own 17-type vocabulary being exercised on canonical `JobRole` nodes, not a Pipeline-B sync gap. Only `REQUIRES_SKILL`, `BELONGS_TO_ORG`, `HAS_PARENT`, `REQUIRES_COMPETENCY`, `RATED`, `DEVELOPS`, `IS_IN_DEPT` overlap Pipeline B's own declared vocabulary, and of those, only `REQUIRES_SKILL` accounts for a materially large share (73,677 of 78,005, ≈94%). **G-12 is, in practice, almost entirely the `REQUIRES_SKILL` finding above, plus noise.** Confidence upgraded from PARTIALLY VERIFIED (2-of-5 sample) to **CONFIRMED** (full-scale count).

I also checked whether the `HAS_PARENT` gap (§ above, 666 live vs. 1,261 SQL-expected) has a similar hidden-legacy explanation: it does not. Full endpoint-tagging breakdown: 637 canonical→canonical, 5 legacy→canonical, 24 fully legacy = 666 total, matching the reconcile tool's count exactly — the 47% gap is real, not hidden elsewhere.

## 5. Orphan node investigation — G-09 (RESOLVED) and K-09 (open)

**G-09 — RESOLVED, CONFIRMED.** ~42,500 untagged Neo4j nodes in G2G's graph (`:Signal` 25,783, `:Evidence` 16,680, `:Case` 54) belong to a third product, **Enterprise Brain** (`hp-enterprise-brain`, internal code `eb`), which shares `hp_erp`'s MySQL database under an `hpbrain_*` prefix but whose codebase isn't checked out in this environment. Confirmed by seven independent, convergent points (full chain in the source document): `hp_erp` code explicitly disclaims writing these tables; a live `hpbrain_ai_executions.product='eb'` column value; a live `hpbrain_evidence.provenance` JSON naming the source repo and a developer's filesystem path verbatim; `next_lms_erp`'s own `SignalWriter.php` docblock confirming the lineage ("ported from hp-enterprise-brain"); verbatim content matches between live Neo4j node properties and live `hpbrain_*` SQL rows; matching relationship shapes between Neo4j edges and SQL foreign keys; zero `INSERT` into any `hpbrain_*` table anywhere in `hp_erp`'s `app/` tree. No security impact — separate tenant convention, never queried by any governed G2G path. **Residual, unresolved**: `hpbrain_signals` has only 5 live SQL rows (tenant 22, seeder-tagged) against 25,783 live `:Signal` nodes — count-reconciliation cause is **BLOCKED**, needs the `hp-enterprise-brain` repository.

**K-09 — PARTIALLY ADVANCED this session, still not fully resolved.** K-12's structural twin: unattributed `AiAgent` (45 nodes), `AiCapability` (103), `ProductDomain` (4) orphan nodes, with no writer found anywhere in `app/`, `config/neo4j_graph.php`, `database/neo4j/`, or (checked this session, broader) any `.cypher`/`.json` file in the repo — confirmed zero writers by grep.

**New evidence this session, strengthening a hypothesis without fully confirming it**: live property sampling found `AiAgent` nodes keyed like `intervention_recommendation`, `fee_arrears_detection` (reading like a registry of this platform's own AI Stack pipelines), and — critically — **`ProductDomain` nodes have exactly 4 live values: `k12`, `people_competency`, `enterprise_brain`, `shared`.** Relationship shape: `AiAgent-[BELONGS_TO_DOMAIN]->ProductDomain`, `AiAgent-[HAS_CAPABILITY]->AiCapability`, `AiAgent-[OPERATES_ON]->OntologyEntity`, `AiAgent-[DEPENDS_ON|CAN_HANDOFF_TO|SHARES_ENTITY]->AiAgent`, `AiAgent-[EXECUTED_AGENT]->OrchestrationTask`.

The literal string `enterprise_brain` appearing as a `ProductDomain` value is the same category of evidence (though weaker — one data point, not seven) that confirmed G-09's attribution to Enterprise Brain. `people_competency` also reads as plausibly G2G-side (competency/capability intelligence), not K-12-side. **Working hypothesis, NOT CONFIRMED**: this may be a cross-product AI-agent capability registry — spanning K-12, G2G, and Enterprise Brain — built and maintained by code outside all three repos checked out in this environment, structurally identical in kind to G-09 (a meta-graph belonging to a fourth, uninspectable codebase) rather than genuinely orphaned data within `next_lms_erp` itself. **BLOCKED** from full confirmation the same way G-09's residual count-drift question is — would need access to whatever system actually writes `AiAgent`/`AiCapability`/`ProductDomain`, not present in this environment. Recommend treating this as "probably not K-12's own problem to fix" rather than "unknown, needs K-12-side investigation," pending confirmation.

## 6. K-08 — The "~37,000 dark nodes" (resolved into three separate situations)

Original claim (2026-12-01 era): after K-12's tenant-leak fix, ~37,000 untagged legacy nodes became invisible to every tenant-scoped query. **Root cause now CONFIRMED to be three different situations**, not one:

1. **`:Result` (32,258 of 149,057 total) — recoverable, not permanent, contrary to the live code's own docblock.** A 10-record end-to-end trace confirmed all 10 sampled dark `:Result` nodes' underlying students have a valid `sub_institute_id` in SQL, with a `:Student` bridge node already live in the graph, and the tenant independently re-derivable a third way via `question_paper_id`. `sync_log` shows only 7,288 of 149,057 live `:Result` nodes were ever touched by the live Outbox pipeline — ~95% came from the one-time `neo4j:load` bulk import, which never created the bridging edge or ran a tenant backfill.
2. **`:JobRole` (3,832 of 5,805) — a faithful mirror of upstream data, not a graph-layer bug.** `s_jobrole` genuinely has `sub_institute_id` NULL for exactly 3,832 rows; the live graph distribution matches row-for-row.
3. **A meaningful, unquantified slice was never tenant data in the first place** — `Framework`, `Occupation`, `Degree`, reference `Exam` are deliberately untenanted seed content, swept into the original count only because the diagnostic query was a blanket `WHERE sub_institute_id IS NULL` with no distinction for "never meant to have a tenant."

**Impact**: data-integrity, not security (real data is dark, not over-exposed). Recommend excluding deliberately-untenanted reference labels from any future "tenant coverage" diagnostic.

## 7. Tenant isolation — live confirmation

**K-12's 2026-12-01 fail-closed fix holds** — no cross-tenant leak found on the centralized Explorer across either audit pass. **The decentralized path (`GraphQueryService`) has no class-scope narrowing** — a confirmed, live, structural gap, not a leak between tenants (tenant isolation itself holds) but an over-broad exposure within a tenant. Full detail in `04-api-assessment-and-contracts.md` (K-01).

**G2G's canonical Pipeline B is tenant-stamped and fail-closed on every node.** A narrow 5-record live sample found 2 of 5 canonical nodes with a relationship edge reaching into untagged (non-tenant-stamped) territory (G-12) — not a cross-tenant leak itself, but evidence that "started from a canonical node" doesn't guarantee every node reached by a hop is also tenant-safe. Not quantified at scale.

## 8. What remains for a fully systematic Phase 2 pass

- Full-scale quantification of G-12 (canonical→legacy edge leakage) via `MATCH (:G2gNode)-[r]-(m) WHERE NOT m:G2gNode RETURN type(r), labels(m), count(*)` — not run this session.
- K-09 investigated to G-09's depth.
- Root-cause split of `REQUIRES_SKILL`'s 100%-missing state (outage-caused vs. pre-existing) — see §4.
- A full per-`uid` diff (not just aggregate counts) and a per-property freshness check on both products — explicitly out of scope for the count-only reconcile tools used this session, per their own documented limitations.
