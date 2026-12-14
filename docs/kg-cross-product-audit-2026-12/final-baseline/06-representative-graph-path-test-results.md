# Deliverable 6 of 8 — Representative Graph Path Test Results

Phase 5 of the audit brief: K-12 LMS/PAL/EXAM relationship paths, G2G user/organization/role relationship paths, each verified against source SQL records. Confidence legend as in `01`.

**Honest framing, stated up front**: a literal Phase 5 pass means picking real record ids and walking them through the live UI/API end-to-end, comparing what the screen shows to what SQL says. That was **not** attempted — it needs real test credentials for at least one tenant with both an admin-equivalent and a restricted role on each product, which §4 of `04-api-assessment-and-contracts.md` confirms don't exist for either product without a write action (setting a password) this audit's mandate excludes. What follows instead is the next-best, fully read-only substitute: **live relationship-level reconciliation** (2026-12-08, this session) that checks each named path's actual Neo4j edge population against the SQL rows that should produce it — which is real live verification of the paths themselves, just not a UI walkthrough of a specific record.

---

## 1. K-12 — LMS curriculum paths

| Path | SQL source | Live Neo4j state **[2026-12-08]** | Verdict |
|---|---|---|---|
| `(Standard)-[:HAS_SUBJECT]->(Subject)` | `sub_std_map` | 5,837 live edges, SYNCED | **VERIFIED** |
| `(Subject)-[:HAS_CHAPTER]->(Chapter)` | `chapter_master` | 7,255 live edges, SYNCED | **VERIFIED** |
| `(Chapter)-[:HAS_LESSON]->(Lesson)` | `lms_lesson_plan` | 1,113 live edges, SYNCED | **VERIFIED** |
| `(Curriculum)-[:HAS_UNIT]->(Unit)` | `lms_units` | 66 live edges, SYNCED | **VERIFIED** |
| `(Chapter)-[:HAS_CONCEPT]->(Concept)` | `lms_concept` | 9,041 live edges, SYNCED | **VERIFIED** |
| `(Lesson)-[:COVERS]->(Concept)` | `lms_concept` (no `lesson_id` column) | 9 static edges only | **MISSING by design** — `lms_concept` has no `lesson_id`; cannot populate from live data, documented as a permanent `NO SOURCE` case, not a defect |

### Student/course path

| Path | SQL source | Live Neo4j state | Verdict |
|---|---|---|---|
| `(StuDetail)-[:HAS_STUDENT]->(Student)` | `tblstudent` | 192,292 live edges, SYNCED | **VERIFIED** |
| `(Student)-[:ENROLLED_IN]->(Standard)` | `tblstudent_enrollment` | 186,868 live edges, SYNCED | **VERIFIED** |

Node-level reconcile on the underlying tables (`tblstudent`→StuDetail, `tblstudent_enrollment`→Student) found **0 missing of 3,000 checked each** — the student/enrollment backbone is clean, live, 2026-12-08.

## 2. K-12 — EXAM assessment/question/concept paths

| Path | SQL source | Live Neo4j state **[2026-12-08]** | Verdict |
|---|---|---|---|
| `(Subject)-[:HAS_ASSESSMENT]->(Assessment)` | `question_paper` | 563 live edges, SYNCED | **VERIFIED**, but node-level: 831 of 3,000 checked `question_paper` rows missing from the graph entirely — see outage note below |
| `(Assessment)-[:HAS_QUESTION]->(Question)` | `question_paper` | 33,148 live edges, SYNCED | **VERIFIED**, but node-level: `lms_question_master`, 3,000 of 3,000 checked missing — **100% of the sampled window**, direct consequence of the active sync outage (`05-index-constraints-synchronization-audit.md` §4.1) |
| `(Question)-[:BELONGS_TO]->(Chapter)` | `lms_question_master` | 129,469 live edges, SYNCED | **VERIFIED** for existing synced questions; **10 stale duplicate edges** found (source has >1 target, MariaDB disagrees with the extra one) |
| `(Question)-[:ASSESSES]->(Concept)` | `lms_question_master` | 36,569 live edges, SYNCED | **VERIFIED** for existing synced questions; **4,823 stale duplicate edges found — a 17x increase over the 283 documented 2026-09-28.** See `03-graph-data-validation-report.md` §2 (K-15) |

**Path-level conclusion for EXAM**: the relationship *mechanics* are correctly built where sync has run (SYNCED status, correct edge direction and cardinality confirmed) — but the live outage means **any question authored after 2026-12-05** is entirely absent from this path end-to-end, and a substantial, newly-grown set of already-synced questions carry a stale `ASSESSES` edge pointing at a concept their SQL row no longer agrees with. A UI walkthrough today, for any of the 6,241 unsynced questions, would show a real divergence between the screen and SQL.

## 3. K-12 — PAL learning activity / mastery paths

| Path | SQL source | Status |
|---|---|---|
| `(Student)-[:MASTERS]->(Concept)` | Computed from result aggregates, owned by the PAL coherence pass | `NO SOURCE` in the reconcile tool's classification — not a row-level FK, by design |
| `(StuDetail)-[:HAS_MASTERY]->(:Concept)` (Coherence projection) | `pal_concept_mastery` | **PARTIALLY VERIFIED** — `concept_ref_id` column confirmed to exist live (2026-12-07 `SHOW COLUMNS`), but no FK constraint contractually guarantees its target table; not re-walked against a specific live record this session |
| `(Concept)-[:PREREQUISITE_OF]->(Concept)` | Derived by pairing concepts within one chapter, not a MariaDB relationship | 7,958 live edges, `NO SOURCE` classification (by design, not a defect) |
| `(StuDetail)-[:HAS_ATTENDANCE]->(AttendanceRecord)` | `attendance_student` | 4,999 live edges, SYNCED; node-level: 58 of 3,000 checked missing (outage-related) |
| `(StuDetail)-[:MADE_PAYMENT]->(FeePayment)` | `fees_collect` | 214,569 live edges, SYNCED; node-level: 26 of 3,000 checked missing (outage-related) |
| `(Standard)-[:HAS_FEE_SCHEDULE]->(FeeRecord)` | `fees_breackoff` | 120,244 live edges, SYNCED; node-level: 0 missing |

**Not independently walked this session**: a specific PAL mastery record end-to-end through the actual coherence-map UI. Code-level tracing (which SQL feeds which Cypher) is complete per `01`/`02`; a live UI/API confirmation needs real credentials (BLOCKED, `04` §4).

## 4. G2G — User/organization/department paths

| Path | SQL source | Live Neo4j state **[2026-12-08]** | Verdict |
|---|---|---|---|
| `(Person)-[:BELONGS_TO_ORG]->(Organization)` | `tbluser.sub_institute_id` | FK-driven, global estimate 6,778 live vs. 6,566 SQL-expected across 3 contributing tables (Department/Person/JobRole combined) | **PARTIALLY VERIFIED** — aggregate is close but not independently attributable to this specific edge alone |
| `(Person)-[:WORKS_IN]->(Department)` | `tbluser.department_id` | 334 live vs. 335 SQL-expected | **VERIFIED**, 1 row off |
| `(Department)-[:BELONGS_TO_ORG]->(Organization)` | `hrms_departments.sub_institute_id` | Node-level: `hrms_departments`→Department 1,261/1,261, 100% | **VERIFIED** |
| `(Department)-[:HAS_PARENT]->(Department)` | `hrms_departments.parent_id` | **666 live vs. 1,261 SQL-expected — 47% under** | **NOT VERIFIED as complete** — a real, sizeable gap, not previously flagged; this is an estimate (FK-driven, not individually stamped), but the magnitude warrants follow-up |
| `(Department)-[:HEADED_BY]->(Person)` | `hrms_departments.head_user_id` | 35/35 | **VERIFIED** |

## 5. G2G — User/role/permission paths

| Path | SQL source | Live Neo4j state **[2026-12-08]** | Verdict |
|---|---|---|---|
| `(Person)-[:HAS_PROFILE]->(RoleProfile)` | `tbluser.user_profile_id` | 356 live vs. 358 SQL-expected | **VERIFIED**, 2 rows off |
| `(Person)-[:HOLDS_JOBROLE]->(JobRole)` | `tbluser.jobtitle_id` | 299 live vs. 323 SQL-expected | **NOT VERIFIED as complete** — 24 rows short, not previously flagged |
| `(JobRole)-[:IS_IN_DEPT]->(Department)` | `s_user_jobrole.department_id` | 5,259 live vs. 4,947 SQL-expected (live count exceeds SQL — likely stale edges from prior deletes not yet drained, consistent with the reconcile tool's own stated interpretation for negative diffs) | **PARTIALLY VERIFIED** |
| `(JobRole)-[:REQUIRES_SKILL]->(KasbaItem)` | `s_user_skill_jobrole` | 0 live edges to canonical `:KasbaItem`, but **73,677 live edges to untagged legacy `:Skill` nodes** via the same relationship type | **Corrected finding — not missing, mis-routed.** Pipeline A still writes this edge directly onto the canonical `JobRole` node, targeting its own legacy `:Skill` vocabulary; Pipeline B's declared canonical version is essentially unbuilt. The canonical Explorer UI only matches `:G2gNode:<Label>` patterns, so it shows this relationship as empty for every job role despite the data existing. See `03-graph-data-validation-report.md` §4 (G-14) |
| `(JobRole)-[:REQUIRES_COMPETENCY]->(Competency)` | `jobrole_competency_map` | 2,031 live vs. 2,306 SQL — 275 missing (12%) | **NOT VERIFIED as complete** |

**Path-level conclusion for G2G user/org/role**: the organizational backbone (Person/Department/Organization structure) is close to fully synced with only small, single-digit-percent gaps — consistent with "healthy, occasionally-lagging pipeline." The **competency/skill layer** is split between two different failure modes: `REQUIRES_SKILL` isn't missing — it's live and populated (73,677 edges) but mis-routed through the legacy pipeline onto untagged `:Skill` nodes the canonical Explorer UI never matches, so the UI shows it as empty while the data genuinely exists; `RATED` (24 of 1,790 live, no hidden legacy copy found) and `REQUIRES_COMPETENCY` (275 of 2,306 missing, 12%) are real, ordinary sync gaps with no such explanation. Either way, "what skills does this job role require" — core to the Capability Intelligence module's value proposition — does not work correctly today through the governed KG system, just for two different underlying reasons depending on which edge you ask about.

## 6. Summary — what Phase 5 established and what it didn't

**Established, with live evidence**: every named relationship type in the brief's example paths exists in the graph with correct direction and (where checked) plausible cardinality; the specific places where a live UI walkthrough would show wrong data today are now identified by table/edge, not just suspected (K-12: any question authored after 2026-12-05, any `ASSESSES` edge among the 4,823 stale ones; G2G: any `REQUIRES_SKILL` query, any `RATED` query, any newly-created record on either product since its respective outage began).

**Not established**: a genuine end-to-end UI/API walkthrough of one specific, named real record on either product, comparing exactly what a screen shows to what SQL says for that one record. This remains **BLOCKED** on the absence of authorized test credentials, as detailed in `04-api-assessment-and-contracts.md` §4, and is the natural next step if credentials are ever made available for this specific purpose.
