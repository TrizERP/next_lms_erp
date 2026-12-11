# Deliverable 2 of 8 — Module-Wise Node and Relationship Mapping

Companion to `01-kg-architecture-audit.md`. Confidence legend as defined there. Evidence dated 2026-12-07 unless marked **[2026-12-08 LIVE]**.

---

## Part A — K-12 (`next_lms_erp`)

### A.1 Label families — VERIFIED

Source: `app/Services/Graph/GraphSchema.php:50-313` (LABELS, ~116 entries) + `app/Services/Graph/GraphVocabulary.php:34-237` (family grouping).

| Family | Representative labels | Purpose |
|---|---|---|
| organization | Institute, Division, Department, Role, GradeScheme | Tenant/org structure |
| people | Staff (Teacher is dead/unused) | HR persons |
| student | StuDetail, Student, AttendanceRecord | Learner identity + live attendance (added 2026-11-27) |
| academic | Standard, Subject, Chapter, Concept, Curriculum, Unit, Lesson, Topic, Content, LearningContent, TeachingResource, AcademicYear, Period | Curriculum hierarchy. Misconception/CompetencyStandards/ChapterStandardMap are dead/unsourced |
| assessment | Assessment, Result, Question, Examination, Grade, CoScholasticArea | Exams/results/questions |
| hr_ops | leave/payroll/shift labels | Staff-operational records |
| operations | library, transport, hostel, inventory, front-desk, circulars | ERP ops |
| finance | FeeHead…FeeRecord/FeePayment | Two generations: one-off CSV ingest vs. live-synced FeeRecord/FeePayment (added 2026-11-03) |
| skills | O*NET/SQAA/skill-taxonomy | K-12's own skills graph — explicitly distinct from G2G's Competency graph on the other Neo4j server |
| platform | calendar/task/workflow/gamification, WorkflowChain/Run/RunStep (added 2026-11-24) | Cross-cutting |

`GraphVocabulary` has **no `intelligence` family** — Signal/Evidence/Case/Recommendation/Decision live over MySQL in `app/Brain/Intelligence`, not in Neo4j (distinct from G2G's Enterprise-Brain-sourced orphan nodes of the same names — see `03-graph-data-validation-report.md`, G-09).

### A.2 SQL source tables & join keys — VERIFIED (curriculum/exam/fees); PARTIALLY VERIFIED (PAL mastery)

Authoritative map: `config/neo4j.php:118+` (`projections`).

| Domain | SQL table | Neo4j label | Join key | Stability |
|---|---|---|---|---|
| Chapter | `chapter_master` | `:Chapter` | `id`→`chId` | OK |
| Concept | `lms_concept` | `:Concept` | `id`→`conceptId` | **No `lesson_id` column** — `(:Lesson)-[:COVERS]->(:Concept)` can never populate from live data; `chapter_id`→`HAS_CONCEPT` is the only working edge |
| Curriculum | `lms_curriculum` | `:Curriculum` | `id`→`curriculumId` | OK |
| Unit | `lms_units` | `:Unit` | `id`→`unitId` via `curriculum_id` | OK |
| Lesson | `lms_lesson_plan` | `:Lesson` | `id`→`lessonId`, year-scoped | OK (older ingest bug fixed) |
| Assessment | `question_paper` | `:Assessment` | `id`→`assId` | No `concept_id` column — `ASSESSES` cannot originate here |
| Question | `lms_question_master` | `:Question` | `id`→`qId` | `concept_id`/`chapter_id` are the real `ASSESSES`/`BELONGS_TO` source |
| Fees (schedule) | `fees_breackoff` | `:FeeRecord` | row `id`, hangs off `:Standard` | No `student_id` column — per-standard/section/month schedule, not a payment |
| Fees (payment) | `fees_collect` | `:FeePayment` | `student_id` FK | `is_deleted` cancellation flag unwatched until 2026-11-24 |
| PAL mastery | `pal_concept_mastery` | `(:StuDetail)-[:HAS_MASTERY]->(:Concept)` | `learner_id`→sdId, `concept_ref_id`→conceptId | `concept_ref_id` column existence **VERIFIED** live 2026-12-07 (`bigint(20) unsigned`); no FK constraint |

**Permanent join trap, confirmed permanent as of 2026-10-28**: `content_master` has 30,787 rows; only 4,632 resolve to a live `chapter_master` row via `chapter_id`. Pre-2022 content tagged against a renumbered chapter-id space with no legacy-id column. Deliberately labelled `:TeachingResource`, not `:Content`/`:LearningContent`, to avoid a silent double-key collision with those existing labels.

### A.3 Every graph-write mechanism — VERIFIED, exhaustive search per the audit brief's "no pipeline assumed unused" instruction

| # | Writer | Source table(s) | Target label(s) | Tenant enforcement | Identity/dedup key | Still invoked? |
|---|---|---|---|---|---|---|
| 1 | **Outbox/Drain** (`GraphOutbox.php`+`GraphDrain.php`) | ~40+ tables per `config/neo4j.php` | Most of the ~116-label whitelist | `sub_institute_id`, fail-closed since 2026-12-01 | `uid` | **Yes** — scheduled every minute. **Currently not processing — see `07`/`08`** |
| 2 | **Coherence projections** (`CoherenceGraphProjection.php`) | `pal_concept_mastery`, `lms_concept`, PAL tables | Concept/HAS_MASTERY/REQUIRES/CROSS_LINKS/Misconception network | `sub_institute_id`, per (tenant, standard, subject) | MERGE on declared keys | **Yes** — inline push + 5-min sweep + nightly closure |
| 3 | **`neo4j:load`** (`LoadCommand.php` + `config/neo4j_graph.php`, 8,859-line registry) | Any registered table, incl. `lms_online_exam`, `s_jobrole` | Matches registry — the dominant historical writer for `:Result` (~95% of all live `:Result` nodes came from this, not Outbox/Drain) | Per-registry rule; MERGE on `uid` | **Manual-only** — not in `Kernel.php` schedule |
| 4 | **`neo4j:cypher`** (`CypherRunCommand.php` + `database/neo4j/cypher/*.cypher`) | Module-specific | Varies | Script-dependent | Refuses DELETE/REMOVE/DROP/DETACH | **Manual-only** |
| 5 | **CAI-CORE** (`cai:seed-graph`) | Static reference content | `:Occupation`, `:Stream`, `:Subject`, `:Exam`, `:Degree`, `:StreamPolicy` | None by design (reference data) | Own convention, not `uid` — **bypasses `GraphSchema::assertLabel()` entirely** | **Manual-only** |
| 6 | **`pal:seed-framework-graph`** | Static reference content (NCDG/CASEL/Gardner/NGSS) | `:Framework` | None by design | Own convention | **Manual-only** |
| 7 | **`neo4j:copy-lms-pal`** | LMS+PAL slice | Copies into a separate instance (`config('neo4j.targets.lms_pal')`) | Preserves source tenant properties | Stamps `_migrated_from_id` | **Manual-only** |
| 8 | **Legacy residual writers** (`Helper.php:3148-3230`) | 6 call sites in `assessmentQuestionController.php`, `palController.php` | `:Question`/`:Chapter`/`:Assessment` (hardcoded labels, never validated against `GraphSchema`) | None | Hardcoded at call site | **Gated off** — `config('neo4j.writes_enabled')`, default **false** |
| 9 | **`addAssesmentController.php`** | `POST /assessment` | `:Assessment` | Same gate | Composite key `{assId, sub_institute_id}` — differs from Outbox's single-key convention | **Gated off**, same flag |
| 10 | **`ULUGraphService.php`** (PAL ULU) | PAL ULU feature data | `:LearningUnit` (new), `:Concept` matched on bare `id` — **not** `GraphSchema`'s declared `conceptId` key | Not assessed | `id` — a real dual-key collision risk, same defect class as the known `standard`/`lms_lesson_plan` issue | **Live-wired, zero live footprint** — 0 `:LearningUnit` nodes, 0 bare-`id` `:Concept` nodes confirmed by live query |

**Overlaps/duplication**: `:Result` — Outbox/Drain theoretically covers it, `sync_log` evidence shows ~95% actually came from `neo4j:load`. `:Concept` — governed writers use `conceptId`; `ULUGraphService` uses bare `id`; on a collision course if ULU ever gets real usage, no live collision yet. `:Subject`/`:Exam` — CAI-CORE reuses these bare label names for unrelated career-guidance content under a different key convention than the real curriculum labels; no explicit disclaimer found (unlike `:Framework`/`:Competency`), no live key collision found either.

### A.4 K-12 labels with no live source — VERIFIED **[2026-12-08 LIVE]**

Present in the graph, nothing updates them (`neo4j:reconcile` output, run live this session):

| Label | Expected table | Live node count | Why it cannot sync |
|---|---|---|---|
| LearningContent | `suggested_content` | 11 | Table exists but has no `concept_id`/`misconception_id`/`title`/`modality`/`bloom_level` |
| LearningObjects | `lms_learning_objectives` | 8 | Table does not exist |
| CompetencyStandards | `lms_competency_standards` | 40 | Table does not exist |
| ChapterStandardMap | `lms_chapter_standard_map` | 96 | Table does not exist |
| AssessmentTypology | `lms_assessment_typology` | 3 | Table does not exist |

---

## Part B — G2G (`hp_erp`)

### B.1 Documented node entities — VERIFIED against `GraphSchema.php` and **[2026-12-08 LIVE]** reconcile counts

Source: `hp_erp/docs/knowledge-graph-architecture-and-model.md` §4, cross-checked against `GraphSchema.php` (1,013 lines) and today's live `g2g:graph-reconcile` run. 37 node tables across 6 families; live SQL-vs-Neo4j coverage noted where it diverges from 100%.

#### Organizational Management

| SQL Table | Neo4j Label | `uid` Pattern | Live coverage **[2026-12-08]** |
|---|---|---|---|
| `school_setup` | `:Organization:G2gNode` | `g2g:Organization:{id}:{id}` | 20/20 — 100% |
| `org_details` | enriches `:Organization:G2gNode` | — | n/a (enrichment table, no node identity of its own) |
| `hrms_departments` | `:Department:G2gNode` | `g2g:Department:{sub_institute_id}:{id}` | 1,261/1,261 — 100% |
| `tbluser` | `:Person:G2gNode` | `g2g:Person:{sub_institute_id}:{id}` | 358/358 — 100% |
| `tbluserprofilemaster` | `:RoleProfile:G2gNode` | `g2g:RoleProfile:{sub_institute_id}:{id}` | 111/111 — 100% |
| `org_locations` *(ext)* | `:Location:G2gNode` | — | Planned Phase 3, not yet live |

#### Capability Intelligence

| SQL Table | Neo4j Label | Live coverage **[2026-12-08]** |
|---|---|---|
| `s_user_jobrole` | `:JobRole:G2gNode` | 4,947/4,947 — 100% |
| `s_user_jobrole_task` | `:JobRoleTask:G2gNode` | 92,669/92,669 — 100% |
| `s_competency_frameworks` | `:Framework:G2gNode` | 699/699 — 100% |
| `competency` | `:Competency:G2gNode` | **244/267 — 91.4%** (23 rows never synced) |
| `s_users_skills` / `s_user_knowledge` / `s_user_ability` / `s_user_attitude` / `s_user_behaviour` | `:KasbaItem:G2gNode` (5 `kasbaType` variants) | 100% each |
| `competency_proficiency_levels` | `:ProficiencyLevel:G2gNode` | **0/168 — 0%, entirely unsynced** — flagged by the reconcile tool itself as a "missing label" (zero nodes of this label exist at all, not even legacy-keyed). Documented in the architecture doc as already implemented (#16); live data contradicts that. See `03`/`07` |

#### Talent Management

| SQL Table | Neo4j Label | Live coverage **[2026-12-08]** |
|---|---|---|
| `talent_job_postings` → `:JobPosting:G2gNode`, `talent_job_applications` → `:JobApplication:G2gNode`, `talent_offers` → `:Offer:G2gNode`, `s_performance_goals` → `:Goal:G2gNode`, `s_performance_reviews` → `:PerformanceReview:G2gNode`, `s_mobility_talent_pools` → `:TalentPool:G2gNode` | | All 100% |
| `s_competency_certifications` *(ext)* | `:Certification:G2gNode` | Planned Phase 3, not yet live |

#### LMS & Training, HRIT & Task, Sales/Marketing/GTM, Agentic AI

All remaining documented tables (`sub_std_map`→Course, `lms_virtual_classroom`→Training, `hrms_emp_leaves`→LeaveRequest, `task`→Task, the 10 `crm_*`/`gtm_*` tables, `agentic_agents`→Agent) show **100% live coverage** as of 2026-12-08, confirming the architecture doc's claims hold for node-level sync on these tables specifically.

### B.2 Edge-only & derived relationships — VERIFIED structure; live coverage **[2026-12-08 LIVE]** shows real gaps

| SQL Table | Relationship | Live coverage |
|---|---|---|
| `competency_kasba_item` | `(Competency)-[:HAS_KASBA_ITEM]->(KasbaItem)` | 220/348 — 128 missing |
| `jobrole_competency_map` | `(JobRole)-[:REQUIRES_COMPETENCY]->(Competency)` | 2,031/2,306 — 275 missing |
| `s_user_skill_jobrole` | `(JobRole)-[:REQUIRES_SKILL]->(KasbaItem)` | **0/87,804 via the canonical path, BUT 73,677 live edges exist pointing at untagged legacy `:Skill` nodes instead of `:KasbaItem`** — Pipeline A still owns this relationship type end-to-end; Pipeline B's declared canonical version is essentially unimplemented (1 edge total). Not a sync failure — a pipeline-routing/architecture-drift finding. The canonical Explorer UI (`GraphModuleBrowser`, matches `:G2gNode:<Label>` only) shows zero skill requirements for any job role as a result. See `03` §4 and `07` (G-14) |
| `jobrole_task_competency_map` | `(JobRoleTask)-[:EXERCISES_COMPETENCY]->(Competency)` | 880/960 — 80 missing |
| `s_competency_framework_items` | `(Framework)-[:HAS_COMPETENCY]->(Competency)` | 166/166 — match |
| `competency_kasba_rating` | `(Person)-[:RATED]->(KasbaItem)` | **20/1,790 — 98.9% missing** |
| `course_competency_map` | `(Course)-[:DEVELOPS]->(Competency)` | 77/77 — match |
| `lms_course_enroll` | `(Person)-[:ENROLLED_IN]->(Course)` | 1,393/1,496 — 103 missing |
| `lms_assignments` | `(Person)-[:ASSIGNED_LEARNING]->(Competency\|KasbaItem)` | 48/60 — 12 missing |
| `lms_session_registrations` | `(Person)-[:ATTENDED]->(Training)` | 1/4 — 3 missing |
| `s_mobility_talent_pool_members` | `(Person)-[:MEMBER_OF]->(TalentPool)` | 0/0 — match (no data yet) |

FK-column-driven relationship types (not individually stamped with `source_table`/`source_pk`, so Neo4j counts here are global estimates, not per-table-verifiable) — selected notable deviations from the 2026-12-08 live run: `HAS_PARENT` 666 live vs. 1,261 SQL-expected (47% under); `FOR_DEPARTMENT` 99 live vs. 778 expected (87% under); `ASSIGNED_TASK`/`CREATED_TASK`/`EXECUTES_TASK` all materially under SQL-expected counts; `FOR_COURSE` 0 live vs. 1 expected. Full table of all 38 FK-driven types in the raw reconcile output (`g2g:graph-reconcile`, run 2026-12-08, archived alongside this document series). These are estimates per the tool's own documented limitation — not independently attributable to a specific contributing table — but the magnitude on `HAS_PARENT`/`FOR_DEPARTMENT` is large enough to warrant follow-up (see `07`).

### B.3 Every graph-write mechanism (G2G side) — VERIFIED

| # | Writer | Target label(s) | Tenant enforcement | Still invoked? |
|---|---|---|---|---|
| 1 | **Pipeline A** (`Neo4jProjector.php`) | Bare `:JobRole`, `:Department`, `:Person`, `:Competency`, `:KasbaItem`, etc. (13 labels) | None on write | **Yes** — `events:project` every 5 min |
| 2 | **Pipeline B** (`G2gGraphProjector.php`) | `:G2gNode`-tagged, 32 labels / 6 families | `sub_institute_id` on every node, fail-closed | Scheduled every minute — **not currently processing, see `07`/`08`** |
| 3 | **Enterprise Brain / `eb`** (writer not present in this repo) | `:Signal`, `:Evidence`, `:Case`, `:Hypothesis`, `:Recommendation` | `tenantId` (camelCase), independent tenant scheme | Not scheduled in `hp_erp` or `next_lms_erp`; evidence of historical bulk import plus some ongoing live writes on real tenants — see `03` (G-09) |
| 4 | `Neo4jService::createNode()` | `:Content` (shape matches `LmsDataContentNeo4j` model) | None | **Dead** — zero callers |
| 5 | `Neo4jService::createRelationship()` | n/a — builds Cypher via string concatenation, `$params` never bound | None | **Dead** — zero callers, reconfirmed this round |

**Overlaps/duplication**: `:JobRole` — 510 untagged (Pipeline A) vs. 4,947 canonical tagged (Pipeline B), confirmed unchanged across both audit rounds. A narrow live sample (5 records) found 2 of 5 canonical `:G2gNode` records with a relationship edge reaching into untagged Pipeline-A territory — canonical tagging on a node does not guarantee its relationships are isolated from legacy data (G-12, not quantified at scale).

---

## Part C — Cross-reference

K-12's ~116 labels and G2G's 32 labels share **zero** overlapping label names used for the same purpose — the one bare-name collision (`:Subject`/`:Exam` used by both K-12's CAI-CORE career-guidance seed and K-12's own curriculum data) is internal to K-12, not cross-product, since the two products run on physically separate Neo4j instances (§0 of `01`). No action needed; noted for completeness per the brief's "SQL source tables and source entity identifiers" ask.
