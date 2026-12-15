"""Requirement-to-task workflow on LangGraph, driving the Autonomous Development API.

    intake -> analyse -> [clarify] -> [approve] -> advance -> plan_tasks -+-> finalize
                 ^                                   ^                   |
                 |                                   +--- executing -----+
                 +-- phases decide every edge; anything unexpected -> fail

A person is in the loop at three points, each a LangGraph ``interrupt`` that checkpoints and waits: the analyst's questions,
the plan approval, and every task/sandbox approval. Nothing here approves on anyone's behalf.
"""
from __future__ import annotations

import asyncio
import operator
from dataclasses import dataclass
from datetime import datetime, timezone
from typing import Annotated, Any, Awaitable, Callable, TypedDict

from langgraph.checkpoint.base import BaseCheckpointSaver
from langgraph.graph import END, START, StateGraph
from langgraph.types import interrupt

from .config import Settings
from .discovery import definitions_from_contract, unavailable_from_agents
from .laravel import ApiError, AutonomousDevClient, TransientError, scrub
from .registry import AgentRegistry, sync_agents
from .router import AgentRouter, RoutingError, capability_for_task_type

STARTABLE = {"draft", "needs_clarification", "analysed", "rejected"}
TERMINAL_TASK = {"completed", "cancelled"}
MAX_BACKOFF = 30.0


class WorkflowState(TypedDict, total=False):
    # -- submitted (never contains a credential)
    task_id: str
    tenant_id: str
    product: str
    project_id: int
    repository_id: int | None
    requirement: dict
    max_retries: int
    granted_permissions: list[str]
    # -- progress
    requirement_id: int
    reference: str
    phase: str
    questions: list[str]
    pending_approvals: list[dict]
    stuck: list[dict]
    unavailable_agents: list[str]
    tasks: list[dict]
    ready_tasks: list[int]
    waiting_tasks: dict[str, list[int]]
    cycles: int
    # -- outcome
    status: str  # running | completed | rejected | cancelled | failed
    error: str | None
    result: dict | None
    trace: Annotated[list[dict], operator.add]


def now() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def step(node: str, note: str = "", **extra: Any) -> list[dict]:
    return [{"node": node, "at": now(), "note": note[:300], **extra}]


# ---------------------------------------------------------------------------------------------------------------- task logic
def flatten_tasks(tree: list[dict]) -> list[dict]:
    """The API returns a tree (subtasks inside tasks); the workflow reasons over a flat list."""
    out: list[dict] = []
    for t in tree:
        out.append({k: v for k, v in t.items() if k != "subtasks"})
        out.extend(flatten_tasks(t.get("subtasks") or []))
    return out


def analyse_dependencies(tasks: list[dict]) -> dict:
    """Which tasks can run now, which wait on what, and whether the dependency graph is sound (no cycle, no missing task)."""
    by_id = {t["id"]: t for t in tasks}
    deps = {t["id"]: list(t.get("depends_on") or []) for t in tasks}
    missing = sorted({d for ds in deps.values() for d in ds if d not in by_id})

    # Kahn's algorithm doubles as the cycle check and gives a stable execution order.
    indegree = {i: sum(1 for d in ds if d in by_id) for i, ds in deps.items()}
    queue = sorted(i for i, n in indegree.items() if n == 0)
    order: list[int] = []
    while queue:
        n = queue.pop(0)
        order.append(n)
        for i, ds in deps.items():
            if n in ds:
                indegree[i] -= 1
                if indegree[i] == 0:
                    queue.append(i)
        queue.sort()

    ready, waiting = [], {}
    for t in tasks:
        if t["status"] in TERMINAL_TASK or t["status"] in {"running", "awaiting_approval", "failed"}:
            continue
        blockers = [d for d in deps[t["id"]] if d in by_id and by_id[d]["status"] != "completed"]
        if blockers:
            waiting[str(t["id"])] = blockers
        elif t["status"] in {"ready", "assigned", "pending"}:
            ready.append(t["id"])
    return {"ready": ready, "waiting": waiting, "order": order, "has_cycle": len(order) != len(by_id), "missing": missing}


# ------------------------------------------------------------------------------------------------------------------ plumbing
@dataclass
class Deps:
    client: AutonomousDevClient
    registry: AgentRegistry
    settings: Settings
    sleep: Callable[[float], Awaitable[None]] = asyncio.sleep
    persist_registry: Callable[[AgentRegistry], Awaitable[None]] | None = None  # saves the synced registry
    log: Callable[..., None] = lambda *a, **k: None


async def retrying(deps: Deps, attempts: int, fn: Callable[[], Awaitable[Any]]) -> Any:
    """Bounded retries with exponential backoff for transient failures only. ``attempts`` is the total number of tries."""
    attempts = max(1, attempts)
    for i in range(attempts):
        try:
            return await fn()
        except TransientError:
            if i == attempts - 1:
                raise
            await deps.sleep(min(deps.settings.retry_backoff_seconds * (2**i), MAX_BACKOFF))


def build_graph(deps: Deps, checkpointer: BaseCheckpointSaver):
    router = AgentRouter(deps.registry)
    client = deps.client

    def tries(state: WorkflowState) -> int:
        # max_retries counts *re*tries; 1 + retries total attempts, never above the service-wide ceiling.
        return 1 + min(int(state.get("max_retries", 2)), deps.settings.max_retries)

    def guard(node: str):
        """A node that fails for a reason retrying cannot fix, or runs out of retries, ends the run as ``failed`` with a
        readable error instead of crashing it, so the status endpoint always has something true to say."""

        def wrap(fn):
            async def run(state: WorkflowState) -> dict:
                try:
                    return await fn(state)
                except (ApiError, RoutingError) as e:
                    msg = e.message if isinstance(e, ApiError) else str(e)
                    return {"error": f"{node}: {scrub(msg)}", "trace": step(node, f"failed: {scrub(msg)}")}
                except TransientError as e:
                    return {"error": f"{node}: gave up after {tries(state)} attempt(s): {scrub(e)}", "trace": step(node, "retries exhausted")}

            run.__name__ = node
            return run

        return wrap

    def route(state: WorkflowState, capability: str, prefer: str | None = None):
        return router.route(
            capability, state["product"], state.get("granted_permissions"), state.get("unavailable_agents", []), prefer
        )

    def snapshot(progress: dict) -> dict:
        return {
            "phase": progress["phase"],
            "questions": progress.get("questions") or [],
            "pending_approvals": progress.get("pending_approvals") or [],
            "stuck": progress.get("stuck") or [],
        }

    # ---- nodes
    @guard("intake")
    async def intake(state: WorkflowState) -> dict:
        # Discovery: the registry is rebuilt from the backend's published contract and this institute's registrations.
        contract = await retrying(deps, tries(state), client.workflow)
        agents = await retrying(deps, tries(state), client.agents)
        sync_agents(deps.registry, definitions_from_contract(contract, deps.settings.product_scope))
        if deps.persist_registry:
            await deps.persist_registry(deps.registry)
        unavailable = unavailable_from_agents(agents)
        state = {**state, "unavailable_agents": unavailable}
        manager = route(state, "planning.intake")  # fail early and clearly if the agents are not registered
        route(state, "planning.analyse")
        route(state, "planning.delegate")

        if state.get("requirement_id"):
            return {"unavailable_agents": unavailable, "trace": step("intake", "requirement already created")}

        body = {k: v for k, v in state["requirement"].items() if v is not None}
        if state.get("repository_id"):
            body["repository_id"] = state["repository_id"]
        created = await retrying(deps, tries(state), lambda: client.create_requirement(state["project_id"], body))
        return {
            "unavailable_agents": unavailable,
            "requirement_id": created["id"],
            "reference": created["reference"],
            "trace": step("intake", f"{created['reference']} created", agent=manager.agent.agent_key),
        }

    @guard("analyse")
    async def analyse(state: WorkflowState) -> dict:
        rid = state["requirement_id"]
        analyst = route(state, "planning.analyse")

        async def attempt() -> dict:
            # Safe to repeat after a timeout: only start when the requirement has not been started already.
            req = await client.get_requirement(rid)
            if req["status"] in STARTABLE:
                return (await client.start(rid))["progress"]
            return await client.progress(rid)

        progress = await retrying(deps, tries(state), attempt)
        return {**snapshot(progress), "trace": step("analyse", f"phase {progress['phase']}", agent=analyst.agent.agent_key)}

    async def clarify(state: WorkflowState) -> dict:
        questions = state.get("questions") or []
        answers = interrupt({"kind": "clarification", "task_id": state["task_id"], "questions": questions})
        rid = state["requirement_id"]

        @guard("clarify")
        async def apply(s: WorkflowState) -> dict:
            async def attempt() -> None:
                if (await client.get_requirement(rid))["status"] == "needs_clarification":
                    await client.clarify(rid, answers)

            await retrying(deps, tries(s), attempt)
            return {"questions": [], "trace": step("clarify", f"{len(answers)} answer(s) recorded")}

        return await apply(state)

    async def approve(state: WorkflowState) -> dict:
        pending = state.get("pending_approvals") or []
        # Pause: the caller resumes with {"decisions": {"<approval id>": {"decision": "approve|reject", "note": "..."}}}.
        resumed = interrupt({"kind": "approval", "task_id": state["task_id"], "approvals": pending})
        decisions, by = resumed["decisions"], resumed.get("by")

        @guard("approve")
        async def apply(s: WorkflowState) -> dict:
            plan_rejected, notes = False, []
            for ap in pending:
                d = decisions.get(str(ap["id"]))
                if not d:
                    continue

                async def attempt(ap=ap, d=d) -> None:
                    current = await client.approval(ap["id"])
                    if current["status"] == "pending":
                        await client.decide(ap["id"], d["decision"], d.get("note"))

                await retrying(deps, tries(s), attempt)
                notes.append(f"{ap['kind']} #{ap['id']} {d['decision']}d" + (f" by user {by}" if by else ""))
                plan_rejected = plan_rejected or (ap["kind"] == "task_plan" and d["decision"] == "reject")

            if plan_rejected:
                return {"status": "rejected", "pending_approvals": [], "trace": step("approve", "; ".join(notes))}
            if not notes:
                return {"error": "approve: no decision matched a pending approval", "trace": step("approve", "nothing decided")}
            return {"pending_approvals": [], "trace": step("approve", "; ".join(notes))}

        return await apply(state)

    @guard("advance")
    async def advance(state: WorkflowState) -> dict:
        cycles = state.get("cycles", 0) + 1
        if cycles > deps.settings.max_advance_cycles:
            return {"error": f"advance: still not finished after {deps.settings.max_advance_cycles} advance calls", "cycles": cycles}
        manager = route(state, "planning.delegate")
        data = await retrying(deps, tries(state), lambda: client.advance(state["requirement_id"]))
        progress = data["progress"]
        return {
            **snapshot(progress),
            "cycles": cycles,
            "trace": step("advance", f"phase {progress['phase']}; tasks {progress['tasks']['by_status']}", agent=manager.agent.agent_key),
        }

    @guard("plan_tasks")
    async def plan_tasks(state: WorkflowState) -> dict:
        tree = await retrying(deps, tries(state), lambda: client.tasks(state["requirement_id"]))
        tasks = flatten_tasks(tree)
        dep = analyse_dependencies(tasks)
        if dep["has_cycle"] or dep["missing"]:
            raise RoutingError("planning.delegate", f"the task graph is not sound (cycle={dep['has_cycle']}, missing={dep['missing']})")

        notes = []
        for t in tasks:
            if t["status"] in TERMINAL_TASK or t.get("assignment"):
                continue
            chosen = route(state, capability_for_task_type(t["task_type"]))
            try:
                await retrying(deps, tries(state), lambda t=t, chosen=chosen: client.assign(t["id"], chosen.agent.agent_key, "Routed by capability."))
                notes.append(f"{t['reference']}->{chosen.agent.agent_key}")
            except ApiError as e:  # e.g. the task started meanwhile; Laravel stays the authority on assignments
                notes.append(f"{t['reference']} not assigned ({e.status})")

        summary = [
            {k: t.get(k) for k in ("id", "reference", "title", "task_type", "status", "depends_on")}
            | {"agent": (t.get("assignment") or {}).get("agent_key")}
            for t in tasks
        ]
        return {
            "tasks": summary,
            "ready_tasks": dep["ready"],
            "waiting_tasks": dep["waiting"],
            "trace": step("plan_tasks", f"{len(tasks)} task(s), {len(dep['ready'])} ready" + (f"; assigned {', '.join(notes)}" if notes else "")),
        }

    @guard("finalize")
    async def finalize(state: WorkflowState) -> dict:
        executions: dict[str, list[dict]] = {}
        for t in state.get("tasks", []):
            runs = await retrying(deps, tries(state), lambda t=t: client.executions(t["id"]))
            executions[str(t["id"])] = [
                {k: r.get(k) for k in ("agent_key", "attempt", "status", "duration_ms", "safe_error")}
                | {"summary": (r.get("output") or {}).get("summary")}
                for r in runs
            ]
        # A finished task's assignment is released, so the agent that ran it is read from its execution record.
        tasks = [{**t, "agent": t.get("agent") or next((r["agent_key"] for r in executions[str(t["id"])] if r.get("agent_key")), None)} for t in state.get("tasks", [])]
        result = {
            "requirement": {"id": state["requirement_id"], "reference": state.get("reference")},
            "tasks": tasks,
            "executions": executions,
        }
        return {"status": "completed", "tasks": tasks, "result": result, "trace": step("finalize", f"{len(state.get('tasks', []))} task(s) completed")}

    async def fail(state: WorkflowState) -> dict:
        stuck = "; ".join(f"{t.get('reference')} ({t.get('status')}): {t.get('reason')}" for t in state.get("stuck", []))
        why = state.get("error") or f"The requirement stopped in phase {state.get('phase')!r}" + (f": {stuck}" if stuck else ".")
        deps.log("workflow_failed", task_id=state.get("task_id"), reason=why)
        return {"status": "failed", "error": scrub(why), "trace": step("fail", scrub(why))}

    async def cancelled(state: WorkflowState) -> dict:
        return {"status": "cancelled", "trace": step("cancelled", "requirement cancelled")}

    # ---- conditional edges: every one is decided by the phase Laravel reports
    def after_progress(state: WorkflowState) -> str:
        if state.get("error"):
            return "fail"
        if state.get("status") == "rejected":
            return END
        return {
            "awaiting_clarification": "clarify",
            "awaiting_plan_approval": "approve",
            "awaiting_approval": "approve",
            "executing": "advance",
            "done": "finalize",
            "cancelled": "cancelled",
            "plan_rejected": END,
        }.get(state.get("phase", ""), "fail")

    def after_gate(state: WorkflowState) -> str:
        if state.get("error"):
            return "fail"
        return END if state.get("status") == "rejected" else "advance"

    def after_plan(state: WorkflowState) -> str:
        return "fail" if state.get("error") else after_progress(state)

    g = StateGraph(WorkflowState)
    for name, fn in [
        ("intake", intake), ("analyse", analyse), ("clarify", clarify), ("approve", approve), ("advance", advance),
        ("plan_tasks", plan_tasks), ("finalize", finalize), ("fail", fail), ("cancelled", cancelled),
    ]:
        g.add_node(name, fn)

    g.add_edge(START, "intake")
    g.add_conditional_edges("intake", lambda s: "fail" if s.get("error") else "analyse", ["analyse", "fail"])
    g.add_conditional_edges("analyse", after_progress, ["clarify", "approve", "advance", "finalize", "cancelled", "fail", END])
    g.add_conditional_edges("clarify", lambda s: "fail" if s.get("error") else "advance", ["advance", "fail"])
    g.add_conditional_edges("approve", after_gate, ["advance", "fail", END])
    g.add_conditional_edges("advance", lambda s: "fail" if s.get("error") else "plan_tasks", ["plan_tasks", "fail"])
    g.add_conditional_edges("plan_tasks", after_plan, ["approve", "advance", "finalize", "cancelled", "fail", "clarify", END])
    g.add_edge("finalize", END)
    g.add_edge("fail", END)
    g.add_edge("cancelled", END)
    return g.compile(checkpointer=checkpointer)
