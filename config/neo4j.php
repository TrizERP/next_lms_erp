<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Neo4j Database Connection
    |--------------------------------------------------------------------------
    */
    
    'host' => env('NEO4J_HOST', 'localhost'),
    'port' => env('NEO4J_PORT', 7687),
    'username' => env('NEO4J_USERNAME', 'neo4j'),
    'password' => env('NEO4J_PASSWORD', 'neo4j'),
    'uri' => env('NEO4J_URI', 'bolt://localhost:7687'),
    // HTTP transaction endpoint, same server/credentials, different port. Used only by
    // neo4j:copy-lms-pal, which switched off the Bolt driver entirely after it proved
    // unreliable for this one-time bulk transfer — see that command's docblock.
    'http_uri' => env('NEO4J_HTTP_URI'),

    /*
    |--------------------------------------------------------------------------
    | Secondary target connections
    |--------------------------------------------------------------------------
    |
    | Additive only — the keys above (`uri`/`username`/`password`) stay pointed
    | at the K12 graph and remain what every live sync pipeline (A/B) writes to.
    | `targets.lms_pal` is consumed ONLY by `neo4j:copy-lms-pal`, a one-time
    | seed copy into a brand-new, separate Neo4j instance dedicated to LMS+PAL
    | work. It does not change where ongoing sync writes.
    |
    */
    'targets' => [
        'lms_pal' => [
            'uri'      => env('NEO4J_LMSPAL_URI'),
            'http_uri' => env('NEO4J_LMSPAL_HTTP_URI'),
            'username' => env('NEO4J_LMSPAL_USERNAME', 'neo4j'),
            'password' => env('NEO4J_LMSPAL_PASSWORD'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Application writes to Neo4j  (decision RESIDUAL-WRITERS, 2026-08-10)
    |--------------------------------------------------------------------------
    |
    | Master switch for every application-path write to the graph. Defaults to
    | FALSE so the migration rebuild cannot be polluted by live traffic: three
    | routes still write to Neo4j (POST /lms/pal, POST /assessment_question/store,
    | POST /neo4j/assessment) and any of them firing during the rebuild seeds
    | nodes under the old key convention — that is defect D2, reintroduced.
    |
    | Reads are NOT affected. The artisan loader (neo4j:load) bypasses this flag
    | deliberately; it is the one component that is supposed to write.
    |
    | Turn back on at Phase 15 (live sync), not before.
    |
    */
    'writes_enabled' => filter_var(env('NEO4J_WRITES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Live application -> graph sync  (Phase 15)
    |--------------------------------------------------------------------------
    |
    | Deliberately a SEPARATE switch from `writes_enabled` above. That flag
    | gates the three *legacy* writer routes (POST /lms/pal,
    | POST /assessment_question/store, POST /neo4j/assessment), which still key
    | nodes under the pre-migration convention — turning it on reintroduces
    | defect D2. This flag gates only the App\Services\Graph projections, which
    | write the keys the live graph actually uses.
    |
    | Leave `writes_enabled` false and this true: new application data reaches
    | the graph, the legacy writers stay muted.
    |
    */
    'sync_enabled' => filter_var(env('NEO4J_SYNC_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    /*
    | When a projection throws (Neo4j down, bolt timeout), record the entity in
    | the `neo4j_sync_outbox` table so `php artisan neo4j:sync-drain` can retry.
    | The originating HTTP request NEVER fails because of a graph error.
    */
    'outbox_enabled' => filter_var(env('NEO4J_OUTBOX_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    /*
    | Max retries the drain command will make before marking a row 'failed'.
    */
    'outbox_max_attempts' => (int) env('NEO4J_OUTBOX_MAX_ATTEMPTS', 5),

    /*
    |--------------------------------------------------------------------------
    | Graph size budgets  (neo4j:verify G6/G7)
    |--------------------------------------------------------------------------
    |
    | Ceilings used only as an operational "did something runaway" alarm, not
    | a hard architectural limit. Live-measured 2026-10-28: 991,981 nodes /
    | 2,968,689 relationships, up from 881,734 / 2,912,957 earlier the same
    | day — the graph is growing quickly across multiple active pipelines, so
    | these carry real headroom above the current measurement rather than
    | being set to just-barely-pass. Raise again if growth continues to close
    | the gap; the point is an early warning, not a number to keep lowering.
    */
    'graph_budget' => [
        'nodes' => (int) env('NEO4J_NODE_BUDGET', 1500000),
        'relationships' => (int) env('NEO4J_RELATIONSHIP_BUDGET', 4000000),
    ],

    /*
    |--------------------------------------------------------------------------
    | K12 entity -> graph shape  (live sync projections)
    |--------------------------------------------------------------------------
    |
    | Read by App\Services\Graph\ProjectionRegistry and by the sync-trigger
    | migration. Kept here rather than in a config file of its own so there is
    | one place that describes the Neo4j integration.
    |
    */
    'projections' => [

    /**
     * -----------------------------------------------------------------------------
     * K12 entity -> graph shape, as data.
     * -----------------------------------------------------------------------------
     *
     * Each entry maps one MariaDB table onto one Neo4j label plus the edges that
     * table's own foreign keys support. `App\Services\Graph\TableGraphProjection`
     * executes them; `App\Services\Graph\ProjectionRegistry` resolves them.
     *
     * -----------------------------------------------------------------------------
     * THESE SPECS DESCRIBE THE COLUMNS THAT EXIST, NOT THE ONES k12_cypher.txt WANTS
     * -----------------------------------------------------------------------------
     * The ingest script was written against a schema this database does not have.
     * Verified column-by-column on 2026-08-21 against `vivek_erp`; every divergence
     * below is deliberate and is noted at the entity it affects. The headline ones:
     *
     *   - `lms_concept` has NO `lesson_id`, `difficulty_level`, `bloom_level` or
     *     `pedagogy_tag`. The script's `(:Lesson)-[:COVERS]->(:Concept)` therefore
     *     cannot be built, which is why the live graph has 9 COVERS edges against
     *     1,372 `(:Chapter)-[:HAS_CONCEPT]->(:Concept)`. Chapter is the join that
     *     works, so that is the edge these specs emit.
     *   - `question_paper` has NO `concept_id`, so `(:Assessment)-[:ASSESSES]->
     *     (:Concept)` has no source. `lms_question_master.concept_id` does exist,
     *     so ASSESSES hangs off the question here. Check the live edge count via
     *     `php artisan neo4j:reconcile --relationships` rather than trusting a
     *     number in this comment — it drifts. As of 2026-09-28 this edge (and
     *     `BELONGS_TO` below it) also carried a real defect: `TableGraphProjection`
     *     never diffed a re-pointed FK against its last queued value, so re-tagging
     *     `concept_id`/`chapter_id` on an existing question left a stale edge beside
     *     the new one (283 / 7,143 Questions respectively). Fixed via
     *     `TableGraphProjection::previousTarget()`; `ReconcileCommand`'s
     *     `--relationships` stale-edge check repairs the backlog with `--fix`.
     *     (An earlier read of this also suspected `CoherenceGraphProjection::
     *     projectAssesses()` as a second writer in conflict — it exists, but has
     *     barely run against production, 26 edges, zero conflicts. Not the cause.
     *     Re-measured 2026-10-10 after the drain backlog cleared: the split is now
     *     16,135 edges with no `quality_status` (this pipeline) vs 20,259 tagged
     *     (CoherenceGraphProjection's nightly pass) — the ratio moved because the
     *     outbox scheduler had been dormant for days and just drained a large
     *     backlog, not because of a new conflict. The two pipelines still can't
     *     clobber each other: this spec sets no properties on ASSESSES at all
     *     (see `key_column`/`properties` above — there is no entry for this
     *     relationship), so it can only ever MERGE the bare edge, never touch
     *     `quality_status`. If a future edit here adds a `properties` entry to
     *     this relationship, check `CoherenceGraphProjection::projectAssesses()`'s
     *     `quality_status` discriminator first — that guard assumes this pipeline
     *     stays property-free on this edge.)
     *   - `lms_lesson_plan` has NO `lesson_title`, `teacher_id`, `pedagogy_tag` or
     *     `status`. The script's displayLabel for :Lesson referenced
     *     `row.curriculum_name`, a column of a different table entirely, which is
     *     why every live :Lesson node has no displayLabel at all. Fixed here.
     *   - `lms_misconceptions`, `lms_learning_objectives`, `lms_competency_standards`
     *     and `lms_chapter_standard_map` DO NOT EXIST in this database, so
     *     :Misconception, :LearningObjects, :CompetencyStandards and
     *     :ChapterStandardMap have no live source and are deliberately absent.
     *     (Misconceptions do exist, under `pal_misconceptions` /
     *     `pal_misconception_library`, but on the PAL model rather than the K12
     *     one — they are synced by the PAL coherence pass, not by this outbox.)
     *     UPDATE 2026-11-03: a real migration
     *     (`2026_05_21_102502_create_lms_assessment_typology_table`) does create
     *     `lms_assessment_typology` with a real, DB-enforced `curriculum_id` FK
     *     — but the table does NOT exist in this database today (confirmed via
     *     `information_schema.TABLES`, not assumed), so this line's original
     *     claim is still correct for THIS database, just for a different reason
     *     than originally written: the migration exists but was never run here.
     *     :AssessmentTypology's 3 live Neo4j nodes (from the original one-off
     *     batch load, CSV-confirmed) therefore still have no live MySQL source
     *     to sync from — left out of the Knowledge Graph coverage pass below
     *     for this reason, not forced.
     *   - `suggested_content` exists but has none of the columns the script's
     *     :LearningContent block reads (no `concept_id`, `misconception_id`,
     *     `title`, `modality`, `bloom_level`). Projecting it would produce nodes
     *     made entirely of nulls, so it is left out.
     *   - `content_master` (added 2026-10-10, for Chapter Management / Teach-Learn's
     *     teaching-resource browsing) is the real table behind both screens'
     *     content lists — confirmed live via chapterController's own
     *     `content_master.chapter_id = chapter_master.id` join. Two things
     *     the original ask assumed turned out not to hold:
     *       - `concept_id` exists on the table but is populated on 1 row out of
     *         30,792. A :TeachingResource-[:TEACHES]->:Concept edge from it would
     *         be correct for exactly one row and is not built here — that is the
     *         "say so plainly" case, not a column to project nulls from. The
     *         concept-level edge this screen would want already exists, for the
     *         rows that genuinely carry concept-level data: see
     *         CoherenceGraphProjection::projectTeaches(), which builds
     *         (:Content)-[:TEACHES]->(:Concept) by joining `pal_content_metadata`
     *         onto `content_master.id` — 124 of the 30,792 rows, the ones with a
     *         PAL-generated variant attached, labelled :Content there (a
     *         different label/key convention than :TeachingResource — see
     *         GraphSchema's note on this label for why the two must not merge).
     *       - `chapter_id` IS the working join (30,787/30,792 rows carry one),
     *         but only 4,632 of those values currently resolve to a row that
     *         still exists in `chapter_master` — the rest are pre-2022
     *         sub_institute_id 47/195 content tagged against a chapter id space
     *         that was since renumbered. HAS_CONTENT is still built from it, the
     *         same way HAS_CONCEPT/HAS_LESSON are: the edges whose Chapter
     *         endpoint cannot be found fail and retry through the normal outbox
     *         path, visible in `neo4j:reconcile`, exactly like every other
     *         FK-drift edge in this set — not a new failure mode.
     *         CHECKED 2026-10-28: confirmed permanently unrecoverable, not just
     *         transiently failing. `chapter_master` carries no legacy/old-id
     *         column and `content_master` has no independent key (chapter name,
     *         sequence, etc.) that could re-derive the pre-renumbering mapping —
     *         there is no safe way to reconstruct which current chapter ~26,000
     *         of these rows belong to. These specific queue rows (dominant
     *         category in `neo4j:failed-queue`, Chapter-HAS_CONTENT-TeachingResource)
     *         will keep retrying to the max attempt and failing forever; that is
     *         expected, not a sign something is newly broken. Do not attempt a
     *         guessed chapter re-mapping — wrong associations would be worse than
     *         the content simply having no chapter link.
     *     Labelled :TeachingResource, NOT :Content or :LearningContent — see
     *     GraphSchema's note on this label for why reusing either would double-key
     *     or silently collide with an unrelated node.
     *
     * displayLabel prefixes match the LIVE nodes exactly — note `chapter:` is
     * lower-case where every other label is capitalised. That inconsistency is
     * reproduced on purpose: changing it would rewrite the label on all 7,626
     * existing :Chapter nodes for no gain.
     *
     * Spec keys:
     *   label          Neo4j label; its unique key comes from GraphSchema.
     *   key_column     column holding the node key, when it is NOT the row's PK.
     *   properties     nodeProperty => column.
     *   casts          force a property's type; `_id`-suffixed names and the unique
     *                  key are cast to int automatically.
     *   display_label  ['prefix' => ..., 'column' => ...].
     *   relationships  ['type' => ..., 'from' => [label, column], 'to' => [label, column]]
     *                  where `id` as the column means this row's node key, and
     *                  'list' => 'to'|'from' marks a comma-separated id column.
     */
        /*
        |--------------------------------------------------------------------------
        | Tables that carry a live sync trigger
        |--------------------------------------------------------------------------
        |
        | The trigger migration reads this list, so a table is only ever captured if
        | something here knows how to project it. `tbluser` is deliberately NOT in
        | it: it is the hottest table in the schema (every login writes last_login),
        | it holds all 4,506 users rather than the 118 that are teachers, and no K12
        | edge depends on it — `lms_lesson_plan` has no teacher_id in this database.
        | Its spec is still defined below so backfill and reconcile can reach it on
        | demand.
        |
        */
        'triggered' => [
            'tblstudent',
            'tblstudent_enrollment',
            'standard',
            'sub_std_map',
            'chapter_master',
            'lms_concept',
            'lms_lesson_plan',
            'lms_curriculum',
            'lms_units',
            'question_paper',
            'lms_question_master',
            'lms_online_exam',

            // ---------------------------------------------------------------
            // Added 2026-09-04. `tbluser` is now here after all: the note above
            // kept it out because its only spec projected all 4,771 users into
            // :Teacher, and because every login writes `last_login`. Both are
            // handled now — StaffGraphProjection picks :Teacher or :Staff per
            // person, and the trigger's watch list excludes `last_login`, so a
            // sign-in queues nothing.
            // ---------------------------------------------------------------
            'tbluser',

            // hr
            'hrms_holidays',
            'hrms_leave_types',
            'payroll_types',
            'tbluser_shift_master',
            'employee_salary_structures',
            'hrms_salary_certificate',
            'hrms_emp_leaves',
            'hrms_leave_allocation',
            'mapped_teachers',
            'class_teacher',

            // result
            'result_create_exam',
            'result_exam_master',
            'result_exam_type_master',
            'grade_master_data',
            'result_co_scholastic',
            'result_co_scholastic_parent',
            'result_co_scholastic_grades',
            'result_skillset',
            'result_activity_master',
            'result_activity_group',
            'result_remark_masters',
            'exam_schedule',
            'result_std_grd_maping',

            // assessment
            'question_type_master',
            'counselling_course',
            'counselling_question_master',
            'counselling_online_exam',
            'counselling_question_mapping',
            'lms_offline_exam',
            'lms_online_exam_student',
            'lms_question_mapping',

            // teach-learn / chapter management (added 2026-10-10)
            'content_master',

            // LMS Quiz feature (added 2026-10-10) — see entity spec below.
            'lms_quiz_attempts',

            // Student engagement (added 2026-10-10). NOT a config entity below
            // — EngagementGraphProjection (bespoke, in ProjectionRegistry's
            // BESPOKE list) owns it, because the edge's target label
            // (:TeachingResource vs :Concept) depends on the row's own
            // `activity_type`, which a column-map spec cannot express. Its
            // trigger is installed by its own migration
            // (..._142000_create_neo4j_sync_trigger_lms_student_engagement),
            // with watch/hint columns hand-listed there for the same reason
            // `tblstudent`/`lms_online_exam`/`tbluser` are hand-listed in the
            // original trigger migration — there is no entity spec here to
            // derive them from.
            'lms_student_engagement',

            // Talent Management / Competency Framework Studio (added
            // 2026-10-12) — see entity specs below.
            's_users_skills',
            's_competency_frameworks',
            's_competency_framework_items',

            // Institute ERP foundation tables (added 2026-10-29, user decision
            // after the sync audit found these had no live trigger at all) —
            // see entity specs below.
            'division',
            'academic_year',
            'hrms_departments',
            'school_setup',

            // Knowledge Graph coverage pass (added 2026-11-03) — real, FK-
            // verified entities/relationships that had no live sync at all
            // (front_desk and the five new label tables). `lms_assessment_
            // typology` was audited for this same pass but does NOT exist in
            // this database (confirmed live — `information_schema.TABLES`
            // has no such row, contradicting both the stale comment above
            // and the audit that inferred it from a CSV backup rather than a
            // live query) — deliberately left out, not added here.
            'front_desk',
            'admission_enquiry',
            'consent_master',
            'ptm_booking_master',
            'ptm_time_slots_master',
            'parent_communication',

            // Fees Knowledge Graph pass (added 2026-11-03) — see entity specs
            // below. Decentralized Fees tab had zero reusable Neo4j mapping at
            // all (FeeHead/FeeTitle/FeeConfig/ReceiptBook are a different grain
            // — fee catalog/receipt-book config, not per-student records — and
            // are unmaintained CSV-ingest data, LIABLE_FOR had exactly 1 live
            // edge), so these are genuinely new, not a backfill of an existing
            // but unwired projection.
            'fees_breackoff',
            'fees_collect',

            // Workflow Knowledge Graph pass (added 2026-11-24) — see entity
            // specs below. The Workflow nav tab's approval-chain config/run/
            // step tables had zero sync at all (verified live: zero sync_log
            // rows, zero matching Neo4j labels).
            'platform_workflows',
            'platform_workflow_runs',
            'platform_workflow_run_steps',

            // "Context Graph - Whole LMS Integration" pass, Engagement
            // module (added 2026-11-27). `attendance_student` (one row per
            // student per day) had NO live or batch sync at all before this
            // — the only prior attendance-shaped graph data was a one-time
            // CSV batch load of the term-AGGREGATE table
            // (result_student_attendance_master), not this one. See the
            // entity spec below for why this is a plain declarative
            // TableGraphProjection (no bespoke class needed — one row always
            // maps to exactly one node and one edge, no per-row branching).
            'attendance_student',
        ],

        'entities' => [

            // ---------------------------------------------------------------
            // Standard  (1,000 rows)
            // ---------------------------------------------------------------
            'standard' => [
                'label' => 'Standard',
                'properties' => [
                    'standard_id'      => 'id',
                    'name'             => 'name',
                    'short_name'       => 'short_name',
                    'grade_id'         => 'grade_id',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'display_label' => ['prefix' => 'Standard:', 'column' => 'name'],
            ],

            // ---------------------------------------------------------------
            // Subject  (6,592 mapping rows -> 1,193 subjects)
            //
            // Keyed on `subject_id`, not on the row id: every subject_id foreign
            // key in the schema points at that value. See TableGraphProjection's
            // note for the measurements that settle it.
            // ---------------------------------------------------------------
            'sub_std_map' => [
                'label'      => 'Subject',
                'key_column' => 'subject_id',
                'properties' => [
                    'subject_id'       => 'subject_id',
                    'standard_id'      => 'standard_id',
                    'display_name'     => 'display_name',
                    'sort_order'       => 'sort_order',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['sort_order' => 'int'],
                'display_label' => ['prefix' => 'Subject:', 'column' => 'display_name'],
                'relationships' => [
                    ['type' => 'HAS_SUBJECT', 'from' => ['Standard', 'standard_id'], 'to' => ['Subject', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Chapter  (84 rows)
            // ---------------------------------------------------------------
            'chapter_master' => [
                'label' => 'Chapter',
                'properties' => [
                    'subject_id'       => 'subject_id',
                    'standard_id'      => 'standard_id',
                    'unit_id'          => 'unit_id',
                    'chapter_name'     => 'chapter_name',
                    'key_concepts'     => 'key_concepts',
                    'sort_order'       => 'sort_order',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['sort_order' => 'int', 'syear' => 'int', 'key_concepts' => 'string'],
                'display_label' => ['prefix' => 'chapter:', 'column' => 'chapter_name'],
                'relationships' => [
                    ['type' => 'HAS_CHAPTER', 'from' => ['Subject', 'subject_id'], 'to' => ['Chapter', 'id']],
                    ['type' => 'HAS_CHAPTER', 'from' => ['Unit', 'unit_id'],       'to' => ['Chapter', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Concept  (1,774 rows)
            //
            // HAS_CONCEPT, not the script's Lesson-COVERS-Concept: lms_concept
            // has chapter_id and no lesson_id.
            // ---------------------------------------------------------------
            'lms_concept' => [
                'label' => 'Concept',
                'properties' => [
                    'id'                        => 'id',
                    'name'                      => 'name',
                    'subject_id'                => 'subject_id',
                    'standard_id'               => 'standard_id',
                    'chapter_id'                => 'chapter_id',
                    'topic_id'                  => 'topic_id',
                    'mastery_threshold'         => 'mastery_threshold',
                    'estimated_mastery_minutes' => 'estimated_mastery_minutes',
                    'syear'                     => 'syear',
                    'sub_institute_id'          => 'sub_institute_id',
                ],
                'casts' => [
                    'id'                        => 'int',
                    'syear'                     => 'int',
                    'estimated_mastery_minutes' => 'int',
                    'mastery_threshold'         => 'string',
                ],
                'display_label' => ['prefix' => 'Concept:', 'column' => 'name'],
                'relationships' => [
                    ['type' => 'HAS_CONCEPT', 'from' => ['Chapter', 'chapter_id'], 'to' => ['Concept', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Lesson  (1,192 rows)
            //
            // Property set rebuilt from the columns this table really has. Every
            // live :Lesson currently has an ABSENT displayLabel because the ingest
            // script read `row.curriculum_name` here; this gives them one.
            // ---------------------------------------------------------------
            'lms_lesson_plan' => [
                'label' => 'Lesson',
                'properties' => [
                    'standard_id'        => 'standard_id',
                    'subject_id'         => 'subject_id',
                    'chapter_id'         => 'chapter_id',
                    'topic_id'           => 'topic_id',
                    'lesson_plan_number' => 'lesson_plan_number',
                    'learning_objective' => 'learningobjective',
                    'period_number'      => 'numberofperiod',
                    'syear'              => 'syear',
                    'sub_institute_id'   => 'sub_institute_id',
                ],
                'casts' => [
                    'syear'              => 'int',
                    'lesson_plan_number' => 'string',
                    'learning_objective' => 'string',
                    'period_number'      => 'string',
                ],
                'display_label' => ['prefix' => 'Lesson:', 'column' => 'lesson_plan_number'],
                'relationships' => [
                    ['type' => 'HAS_LESSON', 'from' => ['Chapter', 'chapter_id'], 'to' => ['Lesson', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Curriculum  (10 rows)
            // ---------------------------------------------------------------
            'lms_curriculum' => [
                'label' => 'Curriculum',
                'properties' => [
                    'curriculum_name'  => 'curriculum_name',
                    'board'            => 'board',
                    'framework'        => 'framework',
                    'total_marks'      => 'total_marks',
                    'internal_marks'   => 'internal_marks',
                    'subject_id'       => 'subject_id',
                    'standard_id'      => 'standard_id',
                    'syear'            => 'syear',
                    'status'           => 'status',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => [
                    'total_marks'    => 'int',
                    'internal_marks' => 'int',
                    'syear'          => 'int',
                    'status'         => 'string',
                    'board'          => 'string',
                    'framework'      => 'string',
                ],
                'display_label' => ['prefix' => 'Curriculum:', 'column' => 'curriculum_name'],
                'relationships' => [
                    ['type' => 'INCLUDES',              'from' => ['Curriculum', 'id'],         'to' => ['Subject', 'subject_id']],
                    ['type' => 'BELONGS_TO_CURRICULUM', 'from' => ['Subject', 'subject_id'],    'to' => ['Curriculum', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Unit  (60 rows)
            // ---------------------------------------------------------------
            'lms_units' => [
                'label' => 'Unit',
                'properties' => [
                    'curriculum_id'   => 'curriculum_id',
                    'unit_number'     => 'unit_number',
                    'name'            => 'name',
                    'total_marks'     => 'total_marks',
                    'planned_periods' => 'planned_periods',
                ],
                'casts' => ['unit_number' => 'int', 'total_marks' => 'int', 'planned_periods' => 'int'],
                'display_label' => ['prefix' => 'Unit:', 'column' => 'name'],
                'relationships' => [
                    ['type' => 'HAS_UNIT', 'from' => ['Curriculum', 'curriculum_id'], 'to' => ['Unit', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Assessment  (5,440 rows)
            //
            // `question_ids` is a comma-separated list, read exactly as the ingest
            // script's `UNWIND split(row.question_ids, ',')` does.
            // ---------------------------------------------------------------
            'question_paper' => [
                'label' => 'Assessment',
                'properties' => [
                    'paper_name'       => 'paper_name',
                    'grade_id'         => 'grade_id',
                    'standard_id'      => 'standard_id',
                    'subject_id'       => 'subject_id',
                    'total_marks'      => 'total_marks',
                    'total_ques'       => 'total_ques',
                    'question_ids'     => 'question_ids',
                    'exam_type'        => 'exam_type',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => [
                    'total_marks'  => 'int',
                    'total_ques'   => 'int',
                    'syear'        => 'int',
                    'question_ids' => 'string',
                    'exam_type'    => 'string',
                ],
                'display_label' => ['prefix' => 'Assessment:', 'column' => 'paper_name'],
                'relationships' => [
                    ['type' => 'HAS_ASSESSMENT', 'from' => ['Subject', 'subject_id'], 'to' => ['Assessment', 'id']],
                    ['type' => 'HAS_QUESTION',   'from' => ['Assessment', 'id'],      'to' => ['Question', 'question_ids'], 'list' => 'to'],
                ],
            ],

            // ---------------------------------------------------------------
            // Question  (64,594 rows)
            // ---------------------------------------------------------------
            'lms_question_master' => [
                'label' => 'Question',
                'properties' => [
                    'question_type_id' => 'question_type_id',
                    'concept_id'       => 'concept_id',
                    'standard_id'      => 'standard_id',
                    'subject_id'       => 'subject_id',
                    'chapter_id'       => 'chapter_id',
                    'question_title'   => 'question_title',
                    'points'           => 'points',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['points' => 'int', 'question_title' => 'string'],
                'display_label' => ['prefix' => 'Question:', 'column' => 'question_title'],
                'relationships' => [
                    ['type' => 'BELONGS_TO', 'from' => ['Question', 'id'], 'to' => ['Chapter', 'chapter_id']],
                    ['type' => 'ASSESSES',   'from' => ['Question', 'id'], 'to' => ['Concept', 'concept_id']],
                ],
            ],

            /*
            |--------------------------------------------------------------------
            | Added 2026-09-04 — live sync for the eight module scripts
            |--------------------------------------------------------------------
            |
            | Everything below follows the same contract as the K12 entities above:
            | one table, one label, a column map, and the edges that table's own
            | foreign keys support. Adding one is a spec plus a name in `triggered`.
            |
            | `edges_only => true` marks a join table — a row that IS a link and is
            | not a node. Without it every such row would also MERGE a node keyed on
            | a row id that means nothing in the graph.
            |
            | WHAT IS DELIBERATELY NOT HERE
            |
            |  * `tbluser` — bespoke (StaffGraphProjection): it maps to :Teacher for
            |    the 118 the reference ingest claimed and :Staff for the other 4,653.
            |
            |  * Aggregate sources — `hrms_attendances`, `result_personalize_marks`,
            |    `lms_online_exam_answer`, `library_book_circulations`,
            |    `transport_map_student`, `fees_breackoff`, the sms/whatsapp logs and
            |    their kin. One edge there summarises thousands of rows (2.4M answers
            |    become 24k MASTERS_CHAPTER edges), so a per-row trigger cannot
            |    produce a correct value — it would have to re-aggregate the whole
            |    group on every insert. Those are refreshed by
            |    `neo4j:refresh-aggregates`, which re-runs the aggregate sections of
            |    the module scripts on a schedule.
            |
            |  * The 30 `onet_*` tables — static US reference data, replaced by a
            |    bulk import once a year, never edited by a user. Triggers there
            |    would be pure overhead.
            */

            // ================= hr =================

            'hrms_holidays' => [
                'label' => 'Holiday',
                'properties' => [
                    'holiday_name'     => 'holiday_name',
                    'description'      => 'description',
                    'day_type'         => 'day_type',
                    'department'       => 'department',
                    'from_date'        => 'from_date',
                    'to_date'          => 'to_date',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['from_date' => 'string', 'to_date' => 'string'],
                'display_label' => ['prefix' => 'Holiday:', 'column' => 'holiday_name'],
                'relationships' => [
                    // :Institute is keyed `Institute:<tenant>:0:<tenant>` — the
                    // institute id IS the tenant, which is why the endpoint column
                    // is sub_institute_id.
                    ['type' => 'HAS_HOLIDAY', 'from' => ['Institute', 'sub_institute_id'], 'to' => ['Holiday', 'id']],
                ],
            ],

            'hrms_leave_types' => [
                'label' => 'LeaveType',
                'properties' => [
                    'leave_type'       => 'leave_type',
                    'carry_forward'    => 'carry_forward',
                    'sort_order'       => 'sort_order',
                    'status'           => 'status',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['sort_order' => 'int'],
                'display_label' => ['prefix' => 'LeaveType:', 'column' => 'leave_type'],
            ],

            'payroll_types' => [
                'label' => 'PayrollType',
                'properties' => [
                    'payroll_type'     => 'payroll_type',
                    'payroll_name'     => 'payroll_name',
                    'amount_type'      => 'amount_type',
                    'sort_order'       => 'sort_order',
                    'status'           => 'status',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['sort_order' => 'int'],
                'display_label' => ['prefix' => 'PayrollType:', 'column' => 'payroll_name'],
            ],

            'tbluser_shift_master' => [
                'label' => 'StaffShift',
                'properties' => [
                    'shift_name'       => 'shift_name',
                    'start_time'       => 'start_time',
                    'end_time'         => 'end_time',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['start_time' => 'string', 'end_time' => 'string'],
                'display_label' => ['prefix' => 'StaffShift:', 'column' => 'shift_name'],
            ],

            // No amounts: `employee_salary_data` is a JSON blob of pay figures and
            // the ledger stays in MariaDB.
            'employee_salary_structures' => [
                'label' => 'SalaryStructure',
                'properties' => [
                    'employee_id'      => 'employee_id',
                    'year'             => 'year',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['year' => 'int'],
                'display_label' => ['prefix' => 'SalaryStructure:', 'column' => 'year'],
                'relationships' => [
                    ['type' => 'HAS_SALARY_STRUCTURE', 'from' => ['Staff', 'employee_id'], 'to' => ['SalaryStructure', 'id']],
                ],
            ],

            'hrms_salary_certificate' => [
                'label' => 'SalaryCertificate',
                'properties' => [
                    'employee_id'      => 'employee_id',
                    'department_id'    => 'departement_id',
                    'payroll_type_id'  => 'payroll_type_id',
                    'year'             => 'year',
                    'month'            => 'month',
                    'reason'           => 'reason',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['year' => 'int', 'month' => 'string'],
                'display_label' => ['prefix' => 'SalaryCertificate:', 'column' => 'year'],
                'relationships' => [
                    ['type' => 'HAS_SALARY_CERTIFICATE', 'from' => ['Staff', 'employee_id'], 'to' => ['SalaryCertificate', 'id']],
                ],
            ],

            // Join tables: a leave IS the edge. The Staff endpoint falls back to
            // :Teacher through GraphSchema's sibling rule when the person is one
            // of the 118.
            'hrms_emp_leaves' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'TOOK_LEAVE', 'from' => ['Staff', 'user_id'], 'to' => ['LeaveType', 'leave_type_id'],
                     'key' => ['leaveId' => 'id']],
                ],
            ],

            'hrms_leave_allocation' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'ALLOCATED_LEAVE', 'from' => ['Staff', 'employee_id'], 'to' => ['LeaveType', 'leave_type_id'],
                     'key' => ['year' => 'year']],
                ],
            ],

            'mapped_teachers' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'MAPPED_TO', 'from' => ['Staff', 'teacher_id'], 'to' => ['Subject', 'subject_id'],
                     'key' => ['syear' => 'syear']],
                ],
            ],

            'class_teacher' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'CLASS_TEACHER_OF', 'from' => ['Staff', 'teacher_id'], 'to' => ['Division', 'division_id'],
                     'key' => ['syear' => 'syear']],
                ],
            ],

            // ================= result =================

            'result_create_exam' => [
                'label' => 'Examination',
                'properties' => [
                    'title'              => 'title',
                    'exam_type_id'       => 'exam_id',
                    'standard_id'        => 'standard_id',
                    'subject_id'         => 'subject_id',
                    'term_id'            => 'term_id',
                    'syear'              => 'syear',
                    'points'             => 'points',
                    'con_point'          => 'con_point',
                    'marks_type'         => 'marks_type',
                    'medium'             => 'medium',
                    'report_card_status' => 'report_card_status',
                    'exam_date'          => 'exam_date',
                    'sort_order'         => 'sort_order',
                    'sub_institute_id'   => 'sub_institute_id',
                ],
                'casts' => [
                    'syear' => 'int', 'term_id' => 'int', 'sort_order' => 'int',
                    'points' => 'float', 'con_point' => 'float', 'exam_date' => 'string',
                ],
                'display_label' => ['prefix' => 'Examination:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'OF_EXAM_TYPE',     'from' => ['Examination', 'id'],        'to' => ['ExamType', 'exam_id']],
                    ['type' => 'HAS_EXAMINATION',  'from' => ['Standard', 'standard_id'],  'to' => ['Examination', 'id']],
                    ['type' => 'EXAMINES_SUBJECT', 'from' => ['Examination', 'id'],        'to' => ['Subject', 'subject_id']],
                ],
            ],

            // PascalCase columns. `pk` stays `id` because the trigger and the
            // projection both read the row by primary key, and MariaDB column
            // names are case-insensitive on this server.
            'result_exam_master' => [
                'label' => 'ExamType',
                'properties' => [
                    'code'             => 'Code',
                    'exam_type'        => 'ExamType',
                    'exam_title'       => 'ExamTitle',
                    'standard_id'      => 'standard_id',
                    'term_id'          => 'term_id',
                    'weightage'        => 'weightage',
                    'sort_order'       => 'SortOrder',
                    'sub_institute_id' => 'SubInstituteId',
                ],
                'casts' => ['sort_order' => 'int', 'term_id' => 'int', 'weightage' => 'float'],
                'display_label' => ['prefix' => 'ExamType:', 'column' => 'ExamTitle'],
                // Knowledge Graph coverage pass (2026-11-03): `ExamType` (NOT
                // NULL, DB-enforced) is the real FK into result_exam_type_master
                // — simply never declared before, so :ExamType and
                // :ExamTypeCategory had nodes but zero edges between them.
                'relationships' => [
                    ['type' => 'OF_EXAM_TYPE_CATEGORY', 'from' => ['ExamType', 'Id'], 'to' => ['ExamTypeCategory', 'ExamType']],
                ],
            ],

            'result_exam_type_master' => [
                'label' => 'ExamTypeCategory',
                'properties' => [
                    'code'             => 'Code',
                    'exam_type'        => 'ExamType',
                    'short_name'       => 'ShortName',
                    'sort_order'       => 'SortOrder',
                    'sub_institute_id' => 'SubInstituteId',
                ],
                'casts' => ['sort_order' => 'int'],
                'display_label' => ['prefix' => 'ExamTypeCategory:', 'column' => 'ExamType'],
            ],

            'grade_master_data' => [
                'label' => 'Grade',
                'properties' => [
                    'title'            => 'title',
                    'grade_scheme_id'  => 'grade_id',
                    'breakoff'         => 'breakoff',
                    'gp'               => 'gp',
                    'comment'          => 'comment',
                    'syear'            => 'syear',
                    'sort_order'       => 'sort_order',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int', 'sort_order' => 'int', 'breakoff' => 'float', 'gp' => 'float'],
                'display_label' => ['prefix' => 'Grade:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'HAS_GRADE', 'from' => ['GradeScheme', 'grade_id'], 'to' => ['Grade', 'id']],
                ],
            ],

            'result_co_scholastic' => [
                'label' => 'CoScholasticArea',
                'properties' => [
                    'title'            => 'title',
                    'parent_id'        => 'parent_id',
                    'mark_type'        => 'mark_type',
                    'max_mark'         => 'max_mark',
                    'co_grade'         => 'co_grade',
                    'standard_id'      => 'standard_id',
                    'term_id'          => 'term_id',
                    'sort_order'       => 'sort_order',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['term_id' => 'int', 'sort_order' => 'int', 'max_mark' => 'float'],
                'display_label' => ['prefix' => 'CoScholasticArea:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'IN_PART', 'from' => ['CoScholasticArea', 'id'], 'to' => ['CoScholasticParent', 'parent_id']],
                ],
            ],

            'result_co_scholastic_parent' => [
                'label' => 'CoScholasticParent',
                'properties' => [
                    'title'            => 'title',
                    'part_no'          => 'part_no',
                    'part_name'        => 'part_name',
                    'status'           => 'status',
                    'sort_order'       => 'sort_order',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['sort_order' => 'int', 'part_no' => 'string'],
                'display_label' => ['prefix' => 'CoScholasticParent:', 'column' => 'title'],
            ],

            'result_co_scholastic_grades' => [
                'label' => 'CoScholasticGradeBand',
                'properties' => [
                    'title'            => 'title',
                    'break_off'        => 'break_off',
                    'area_id'          => 'map_id',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['break_off' => 'float'],
                'display_label' => ['prefix' => 'CoScholasticGradeBand:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'HAS_GRADE_BAND', 'from' => ['CoScholasticArea', 'map_id'], 'to' => ['CoScholasticGradeBand', 'id']],
                ],
            ],

            'result_skillset' => [
                'label' => 'Skillset',
                'properties' => [
                    'title'            => 'title',
                    'main_title'       => 'main_title',
                    'standard'         => 'standard',
                    'sort_order'       => 'sort_order',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['sort_order' => 'int', 'standard' => 'string'],
                'display_label' => ['prefix' => 'Skillset:', 'column' => 'title'],
            ],

            'result_activity_master' => [
                'label' => 'Activity',
                'properties' => [
                    'title'            => 'title',
                    'skillset_id'      => 'skill_id',
                    'standard'         => 'standard',
                    'term_id'          => 'term_id',
                    'sort_order'       => 'sort_order',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['term_id' => 'int', 'sort_order' => 'int', 'standard' => 'string'],
                'display_label' => ['prefix' => 'Activity:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'IN_SKILLSET', 'from' => ['Activity', 'id'], 'to' => ['Skillset', 'skill_id']],
                ],
            ],

            'result_activity_group' => [
                'label' => 'ActivityGroup',
                'properties' => [
                    'title'            => 'title',
                    'sort_order'       => 'sort_order',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['sort_order' => 'int'],
                'display_label' => ['prefix' => 'ActivityGroup:', 'column' => 'title'],
            ],

            'result_remark_masters' => [
                'label' => 'RemarkTemplate',
                'properties' => [
                    'title'              => 'title',
                    'remark_status'      => 'remark_status',
                    'marking_period_id'  => 'marking_period_id',
                    'syear'              => 'syear',
                    'sort_order'         => 'sort_order',
                    'sub_institute_id'   => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int', 'sort_order' => 'int'],
                'display_label' => ['prefix' => 'RemarkTemplate:', 'column' => 'title'],
            ],

            'exam_schedule' => [
                'label' => 'ExamSchedule',
                'properties' => [
                    'title'            => 'title',
                    'standard_id'      => 'standard_id',
                    'division_id'      => 'division_id',
                    'exam_date'        => 'date_',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int', 'exam_date' => 'string'],
                'display_label' => ['prefix' => 'ExamSchedule:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'HAS_EXAM_SCHEDULE', 'from' => ['Standard', 'standard_id'], 'to' => ['ExamSchedule', 'id']],
                ],
            ],

            'result_std_grd_maping' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'USES_GRADE_SCHEME', 'from' => ['Standard', 'standard'], 'to' => ['GradeScheme', 'grade_scale']],
                ],
            ],

            // ================= assessment =================

            'question_type_master' => [
                'label' => 'QuestionType',
                'properties' => [
                    'question_type'    => 'question_type',
                    'status'           => 'status',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int'],
                'display_label' => ['prefix' => 'QuestionType:', 'column' => 'question_type'],
            ],

            'counselling_course' => [
                'label' => 'CounsellingCourse',
                'properties' => [
                    'title'            => 'title',
                    'description'      => 'description',
                    'sort_order'       => 'sort_order',
                    'status'           => 'status',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['sort_order' => 'int'],
                'display_label' => ['prefix' => 'CounsellingCourse:', 'column' => 'title'],
            ],

            'counselling_question_master' => [
                'label' => 'CounsellingQuestion',
                'properties' => [
                    'question_title'   => 'question_title',
                    'description'      => 'description',
                    'course_id'        => 'counselling_course_id',
                    'question_type_id' => 'question_type_id',
                    'points'           => 'points',
                    'multiple_answer'  => 'multiple_answer',
                    'status'           => 'status',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['points' => 'int'],
                'display_label' => ['prefix' => 'CounsellingQuestion:', 'column' => 'question_title'],
                'relationships' => [
                    ['type' => 'HAS_COUNSELLING_QUESTION', 'from' => ['CounsellingCourse', 'counselling_course_id'], 'to' => ['CounsellingQuestion', 'id']],
                ],
            ],

            'counselling_online_exam' => [
                'label' => 'CounsellingResult',
                'properties' => [
                    'user_id'          => 'user_id',
                    'course_id'        => 'course_id',
                    'total_right'      => 'total_right',
                    'total_wrong'      => 'total_wrong',
                    'obtain_marks'     => 'obtain_marks',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['total_right' => 'int', 'total_wrong' => 'int', 'obtain_marks' => 'int'],
                'display_label' => ['prefix' => 'CounsellingResult:', 'column' => 'obtain_marks'],
                'relationships' => [
                    ['type' => 'FOR_COURSE', 'from' => ['CounsellingResult', 'id'], 'to' => ['CounsellingCourse', 'course_id']],
                ],
            ],

            'lms_offline_exam' => [
                'label' => 'OfflineExam',
                'properties' => [
                    'student_id'        => 'student_id',
                    'question_paper_id' => 'question_paper_id',
                    'assignment_id'     => 'assignment_id',
                    'total_right'       => 'total_right',
                    'total_wrong'       => 'total_wrong',
                    'obtain_marks'      => 'obtain_marks',
                    'syear'             => 'syear',
                    'sub_institute_id'  => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int', 'total_right' => 'int', 'total_wrong' => 'int', 'obtain_marks' => 'int'],
                'display_label' => ['prefix' => 'OfflineExam:', 'column' => 'obtain_marks'],
                'relationships' => [
                    ['type' => 'HAS_OFFLINE_EXAM',        'from' => ['StuDetail', 'student_id'], 'to' => ['OfflineExam', 'id']],
                    ['type' => 'FOR_OFFLINE_ASSESSMENT',  'from' => ['OfflineExam', 'id'],       'to' => ['Assessment', 'question_paper_id']],
                ],
            ],

            'lms_online_exam_student' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'ASSIGNED_EXAM', 'from' => ['StuDetail', 'student_id'], 'to' => ['Assessment', 'question_paper_id'],
                     'key' => ['assignmentId' => 'id']],
                ],
            ],

            'counselling_question_mapping' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'TAGGED_AS', 'from' => ['CounsellingQuestion', 'questionmaster_id'], 'to' => ['MappingType', 'mapping_value_id']],
                ],
            ],

            'lms_question_mapping' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'TAGGED_AS', 'from' => ['Question', 'questionmaster_id'], 'to' => ['MappingType', 'mapping_value_id']],
                ],
            ],

            // ---------------------------------------------------------------
            // TeachingResource  (30,792 rows — content_master)
            //
            // Backs both Chapter Management's content list and Teach-Learn's
            // teaching-resource browsing (Course Catalog). See the big docblock
            // above for why this is its own label rather than :Content or
            // :LearningContent, and why there is no Concept edge from this
            // table. `filename`, not `url`, is the live file reference — `url`
            // is null on every sampled row.
            // ---------------------------------------------------------------
            'content_master' => [
                'label' => 'TeachingResource',
                'properties' => [
                    'title'            => 'title',
                    'chapter_id'       => 'chapter_id',
                    'subject_id'       => 'subject_id',
                    'standard_id'      => 'standard_id',
                    'topic_id'         => 'topic_id',
                    'concept_id'       => 'concept_id',
                    'content_category' => 'content_category',
                    'file_type'        => 'file_type',
                    'filename'         => 'filename',
                    'source'           => 'source',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => [
                    'title' => 'string', 'content_category' => 'string',
                    'file_type' => 'string', 'filename' => 'string', 'source' => 'string',
                    'syear' => 'int',
                ],
                'display_label' => ['prefix' => 'TeachingResource:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'HAS_CONTENT', 'from' => ['Chapter', 'chapter_id'], 'to' => ['TeachingResource', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // QuizAttempt  (lms_quiz_attempts — LMS Quiz feature, added
            // 2026-10-10)
            //
            // One row per student attempt at a teacher-authored, non-adaptive
            // quiz. The quiz itself is just a `question_paper` row (exam_type
            // = 'quiz') that already gets :Assessment + HAS_QUESTION edges
            // from the `question_paper` spec above — nothing new was needed
            // there. This spec only has to project the ATTEMPT.
            //
            // Shaped exactly like `lms_offline_exam` above (same two-edge
            // pattern: student -> attempt, attempt -> assessment) rather than
            // inventing a relationship-with-properties shortcut: the generic
            // TableGraphProjection never sets properties on an edge (see its
            // own docblock), only on the node it MERGEs — so the score lives
            // on the :QuizAttempt node, the same place OfflineExam's
            // obtain_marks lives on :OfflineExam. Both relationship types
            // used here (ATTEMPTED, FOR_ASSESSMENT) were already in
            // GraphSchema's whitelist before this entry; neither needed
            // adding.
            //
            // The node is written on every INSERT (attempt started) and again
            // on the UPDATE that completes it (status/score columns change) -
            // the migration's watch-column diff (derived from this spec)
            // takes care of only firing on an actual change.
            // ---------------------------------------------------------------
            'lms_quiz_attempts' => [
                'label' => 'QuizAttempt',
                'properties' => [
                    'student_id'        => 'student_id',
                    'question_paper_id' => 'question_paper_id',
                    'status'            => 'status',
                    'total_questions'   => 'total_questions',
                    'correct_count'     => 'correct_count',
                    'wrong_count'       => 'wrong_count',
                    'score_marks'       => 'score_marks',
                    'max_marks'         => 'max_marks',
                    'syear'             => 'syear',
                    'sub_institute_id'  => 'sub_institute_id',
                ],
                'casts' => [
                    'status' => 'string', 'total_questions' => 'int', 'correct_count' => 'int',
                    'wrong_count' => 'int', 'score_marks' => 'float', 'max_marks' => 'float',
                    'syear' => 'int',
                ],
                'display_label' => ['prefix' => 'QuizAttempt:', 'column' => 'status'],
                'relationships' => [
                    ['type' => 'ATTEMPTED',      'from' => ['StuDetail', 'student_id'], 'to' => ['QuizAttempt', 'id']],
                    ['type' => 'FOR_ASSESSMENT', 'from' => ['QuizAttempt', 'id'],       'to' => ['Assessment', 'question_paper_id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Competency  (added 2026-10-12 — Talent Management / Competency
            // Framework Studio. `s_users_skills`, 5,029 rows, the tenant
            // competency catalog CompetencyStudioController's own
            // `frameworkStructure()`/`weights()` already read. This is NOT
            // PAL's `lms_concept`/:Concept graph and NOT G2G's hp_erp
            // Competency/KASBA graph — see GraphSchema's note on this label
            // for the two collisions checked and ruled out before adding it.
            // ---------------------------------------------------------------
            's_users_skills' => [
                'label' => 'Competency',
                'properties' => [
                    'title'            => 'title',
                    'description'      => 'description',
                    'category'         => 'category',
                    'sub_category'     => 'sub_category',
                    'competency_type'  => 'competency_type',
                    'approve_status'   => 'approve_status',
                    'status'           => 'status',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => [
                    'category' => 'string', 'sub_category' => 'string',
                    'competency_type' => 'string', 'approve_status' => 'string', 'status' => 'string',
                ],
                'display_label' => ['prefix' => 'Competency:', 'column' => 'title'],
            ],

            // ---------------------------------------------------------------
            // CompetencyFramework  (added 2026-10-12). `s_competency_frameworks`,
            // 5 live rows, CRUD'd by CompetencyFrameworkController. No FK
            // relationship on this row itself — the framework -> competency
            // hierarchy is the join table just below, because a framework's
            // competency set is a MANY-rows-to-many-rows fact
            // (`s_competency_framework_items`), not a column on this one.
            // ---------------------------------------------------------------
            's_competency_frameworks' => [
                'label' => 'CompetencyFramework',
                'properties' => [
                    'name'             => 'name',
                    'description'      => 'description',
                    'status'           => 'status',
                    'version'          => 'version',
                    'jobrole'          => 'jobrole',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['status' => 'string', 'version' => 'string', 'jobrole' => 'string'],
                'display_label' => ['prefix' => 'CompetencyFramework:', 'column' => 'name'],
            ],

            // ---------------------------------------------------------------
            // Framework -> Competency hierarchy  (added 2026-10-12).
            // `s_competency_framework_items`, 36 rows — a pure join between two
            // rows that already have their own node above (CompetencyFramework,
            // Competency); it mints no node of its own, same pattern as
            // `class_teacher`/`hrms_emp_leaves` below. `required_proficiency`
            // is NOT carried onto the edge: this pipeline's relationships are
            // bare MERGEs (see TableGraphProjection's `edgeKey` — no spec in
            // this file sets edge properties; ASSESSES's own docblock entry
            // above explains why that discipline matters), so the proficiency
            // value stays a MariaDB-only fact, read from
            // `CompetencyFrameworkController::items()` as today.
            // ---------------------------------------------------------------
            's_competency_framework_items' => [
                'edges_only' => true,
                'relationships' => [
                    ['type' => 'HAS_COMPETENCY', 'from' => ['CompetencyFramework', 'framework_id'], 'to' => ['Competency', 'competency_id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Institute ERP foundation tables (added 2026-10-29).
            // ---------------------------------------------------------------
            // ERP_SQL_Neo4j_Complete_Synchronization_Audit.docx found these four
            // had NO live trigger at all — only a one-time Pipeline C batch load
            // from 2026-08-10, since gone 79+ days stale and confirmed incomplete
            // (5 of 113 departments for tenant 1). User decision 2026-10-29: add
            // a live trigger, the same mechanism every other table here uses.
            // GraphSchema.php already had a native key reserved for each of these
            // labels (instituteId/divisionId/departmentId/academicyearId) from
            // when the uid-keyed batch load first ran — this live trigger MERGEs
            // on that SAME native key, so it enriches/refreshes those existing
            // uid-keyed nodes going forward rather than creating a second,
            // disconnected population (the exact defect this audit found and
            // fixed for :Standard/:Lesson/:Subject). A one-time backfill of the
            // native key onto the existing batch-loaded nodes is a separate,
            // already-designed step (g1_result_tenant_backup_execute.php's
            // sibling for these four tables has not yet been written) — until
            // that runs, this trigger's own inserts/updates will each create a
            // fresh, correctly-keyed node per touched row, and the old uid-keyed
            // snapshot nodes remain exactly as stale as they are today, not
            // worse.
            'division' => [
                'label' => 'Division',
                'properties' => [
                    'name'             => 'name',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'display_label' => ['prefix' => 'Division:', 'column' => 'name'],
            ],
            'academic_year' => [
                'label' => 'AcademicYear',
                'properties' => [
                    'title'            => 'title',
                    'short_name'       => 'short_name',
                    'syear'            => 'syear',
                    'start_date'       => 'start_date',
                    'end_date'         => 'end_date',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'display_label' => ['prefix' => 'AcademicYear:', 'column' => 'title'],
            ],
            'hrms_departments' => [
                'label' => 'Department',
                'properties' => [
                    'name'             => 'department',
                    'code'             => 'code',
                    'description'      => 'description',
                    'status'           => 'status',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['status' => 'string'],
                'display_label' => ['prefix' => 'Department:', 'column' => 'department'],
            ],
            // `school_setup` IS the institute (tenant.mode "self" in
            // config/neo4j_graph.php) — it has no separate sub_institute_id
            // column, so the property is mapped from the row's own primary key.
            // Its PK is `Id` (capital); MySQL column-name matching is
            // case-insensitive (verified live 2026-10-29), so the generic
            // `WHERE id = ?` re-fetch in TableGraphProjection::enqueue() matches
            // it with no special-casing needed — the trigger migration below
            // still spells it `Id` to match the live schema exactly.
            'school_setup' => [
                'label' => 'Institute',
                'properties' => [
                    'name'             => 'SchoolName',
                    'short_code'       => 'ShortCode',
                    // 'Id', not 'id': properties() reads $row[$column] off a row
                    // cast from a stdClass whose keys preserve the live schema's
                    // exact column-name case — confirmed by reading
                    // TableGraphProjection.php directly, not assumed.
                    'sub_institute_id' => 'Id',
                ],
                'display_label' => ['prefix' => 'Institute:', 'column' => 'SchoolName'],
            ],

            /*
            |--------------------------------------------------------------------
            | Knowledge Graph coverage pass (added 2026-11-03)
            |--------------------------------------------------------------------
            |
            | Five real, FK-verified entities that previously had no graph
            | mapping at all, plus one real relationship on an existing
            | label (FrontDeskEntry). Every target label below was verified
            | against the live schema and controller code, not guessed — see
            | the audit behind this pass. `StuDetail` (not `Student`) is the
            | correct target for every student-side edge: these tables all
            | key off `tblstudent.id` (the master person record), which is
            | `:StuDetail`, not `:Student` (the per-year enrollment) — the
            | same inversion already documented on `:Student`/`:StuDetail`
            | above.
            */

            'front_desk' => [
                'label' => 'FrontDeskEntry',
                'properties' => [
                    'visitor_type'     => 'VISITOR_TYPE',
                    'title'            => 'TITLE',
                    'to_whom_meet'     => 'TO_WHOM_MEET',
                    'date'             => 'DATE',
                    'sub_institute_id' => 'SUB_INSTITUTE_ID',
                ],
                'display_label' => ['prefix' => 'FrontDeskEntry:', 'column' => 'TITLE'],
                'relationships' => [
                    // STUDENT_ID is `required` in the live API controller — a real, populated FK.
                    ['type' => 'FOR_STUDENT', 'from' => ['FrontDeskEntry', 'ID'], 'to' => ['StuDetail', 'STUDENT_ID']],
                ],
            ],

            // AssessmentTypology was audited for this pass (real DB-enforced
            // `curriculum_id` FK per the migration, a drafted-but-never-
            // effective repair Cypher, :Curriculum's dual-key fallback would
            // have resolved it automatically via GraphDrain) but
            // `lms_assessment_typology` does not exist in this database —
            // confirmed live, not assumed. No spec/trigger added; see the
            // coverage report for why this is "needs live-environment
            // verification", not "implemented".

            'admission_enquiry' => [
                'label' => 'AdmissionEnquiry',
                'properties' => [
                    'enquiry_no'           => 'enquiry_no',
                    'first_name'           => 'first_name',
                    'last_name'            => 'last_name',
                    'syear'                => 'syear',
                    'status'               => 'status',
                    'source_of_enquiry'    => 'source_of_enquiry',
                    'sub_institute_id'     => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int'],
                'display_label' => ['prefix' => 'AdmissionEnquiry:', 'column' => 'enquiry_no'],
                'relationships' => [
                    ['type' => 'APPLIES_TO_STANDARD', 'from' => ['AdmissionEnquiry', 'id'], 'to' => ['Standard', 'admission_standard']],
                    ['type' => 'CREATED_BY', 'from' => ['AdmissionEnquiry', 'id'], 'to' => ['Staff', 'created_by']],
                ],
            ],
            // ---------------------------------------------------------------
            // Inventory (added 2026-12-01). The Inventory agents read these labels, and until now NOTHING kept them
            // current: no entity spec existed, so `neo4j:reconcile` could not see them and the graph held 6 of 46 items.
            //
            // Declared here only so the ordinary projection path (`neo4j:reconcile --fix`, scheduled nightly, and the
            // drain) can create and repair them. They are deliberately NOT in the `triggered` list above: a live
            // trigger is database DDL, which is a separate, separately-approved change. Until one is added the nightly
            // reconcile is what keeps these in step, so a new item reaches the graph within a day, not instantly.
            // Properties match the nodes already in the graph, so existing nodes are updated in place, not duplicated.
            // ---------------------------------------------------------------
            'inventory_item_master' => [
                'label' => 'InventoryItem',
                'properties' => [
                    'title'            => 'title',
                    'description'      => 'description',
                    'category_id'       => 'category_id',
                    'sub_category_id'  => 'sub_category_id',
                    'item_type_id'     => 'item_type_id',
                    'opening_stock'    => 'opening_stock',
                    'minimum_stock'    => 'minimum_stock',
                    'item_status'      => 'item_status',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int'],
                'display_label' => ['prefix' => 'InventoryItem:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'IN_CATEGORY', 'from' => ['InventoryItem', 'id'], 'to' => ['ItemCategory', 'category_id']],
                    ['type' => 'IN_SUB_CATEGORY', 'from' => ['InventoryItem', 'id'], 'to' => ['ItemSubCategory', 'sub_category_id']],
                    ['type' => 'OF_ITEM_TYPE', 'from' => ['InventoryItem', 'id'], 'to' => ['ItemType', 'item_type_id']],
                ],
            ],
            'inventory_item_category_master' => [
                'label' => 'ItemCategory',
                'properties' => [
                    'title'            => 'title',
                    'description'      => 'description',
                    'status'           => 'status',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int'],
                'display_label' => ['prefix' => 'ItemCategory:', 'column' => 'title'],
            ],
            'inventory_item_sub_category_master' => [
                'label' => 'ItemSubCategory',
                'properties' => [
                    'title'            => 'title',
                    'description'      => 'description',
                    'category_id'      => 'category_id',
                    'status'           => 'status',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int'],
                'display_label' => ['prefix' => 'ItemSubCategory:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'UNDER_CATEGORY', 'from' => ['ItemSubCategory', 'id'], 'to' => ['ItemCategory', 'category_id']],
                ],
            ],
            'inventory_item_type' => [
                'label' => 'ItemType',
                'properties' => [
                    'title'            => 'title',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'display_label' => ['prefix' => 'ItemType:', 'column' => 'title'],
            ],
            'inventory_vendor_master' => [
                'label' => 'Vendor',
                'properties' => [
                    'vendor_name'      => 'vendor_name',
                    'company_name'     => 'company_name',
                    'short_name'       => 'short_name',
                    'business_type'    => 'business_type',
                    'contact_number'   => 'contact_number',
                    'email'            => 'email',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int'],
                'display_label' => ['prefix' => 'Vendor:', 'column' => 'vendor_name'],
            ],
            // The vendor->item edges (QUOTED / PURCHASE_ORDER / SUPPLIED) hang off `inventory_item_quotation_details` and
            // `inventory_generate_po_details`, whose rows are per-transaction rather than per-node. A declarative spec
            // cannot say "edge from vendor_id to item_id, typed by which table it came from", so those edges are not
            // declared here; they stay as the one-off load already in the graph. Said plainly, not silently omitted.

            // `(:StuDetail)-[:HAS_ADMISSION_ENQUIRY]->(:AdmissionEnquiry)`:
            // the FK (`tblstudent.admission_id`) lives on `tblstudent`, not
            // on this table, so it cannot be declared here — a declarative
            // relationship spec can only reference a column on the table it
            // is declared against. Expressing it would mean editing
            // `tblstudent`'s own entity spec/trigger, which is this
            // database's hottest, most central table; deliberately out of
            // scope for this pass given the risk. Existing rows are linked
            // once via a one-off backfill script (GraphOutbox::relationship()
            // directly, no spec involved) — this one edge, unlike every
            // other one in this pass, will NOT automatically stay current as
            // new admissions happen until a future, separately-scoped change
            // touches `tblstudent`'s trigger. Documented, not silently
            // claimed as fully live-synced.

            'consent_master' => [
                'label' => 'Consent',
                'properties' => [
                    'title'              => 'title',
                    'date'               => 'date',
                    'accountable_status' => 'accountable_status',
                    'amount'             => 'amount',
                    'status'             => 'status',
                    'sub_institute_id'   => 'sub_institute_id',
                ],
                'display_label' => ['prefix' => 'Consent:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'HAS_CONSENT', 'from' => ['StuDetail', 'student_id'], 'to' => ['Consent', 'ID']],
                    ['type' => 'IN_DIVISION', 'from' => ['Consent', 'ID'], 'to' => ['Division', 'division_id']],
                    ['type' => 'APPLIES_TO_STANDARD', 'from' => ['Consent', 'ID'], 'to' => ['Standard', 'standard_id']],
                ],
                // `created_by` is stored as varchar on this table (unlike
                // admission_enquiry's clean int) — not projected as a Staff
                // edge this pass; a fuzzy cast isn't a verified relationship.
            ],

            'ptm_booking_master' => [
                'label' => 'PtmBooking',
                'properties' => [
                    'date'                 => 'DATE',
                    'confirm_status'       => 'CONFIRM_STATUS',
                    'ptm_attended_status'  => 'PTM_ATTENDED_STATUS',
                    'sub_institute_id'     => 'SUB_INSTITUTE_ID',
                ],
                'display_label' => ['prefix' => 'PtmBooking:', 'column' => 'DATE'],
                'relationships' => [
                    ['type' => 'BOOKED_PTM', 'from' => ['StuDetail', 'STUDENT_ID'], 'to' => ['PtmBooking', 'ID']],
                    ['type' => 'IN_SLOT', 'from' => ['PtmBooking', 'ID'], 'to' => ['PtmTimeSlot', 'TIME_SLOT_ID']],
                ],
                // TEACHER_ID/PTM_ATTENDED_BY -> Staff deferred this pass — no
                // existing relationship type fits cleanly; the core booking
                // connection (student + slot) already resolves the "disconnected
                // dot" problem without inventing a new type for a secondary edge.
            ],

            // "Context Graph - Whole LMS Integration" pass, Engagement
            // module (added 2026-11-27). The first LIVE, per-day attendance
            // edge in the graph — ATTENDED (a stale one-time cross-join) and
            // the batch-only ATTENDANCE edge (term aggregates) are both left
            // exactly as they are; this is a new, correctly-named edge, not
            // a fix of either of those.
            'attendance_student' => [
                'label' => 'AttendanceRecord',
                'properties' => [
                    'syear'              => 'syear',
                    'student_id'         => 'student_id',
                    'term_id'            => 'term_id',
                    'attendance_date'    => 'attendance_date',
                    'attendance_code'    => 'attendance_code',
                    'teacher_id'         => 'teacher_id',
                    'standard_id'        => 'standard_id',
                    'section_id'         => 'section_id',
                    'sub_institute_id'   => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int', 'term_id' => 'int', 'teacher_id' => 'int', 'standard_id' => 'int', 'section_id' => 'int'],
                'display_label' => ['prefix' => 'Attendance:', 'column' => 'attendance_date'],
                'relationships' => [
                    ['type' => 'HAS_ATTENDANCE', 'from' => ['StuDetail', 'student_id'], 'to' => ['AttendanceRecord', 'id']],
                ],
            ],

            'ptm_time_slots_master' => [
                'label' => 'PtmTimeSlot',
                'properties' => [
                    'ptm_date'         => 'ptm_date',
                    'title'            => 'title',
                    'from_time'        => 'from_time',
                    'to_time'          => 'to_time',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'display_label' => ['prefix' => 'PtmTimeSlot:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'APPLIES_TO_STANDARD', 'from' => ['PtmTimeSlot', 'id'], 'to' => ['Standard', 'standard_id']],
                    ['type' => 'IN_DIVISION', 'from' => ['PtmTimeSlot', 'id'], 'to' => ['Division', 'division_id']],
                ],
            ],

            'parent_communication' => [
                'label' => 'ParentCommunication',
                'properties' => [
                    'title'            => 'title',
                    'syear'            => 'syear',
                    'date'             => 'date_',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'casts' => ['syear' => 'int'],
                'display_label' => ['prefix' => 'ParentCommunication:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'SENT_COMMUNICATION', 'from' => ['StuDetail', 'student_id'], 'to' => ['ParentCommunication', 'id']],
                ],
                // `reply_by` -> Staff deferred this pass, same reasoning as PTM's teacher edge.
            ],

            // ---------------------------------------------------------------
            // FeeRecord (added 2026-11-03, 197,613 rows) — a per-standard/
            // grade/section/month fee DEMAND SCHEDULE, not a per-student
            // record: this table has no student_id column at all. Hangs off
            // :Standard, which a student reaches via the existing
            // ENROLLED_IN edge — not a direct student->FeeRecord edge, which
            // the real schema cannot support.
            // ---------------------------------------------------------------
            'fees_breackoff' => [
                'label' => 'FeeRecord',
                'properties' => [
                    'fee_type_id'      => 'fee_type_id',
                    'grade_id'         => 'grade_id',
                    'standard_id'      => 'standard_id',
                    'section_id'       => 'section_id',
                    'month_id'         => 'month_id',
                    'amount'           => 'amount',
                    'syear'            => 'syear',
                    'sub_institute_id' => 'sub_institute_id',
                ],
                'display_label' => ['prefix' => 'FeeRecord:', 'column' => 'fee_type_id'],
                'relationships' => [
                    ['type' => 'HAS_FEE_SCHEDULE', 'from' => ['Standard', 'standard_id'], 'to' => ['FeeRecord', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // FeePayment (added 2026-11-03, `fees_collect`) — a real per-
            // student payment, unlike FeeRecord above (`student_id` is a
            // genuine FK here). Only non-sensitive, graph-exploration-relevant
            // columns are projected — bank/cheque details, free-text remarks,
            // the generated `fees_html` blob, and the per-title_N itemised
            // breakdown are deliberately left out of Neo4j.
            // ---------------------------------------------------------------
            'fees_collect' => [
                'label' => 'FeePayment',
                'properties' => [
                    'student_id'       => 'student_id',
                    'standard_id'      => 'standard_id',
                    'term_id'          => 'term_id',
                    'syear'            => 'syear',
                    'amount'           => 'amount',
                    'payment_mode'     => 'payment_mode',
                    'receiptdate'      => 'receiptdate',
                    'receipt_no'       => 'receipt_no',
                    'sub_institute_id' => 'sub_institute_id',
                    // Added 2026-11-24: a cancellation only flips this column, and it
                    // was not watched, so cancelled receipts never re-synced and stayed
                    // live in the graph. See the fees Knowledge Graph sync audit.
                    'is_deleted'       => 'is_deleted',
                ],
                'display_label' => ['prefix' => 'Payment:', 'column' => 'receipt_no'],
                'relationships' => [
                    ['type' => 'MADE_PAYMENT', 'from' => ['StuDetail', 'student_id'], 'to' => ['FeePayment', 'id']],
                ],
            ],

            // ---------------------------------------------------------------
            // Workflow Knowledge Graph pass (added 2026-11-24) — the Workflow
            // nav tab's approval-chain config (`platform_workflows`) and its
            // run-time tables. Verified live before this pass: zero sync_log
            // rows and zero matching Neo4j labels for any of the three.
            //
            // `steps` (platform_workflows' own JSON step-ladder config) is
            // deliberately NOT projected as a node property — it is config,
            // already fully readable via the ordinary API, and the real
            // per-step state for a RUN is `platform_workflow_run_steps`
            // (its own node below), which is what a graph traversal actually
            // wants to walk.
            // ---------------------------------------------------------------
            'platform_workflows' => [
                'label' => 'WorkflowChain',
                'properties' => [
                    'sub_institute_id' => 'sub_institute_id',
                    'flow_key'         => 'flow_key',
                    'module'           => 'module',
                    'component'        => 'component',
                    'name'             => 'name',
                    'description'      => 'description',
                    'status'           => 'status',
                    'condition'        => 'condition',
                    // Added 2026-11-25: WorkflowController::index() now reads
                    // chain data FROM Neo4j (not SQL) by user request, so the
                    // step ladder itself — previously left out as "config,
                    // already readable via the ordinary API" — has to travel
                    // too, or the graph-backed read would be missing the
                    // actual approver/SLA/escalation config per step. Stored
                    // as its own JSON string (cast below), decoded back into
                    // an array on read the same way PlatformWorkflow's own
                    // Eloquent cast already does for the SQL row.
                    'steps'            => 'steps',
                    'on_reject'        => 'on_reject',
                    'notify_requester' => 'notify_requester',
                    'created_by'       => 'created_by',
                    'updated_by'       => 'updated_by',
                    // Named apart from a plain `created_at`/`updated_at`:
                    // GraphDrain's MERGE unconditionally does
                    // `SET n += $props, n.updated_at = datetime()` for every
                    // label, so an `updated_at` property here would be
                    // overwritten with the sync timestamp on every write,
                    // not carry the real SQL value. These two are read back
                    // under their own names in WorkflowController's graph
                    // read, never as `updated_at` itself.
                    'sql_created_at'   => 'created_at',
                    'sql_updated_at'   => 'updated_at',
                ],
                'casts' => ['steps' => 'string'],
                'display_label' => ['prefix' => 'Workflow:', 'column' => 'name'],
            ],

            // One request for sign-off against a chain. `entity_type`/
            // `entity_id` are kept as plain string properties, not resolved
            // into an edge to the real record: today the only value ever
            // written is 'sample_tc_request' (no real caller exists yet, see
            // EngineController), so there is no stable entity_type -> label
            // mapping to build a generic resolver against without guessing.
            'platform_workflow_runs' => [
                'label' => 'WorkflowRun',
                'properties' => [
                    'sub_institute_id'  => 'sub_institute_id',
                    'workflow_id'       => 'workflow_id',
                    'flow_key'          => 'flow_key',
                    'entity_type'       => 'entity_type',
                    'entity_id'         => 'entity_id',
                    'title'             => 'title',
                    'requested_by'      => 'requested_by',
                    'requested_by_name' => 'requested_by_name',
                    'status'            => 'status',
                    'current_step'      => 'current_step',
                    'is_sample'         => 'is_sample',
                ],
                // `entity_id` is a human-assigned string ('S-001', 'KG-TEST-001'),
                // not a real foreign key — but TableGraphProjection::cast()'s
                // generic rule forces anything ending `_id` to int unless
                // overridden, and `is_numeric('S-001')` is false, so every
                // run's `entity_id` was silently stored as NULL until this
                // override (found live during Task 2 testing, 2026-11-25:
                // all 3 original sample runs had entity_id=NULL in Neo4j).
                'casts' => ['current_step' => 'int', 'entity_id' => 'string'],
                'display_label' => ['prefix' => 'Run:', 'column' => 'title'],
                'relationships' => [
                    ['type' => 'FOR_CHAIN', 'from' => ['WorkflowRun', 'id'], 'to' => ['WorkflowChain', 'workflow_id']],
                ],
            ],

            // One step of one run. `assignee_user_id`/`acted_by` are both
            // nullable — most steps carry neither edge until a person is
            // actually resolved (Stage 3) or acts.
            'platform_workflow_run_steps' => [
                'label' => 'WorkflowRunStep',
                'properties' => [
                    'run_id'           => 'run_id',
                    'step_order'       => 'step_order',
                    'step_name'        => 'step_name',
                    'approver_type'    => 'approver_type',
                    'approver'         => 'approver',
                    'status'           => 'status',
                    'assignee_user_id' => 'assignee_user_id',
                    'acted_by'         => 'acted_by',
                    'acted_by_name'    => 'acted_by_name',
                    'due_at'           => 'due_at',
                    'on_breach'        => 'on_breach',
                    'allow_delegate'   => 'allow_delegate',
                    'require_comment'  => 'require_comment',
                ],
                'casts' => ['step_order' => 'int', 'acted_by' => 'int'],
                'display_label' => ['prefix' => 'Step:', 'column' => 'step_name'],
                'relationships' => [
                    ['type' => 'PART_OF', 'from' => ['WorkflowRunStep', 'id'], 'to' => ['WorkflowRun', 'run_id']],
                    ['type' => 'ASSIGNED_TO', 'from' => ['WorkflowRunStep', 'id'], 'to' => ['Staff', 'assignee_user_id']],
                    ['type' => 'ACTED_BY', 'from' => ['WorkflowRunStep', 'id'], 'to' => ['Staff', 'acted_by']],
                ],
            ],
        ],
    ],
];
