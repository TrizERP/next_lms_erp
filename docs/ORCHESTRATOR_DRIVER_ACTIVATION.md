# Keeping the existing agent automations running: what drives what

Nothing in this document has been started. It records what the code needs, so an operator can switch it on deliberately.

## Who drives what

| Thing | Driven by | Runs without the scheduler? |
|---|---|---|
| Users, Attendance, Fees Flow, Exam, Exam Assessment Flow, Time Table, Admission, Transport, Inventory pipelines | `ai:pipeline-worker` (long-lived, one at a time via heartbeat `pipeline_worker:alive`); also `ai:pipeline-tick` | Yes, once the worker runs |
| Fees five-agent stack (`App\Services\Fees`, sequential loops) | scheduler entry `fees-agent-tick` (also the `fees_loops` step of `ai:drive`) | No |
| Course Catalogue agent (and other state-table stacks) | scheduler entry `course-catalogue-agent-tick` | No |
| Keeping the worker alive while an automation is active | scheduler entry `users-attendance-agent-tick` | No |
| Recovery supervisor (detect, diagnose, resume, release stale lease, restart worker, escalate) | scheduler entry `ai-orchestrator-tick`, only while `AI_ORCHESTRATOR_TICK_ENABLED=true` | No |

Evidence that the scheduler was not running on the dev machine: Course Catalogue's last cycle in `lms_catalogue_agent_state` is 2026-12-05 and the supervisor's last autonomous cycle is 2026-12-07.

## The one process that is missing

Something must run the Laravel scheduler, or its AI entries. Two ways:

1. **Full scheduler**: `php artisan schedule:work` (or a cron / Task Scheduler entry for `schedule:run` each minute). This also runs every non-AI task in `app/Console/Kernel.php`: `platform:schedule-run` (each school's due tasks and notification retries), alumni jobs, `neo4j:reconcile --fix`, `pal:tag-content`, `brain:intelligence`, video sweeps. Do not use it on a shared or live database unless all of those are intended.
2. **AI only**: `php artisan ai:drive` (new, `app/Console/Commands/AiDriveCommand.php`). Each round (60 s, `--sleep`) it runs only: module pipeline ticks, Course Catalogue, Fees loops, Exam Assessment, worker keep-alive, and the supervisor tick (only while `AI_ORCHESTRATOR_TICK_ENABLED=true`). `--once` runs one round; `--max-minutes` bounds it.

## What also has to be on

- `AI_ORCHESTRATOR_TICK_ENABLED=true` (env). Without it the supervisor never runs.
- Autonomous Mode switched on for the institute (UI, stored in file cache `orch_auto:{inst}`). Without it the supervisor observes but does not repair.
- A person must have started each module's automation in its own screen. The driver never starts an automation.

## Duplicate protection (what stops two runners doing the same work)

- `ai:drive`: one copy only (`ai_drive:alive` cache key); a second exits at once.
- `ai:pipeline-worker`: one only (`pipeline_worker:alive` heartbeat).
- Supervisor tick: cache lock `orch_supervisor:tick`.
- Every module cycle takes a lease `pipeline_auto:{module}:{inst}` (900 s). A second runner cannot start a cycle while it is held.
- Resume re-checks that a cycle is really interrupted and takes the lease first; finished stages are never rerun. A second resume finds nothing to resume.
- Stale-lease release only acts when the lease is old and no stage was ever recorded.
- Supervisor budget: 3 repair attempts per agent per 6 h, 10 min back-off, then it escalates to a person.
- The scheduler entries use `withoutOverlapping`.

## Which actions write to the live database or have outside effects

Once the driver is on, these are real:

- Every module cycle writes that module's own tables, as it always did when started from the module (for example attendance, fees, timetable, admission rows and their agent audit).
- Course Catalogue tick writes `lms_catalogue_agent_state` and its run records.
- Each supervisor cycle that acts or escalates writes one `ai_audit_logs` row (`orchestration.autonomous.cycle`).
- A supervisor `recovery_run` (only for a stalled non-pipeline stack with a safe entry point) creates orchestration run rows.
- Resume, stale-lease release and worker keep-alive write only cache keys, and the worker keep-alive starts a process.
- Admin recovery records (`orch_recovery:{inst}:{agent}`, 24 h) and Autonomous Mode state are cache only.

External messages: SMS, WhatsApp and email stay behind each module's existing approval. The driver and supervisor never approve a delivery.

## What this does not do

- Single-call stacks (PAL, Engagement, Curriculum Planning, LMS Exam Assessment, Teach/Learn, Course Catalogue, Fees governed sweep) keep no mid-cycle checkpoint. They show stage reporting and a cause; their own schedule starts the next cycle. They are never reported as resumed.
- No Retry button: pipelines retry on their own interval.
