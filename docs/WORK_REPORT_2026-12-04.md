# AI Orchestration Platform (LMS K12): Work Report, 4 December 2026

Scope: LMS K12 only. G2G and Enterprise Brain were not touched, as instructed. Nothing was committed to git. The scheduler, Autonomous mode, the chat bridge, GitHub actions and deployments are all still off.

Backend repo: `d:\next_lms_erp`. Frontend repo: `d:\lms_k12`.

---

## 1. Analysis and planning

**Task 1. Read the two reference discussions**
Description: Read the "Create Agent Engine" discussion (shared orchestration engine, Autonomous Development Department) and the three-product orchestrator report that were pasted into the session. The "Daily LMS Learning Plan" link returned only its title and the text was never provided, so nothing from it was used. Status: done, one input still missing.

**Task 2. Review the existing architecture**
Description: Studied the central agent registry, the workflow orchestrator and run store, the nine module pipelines, the table-state stacks, the governed agents and the pipeline worker. Decision: do not create new agents; manage the existing ones.

**Task 3. Fix the design rules**
Description: State lives in cache and existing tables only (no migrations). The monitor reads each agent's own store (no copies, so no drift). Recovery runs as tracked orchestration runs with a retry budget. Pipelines owned by the worker are never run by the orchestrator. Observe-only stacks are never run.

---

## 2. Backend development (`d:\next_lms_erp`)

**Task 4. Queue for orchestration requests** (`OrchestrationQueue.php`, new)
Description: Cache-based queue with submit, claim (lock), retry (maximum 2 attempts), cancel, expired-lease recovery and institute isolation. The stored user scope is never returned to callers.

**Task 5. Live fleet monitor** (`FleetMonitor.php`, new)
Description: Classifies every agent as running, active, idle, stopped, failing, stalled or unavailable, reading each agent's own store. Includes a 5-second shared cache for dashboard polling, a lightweight pipeline-only health read for the supervisor, and pipeline diagnosis and repair helpers.

**Task 6. Registration of the table-state stacks** (`StatePipelineCatalog.php`, new)
Description: Registered 8 stacks that keep state in their own tables: PAL, Engagement, Curriculum Planning, LMS Exam Assessment, Teach/Learn, Course Catalogue (observe-only), Fees stack and Fees governed sweep. Each is run only through its own `runPipeline()` entry point. Added a filter so only short scalar outputs are shown (this fixed a raw-JSON dump in the UI).

**Task 7. Registry and executor changes** (`CentralAgentRegistry.php`, `ExistingAgentExecutor.php`, modified)
Description: The registry now lists the table-state stacks. The two broken Fees manifest rows are assigned to the Fees module (they were previously under a generic "General" bucket). The executor gained a `state_pipeline` branch.

**Task 8. Autonomous supervisor and autonomous mode** (`AutonomousSupervisor.php`, `AutonomousMode.php`, new)
Description: Each tick recovers expired queue leases, runs queued requests (maximum 2 per tick), watches the fleet and audits only fresh moves into failing or stalled, ensures the pipeline worker is alive, and runs per-institute autonomous cycles. Stalled stacks are re-run as tracked runs (once per 10 minutes, 3 times per 6 hours per agent), then escalated. A shared `decide()` function feeds both the real cycle and the dashboard preview, so they cannot disagree.

**Task 9. Safe recovery for the nine pipelines** (Phase 2)
Description: The orchestrator never runs a worker-owned pipeline's cycle. It diagnoses the cause of a stall and repairs only that:
- no stored credentials: escalate (Stop and Start in the module needed),
- missing from the schedule index the worker reads: put it back,
- worker not running: restart the worker,
- worker alive but the pipeline 10 or more intervals behind: escalate,
- failing pipelines retry on their own schedule; escalate after 3 failed checks in a row.
The same attempt budget and backoff apply. Added two small additive methods to `ModuleAgentPipeline.php` (`autoDiagnosis`, `repairAutoIndex`); nothing else in that class changed.

**Task 10. Chat bridge** (`ChatOrchestrationBridge.php`, new; hook in `AskPipeline.php`)
Description: For questions spanning two or more modules it queues an orchestration run and appends one section to the answer. Controlled by `AI_ORCHESTRATION_CHAT_BRIDGE`, default OFF. Skipped for students, module pages and navigation answers.

**Task 11. Tick command and scheduling** (`AiOrchestratorTickCommand.php`, `Kernel.php`, `config/ai.php`)
Description: `php artisan ai:orchestrator-tick` runs one supervisor tick. The scheduler entry exists but is gated by `AI_ORCHESTRATOR_TICK_ENABLED`, default OFF.

**Task 12. Agent detail service** (`AgentDetailService.php`, new)
Description: Everything about one agent: responsibility, capabilities, dependencies in both directions, its own runs, orchestration tasks that used it, and recovery events.

**Task 13. Module workflow service** (`ModuleWorkflowService.php`, new)
Description: For one module and product, returns every agent with: why it belongs there, who runs it, how it receives work, what happens after it finishes, where its output is stored, dependencies, live run, case and recommendation counts, and a pipeline's internal agents read from the pipeline class itself (for example Question Bank Reader, Question Generator, Paper Builder, Paper Validator & Publisher). Also returns the flow between agents and links to other modules.

**Task 14. API endpoints** (`OrchestrationController.php`, `routes/ai.php`)
Description: Added `/fleet`, `/submit`, `/queue`, `/queue/{ticket}/cancel`, `/autonomous` (with live preview), `/autonomous/start`, `/autonomous/stop`, `/agent-detail/{key}` and `/module-workflow/{module}?product=`.

---

## 3. Frontend development (`d:\lms_k12`)

**Task 15. Central navigation entry** (`Header.tsx`)
Description: AI Intelligence → AI Orchestration, shown to administrators only, opening `/ai/orchestration`. The shared navigation registry was not edited.

**Task 16. Orchestration console** (`app/ai/orchestration/`)
Description: Three tabs (Overview, Queue & runs, Autonomous mode), 8-second refresh, and URL-held state (`view`, `module`, `product`, `agent`, `run`) so any view can be shared as a link.

**Task 17. Overview**
Description: Fleet counts, a collapsible "How to read this page", Needs attention list, module cards (agent count, health chips, who drives them, last activity) and a Cross-product intelligence section.

**Task 18. Module workflow page**
Description: Shows how a module's agents are run, a "who hands work to whom" flow, Step 1 governed agents in dependency order and Step 2 automations. Each card answers why the agent belongs, who runs it, how it receives work, what happens after, dependencies, where output is stored and live status.

**Task 19. Agent drawer**
Description: Responsibility, status and automation settings, dependencies, task execution history, generated outputs, errors and recovery. Handles an unknown agent with a clear message.

**Task 20. Autonomous tab live view**
Description: Added "Live view: what it is watching now", a table of every watched automation with health, next run and what the supervisor would do (nothing, re-run, repair, wait, escalate), plus the cycle history of what it has actually done. It runs nothing.

**Task 21. AI Stack links**
Description: Added working links for Exam & Assessment, Timetable, Curriculum Planning and PAL/New PAL.

**Task 22. Connection reliability**
Description: The "Failed to fetch" error came from the dashboard's own polling overloading a single-threaded dev server. Fixed with a 5-second server cache, slower secondary polling, one retry on a dropped connection and a clearer message that keeps the last data.

**Task 23. Product separation fix**
Description: A module view mixed the Enterprise Brain Attendance agent into the K12 Attendance module. Modules are now filtered by product.

**Task 24. API client** (`lib/intelligence/client.ts`)
Description: Added the functions and types for fleet, queue, runs, autonomous mode, agent detail and module workflow.

---

## 4. Data safety and investigation

**Task 25. Backups**
Description: Full dump of `workflow_runs`, `workflow_steps`, `ai_agent_runs`, `ai_audit_logs` and `fees_agent_state` in `C:\Users\HP\orchestrator-backups\2026-12-04\`. Restore verified in a scratch MariaDB (63 / 129 / 18,297 / 59,952 rows).

**Task 26. Test institute**
Description: Institute 259 (empty) was chosen for every test that writes to the database.

**Task 27. End-to-end test (22 of 22 checks passed)**
Description: Registration, queue and tick, dependency waves with hand-offs, rejection blocking dependents, retry, expired-lease recovery, cancellation, institute isolation, recovery of a deliberately stalled Fees row through a tracked run, backoff and stop. The temporary row was removed and the table is back to its 3 backed-up rows. An isolation check confirmed all orchestration rows belong to institute 259.

**Task 28. Review of stalled and failing pipelines before any tick**
Description: No failing pipelines; 60 stalled, mostly Course Catalogue in all 57 active institutes (nothing has ticked it since 2026-12-03; it is observe-only).

**Task 29. Two broken manifest rows**
Description: `fees_next_best_action` and `fees_agentic_insight` have no code in any git branch and one old run each (institute 47, 2026-11-21). Left untouched; the decision to deactivate is yours.

---

## 5. Testing

**Task 30. Automated tests**
Description: Final result: **51 tests, 689 assertions, all passing** (orchestration suite plus `AskPipelineLanguageTest`). New test files: `AutonomousSupervisorTest`, `FleetCoverageAndBridgeTest`, `AgentDetailTest`, `ModuleWorkflowTest` (7 tests), `PipelineRecoveryTest` (8 tests).

**Task 31. Real HTTP and rendering checks**
Description: Called the live endpoints with a locally minted token (read-only): module workflows for all 14 modules plus the Brain view, agent drawer, 404 handling and the autonomous preview. Rendered the module page on the server with that live data for all 15 views; every agent name present and no `undefined` text. `tsc` is clean on the orchestration files, `Header.tsx` and `client.ts`.

---

## 6. Documentation

**Task 32. Manual test guide** (`docs/ORCHESTRATION_MANUAL_TEST_GUIDE.md`)
Description: 13 manual tests, each with expected result and how to tell pass from fail; updated for the menu entry, module cards and the module workflow view.

**Task 33. User guide** (`docs/ORCHESTRATION_USER_GUIDE.md`)
Description: Every tab, button and field, where its data comes from, what a click does, how to verify it, how to tell which agents are module-automated or orchestrator-run, and the nine-pipeline recovery rules.

**Task 34. Project memory**
Description: Updated the orchestrator memory note with what was built, test institute 259, backups, flags and what is untested.

---

## 7. Explanations delivered

**Task 35. Written explanations**
Description: How the module AI Stack and the orchestrator relate (what it reads, what it runs, what it never does); Exam & Assessment as a worked example; what Autonomous mode does and does not do; the Autonomous Development Department (agents, hand-offs, access, GitHub, approvals) with a five-phase plan; the meaning of the numbers on the dashboard screenshots; why the Queue tab is empty and how to fill it.

---

## 8. Not done / needs your action

1. **Real browser check:** the pages have not been clicked through in a browser. Please run manual tests 1 to 13.
2. **Not exercised for real:** a scheduler tick, a worker restart (stubbed only), and the chat bridge with the flag on.
3. **Phases 3 to 5 not started:** AI-based planning, the Autonomous Development Department, and G2G and Enterprise Brain. They wait for your testing and approval.
4. **Check before enabling Autonomous mode:** what a re-run of the LMS Exam Assessment Pipeline writes (questions or AI calls) has not been verified.
5. **Open decisions:** deactivate the two broken Fees rows or not; whether staff (not only administrators) should see the menu entry; "Daily LMS Learning Plan" text still needed.
6. **Current state of flags:** scheduler off, Autonomous mode off, chat bridge off, nothing committed.
