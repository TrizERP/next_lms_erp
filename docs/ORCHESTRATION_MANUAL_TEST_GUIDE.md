# LMS K12 AI Orchestration Platform: manual test guide

Written for: the person verifying the orchestrator by hand (an administrator of an LMS K12 institute).

## Before you start

| Item | What to do |
|---|---|
| Backend | `d:\next_lms_erp` running (`php artisan serve` or your usual host). |
| Frontend | `d:\lms_k12` running (`npm run dev`). |
| Login | An **administrator** of the institute you test with. Use institute **259** (empty test institute, nothing else uses it) or any institute you are happy to add test rows to. Start/Stop of autonomous mode needs an administrator; a non-admin sees "no access". |
| Scheduler | Off by default. `AI_ORCHESTRATOR_TICK_ENABLED` is `false` (config `ai.orchestration.tick_enabled`). Everything below that says "run the tick" uses the command, so you stay in control: `php artisan ai:orchestrator-tick` from `d:\next_lms_erp`. |
| Chat bridge | Off by default (`AI_ORCHESTRATION_CHAT_BRIDGE=false`). Test 11 turns it on and off again. |
| Backups | `C:\Users\HP\orchestrator-backups\2026-12-04\` (full dump of `workflow_runs`, `workflow_steps`, `ai_agent_runs`, `ai_audit_logs`, plus `fees_agent_state`). |

The tick output is one JSON line: `{"recovered":[...],"ran":[...],"watch":{...},"autonomous":[...]}`.

---

## 1. Open the dashboard
1. Log in to LMS K12 as the administrator.
2. Open **AI Intelligence → AI Orchestration** in the top navigation (administrators only), or go to `http://localhost:3000/ai/orchestration`.

**Expected:** three tabs (Overview, Queue & runs, Autonomous mode); Overview shows Fleet, Needs attention and a grid of module cards. A "last updated" time changes about every 8 seconds.
**Pass:** the page loads and the time keeps updating. **Fail:** blank page, a login redirect loop, or a red error banner that stays after Refresh.

## 2. Check all registered agents
1. On Overview, read the Fleet total, then open module cards one by one (the 14 LMS K12 modules) and add up their agents.
2. Across the module views, look for the stacks: `pipeline:pal`, `pipeline:engagement`, `pipeline:curriculum-planning`, `pipeline:lms-exam-assessment`, `pipeline:teach-learn`, `pipeline:course-catalogue`, `pipeline:fees-stack`, `pipeline:fees-governed`, the nine module pipelines (`pipeline:users`, `pipeline:attendance`, `pipeline:fees-flow`, `pipeline:exam-flow`, `pipeline:exam-assessment-flow`, `pipeline:timetable`, `pipeline:admission-flow`, `pipeline:transport-flow`, `pipeline:inventory-flow`), the governed `k12_*` agents and the `brain:*` agents.

**Expected:** about **44 agents** (45 registered, minus the orchestrator itself), grouped by module. `fees_next_best_action` and `fees_agentic_insight` sit under **Fees**, not under General. `pipeline:course-catalogue` shows an "observed only" tag. `fees_next_best_action` and `fees_agentic_insight` show as **unavailable** (their classes never existed).
**Pass:** all of the above are present with a health badge. **Fail:** a stack is missing or the count is far below 44.

## 3. Start and stop autonomous execution
1. In the **Autonomous mode** panel, choose an interval (60 s is fine for testing) and press **Start**.
2. Expected right away: badge **On**, a next-run time, and the notice "Scheduler is off: cycles only run when ai:orchestrator-tick is run manually".
3. In a terminal run `php artisan ai:orchestrator-tick`. The JSON `autonomous` array should contain an entry for your institute.
4. Press **Stop**. Badge **Off**; the next tick's `autonomous` array is empty.

**Pass:** On/Off follows the buttons and a cycle appears in the panel's history after the tick. **Fail:** the buttons give an error as an administrator, or cycles keep appearing after Stop.
Non-admin check: log in as a non-admin and press Start: expect a readable "no access" message, not a crash.

## 4. Verify agents execute automatically
Autonomous cycles only act on **stalled** pipelines that can be run safely (see "What it will and won't run" below). To see it for real in institute 259, ask me to re-create the stalled `fees_agent_state` row (the end-to-end test did this and then removed it).
Otherwise verify with the queue (Test 5): a submitted request runs **without you pressing Run**, on the next tick.

**Expected in a cycle with a stalled, runnable stack:** the history entry shows one **recovery action** with a run reference that opens a run drill-down, and the stack's own state moves from stalled to active.
**Pass:** the run shows `completed` and the agent's health changes. **Fail:** the stack stays stalled and no action is listed.

### What it will and won't run
- It runs: stalled stacks that have a safe one-shot entry point (PAL, Engagement, Curriculum Planning, LMS Exam Assessment, Teach/Learn, both Fees stacks), at most once per 10 minutes and 3 times per 6 hours per agent. After that it **escalates** and waits for a person.
- It does not run: the nine module pipelines (owned by the pipeline worker; the orchestrator only keeps that worker alive) and Course Catalogue (observed only). These appear under **escalations** with the reason.
- It never starts or stops an existing agent's own automation.

## 5. Check task queues and execution dependencies
1. In the **Queue** panel, submit: `compare attendance with exam results and the execution center`.
2. Expected: a new item, status **queued**, counts update.
3. Run `php artisan ai:orchestrator-tick`. Within a few seconds the item shows **completed** with a run reference.
4. Open the run in **Run history**. Check the task list.

**Expected:** several tasks. Collector agents (attendance, result) run in the **same wave**; `brain:cross_module` runs in a **later wave** and lists the collectors as `depends_on`. The handoffs section shows data passed downstream.
**Pass:** dependent task ran after its dependencies; status `completed`. **Fail:** a dependent ran in the same or an earlier wave, or the item stays queued after the tick.

## 6. Monitor individual agent progress
1. In the Agents table, open any pipeline row (e.g. PAL or Fees Governed Sweep).
2. Compare **last cycle**, **next run**, **interval** and **outputs** with the module's own screen (AI Stack / agent control card).

**Expected:** identical values: the orchestrator reads the same table the module screen reads.
**Pass:** they match to the second. **Fail:** they differ (that would be a sync bug; report the agent key).

## 7. Verify generated outputs in their modules
1. Run a recovery or queue request that touches a module (Test 4/5).
2. Open the module's own AI Stack screen (Fees, Attendance, PAL ...).

**Expected:** any recommendation, case or run the agent produced appears there exactly as if the module had run it, because the orchestrator calls the module's own entry point. The orchestrator creates no duplicate copy of the output.
**Pass:** the output is in the module, run history shows the same run. **Fail:** output only appears in the orchestrator, or twice in the module.

## 8. Failure recovery, retry, cancellation
1. **Cancel:** submit a request and, **before** running the tick, press **Cancel** on it. Run the tick. Expected: status **cancelled**, never run, no run reference.
2. **Retry (automatic):** needs a transient error, which is hard to cause by hand; covered by the automated test ("transient failure re-queues, attempt 2 succeeds"). To see the mechanics: submit a request, stop your database connection for a moment, run the tick, restore it, run the tick again. Expected: attempts shows 1 then 2.
3. **Dead worker:** this is covered by the automated test (expired lease is re-queued). Manually: do not kill the tick mid-run in production.
4. **Dependency failure:** submit with the API (below) a request whose first task is `pipeline:users` as a non-administrator. Expected: that task **rejected**, its dependent **blocked_by_dependency**, run status **failed**.

API form (token from your browser's network tab; never paste it into chat):
```
POST /api/ai/orchestration/submit
{"product":"k12","tasks":[{"task_id":"u","agent_key":"pipeline:users"},
 {"task_id":"a","agent_key":"brain:attendance","depends_on":["u"]}]}
```
**Pass:** statuses as above, and the Needs-attention panel lists the failed run. **Fail:** the dependent task runs anyway.

## 9. Verify agent statuses stay synchronised
1. In the module's own screen, **Stop** an automation (e.g. the Attendance automation) for your test institute.
2. Within about 8 seconds the orchestrator's Agents table should show it as **stopped**. Start it again; it should show **active**/**running**.

**Pass:** the dashboard follows the module with no action in the dashboard. **Fail:** it keeps the old state after a refresh (then something is cached or hardcoded; report it).

## 10. Confirm existing LMS K12 functionality still works
Do a normal pass over what you use every day, with the orchestrator on and the chat bridge **off**:
- Log in, open the dashboard, open Fees / Attendance / Exam / Admission / Transport / Inventory / Timetable AI Stack screens; start and stop one automation; run one pipeline manually.
- Open the chatbot (floating button) and ask 3 normal questions ("show overdue fees", "attendance today", "go to fees").

**Expected:** all behave exactly as before. The orchestrator adds no change to these screens.
**Pass:** nothing different from before. **Fail:** any screen errors that did not before.

## 11. Chat bridge (optional; flag, off by default)
1. In `.env` set `AI_ORCHESTRATION_CHAT_BRIDGE=true`; run `php artisan config:clear`.
2. As an administrator on the **main dashboard** (not a module page), ask: `compare attendance with exam results and fees arrears`.
3. Expected: the normal answer **plus** a section "Cross-module analysis queued" with a ticket. The ticket appears in the Queue panel.
4. Ask a single-module question or use a module page: expected: no extra section, no queue item.
5. Set the flag back to `false` and run `php artisan config:clear`.

**Pass:** extra section only for multi-module questions, answer otherwise unchanged. **Fail:** the original answer changes or disappears, or the chat errors.

## 12. Scheduler (do last, deliberately)
1. Set `AI_ORCHESTRATOR_TICK_ENABLED=true`; `php artisan config:clear`.
2. Confirm `php artisan schedule:list` shows `ai-orchestrator-tick` and a scheduler is running in your environment.
3. Submit a queue request and do **not** run the tick: it should complete within about a minute.
4. Turn the flag back off if you do not want it running.

**Pass:** it completes by itself. **Fail:** it stays queued for several minutes while the scheduler is confirmed running.
**Note:** the first scheduled tick only records a baseline; it will not write audit rows for pipelines that were already stalled.

## 13. Module workflow view and agent drawer
1. Overview, open **Teach/Learn**. Expected: Course Catalogue Reader first, then Content Agent and Activity & Content Analysis Agent, an arrow list that says the catalogue must finish first, and a "Connected to other modules" line for Curriculum Planning.
2. Open **Exam & Assessment**, then open the Exam Assessment Flow Pipeline card and expand **Agents inside this pipeline**. Expected: Question Bank Reader, Question Generator, Paper Builder, Paper Validator & Publisher, each with receives / produces / passes to / stored in.
3. Open **Fees**. Expected: 7 agents; the two unavailable ones show a red notice and the orchestrator does not offer to run them.
4. On each card read: why it belongs here, who runs it, how it receives work, after it finishes, where output is stored.
5. Press **Open ... AI Stack**. Expected for Exam & Assessment, PAL, Timetable and Curriculum Planning: the module's AI Stack page opens (PAL opens the New PAL AI Stack, where the PAL agent control card lives).
6. Click any agent name: the drawer opens with Responsibility, Status, Dependencies, Task history, Outputs, Errors & recovery. Press Escape: it closes. Open a link with a made-up agent key (`?agent=nope`): expect "This agent is not in your scope.", not a crash.
7. Stop the backend for a few seconds. Expected: "Cannot reach the AI backend right now" and the last data stays; it recovers by itself when the backend is back.

**Pass:** every card answers the five questions with real values and no empty placeholders. **Fail:** a blank section, `undefined`, or a module with agents missing.

---

## Known limits (so a "fail" is not a surprise)
- **Course Catalogue** is stalled in every institute right now because nothing has ticked it since 2026-12-03. The orchestrator will escalate it, not run it.
- The two broken manifest rows stay **unavailable**; they were left untouched on purpose.
- The page was type-checked, the module view was rendered server-side against live API data for all 15 module views, and the API was called over real HTTP; it was **not clicked through in a real browser by me**, so Tests 1-3, 5-6 and 13 are the first real use.
- Restoring: `C:\Users\HP\orchestrator-backups\2026-12-04\orch-4tables-before.sql` (verified by restoring into a scratch MariaDB: 63 / 129 / 18,297 / 59,952 rows).
