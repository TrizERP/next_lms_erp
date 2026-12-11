# Autonomous Development: manual test guide (LMS K12)

Written for: the person who will click through the LMS K12 implementation by hand before G2G / Enterprise Brain work starts.

For the requirement-to-task backend (projects, tasks, the Development Manager and Requirement Analyst agents, the API), see `AUTONOMOUS_DEVELOPMENT_REQUIREMENT_TO_TASK.md`.

## 0. Why there are approvals

The agents do the whole job unattended: analyse, plan, write code, run tests, fix failures, review, create a branch. They stop at **three** points on purpose, because the requirement for this pilot was human approval before sensitive file changes, commits and pull requests, and no automatic merge:

| Gate | When it appears | What you are approving |
|---|---|---|
| File change | Only if the plan touches a sensitive file (composer.json, config/*, routes/*, migrations, auth, ...) | The exact file contents |
| Commit | Always | The exact staged diff, message and branch |
| Pull request | Always | The exact PR title and body |

A run that is waiting is shown as **Waiting for your approval**, not as failed. Nothing is merged, ever.

## 1. What you are testing, and against what

There are two ways to run it. Start with A.

**A. Isolated harness (recommended, touches nothing shared).** A small PHP server runs the real controllers, orchestrator, seven agents, sandbox (real `git` and `php` child processes) and approvals on a throwaway SQLite file. The language model is a fixed script and GitHub is the recorded fake. Because the model is scripted, every run produces the same change to the sample Calculator (adds `multiply` and `divide`, first draft deliberately wrong, fixed by the Error Fixing agent), whatever text you type as the requirement.

**B. Real backend and real model.** Needs actions only you can approve (section 8): registering the agents in the shared database and switching the pilot on. The real model's output is not predictable, so expect some runs to need a second try.

## 2. Start it (mode A)

Open two PowerShell windows.

**Window 1, backend harness**

```powershell
New-Item -ItemType Directory -Force C:\temp\devpilot-manual | Out-Null
cd d:\next_lms_erp
$env:DEVPILOT_HARNESS_DIR = "C:\temp\devpilot-manual"
php -S 127.0.0.1:8800 tests/Support/devpilot-http-harness.php
```

Leave it running. To start from scratch later, stop it, delete the contents of `C:\temp\devpilot-manual`, start it again.

**Window 2, LMS K12 frontend**

```powershell
cd d:\lms_k12
$env:NEXT_PUBLIC_GRAPH_API_BASE_URL = "http://127.0.0.1:8800"
npm run dev
```

This points the AI screens of this dev session at the harness. Other AI screens (Ask, fleet, etc.) will not work in this session because the harness only implements the pilot's endpoints; restart `npm run dev` without the variable to go back.

Log in to LMS K12 as an **administrator** (the menu entries are hidden for other roles, and the backend refuses them as well).

## 3. Where things are in the UI

| What | Where | URL |
|---|---|---|
| Start and run the automation, approve, see agents, audit trail | AI menu → **Autonomous Development** | `/ai/dev-pilot` |
| Run detail: tasks, handoffs, logs, checkpoint, Neo4j status | AI menu → **AI Orchestration** → *Queue & runs* → click the run | `/ai/orchestration?view=queue&run=<RUN-REFERENCE>` |

The run reference (`ORCH-...`) is shown on the Autonomous Development page under the status line, with a link to the second page.

## 4. The seven agents

They run in this order on one orchestrator. Each receives the previous agent's result (a "handoff").

1. **Requirement Analysis** (`dev_requirement_analysis`): turns your text into goals, affected files and risks. Asks you a question instead of guessing if the request is unclear.
2. **Planning** (`dev_planning`): orders the steps and the files each step may touch; drops bad paths, duplicates and cycles.
3. **Code Development** (`dev_code_development`): writes only files named in the plan, into the sandbox copy. Sensitive files need the file-change approval first.
4. **Testing** (`dev_testing`): runs the sandbox test command. A failing test is a result, not an error.
5. **Error Fixing** (`dev_error_fixing`): skipped when tests pass; otherwise up to two repair rounds.
6. **Code Review** (`dev_code_review`): fixed rules (eval, shell calls, credentials) plus model comments. Rules win over a permissive model.
7. **GitHub Integration** (`dev_github_integration`): creates branch `dev-pilot/<workspace>`, commits (gate), opens a recorded pull request (gate). Never merges, never touches `main`.

## 5. Step-by-step test: the full workflow

### Step 1: start
1. Open `/ai/dev-pilot`.
2. Type any requirement, for example `Add multiply and divide to the Calculator class. Divide by zero must throw.`
3. Click **Start in sandbox**. It runs for a few seconds.

**Expect:**
- Status line: **Waiting for your decision**, with a workspace name `dp-xxxxxxxx` and a run reference `ORCH-...`.
- An amber card **Commit to the sandbox branch** showing the branch, the commit message and the full diff (`multiply` and `divide` added).
- Under *Agent workflow*: six agents **Done**, the seventh (`dev_github_integration`) **Waiting for your approval**, and the header reads `6/7 done` with **no** "failed" count.
  - `dev_testing` summary: `Tests failed (exit 1).` (first draft is wrong on purpose)
  - `dev_error_fixing` summary: `Fixed after 1 attempt(s); tests pass.`
  - `dev_code_review` summary: `Approved: 1 file(s), tests pass, no blocking findings.`
- *Audit trail* (collapsed): open it; it lists `dev_pilot.workspace.created`, agent starts, `dev_pilot.fix.attempt`, `dev_pilot.approval.requested`.
- No **Continue the run** button yet.

### Step 2: approve the commit
1. Optionally type a note, click **Approve**.

**Expect:** the card disappears, the line **Decision recorded: continue the run** appears, and a **Continue the run** button. Under it: `Commit to the sandbox branch: approved`.

### Step 3: continue, then approve the pull request
1. Click **Continue the run**.

**Expect:** the earlier agents are **not** run again (their durations are unchanged). A new card **Open a pull request** appears with the PR title and body. The commit now exists on the sandbox branch.

2. Click **Approve**, then **Continue the run**.

**Expect:** status **Finished**, all seven agents **Done**. The GitHub agent summary says the pull request was recorded (fake URL on `.invalid`, `merged: false`). The audit trail now also has `dev_pilot.commit.created`, `dev_pilot.github.push_branch`, `dev_pilot.github.create_pull_request`.

### Step 4: look at the evidence on disk
```powershell
cd C:\temp\devpilot-manual\sandbox
Get-ChildItem -Recurse -Depth 2 | Select-Object -First 20 FullName
```
Inside `<institute>\<workspace>\repo` run `git log --oneline` and `git branch`: baseline commit on `main`, your commit on `dev-pilot/<workspace>`. `main` is untouched. In `...\control\` see `audit.jsonl` and `github-recording.jsonl` (two lines: one push, one pull request, no merge).

## 6. Where to see status, progress, logs, checkpoints, results

Open the run in **AI Orchestration → Queue & runs** (or the link on the pilot page).

- **Tasks** list: each agent with status, wave, attempts, duration, what it depends on, summary, error.
- **Handoffs**: which agent passed what to which.
- **Checkpoint and graph** block: last checkpoint time, current step, how many times the run was resumed, and the Neo4j line.
- **Logs**: the run's event log (`orchestration.task.started`, `orchestration.task.awaiting_approval`, `orchestration.run.resumed`, ...).

Check the statuses are honest:
- While waiting: run status `awaiting_approval`, the GitHub task `awaiting_approval`, nothing red.
- After the last Continue: run `completed`.

In the harness database (read-only look):
```powershell
cd d:\next_lms_erp
php -r "$d=new PDO('sqlite:C:/temp/devpilot-manual/harness.sqlite'); foreach($d->query('select agent_key,status,count(*) c from ai_agent_runs group by 1,2 order by 1,2') as $r) echo $r['agent_key'],'  ',$r['status'],'  x',$r['c'],PHP_EOL; foreach($d->query('select run_reference,status from workflow_runs') as $r) echo $r['run_reference'],'  ',$r['status'],PHP_EOL;"
```
**Expect** after the full run: `dev_github_integration  awaiting_approval x2` (the two pauses) and `completed x1`, **no** `failed` row, and the workflow run `completed`.

## 7. Other things worth trying

| Try | Expect |
|---|---|
| Click **Reject** on the commit card, then **Continue the run** | The page says **Stopped on a failure**; the GitHub agent is **Failed** with "A person rejected this commit" (a real failure, so it is red); no commit, no PR. A rejection is final for that approval. |
| Open `/ai/dev-pilot` as a non-admin | Menu entry hidden; the page's calls return "administrators only". |
| Close the browser at the approval card, reopen `/ai/orchestration`, open the run | The run is still `awaiting_approval`; its approval can still be decided through the API; nothing was lost (it is checkpointed). |

## 8. Neo4j: verifying the synchronisation

The engine writes the run into the graph at five moments: when it opens (all tasks `pending`), after each task, after each wave, at the pause, and when it finishes or is resumed. So while it is paused the graph already shows six tasks `completed`, one `awaiting_approval`.

By default the harness has Neo4j **off**, so the Checkpoint block says `Neo4j: not synced`. That is correct for mode A.

To test it for real you must opt in, because it **writes** `OrchestrationRun`, `OrchestrationTask` nodes and `HAS_TASK`, `DEPENDS_ON`, `HANDED_OFF_TO` edges (tagged with the institute and run reference, nothing else) to the graph you point it at. Use a graph you are happy to write test nodes into:

```powershell
cd d:\next_lms_erp
$env:DEVPILOT_HARNESS_DIR = "C:\temp\devpilot-manual"
$env:DEVPILOT_HARNESS_NEO4J = "1"
$env:NEO4J_URI = "bolt://<host>:<port>"
$env:NEO4J_USERNAME = "<user>"
$env:NEO4J_PASSWORD = "<password>"
php -S 127.0.0.1:8800 tests/Support/devpilot-http-harness.php
```

Run the workflow as in section 5. **At the first approval card** (paused), open the run detail:
- Neo4j line: `synced N× (last hh:mm:ss) · 7 nodes and their dependency/handoff edges read back from the graph` (N is well above 8).
- In Neo4j Browser:
  ```cypher
  MATCH (r:OrchestrationRun {run_reference: '<RUN-REFERENCE>'})-[:HAS_TASK]->(t)
  RETURN t.task_id, t.agent_key, t.status ORDER BY t.wave
  ```
  Expect six `completed` and `github` = `awaiting_approval`.
- After the final **Continue**, run the query again: all `completed`, `r.status = 'completed'`.

Clean up afterwards:
```cypher
MATCH (n) WHERE (n:OrchestrationRun OR n:OrchestrationTask) AND n.run_reference = '<RUN-REFERENCE>' DETACH DELETE n
```

This live path has not been executed by me (see the report); the in-memory tests prove the projection calls and their order, not your server.

## 9. Mode B: real backend, real model

These steps change shared state, so they are yours to run:

1. In `d:\next_lms_erp\.env` set `AI_DEV_PILOT_ENABLED=true`.
2. Register the seven agents. Dry run first, then apply for one institute:
   ```powershell
   php artisan ai:dev-pilot:register --institute=<ID>
   php artisan ai:dev-pilot:register --institute=<ID> --apply
   ```
   `--apply` inserts seven rows in `ai_agents`. Undo: delete rows where `domain = 'autonomous_dev'` for that institute.
3. Make sure the AI backend you point LMS K12 at is this code (it is not deployed anywhere yet), and a working model is configured for the `agent_reasoning` module.
4. Unset `NEXT_PUBLIC_GRAPH_API_BASE_URL` (or set it to that backend) and follow section 5.

Expect the same screens; the code the real model writes will differ, and the model may need a second attempt.

## 10. Automated results behind this guide

Backend 94 tests (orchestration engine incl. incremental Neo4j snapshots, sandbox security with real processes, the seven agents, workflow, controller); frontend 163 tests including four real end-to-end runs (real UI → real client → HTTP → real controllers, orchestrator, agents, sandbox): the full workflow, the refusals, a rejection, and the paused state being `awaiting_approval` at the run and task level (the database level is checked by the backend suite and by the query in section 6).
