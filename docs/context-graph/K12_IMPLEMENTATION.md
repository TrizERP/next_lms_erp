# K-12 Implementation (Gate 3 — first pilot)

**Scope:** Suggested Content recommendation recording, per `CONTEXT_LAYER_DESIGN.md` §8.
**Status:** Implemented and verified against a live database.

## What this pilot is, precisely

The master prompt's Phase 3 Use Case 1/2 ("Context-aware PAL recommendation", "Explainable Suggested
Content") asks that a recommendation be recorded with its evidence references and a concise explanation.
Tracing the actual student-facing "Suggested Content" screen (the modal in `lms_k12`'s
`app/pal/page.tsx`, calling `fetchPedagogySuggestedContent` →
`App\Services\PAL\Integration\PedagogySuggestedContentService::getSuggestions()`) found it already
computes real evidence — `root_cause` (prerequisite blockers via
`CoherenceMapRepository::rootBlockers()`, Neo4j-backed) and `graph_content` (concept-targeted content via
`CoherenceMapRepository::contentFor()`) per weak concept — but records none of it. Every call was pure
request/response; nothing durable remembered why a suggestion was made.

**Important correction made during this work**: this is a *different* system from the PAL V4 "Pedagogy
Engine" page (`api\PAL\PedagogyEngineController`, `app/pal/pedagogy-engine/`) that `PHASE_0_AUDIT.md`
originally cited as the explainability surface. That page is explicitly "read-only reference data with
no learner or tenant scope" (its own controller docblock) — a rule-set QA tool, not a per-student
recommendation. `PedagogySuggestedContentService` is the actual learner-facing, per-student path, and is
what this pilot targets.

## What was reused vs. what's new

| Reused, unchanged | New |
|---|---|
| `PedagogySuggestedContentService`'s entire scoring/selection/categorisation logic | One new class: `PedagogySuggestedContentContextRecorder` |
| `CoherenceMapRepository::rootBlockers()`/`contentFor()` | One new call site: a single method call at the end of `getSuggestions()`, before its `return` |
| `App\Domain\AI\Support\AiAuditLogger` and its existing `RECOMMENDATION_DRAFTED` constant/`ai_audit_logs` table | — |
| The API response shape returned to the frontend — byte-for-byte identical to before | — |

**Deliberately not used**: `RecommendationDrafter`/`CaseBuilder`/`EvidenceStore`/`DecisionGate` (the
`App\Domain\AI` signal/case pipeline found during this work, see the audit correction note). That
pipeline models *consequential* actions requiring a named teacher's approval before anything happens
(`RecommendationDrafter`'s own docblock: "what lands in the table is a proposal in `pending_approval`,
waiting on a person"; `CreateAcademicInterventionAction` only runs after that approval is in
`ai_decisions`). Routing a routine, real-time, low-stakes content suggestion through it would either
stall the feature behind an approval queue nobody intends to staff, or flood teachers with one approval
request per student per page view. `AiAuditLogger` — pure observability, no approval semantics — is the
correctly-scoped reuse target, per the master prompt's own instruction to implement only the minimum
required capability.

## Files changed

- **New**: `app/Services/PAL/Integration/PedagogySuggestedContentContextRecorder.php` — takes the
  already-computed weak-concept list and categorised content, extracts concept/content **ids only** (not
  full records) from `root_cause`/`graph_content`, and writes one `AiAuditLogger::RECOMMENDATION_DRAFTED`
  event per call via the existing audit mechanism. Wrapped in try/catch so an audit-write failure can
  never break the live suggested-content response — the same defensive stance
  `PedagogySuggestedContentService` already takes around its own graph calls.
- **Modified**: `app/Services/PAL/Integration/PedagogySuggestedContentService.php` — added one
  constructor dependency (optional, `app()`-resolved default, matching the file's existing pattern for
  `CoherenceMapRepository`) and one call to the recorder immediately before the method's final `return`.
  No existing line of scoring, selection, or categorisation logic was touched; the returned array is
  unchanged.

## Database changes

One migration run, user-approved before execution: `2026_09_29_100600_add_duration_and_knowledge_graph_to_ai_audit_logs.php`
— adds two nullable columns (`duration_ms unsignedInteger`, `knowledge_graph_used boolean`) to the
existing `ai_audit_logs` table. Already written and reviewed in the repo; this pilot did not author it,
only ran it, after confirming via `php artisan migrate:status` that it was genuinely pending (not
applied-but-unmarked) and reading its `up()`/`down()` to confirm it was narrow, additive, and reversible.
This fixes audit persistence for **every** existing caller of `AiAuditLogger::record()` in the codebase,
not just this pilot's new one — see evidence below.

No other schema, API, or graph change was made.

## Tests executed and actual results

Static checks:
- `php -l` on both the new and modified file — no syntax errors.

Runtime checks (via `php artisan tinker`, against the live `vivek_erp` database this app actually
connects to — there is no isolated test database in this environment):

1. **Before the migration**: called the recorder directly and called `AiAuditLogger::record()` directly.
   Both returned cleanly with no row written. Traced to the actual cause via a diagnostic script
   (`Schema::getColumnListing('ai_audit_logs')` showed no `duration_ms`/`knowledge_graph_used` columns;
   the Laravel log showed the real underlying exception — `SQLSTATE[42S22]: Column not found: 1054
   Unknown column 'duration_ms'` — being caught and silently degraded to a log-only fallback inside
   `AiAuditLogger::record()`'s own try/catch). This is what the correction in `PHASE_0_AUDIT.md`
   documents.
2. Ran the single pending migration (`--path=`, scoped to that one file, `--force` since this
   environment has no interactive confirmation prompt available to tinker/CLI automation — the migration
   itself was already reviewed before running). Result: `DONE` in 815.22ms.
3. **After the migration**: re-ran the recorder directly — row persisted
   (`event_type=recommendation.drafted`, `knowledge_graph_used=true` correctly set because the test
   payload's `root_cause`/`graph_content` were non-empty, `payload` carrying concept/content **ids**, not
   full records).
4. Invoked the actual production call site, `PedagogySuggestedContentService::getSuggestions()`, with a
   synthetic learner id, for a real chapter (8677). Result: `status=1`, the pre-existing message text
   unchanged ("Pedagogy profile loaded, but no mapped content was found for this chapter" — this
   particular chapter/student/subject combination had no mapped content, which is the service's own
   correct, pre-existing behavior, not something this change affected), **and** a matching
   `ai_audit_logs` row was written in the same call. This confirms the wiring is live at the real call
   site, not only in an isolated unit test of the new class.
5. All test rows (sentinel `subject_id` values in the 999999990s range, clearly not a real student)
   were deleted after each verification step. No real student, case, or recommendation data was touched
   at any point.

## Security / tenant isolation

`sub_institute_id` is threaded through unchanged from the existing `$context` array
`PedagogySuggestedContentService` already receives (session-derived, as before) into the recorder and
then into `AiAuditLogger`'s own `sub_institute_id` column — no new resolution path, no new trust
boundary. The recorder never receives or stores a student's name, answers, or full content bodies — only
numeric ids and mastery percentages already present in the existing response.

## Outstanding / deferred

- The optional `context_version`/`context_ref` columns proposed in `SHARED_CONTEXT_MODEL.md` §7.1 were
  **not** added — not needed for this pilot; reconstruction of "what led to this suggestion" already
  works by re-reading the `payload` JSON's concept/content ids.
- No frontend change was made. The suggested-content API response is unchanged; this pilot is purely a
  server-side audit-trail addition. Whether/how to surface "this was recorded" in the UI (e.g., an
  explanation panel reading `ai_audit_logs` back) is a separate, not-yet-scoped follow-on.
- The `ai_audit_logs` column gap almost certainly affected every other existing caller
  (`RecommendationDrafter`, `EvidenceStore`, `CaseBuilder`, `SignalStore`, `ExplanationBuilder`,
  `AgentRunner`, etc.) for however long that migration sat pending. This pilot's fix is retroactive for
  future calls only — any historical event from before 2026-10-14 that silently fell back to the log
  file was not backfilled into the table, and doing so was out of scope here.

---

## Shared Context Graph — ContextAssemblyContract (Gate 3+, 2026-12-14)

**Scope:** K-12's implementation of the shared Context Object, per `CONTEXT_LAYER_DESIGN.md` §5/§8 and
`SHARED_CONTEXT_MODEL.md` §2. Approved and built for K-12 only — G2G/Enterprise Brain are separate,
independently-implemented efforts in their own repos, per the master prompt's own "no shared package
across repos" rule.

### Files changed

- **New**: `app/Domain/SharedContext/ContextAssemblyContract.php` (interface), `ContextObject.php`
  (readonly DTO, 24 fields — the schema from `SHARED_CONTEXT_MODEL.md` §2/§8), `Rejected.php` (readonly,
  single validated `reason` field), `ContextAssembler.php` (the adapter — the only new logic in this
  change; everything it calls already existed).
- **New**: `app/Http/Controllers/api/PAL/SharedContextController.php` — thin wiring, same
  success/fail JSON envelope `ContextGraphController` already uses.
- **New**: `tests/Feature/SharedContext/K12ContextAssemblerTest.php` (10 tests), modeled directly on
  `tests/Feature/Pal/ContextGraphControllerTest.php`.
- **New**: `docs/context-graph/GRAPH_RAG_CONTRACT.md` (documentation only — no code change to
  `EvidenceItem`/`EvidenceStore`).
- **Modified**: `routes/pal_api.php` (+1 route, `GET /api/pal/shared-context/{entityType?}/{entityId?}`,
  inside the existing `api/pal` + `pal.auth` group). `app/Domain/AI/Support/AiAuditLogger.php` (+1
  constant, `CONTEXT_ASSEMBLED = 'context.assembled'`, per `CONTEXT_LAYER_DESIGN.md` §4's own "may be
  added" allowance — zero existing lines changed). `docs/context-graph/CONTEXT_LAYER_DESIGN.md` (+1
  dated subsection under §5, this work's own summary).

### What was reused vs. what's new

Everything that reads a table or a graph was reused, unmodified: `AiContextService::resolve()`
(module/`authorizationScope` — called as enrichment, wrapped in try/catch, degrades to empty on failure
rather than failing assembly), `ContextGraphResolver::forSubject()` (the only knowledge-graph read path —
dispatches to the already-existing `LearnerContextGraphService`/`TeacherContextService`/etc.),
`TeacherClassScopeService::isStudentInTeacherScope()`/`allowedStudentIds()`, `DecisionGate::historyFor()`,
and `RoleWorkspaceApiController::roleKeyFor()` (for the native `role` field — `pal_auth`'s own role is
coarse, student/admin/staff only, so a richer value is resolved via the caller's `tbluserprofilemaster`
profile name when available, falling back to the coarse role on any lookup failure).

### Database changes

None. No migration. `ai_audit_logs` is written to via the existing `AiAuditLogger::record()` method with
the one new constant above — same table, same mechanism the Suggested Content pilot already uses.

### Authorization

Re-checked inside `ContextAssembler::assemble()`, every call — never assumed from `$scope`. This route's
params (`entityType`/`entityId`) are not named `learnerId`/`learner_id`/`sessionId`, so `PalApiAuth`'s own
per-route ownership scoping (`resolveTargetLearner()`) never fires for it (confirmed by reading
`PalApiAuth.php` directly before writing anything) — same situation
`CourseContextController`/`AssessmentContextController` are already in, and the same fix: the controller
layer re-checks scope itself. `ContextAssembler::authorizeStudentAccess()` replicates
`PalApiAuth::authorizeLearner()`'s self-check/admin-bypass/teacher-class-scope logic (copied, not
reinvented) for `entity_type=student`; a baseline tenant-only check (`authorizeNonStudentEntity()`)
applies to every other entity grain `ContextGraphResolver` knows about, deliberately without the
finer-grained subject-teacher narrowing `CourseContextController`/`AssessmentContextController` apply for
their own dedicated (standard, subject) endpoints — see "Deliberately not done" below.

### Deviation from the documented contract (noted, not silent)

`ContextAssemblyContract::historyFor()` takes an additional optional `$scope` parameter beyond
`CONTEXT_LAYER_DESIGN.md` §5's literal `historyFor(decisionId)`. The real callee,
`DecisionGate::historyFor(int $recommendationId, McpRequestContext $context)`, requires a tenant-scoped
context to enforce `sub_institute_id` isolation; omitting it would mean either hard-coding a tenant
(unsafe) or re-deriving trust inside the method (against this initiative's own rule). Full reasoning in
the interface's own docblock.

### Tests executed and actual results

Static: `php -l` on every new/modified file — clean.

`tests/Feature/Pal` (the existing suite this change must not regress):

- **True pre-change baseline** (all new files + modifications stashed via `git stash -u`, confirmed via
  `git status --short` showing a clean tree): run twice against the real `vivek_erp` dev database (no
  isolated test DB in this environment, same as every other test run in this repo) — **187/187 passing,
  530 assertions** on the second run. The first of the two stashed runs showed 2 transient errors (523
  assertions) that did not reproduce on an immediate re-run with the identical (stashed) code — concluded
  to be flaky remote-DB/network contention, not a real pre-existing failure, since re-running the exact
  same pre-change code cleanly passed.
- **After restoring all changes** (`git stash pop`, confirmed via `git status --short` showing exactly the
  intended file set): `tests/Feature/Pal` + `tests/Feature/SharedContext` run together —
  **197/197 passing, 596 assertions** (187 existing + 10 new). No newly-introduced failure.
- One PHPUnit deprecation notice appears identically in every run (before and after) — pre-existing,
  unrelated to this change.

`tests/Feature/SharedContext/K12ContextAssemblerTest.php` (10 tests, included in the 197 above): student
self happy path, teacher-in-class-scope happy path, admin-unrestricted happy path, teacher-outside-scope
→ `unauthorized`, student-accessing-another-student → `unauthorized`, unknown student id (self-lookup) →
`not_found`, unknown student id (staff/non-self lookup) → `not_found` (confirming the same no-403-vs-404
discipline `PalApiAuth` already applies, via a different code path), `entity_type` without `entity_id` →
`ambiguous_scope`, no entity/task at all → a valid sparse `ContextObject`, and native-role resolution via
a `tbluserprofilemaster` profile name (`teacher` → `educator`).

### Live verification against the real dev database

Via `php artisan tinker`, against the real `vivek_erp` database (the same one the rest of this repo's
`K12_IMPLEMENTATION.md`/tracker entries verify against), using a temporary script
(`storage/app/tinker_shared_context_verify.php`, deleted after the run) and only sentinel user ids
(`888888881`–`888888884`, clearly synthetic) for anything that was not a pure read:

- Self happy path against a **real** student (tenant 1, student 97382, read-only): returned a
  `ContextObject` with `access_control_result=granted:self`, `role=student`, `role_category=learner`, a
  freshly-generated `trace_id`.
- Cross-tenant denial: caller tenant deliberately set to a non-existent sentinel tenant id, targeting the
  same real student: returned `Rejected(reason=unauthorized)` — confirmed no data leak.
- Sparse (no entity/task) call: returned a valid `ContextObject` with `entity_type=null`,
  `access_control_result=granted:no_entity_scope`.
- `entity_type` given without `entity_id`: returned `Rejected(reason=ambiguous_scope)`.
- Unknown `entity_id` (`999999994`, clearly outside any real range): returned
  `Rejected(reason=not_found)`.
- Confirmed via direct query that the real happy-path and sparse calls each wrote one
  `ai_audit_logs` row with `event_type=context.assembled` — the wiring is live, not only unit-tested.
- **Cleanup**: both diagnostic `ai_audit_logs` rows this script wrote (ids confirmed by exact `actor_id`
  match before deletion — one tied to the real student's id as `subject_id`/`actor_id`, one tied to a
  sentinel actor id) were deleted immediately after confirming them; `remaining context.assembled rows: 0`
  confirmed post-cleanup. The temporary tinker script itself was deleted from `storage/app/`. No real
  student, teacher, or recommendation row was created, modified, or deleted at any point — every
  happy-path check read an existing real record; the only writes were the two audit rows, now removed.

### Deliberately not done

- The fine-grained subject-teacher scope check (`TeacherClassScopeService::isCourseInTeacherScope()`)
  that `CourseContextController`/`AssessmentContextController` apply for their own dedicated
  (standard, subject) endpoints is **not** replicated for this generic route's non-`student` entity grains
  (`teacher`/`curriculum`/`assessment`/`question_paper`) — only a same-tenant, students-denied baseline
  check applies there (`ContextAssembler::authorizeNonStudentEntity()`). Narrowing this per-grain, if
  wanted, is a separate, not-yet-scoped follow-on; it was out of this gate's required test matrix (which
  covers `entity_type=student` exclusively) and inventing it un-reviewed risked a different, un-audited
  authorization rule rather than a faithfully-copied one.
- `AiContextService::resolve()`'s `module`/`route`-matching machinery (`ai_modules` table) has no row for
  this new API route today, so `module` will read `null` in practice until/unless such a row is added —
  honest per this initiative's own "null, never fabricated" rule, not a defect.
- No frontend change. No new table, no Neo4j schema change. `EvidenceItem`/`EvidenceStore` left completely
  untouched — see `GRAPH_RAG_CONTRACT.md` for the documented (not implemented) future integration point.
