# Autonomous Development: requirement-to-task backend

Written for: backend and integration engineers who will run, extend or call the requirement-to-task workflow, and administrators who will switch it on.

For hand-testing the original seven-step pilot through the UI, see `DEV_PILOT_MANUAL_TEST_GUIDE.md`. This document covers what was added on top of it: a work model (projects to tasks), two new agents, the workflow that connects them, and the HTTP API.

## 1. What it does

An administrator records a **requirement** against a **project** and a **repository**. The workflow then:

1. **Intake** (Development Manager): resolves the project and repository and prepares an isolated sandbox workspace from the repository's seed folder.
2. **Analysis** (Requirement Analyst): reads the requirement against the real files and produces functional and technical requirements, user stories with acceptance criteria, implementation steps and a structured task plan. If it cannot proceed without answers it stops and asks.
3. **Plan approval**: a person approves the plan (on by default).
4. **Delegation** (Development Manager): turns the plan into tasks and subtasks with dependencies, scores their priority, assigns each to the registered agent for its type, and requests approval for tasks that touch sensitive files.
5. **Execution**: ready tasks run one at a time, most urgent first, by the Code Development, Testing, Code Review and (optionally) GitHub Integration agents. Each attempt leaves an execution record.

It stops, and can be resumed, whenever a person is needed. Nothing is merged, ever.

## 2. Architecture decisions

| Decision | Why |
|---|---|
| No separate LangGraph service. The existing PHP `CentralAgentRegistry` and `WorkflowOrchestrator` run the graph, and `GET /workflow` publishes it as a contract. | One orchestrator, one registry, one audit trail. An external graph engine can still drive or mirror it through the contract. |
| Two new agents only: `dev_manager` and `dev_requirement_analyst`. Coding, testing and review reuse `dev_code_development`, `dev_testing`, `dev_code_review`. | Existing agent keys are never renamed. |
| Repositories are **seed folders** inside `ai.dev_pilot.seed_roots`. Nothing is cloned from a remote URL. | Cloning a caller-supplied URL is an SSRF risk. `remote_url` is informational and must be a `https://github.com/<owner>/<repo>` address. |
| `dev_approvals` is the source of truth for approvals. Sandbox gates (file change, commit, pull request) are mirrored into it. | "What is waiting for a person" is one query, not a walk over sandbox folders. |
| One orchestration run per requirement; tasks are added to it **one at a time**. | Every task shares one sandbox. The orchestrator would run independent tasks of a wave in parallel. |

## 3. Data model

Created by one idempotent migration (every table is guarded with `hasTable`):

```
php artisan migrate --path=database/migrations/2026_12_07_100000_create_autonomous_dev_tables.php
```

Never run a bare `php artisan migrate` against a shared database.

| Table | Holds |
|---|---|
| `dev_projects` | A project, unique by `(sub_institute_id, project_key)`. Soft-deleted. |
| `dev_repositories` | A repository of a project: provider, seed path, branch, stack, `test_command` as an argv list. |
| `dev_requirements` | `REQ-YYYY-0001`, title, body, priority 1-4, status, analysis (JSON), clarification questions and answers, `workflow_run_reference`, `workspace_key`. |
| `dev_user_stories` | Stories with acceptance criteria. A re-analysis replaces them (the old ones stay soft-deleted). |
| `dev_tasks` | `TSK-YYYY-0001`, type, status, `priority`, `priority_score`, `requires_approval`, `approval_status`, affected files, implementation steps, `blocked_reason`. Subtasks use `parent_task_id`. |
| `dev_task_dependencies` | finish-to-start edges between tasks. |
| `dev_agent_assignments` | Which agent holds a task, who assigned it (`user` or `dev_manager`), active or released. |
| `dev_execution_records` | One row per attempt: agent, run reference, status, duration, scrubbed output, safe error, workspace key. |
| `dev_approvals` | Plan, task, file-change, commit and pull-request approvals. `external_reference` is the sandbox approval id when mirrored. |

Every table carries `sub_institute_id`, always taken from the authenticated scope and never from request input. Orchestration state stays in `workflow_runs` and `workflow_steps`; rows here only point at it by `workflow_run_reference`.

Code: models in `app/Models/AutonomousDev/`, services in `app/Domain/AI/DevPilot/Work/`.

## 4. Status machines

**Requirement:** `draft → analysing → (needs_clarification | analysed) → awaiting_approval → approved → in_progress → done`. `rejected` can return to `analysing`; `cancelled` is reachable from any non-final state. `done` and `cancelled` are final.

**Task:** `pending → ready → assigned → running → (completed | failed | awaiting_approval)`. `blocked` and `failed` can return to `ready`. `completed` and `cancelled` are final. A task becomes `ready` only when its requirement is approved or in progress, it is not a container of subtasks, and everything it depends on is completed or cancelled.

A container task completes when all its subtasks have settled. A requirement is done when every top-level task has settled and at least one completed.

`GET /workflow` returns both machines, derived from the enums, so this section and the contract cannot disagree.

## 5. The agents

Both are registered like the other pilot agents (`ai:dev-pilot:register`, section 8) and found through the shared registry as product `autonomous_dev`.

**`dev_manager`** (coordinator, makes no model calls). Modes, chosen by the `mode` input:
- `intake`: prepares the workspace, returns project, repository and file count.
- `delegate`: handles the plan approval gate, then creates the tasks, assigns agents, requests task approvals and returns what can start. It is idempotent: the same approved plan is not created twice.
- `status`: counts and pending approvals.

**`dev_requirement_analyst`**. Loads the requirement by id (within the caller's institute). Its output goes through `AnalysisValidator` before anything is stored: unsafe paths, unknown dependencies and stories are dropped, duplicate references are made unique, cycles are cleared, and corrections are reported as `warnings`. Given a `task_id` of an *analysis* task it instead investigates read-only and reports findings.

**Priority.** The model proposes a 1-4 priority per task; the order work starts in is decided by `PriorityScorer`, deterministically: weight 40/30/20/10 by priority, plus 5 for every task that waits on it (directly or not), plus 3 if it needs approval, plus a small type bonus (analysis 4, coding 2, testing 1). The same plan always yields the same order.

## 6. The workflow and its pauses

`RequirementToTaskWorkflow` is the only thing that starts an agent for a task.

| Call | Does |
|---|---|
| `start` | Opens a run (intake, analyse, delegate) and takes it as far as it goes. Allowed from `draft`, `needs_clarification`, `analysed`, `rejected`. |
| `advance` | Continues the **same** run: resumes what paused, retries failed tasks **once per call**, then adds tasks until a person is needed, the time limit is reached, or the requirement is done. |
| `progress` | Phase, task counts, pending approvals, startable tasks, stuck tasks. |
| `decide` | Decides an approval. For a mirrored sandbox approval the sandbox record is decided first (that is what the paused agent checks), then the database row. |
| `cancel` | Cancels the requirement and its unfinished tasks, and rejects approvals still waiting on it. |

**Pauses**, and what resolves each:

| Pause | Resolve with |
|---|---|
| Clarification questions | `POST /requirements/{id}/clarifications`, then `advance` |
| Plan approval | decide the `task_plan` approval, then `advance` |
| Task approval (the task names a sensitive file) | decide the `task` approval, then `advance` |
| Sandbox gate: `file_change`, `commit`, `pull_request` | decide the mirrored approval, then `advance`. The paused attempt continues; it is not restarted. |

**Failure rules.** An agent that finishes can still fail its task: a testing task fails unless the tests passed (`tests_failed`), a review task fails unless the verdict is `approve` (`changes_requested`). The GitHub Integration task is never retried automatically. A rejected approval blocks the task and records the reason in `blocked_reason`.

**Guarantees.** One `start`, `advance` or `cancel` per requirement at a time (a second gets 409). One call runs agents for at most `ai.dev_pilot.run_timeout` seconds, then stops resumably. A task that cannot run as it stands (no files named, nothing to integrate, agent not registered) is parked as `blocked` with the reason instead of failing the run.

## 7. HTTP API

Base path: `/api/ai/autonomous-dev` (the prefix is `ai.route_prefix`). All calls need the usual AI API authentication. Responses use the existing envelope `{ success, message, data, errors }`. Ids in the path are numeric.

**Access.** The pilot must be on (otherwise 409) and the caller must be an administrator of the institute in their token (otherwise 403). Records of another institute are 404. Errors: 422 validation, 409 conflict (wrong state, a held lock), 404 not found.

| Method and path | Purpose |
|---|---|
| `GET /workflow` | The integration contract (section 9) |
| `GET /agents` | The six development agents and whether each is registered for this institute |
| `GET, POST /projects` | List (`status`, `page`, `per_page`) / create (`project_key`, `name`, `description`, `settings`) |
| `GET, PATCH, DELETE /projects/{id}` | Read (with repositories) / update / soft-delete (refused while requirements are in progress) |
| `GET, POST /projects/{id}/repositories` | List / add (`name`, `seed_path`, `provider`, `remote_url`, `default_branch`, `stack`, `test_command`) |
| `GET, PATCH /repositories/{id}` | Read / update |
| `POST /projects/{id}/requirements` | Create (`title`, `body` 5-4000 chars, `type`, `priority` 1-4, `repository_id`) |
| `GET /requirements` | List (`project_id`, `status`, paging) |
| `GET /requirements/{id}` | Read, with user stories |
| `POST /requirements/{id}/clarifications` | `answers[]`, one per question |
| `POST /requirements/{id}/start` | Run the workflow |
| `POST /requirements/{id}/advance` | Continue the run |
| `GET /requirements/{id}/progress` | Where it stands |
| `POST /requirements/{id}/cancel` | Cancel |
| `GET, POST /requirements/{id}/tasks` | Task tree with dependencies and assignments / add a task or (with `parent_task_id`) a subtask |
| `GET, PATCH /tasks/{id}` | Read (dependencies, subtasks, assignment, open attempt) / edit |
| `POST /tasks/{id}/status` | Manual change to `ready`, `pending`, `blocked` or `cancelled` only |
| `POST /tasks/{id}/dependencies`, `DELETE /tasks/{id}/dependencies/{dependsOn}` | Add (`depends_on_task_id`) / remove. Cycles are refused; an assigned task keeps its plan. |
| `POST, DELETE /tasks/{id}/assignment` | Assign (`agent_key` optional, default agent for the type) / release |
| `GET /tasks/{id}/executions` | Attempt history, scrubbed |
| `GET /approvals` | List (`status`, `subject_type`, paging) |
| `GET /approvals/{id}` | Read |
| `POST /approvals/{id}/decision` | `decision` = `approve` or `reject`, optional `note` |

A task's `task_type` cannot be changed after creation, because it fixes the agent role. Running a task by hand is not offered: `advance` is the single path that starts an agent.

**Typical sequence**

```
POST /projects                                  -> project id
POST /projects/{id}/repositories                -> repository
POST /projects/{id}/requirements                -> requirement id
POST /requirements/{id}/start                   -> progress.phase = awaiting_plan_approval
GET  /approvals?status=pending                  -> the task_plan approval
POST /approvals/{approval}/decision             {"decision":"approve"}
POST /requirements/{id}/advance                 -> runs the tasks; progress.phase = done, or awaiting_approval
```

`start` and `advance` can take minutes. Call them from a worker or a long-timeout client, not a short browser request.

## 8. Configuration and set-up

| Variable | Default | Meaning |
|---|---|---|
| `AI_DEV_PILOT_ENABLED` | `false` | Master switch for everything above |
| `AI_DEV_PILOT_SANDBOX_ROOT` | `storage/app/dev-sandbox` | Where workspaces are created |
| `AI_DEV_PILOT_SEED_ROOTS` | the folder containing the default seed path (`resources/dev-pilot`) | Comma-separated folders a repository's seed path must resolve inside |
| `AI_DEV_PILOT_REQUIRE_PLAN_APPROVAL` | `true` | A person must approve the plan before tasks are created |
| `AI_DEV_PILOT_MAX_TASKS` | `25` (cap 100) | Top-level tasks per requirement |
| `AI_DEV_PILOT_MAX_SUBTASKS` | `10` (cap 50) | Subtasks per task |
| `AI_DEV_PILOT_RUN_TIMEOUT` | `1800` (60-7200) | Seconds one `start` or `advance` may run agents |

Set-up, in order:

1. Run the migration (section 3), on its own path.
2. Set `AI_DEV_PILOT_SEED_ROOTS` to the folders repositories may be seeded from.
3. Register the agents: `php artisan ai:dev-pilot:register --institute=<id>` is a dry run; add `--apply` to write the rows. Both new agents are included.
4. Set `AI_DEV_PILOT_ENABLED=true`.
5. Confirm with `GET /agents`: all six should be registered and available.

## 9. The orchestration contract

`GET /workflow` returns, as data derived from the code that enforces it: the planning graph (`intake → analyse → delegate`) as nodes and edges, the agent for each task type, each agent's input and output schema, both status machines, the pauses and how to resolve them, the events a run emits, the calls above, and the guarantees.

An external engine drives the workflow by calling `start`, then `advance` after each decision, and reading `progress`. It does not need to host the agents.

Events carry ids and one-line messages, never agent results: `orchestration.*` from the engine, and `dev.task.launched`, `dev.task.completed`, `dev.task.failed`, `dev.task.awaiting_approval`, `dev.task.rejected`, `dev.task.blocked`, `dev.task.retry` from the workflow. Results are read from a task's execution records.

## 10. Security

- **Tenant isolation.** Every query is scoped by the token's institute. Tests check that another institute's administrator gets 404 on projects and requirements, and cannot start them; the other services take the institute from the same scope.
- **Administrators only**, for reads as well as writes.
- **Seed paths** must resolve (after `realpath`) inside `ai.dev_pilot.seed_roots`. A path to the application's own source is refused, and the error does not echo server paths.
- **No shell strings.** A repository's `test_command` is an argv list, and the sandbox command allowlist still decides at run time whether it may execute.
- **Secrets.** Execution output and errors are scrubbed of credential-shaped text before they are stored, and events carry no agent results.
- **Approvals are bound to the artifact.** A sandbox approval records a hash of the exact change; an edited record is not an approval.
- **One path starts agents,** and only one call at a time per requirement.

## 11. Tests

All run on SQLite `:memory:` with a temporary sandbox and no network; only the language model is scripted.

```
vendor/bin/phpunit tests/Feature/AI/DevPilot tests/Unit/AI/DevPilot tests/Unit/AI/Orchestration tests/Feature/AI/Orchestration/OrchestrationEngineInMemoryTest.php
```

| Suite | Covers |
|---|---|
| `tests/Unit/AI/DevPilot/Work/` | Status machines, role/agent map, plan validation, priority scoring |
| `tests/Feature/AI/DevPilot/Work/WorkModelTest` | Services over the real schema: tenancy, references, dependencies, assignment, approvals |
| `.../DevAgentsTest` | The two agents against a real seeded sandbox |
| `.../RequirementToTaskWorkflowTest` | Start to done; plan approval; failed tests and retry; clarification; sensitive file with both approvals; rejection; lock |
| `.../AutonomousDevApiTest` | Routes, the full flow through the controllers, task editing, cancel, access, validation, contract |

Do **not** run the rest of `tests/Feature/AI/Orchestration`: those tests boot against the `.env` database.

## 12. Known limits

- `start` and `advance` run synchronously. There is no queue-backed variant yet.
- Tasks run strictly one at a time, so independent tasks do not run in parallel.
- A requirement's repository is fixed at creation; tasks cannot target a different one.
- `php artisan route:list` currently fails repo-wide on an unrelated route (`result\MarkUploadController`). The API test checks the routes instead.
- Menu entries and UI are not part of this work. A screen needs a `tblmenumaster` row and rights rows from a Laravel migration before it is visible.
