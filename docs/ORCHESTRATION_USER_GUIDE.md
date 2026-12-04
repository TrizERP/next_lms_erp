# AI Orchestration: user guide

This guide explains every screen, tab, button and data field of the LMS K12 AI Orchestration console, where each value comes from, and how to check that it is right. It covers LMS K12 only.

## 1. What it is, in one minute

LMS K12 already has many AI agents. Each module (Fees, Attendance, Teach/Learn, ...) runs its own agents from its own AI Stack screen. The **orchestrator does not replace any of them.** It is a control room on top:

1. **It lists** every agent, grouped by module, from the live registry (not a typed-in list).
2. **It watches** each agent's health by reading the same records the module itself writes. Nothing is copied, so the two views cannot disagree.
3. **It can run work for you**: a request you queue is split into tasks, ordered by dependency, run, retried once on a transient error, and recorded.
4. **It can look after the fleet on its own** ("Autonomous mode"): it re-runs a stalled stack through that stack's own entry point, keeps the pipeline worker alive, and escalates what it cannot fix.

### The three ways an agent is driven

| Kind (badge) | Who starts it | What the orchestrator does |
|---|---|---|
| **Module automation** | You press Start in the module; its scheduler repeats it. | Watches it. For table-state stacks (PAL, Engagement, Curriculum Planning, LMS Exam Assessment, Teach/Learn, both Fees stacks) it re-runs them as a tracked run if they stall and Autonomous mode is on. For the nine module pipelines (Attendance, Fees Flow, Exam ...) it never runs their cycle, because the pipeline worker owns them. Instead, when one stalls, it diagnoses why and repairs only the cause (see "Recovery of the nine pipelines" below). Course Catalogue is observe-only. |
| **Governed agent** | Someone asks: chat, the module AI Stack, an automation that includes it, or a queued plan. | Can include it as a task in a queued plan. Does not change its manifest. |
| **Run by the orchestrator** | You, from the Queue tab (or the chat bridge, if enabled). | Plans, orders, runs, retries and records it. |

Analytics agents (Enterprise Brain, People & Competency) are read-only and appear under "Cross-product intelligence".

### How to tell, at a glance
- **Currently running:** health badge **running** (a cycle is in progress) on the card or in the module list. The Fleet card at the top counts them.
- **Controlled by an existing module automation:** the grey badge **Module automation**.
- **Executed directly by the orchestrator:** only tasks you queued. They appear on **Queue & runs** and in the agent's drawer under *Task execution history*; the agent's own badge stays Governed agent.

## 2. Opening it

Menu: **AI Intelligence → AI Orchestration** (top navigation). It is shown to administrators only; others do not see the entry. The address is `/ai/orchestration`.

Everything on the page refreshes by itself every 8 seconds (the module view and the agent drawer every 16 seconds). **Refresh** forces it. The line "Updated hh:mm:ss" is the last successful load. If the backend cannot be reached you see "Cannot reach the AI backend right now", the last data stays on screen, and it keeps retrying.

The address holds your place: `?view=`, `?module=`, `?product=`, `?agent=`, `?run=`. Copy the link to share exactly what you are looking at.

## 3. The three tabs

### Overview (default)
| Element | What it shows | Source | Click |
|---|---|---|---|
| **How to read this page** | The three kinds of agent and the health words. | Fixed explanatory text. | Expands/collapses. |
| **Fleet** | Total agents, a count per health, and "Worker running / not running · N automation(s) active". | `GET /api/ai/orchestration/fleet`. Health of pipelines from the cache entries `pipeline_auto:<module>:<institute>`; stacks from `lms_*_agent_state` and `fees_agent_state`; governed agents from `ai_agent_runs`. Worker from the worker heartbeat in cache. | Nothing. |
| **Needs attention** | Every failing, stalled or unavailable agent, plus failed orchestration runs and failed queue items. | Same fleet read; runs from `workflow_runs`; queue from cache. | The agent name opens its module and drawer; a run opens Run history. |
| **Modules** | One card per LMS K12 module: agent count, health chips, "N module automation · N governed agent", last activity, red "N need attention". | Fleet read, grouped by each agent's module. | Opens the **module view**. |
| **Cross-product intelligence** | Enterprise Brain and People & Competency analytics modules. | Same fleet read. | Opens that module's view. |

### Queue & runs
| Element | Meaning | Source | Click |
|---|---|---|---|
| **Queue box + Queue button** | Type what you want worked out, for example "compare attendance with exam results". | `POST /orchestration/submit`; stored in cache. | Adds an item with status *queued*. It starts on the next supervisor tick (up to a minute), not instantly. |
| **Queue list** | Ticket, request, status (queued / running / completed / failed / cancelled), attempts, run reference. | `GET /orchestration/queue`. | **Open run** shows the run; **Cancel** (only while queued) stops it before it starts. |
| **Run history** | Every orchestration run: status, tasks, time. | `GET /orchestration/runs` from `workflow_runs` and `workflow_steps`. | Opens **Run detail**. |
| **Run detail** | *Tasks* (agent, status, dependencies, summary, attempts), *Handoffs* (data passed from one agent to the next), *Errors*, *Log*. | `GET /orchestration/runs/{ref}`. | Close with the X. |

How to verify: queue a request, run `php artisan ai:orchestrator-tick`, reload. The item should be *completed* with a run reference, and in the run, collector agents share a wave while the analysing agent runs later and lists them as `depends_on`.

### Autonomous mode
| Element | Meaning | Source |
|---|---|---|
| **On / Off** badge | Whether the supervisor looks after this institute. | Cache entry `orch_auto:<institute>`. |
| **Every N minutes** | How often a cycle runs for this institute. | Same entry. |
| **Start / Stop** | Switches it on or off. Administrators only. Stopping takes effect before the next cycle. | `POST /orchestration/autonomous/start|stop`. |
| **Next run / last cycle / cycles** | Schedule and counters. | Same entry. |
| **"Scheduler is off" notice** | Cycles run only when `ai:orchestrator-tick` runs (by hand or by the scheduler). Shown while `AI_ORCHESTRATOR_TICK_ENABLED` is false, which is the default. | `config('ai.orchestration.tick_enabled')`. |
| **Cycle history** | Each cycle: recovery actions (with a run reference you can open), escalations (what it could not fix and why). | Same entry. |

What a cycle does: recover expired queue leases, run queued requests (max 2 per tick), watch the fleet and audit only fresh moves into *failing* or *stalled*, ensure the pipeline worker is alive, then for stalled stacks that have a safe entry point re-run them as a tracked run (not more than once per 10 minutes and 3 times per 6 hours per agent), and escalate the rest.

### Recovery of the nine pipelines

The pipeline worker runs all nine (Users, Attendance, Fees Flow, Exam, Exam Assessment Flow, Time Table, Admission, Transport, Inventory). The orchestrator never runs their cycle itself. When Autonomous mode is on and a pipeline is **stalled**, each cycle checks the cause, in this order:

| Cause found | What the orchestrator does |
|---|---|
| Switched on without stored credentials | **Escalates.** Nothing can run it in the background; press Stop, then Start in the module. |
| Repair budget used (3 attempts in 6 hours) | **Escalates** to a person. |
| Repaired in the last 10 minutes | Waits, to see if the worker picks it up. |
| Missing from the schedule index the worker reads | **Repairs:** puts it back in the index. Interval, options, credentials and schedule are not touched. A stopped automation is never put back on. |
| Pipeline worker is not running | **Restarts the worker** (it only runs automations a person already started). |
| Worker alive, pipeline a little late | Waits: the worker is probably busy with another cycle. |
| Worker alive, pipeline more than 10 intervals late | **Escalates:** check the worker log. |

A **failing** pipeline retries itself on its own schedule, so the orchestrator only waits and counts. After 3 failed checks in a row it escalates with the error text. A pipeline that recovers resets the count. Every repair and escalation is written to the cycle history and the audit log. The Live view on the Autonomous tab shows the same decisions before anything happens ("Would repair the cause", "Waiting", "Would escalate").

## 4. The module view (click a module card)

This is the screen that shows how a module's agents fit together. Data: `GET /api/ai/orchestration/module-workflow/{module}?product=k12`, built by `ModuleWorkflowService` from the central registry, the fleet read, each pipeline's own description of its internal agents, and `ai_agent_runs`.

**Header:** module name, product, agent count and health chips, and **Open <module> AI Stack**, which goes to that module's existing AI Stack screen (navigation only; nothing about the AI Stack changes).

**How this module's agents are run:** the three kinds with how many of each this module has.

**Workflow: who hands work to whom:** arrows between agents: "A must finish first, then B" (a registered dependency) and "Automation X runs agent Y". "Connected to other modules" lists agents in other modules that wait for, or are waited on by, this module's agents (for example Curriculum Planning waits for the Course Catalogue agent). Each name opens the agent drawer.

**Step 1 · Agents (the analysis):** governed agents in dependency order, number 1 first.
**Step 2 · Automations that keep them running:** the module automations and stacks.

Each agent card answers your questions in order:

| Field | Answers | Where it comes from |
|---|---|---|
| Name, health, kind badge, key | What it is and what it is doing now. | Registry and fleet read. |
| Description | Its responsibility. | The agent's own purpose (`ai_agents.purpose`, or the pipeline/stack description). |
| Why it belongs to this module | How it was assigned. | The registry row's domain and module mapping, or the pipeline class's `module()`, or the stack's declared module and state table. |
| Who runs it | Module automation, governed agent or orchestrator, and what the orchestrator does about it. | Kind of agent. |
| How it receives and processes work | Start button and interval for automations; for governed agents the triggers actually seen here (manual, pipeline, ...). | Automation state; `ai_agent_runs.trigger_type` counts. |
| After it finishes | What happens to the result (report, cases, recommendations awaiting approval, next cycle). | Kind of agent; whether it may execute actions. |
| Needs these to finish first / Agents that wait for this one | Dependencies in both directions, including other modules. | Registry dependencies. |
| Runs these governed agents / Run by these automations | Which stack calls which agent. | Stack catalogue. |
| Where its output is stored | Table or cache entry for the run record, cases, recommendations, evidence, audit trail, and anything a pipeline agent writes. | Registry, pipeline description. |
| Live status | Automation on/off and interval, last and next cycle, runs / cases opened / recommendations drafted in this institute. | Cache state; `ai_agent_runs`. |
| **Agents inside this pipeline** | For a module pipeline: each internal agent in order, with responsibility, what it receives, produces, passes on, where it stores, what it does, and the gate it must pass. Open each to read. | The pipeline class's own `agents()` description. |

Examples to open:
- **Teach/Learn:** Course Catalogue Reader → Content Agent and Activity & Content Analysis Agent, with Curriculum Planning (another module) waiting on the catalogue; the Course Catalogue Pipeline runs the catalogue and content agents and is observe-only.
- **Exam & Assessment:** the governed Exam & Assessment Agent, the LMS Exam Assessment Pipeline stack that runs it, and the Exam Assessment Flow Pipeline with its four agents: Question Bank Reader → Question Generator → Paper Builder → Paper Validator & Publisher.
- **Fees:** Fees Agent → Fees Predictive Agent, three automations (Fees Flow Pipeline, Fees Five-Agent Stack, Fees Governed Sweep), and two agents shown as *unavailable* because their code was never written.

## 5. The agent drawer (click any agent name)

Data: `GET /api/ai/orchestration/agent-detail/{agent_key}`. Close with X or Escape.

| Section | Shows |
|---|---|
| Responsibility, capabilities, tools | What it is allowed to do. |
| Status & automation settings | Health, interval, last and next cycle, last error. |
| Dependencies | Upstream and downstream agents (click to jump). |
| Task execution history | The agent's own recent runs (from `ai_agent_runs`, or the pipeline's step runs), and every orchestration task that used it. |
| Generated outputs | Short counters from its state; never whole reports. |
| Errors & recovery | Current error, plus what the orchestrator did: recovery runs, escalations and health changes (from the autonomous history and `ai_audit_logs`). |

An agent that is not in your scope shows "This agent is not in your scope."

## 6. Health words

| Word | Meaning |
|---|---|
| running | A cycle or run is in progress. |
| active | Automation is on and on schedule. |
| idle | Nothing has run for this institute, or it only runs when asked. Not a problem. |
| stopped | Automation exists but is switched off. |
| stalled | On, but the next cycle is more than 3 intervals overdue. |
| failing | Its last cycle or run failed. |
| unavailable | Registered, but its code is missing (it cannot run). |

## 7. How to verify it is working

1. **Same as the module:** open an agent here and the same agent in its module AI Stack. Last cycle, next run and interval must match (Test 6 of the manual test guide).
2. **Follows the module:** Stop an automation in its module; within about 16 seconds it reads *stopped* here.
3. **Run a queued request:** Queue tab, then `php artisan ai:orchestrator-tick`, then reload: *completed* with a run reference.
4. **Autonomous mode:** Start it, run one tick, and a cycle appears in the history; Stop it and no further cycles appear.
5. **Nothing changed in the modules:** your AI Stack screens and automations behave exactly as before; the orchestrator adds no new agents or copies.

## 8. Safe defaults (nothing runs by itself yet)

- The scheduled tick is **off** (`AI_ORCHESTRATOR_TICK_ENABLED=false`). Nothing is run on a timer until you turn it on.
- The chat bridge is **off** (`AI_ORCHESTRATION_CHAT_BRIDGE=false`).
- Autonomous mode is per institute and off until an administrator presses Start.
- Writing tests use institute 259 only; backups are in `C:\Users\HP\orchestrator-backups\2026-12-04\`.
