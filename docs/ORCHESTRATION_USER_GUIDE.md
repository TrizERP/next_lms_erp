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

---

# Engine reference (parallel, retry, resume, goals, chat)

Everything below is **off by default**. Nothing in this section changes behaviour until the flags named in each part are set, and none of them should be set on the shared database until the tests in "Verifying" have been run.

## 9. One engine

The PHP engine in `app/Domain/AI/Orchestration` is the only orchestrator. It is not a second system next to LangGraph: it provides the same ideas (a graph of steps, saved state after every step, stop and resume, human-in-the-loop, plan → act → observe → decide → replan) over the existing Laravel services. A separate LangGraph service now exists beside it for the requirement-to-task Autonomous Development workflow: `services/orchestrator-py` (Python, the one to use) and the earlier `services/orchestrator-ts`. It does not replace this engine: it drives the existing `/api/ai/autonomous-dev` endpoints with the signed-in administrator's own session token, and Laravel stays the system of record. See `services/orchestrator-py/README.md` for authentication, environments, operations and what has and has not been verified against a real backend. The LMS K12 console is `/ai/autonomous-dev` (relay settings `ORCHESTRATOR_URL` and optional `ORCHESTRATOR_BACKEND_ENV`).

| Piece | Class | Job |
|---|---|---|
| Registry | `CentralAgentRegistry` | The agents that exist, read from the database/Neo4j, per institute. Nothing is hard-coded. |
| Routing | `AgentSelector`, `TaskDecomposer` | Choose agents and build the dependency graph (cycle-checked). |
| Run | `WorkflowOrchestrator` | Open → execute in waves → finalize. Also `resume()` and `delegate()`. |
| One task | `TaskExecutionService` → `ExistingAgentExecutor` → `AgentRunner` | Retries, timing, usage; the agent's own role check, tenant pinning and audit still apply. |
| Parallel | `ParallelWaveRunner`, `RunOrchestrationTaskJob` | A wave's independent tasks run on the Laravel queue. |
| State | `OrchestrationRunStore` | `workflow_runs` / `workflow_steps` (existing tables, no migration). |
| Queue | `OrchestrationQueue` | Tickets stored as `workflow_runs` rows, claimed atomically. |
| Goals | `GoalPlanner`, `GoalEvaluator`, `GoalOrchestrator` | Model-planned graph, then observe → decide → replan, within budgets. |
| Chat | `ChatOrchestrationBridge`, `OrchestrationEventSink` | Run an orchestration from a chat turn and stream it. |
| Numbers | `OrchestrationMetrics`, `OrchestrationUsageContext` | Runs, success rates, durations, retries, tokens, cost. |

## 10. Lifecycle of a run

1. **Open** – tasks are planned, write switches (`persist`, `apply`, `send`, `confirm`, `approve`, `execute`) are stripped from every input, and a `workflow_runs` row is written.
2. **Execute** – tasks run in waves. A task waits for its dependencies; a failed dependency blocks it; a false condition skips it. Results are handed to dependants as structured handoffs.
3. **Checkpoint** – after every wave (and every finished task) the whole run state is saved to `workflow_runs.state`, and the worker's lease (`timeout_at`) is renewed.
4. **Finalize** – status is `completed`, `partial` or `failed`; the run is projected to Neo4j (tenant-pinned) and closed.

Projection to Neo4j happens at finalize, not at every checkpoint. A run that dies mid-way reaches Neo4j only when it is resumed to the end.

## 11. Retries, timeouts, recovery

* Retries: `ai.orchestration.retry` (`default_retries`, `base_delay`, `factor`, `max_delay`, `jitter_pct`; a task may set its own `max_retries`, capped). Delay = base × factor^(n−1), capped, plus jitter. Not retried: a refused run, an invalid-argument error, or when the run deadline would pass.
* Timeouts: `task_timeout` and `run_timeout`. PHP cannot interrupt a running agent in-process, so a task that finishes late is kept and marked slow; tasks sent to the queue get a hard deadline. At the run deadline every unfinished task is closed as `timed_out`.
* Dead workers: a run's lease is renewed at each checkpoint. A lapsed lease means the worker died; the supervisor re-queues the run (up to `lease.max_attempts`) and it **resumes from its checkpoint**, running only the unfinished tasks.
* Resume by hand: `POST /api/ai/orchestration/runs/{ref}/resume`. Refused for another institute, and for anyone who neither started the run nor is an administrator.

## 12. Goal mode and delegation

`POST /api/ai/orchestration/goal` (or `/goal/stream`). The planner model is the one configured for the `agent_reasoning` AI module. It is shown only agents the caller may use that **cannot execute actions**; its plan is validated again (unknown agents, duplicates, missing dependencies and cycles are dropped). After each round an evaluator decides `complete`, `replan`, `ask_human` or `abandon`, bounded by `goal.max_iterations`, `max_tasks`, `max_delegations`. An agent may ask for more work by returning `_requests`; the orchestrator accepts a request only if the agent exists, is available, permits the caller's role, cannot write, is not already queued with the same input, and the budget allows it.

## 13. Chat integration and the frontend

`ai.orchestration.chat_mode` = `off` (default) | `ticket` (queue a ticket for cross-module questions) | `run` (run it in the chat and stream it). In `run` mode the stream carries `orchestration` SSE events (`{event, …payload}`) and the final answer carries an `orchestration` record.

LMS K12 (`lib/intelligence/orchestration.ts`, `ask-stream.ts`, `app/components/OrchestrationProgress.tsx`): each event is folded into one live view that shows agents grouped by wave (parallel waves side by side), current/completed/failed counts, retries per task, handoffs, decisions, checkpoints, a timeline and the usage the backend measured; when the persisted record arrives it overrides the stream. A stopped or partly finished run shows **Resume**, which calls the resume endpoint with the caller's own token and replaces the view with the saved run. A run that is waiting on a person shows the question the run asked. Unknown events are ignored, so an old client works with a newer server.

## 14. Safety

* No migrations; no flag is on by default (`AI_ORCHESTRATION_GOAL_ENABLED`, `AI_ORCHESTRATION_CHAT_MODE`, `AI_ORCHESTRATION_PARALLEL`, `AI_ORCHESTRATOR_TICK_ENABLED`).
* Students never reach orchestration. Tenant scope comes from the token; every store query is filtered by institute.
* Orchestrated agents analyse; they do not write. Writes stay behind the existing approval gates.

## 15. Verifying

* Backend (throwaway SQLite, scripted agents; cannot reach the shared database):
  `php vendor/bin/phpunit tests/Feature/AI/Orchestration/OrchestrationEngineInMemoryTest.php tests/Unit/AI/Orchestration`
* Frontend: `node --import tsx --test lib/intelligence/orchestration.test.ts lib/intelligence/ask-stream.test.ts app/components/OrchestrationProgress.dom.test.tsx`
* The older Feature tests under `tests/Feature/AI/Orchestration` run real agents against whatever database the environment points at. Do not run them against the shared database without approval.

## 16. Autonomous Development pilot

A sandboxed, approval-gated, seven-agent software workflow that runs on the same PHP orchestrator as everything else. **Off by default** (`AI_DEV_PILOT_ENABLED=false`). Administrators only. It has never been enabled or registered in the shared database.

### Architecture

* **One orchestrator.** `DevPilotWorkflow::start()` builds an explicit DAG and calls `WorkflowOrchestrator::orchestrate()`. State, checkpoints, retries, handoffs and resume are the engine's, not a copy.
* **Seven agents in the database-driven registry** (domain `autonomous_dev`, rows in `ai_agents`, written by `DevPilotRegistrar`; `php artisan ai:dev-pilot:register` is a dry run, `--apply` writes). All are `may_execute_actions`, admin-only, with no data tools, so they are never offered to the goal planner or to `delegate()`; a person starts them.
* **Workspace.** `<sandbox_root>/<institute>/<run_key>/{repo,control}`. `repo` is a copy of `resources/dev-pilot/sample-repo` (a scratch repository). `control` holds approvals, the audit log and the GitHub recording, outside any path an agent can name. A workspace opens only for the institute that created it.

| Step | Agent key | Responsibility |
|---|---|---|
| analyse | `dev_requirement_analysis` | Turns the request into goals, affected files and risks. Stops to ask when it needs clarification. |
| plan | `dev_planning` | Orders steps; drops invalid or duplicate files, breaks dependency cycles, caps plan length. |
| code | `dev_code_development` | Writes only files named in the plan. A sensitive file in the plan needs a `file_change` approval before anything is written. |
| test | `dev_testing` | Runs the fixed test command in the sandbox. A failing test is a result, not an error. |
| fix | `dev_error_fixing` | Skips when green; otherwise at most `fix_attempts` repair rounds. |
| review | `dev_code_review` | Deterministic rules (eval, shell execution, credentials) plus model comments. Rules override a permissive model. |
| github | `dev_github_integration` | Creates `dev-pilot/<run>`, commits (approval), opens a recorded PR (approval). Never merges. |

### Lifecycle

`start` runs until it finishes or an agent needs a person. The approval wait is raised as a non-retryable failure and the run is checkpointed. The person decides on `POST /api/ai/dev-pilot/{workspace}/approvals/{id}`, then resumes with `POST /api/ai/orchestration/runs/{ref}/resume`. Finished tasks are not run again. Expected stops: a sensitive file change (only if the plan has one), then the commit, then the pull request.

### Security controls

* **Commands:** argv arrays, never a shell; a strict allowlist (`php <script>.php`, and `git` status, diff, add, commit, checkout -b, branch, log, rev-parse). Destructive, network, interpreter and config commands are refused. Child processes get a minimal environment, a timeout and a capped, scrubbed output. PHP runs with `open_basedir`, `disable_functions` and `allow_url_fopen=0`; git runs with no hooks or config.
* **Paths:** no absolute, drive, `..`, `.git`, device or control-character paths; links and junctions that leave the repo are refused; secret filenames are refused.
* **Secrets:** credential-looking content is refused on write and scrubbed from prompts, output and audit; live environment secret values are scrubbed too.
* **Approvals:** bound to a SHA-256 of the exact artifact (file contents; staged diff plus message plus branch; PR text). A different artifact needs a new approval. Decided only by an administrator of the same institute; a rejection is final. Proofs are re-verified at the write, commit and PR call sites.
* **GitHub:** a recorded fake client only (`.invalid` URLs, `fake: true`). It has no merge method and refuses protected branches (main, master, production, develop, staging, release and similar) and credential text.
* **Switch:** every agent and the controller check `ai.dev_pilot.enabled`.
* **Not an OS jail.** The sandbox is defence in depth in PHP, not a container. Do not point it at real repositories.

### Neo4j synchronisation and approval state

* **Incremental graph sync.** The orchestrator mirrors the run into Neo4j (idempotent `MERGE`s) when the run opens, after every task, after every wave and when it finishes or is resumed. The graph therefore shows live task status, not only the end state. It is best effort: after one failed attempt mid-run it stops trying until the final projection, so a down graph costs one timeout rather than one per task, and a run never depends on it. The run records `neo4j_projected`, `neo4j_syncs` and `neo4j_synced_at`.
* **`awaiting_approval` is a status, not a failure.** An agent that stops for a person records its `ai_agent_runs` row, its workflow step, its task and (when nothing else failed) the run as `awaiting_approval`. It is not retried, its dependants are held back, and resuming after the decision re-runs it. A rejection, a refused path, a model outage and every other error remain `failed`. The UI reads the status directly; older runs that stored the wait as `failed` with the same message are still drawn as waiting.

### Frontend (LMS K12)

`/ai/dev-pilot` (`app/ai/dev-pilot`): start a run, see the seven agents and waves, approve or reject each gate with the exact diff shown, and continue the run. An approval wait is drawn as "Waiting for your approval", not as a failure.

### Test results (2026-12-05)

| Suite | Result |
|---|---|
| Backend: orchestration engine (SQLite memory) | 44 pass |
| Backend: sandbox security, real `php`/`git` processes | 20 pass |
| Backend: pilot workflow, per agent, HTTP controller | pass: full workflow with a fix and three approvals; sensitive file; rejection; blocking review; hostile model output; outage retry; switch off; tenant isolation; roles; registration idempotence; controller 200/403/404/409/422 |
| Backend, all of the above run together | 93 tests, 640 assertions, 0 failures |
| Frontend unit and DOM, including the e2e below | 160 pass; `tsc` and `eslint` clean |
| **End to end over real HTTP** | The real console in jsdom, the real client, a `php -S` server (`tests/Support/devpilot-http-harness.php`) serving the real `DevPilotController`, resume controller, orchestrator, seven agents, sandbox and approvals on a throwaway SQLite file. A full run to a recorded PR through two approval screens, plus 401/403/404/422 and a final rejection. Passes. |

What the e2e fakes: the language model (a fixed script), GitHub (the recording), the database (a SQLite file) and authentication (headers). The `McpAuth`, rate-limit and hydrator middleware are existing platform code and are not exercised by it.

### Known gaps

* No real GitHub client and no real model run. The shared MySQL has not been used.
* The three `dev-pilot` routes were checked read-only against the router (`api`, `McpAuth`, `McpRateLimit`, `McpContextHydrator` middleware).
* Neo4j has not been exercised against a live graph by these tests (the engine tests capture every projection call; the live path is covered by the manual guide, `docs/DEV_PILOT_MANUAL_TEST_GUIDE.md`).

## 17. Not yet built

G2G and Enterprise Brain agent integration (deliberately deferred until LMS K12 is signed off) and a queue worker deployment for the `orchestration` queue.
