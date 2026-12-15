# orchestrator-py: shared agent registry and workflow runtime (LangGraph, Python)

Laravel stays the system of record. This service holds the **agent registry**, the **capability router** and the **LangGraph
workflow runtime**, and drives Laravel's Autonomous Development API (`/api/ai/autonomous-dev`, 32 endpoints, see
`Autonomous-Development-API-Reference.pdf`) with the *caller's own* bearer token. The token is never stored in a checkpoint.

## Run
```
py -m venv .venv && .venv\Scripts\pip install -r requirements-dev.txt
copy .env.example .env                                  # BACKEND_ENVIRONMENTS / BACKEND_ENV pick the backend
.venv\Scripts\python -m uvicorn app.main:app_factory --factory --port 8790
.venv\Scripts\python -m pytest -q                      # 35 tests against a test double in tests/ (no network)
set ORCH_TOKEN=<administrator JWT>
.venv\Scripts\python scripts/live_check.py        # READ-ONLY checks against the real backend
.venv\Scripts\python scripts/run_sample.py --project-id <id> --title ... --body ...   # WRITES real rows
```
Docker: `docker build -t orchestrator-py . && docker run -p 8790:8790 -v orch-data:/app/data --env-file .env orchestrator-py` (one worker on purpose).

## Authentication (the logged-in user's own session)
The browser holds the user's Laravel session JWT (LMS K12 keeps it in `localStorage`). LMS K12's relay `app/api/orchestrator/[...path]` checks it
(`lib/security/session-token.ts`) and forwards **that same token** here; this service forwards it to Laravel, whose `McpAuth` and administrator
check validate it on every call. Nothing mints or configures a token.
- **Institute and user come from the token** (`app/auth.py`, first `sub_institute_id`, same as Laravel's default selection), never from the body or a header. An `X-MCP-Institute-Id` or `tenant_id` naming a different institute is a 403; `requested_by` is not accepted. The backend is not sent an institute header.
- Claims are read unsigned **only after** Laravel has accepted the token (`GET /workflow`, cached 60 s per token); expired, malformed or institute-less tokens are refused locally (401), forged ones by Laravel (401), non-administrators and students by Laravel (403).
- **Every** endpoint, including resume, cancel, decision and clarifications, re-authenticates. A task of another institute is a 404 on every operation. The acting user is recorded in the trace.
- The token is never written to SQLite (checkpoints, submissions, registry), logs (scrubbed, `Caller.__repr__` redacted) or responses. This is why a resume needs the user's token again.
- Relay settings (server-side only): `ORCHESTRATOR_URL`, optional `ORCHESTRATOR_BACKEND_ENV` (a name from `BACKEND_ENVIRONMENTS`); the browser cannot choose either.

## Backend URL (local vs live)
`BACKEND_ENVIRONMENTS` is a JSON map of names to URLs, `BACKEND_ENV` (else `APP_ENV`) chooses the active one. A request may select
another *named* environment with `X-Backend-Environment`; the choice is stored with the task, so resume/cancel use the same backend.
Arbitrary URLs are refused (the caller's token is only ever sent to a configured backend). No URL is in the code.

## Data
Nothing is hardcoded: agents are discovered from `GET /workflow` + `GET /agents` (per environment and institute, persisted in SQLite,
re-synced at every task intake, versioned, withdrawn agents disabled); tasks, approvals, executions and results are read from the
backend's endpoints; tenant ids come from the caller's header. `tests/fake_laravel.py` is a test double and is never imported by the service.

## Operations
`GET /tasks` (list, `status` filter), `POST /tasks/{id}/cancel` (backend first, then local), `POST /tasks/{id}/resume` (after a crash;
needs the caller's token again because tokens are never stored). A rejected approval ends the run as `failed` with the backend's
`stuck` reasons. JSON logs to stdout with tokens scrubbed and a request id; per-institute rate limit; non-root container.

## Layout
| File | Role |
|---|---|
| `app/registry.py` | `AgentDefinition` (identity `agent_key`, purpose, capabilities, product scope, permissions, semver version) and a versioned registry. Seeds the six `dev_*` agents. |
| `app/router.py` | Capability router: product scope, enabled, per-institute availability, caller permissions, newest version, deterministic tie-break. |
| `app/workflow.py` | State schema, nodes, conditional edges, task-dependency analysis (cycle/missing/ready), bounded retries. |
| `app/laravel.py` | Client for the reference's endpoints. 5xx/429/timeouts and "already being worked on" are transient; everything else is final. |
| `app/service.py`, `app/main.py` | Submission, background driver, resume, status/result, FastAPI app. |
| `app/discovery.py` | Builds agent definitions from the backend contract (no static list). |

## Workflow
`intake -> analyse -> [clarify] -> [approve] -> advance -> plan_tasks -> (advance | approve | finalize | fail)`.
Every edge is decided by `progress.phase`. `clarify` and `approve` are LangGraph interrupts: the run checkpoints and waits for a
person. Nothing approves on anyone's behalf.

## API (all except `/health*` need `Authorization: Bearer <the user's session JWT>`)
| Call | Purpose |
|---|---|
| `GET /health`, `GET /health/ready` | liveness; readiness (checkpoint store ok, Laravel reachability reported) |
| `GET /agents`, `GET /agents/{key}`, `POST /agents/route` | per-institute registry (discovered), dry-run routing |
| `POST /tasks` | submit (202; idempotent per `task_id`; `tenant_id` must equal the header institute) |
| `GET /tasks/{id}` | status, pending questions/approvals, tasks with agents and dependencies, trace |
| `GET /tasks/{id}/result` | 200 when finished, 409 while not |
| `POST /tasks/{id}/clarifications`, `POST /tasks/{id}/decision` | resume a paused run |
| `POST /tasks/{id}/resume` | continue an `interrupted` run (process restarted mid-run) from its checkpoint |

Callers are verified against Laravel (`GET /workflow` is administrator-only), and another institute's task is a plain 404.

## Durability and retries
Checkpoints: LangGraph `AsyncSqliteSaver` in `SQLITE_PATH`. Retries: only transient failures, `1 + min(max_retries, MAX_RETRIES)`
attempts with exponential backoff; every retried step re-checks state first, so a timed-out `start` or `decide` is not repeated blindly.
`MAX_ADVANCE_CYCLES` stops a workflow that never finishes. Exhausted retries end the run as `failed` with a readable error.

## Not verified
No call has been made with a real administrator token: the workflow has run only against the test double. `scripts/live_check.py` and `scripts/run_sample.py` are the real checks and are waiting for a token.

## All 32 routes of the Autonomous Development reference

14 are called by the checkpointed workflow (`app/laravel.py`, first half). The other 18, plus read access to the rest, are exposed as
`/backend/...` (`app/backend_api.py`), one route each, same paths as the document, e.g. `GET /backend/projects`,
`PATCH /backend/tasks/{id}`, `DELETE /backend/tasks/{id}/dependencies/{dependsOn}`. They use the caller's own token (Laravel decides who may
do what), re-check the session before every state-changing call, refuse an institute in the query or body, and cannot reach `start`,
`advance`, `cancel`, `clarifications` or approval `decision` (those go through `/tasks`). `tests/test_reference_routes.py` reads
`routes/ai.php` and fails if the two sets differ. LMS K12 relays them at `/api/orchestrator/backend/...`.
Verified with a recording transport only; not yet against the real backend (the pilot is off and its tables are not migrated).

## MCP tool runs (LangGraph -> central MCP server)

`app/mcp_client.py` (client: discovery, schema validation both ways, pilot allow-list, bounded retries, timeouts, idempotency keys,
audit events, secret scrubbing), `app/mcp_graph.py` (the LangGraph: `discover -> authorize -> call | preview -> approve (interrupt) -> confirm`)
and `app/tool_runs.py` (`GET /mcp/tools`, `POST/GET /mcp/runs`, `POST /mcp/runs/{id}/decision|resume`). Settings: `MCP_*` in `.env.example`.
Boundaries and handover notes: `docs/MCP_CENTRAL_SERVER.md` in the repository root. Tests use a test double (`tests/fake_mcp.py`)
that serves the real tool metadata; they are not a live integration.
