"""One governed tool call as a LangGraph workflow, over the central MCP server.

    discover -> authorize -+-> call_read ---------------------------------+-> finalize
                           |                                              |
                           +-> preview -> approve (interrupt) -> confirm -+
                       any failure -> fail

* ``discover`` reads the tool's contract (version, schema, capabilities, tenant scope) from the server's registry, and pins an
  ``expected_version`` if the caller asked for one, so a tool that changed under the caller is refused instead of run.
* ``authorize`` applies the client-side pilot allow-list and validates the arguments against the published schema. Laravel applies
  the same rules again; neither side trusts the other.
* A read goes straight through. A write is a **preview**, then a LangGraph ``interrupt`` that waits for a person, then a **confirm**
  that carries the single-use confirmation token and a deterministic idempotency key. Nothing here approves on anyone's behalf.
* Every result is validated against the response contract before it enters state. The bearer token is never part of state, and the
  confirmation token is kept in process memory only (after a restart the preview is re-requested and must be identical to what the
  person approved, otherwise the run fails rather than act on something they did not see).
"""
from __future__ import annotations

import operator
from dataclasses import dataclass, field
from typing import Annotated, Any, Awaitable, Callable, TypedDict

from langgraph.checkpoint.base import BaseCheckpointSaver
from langgraph.graph import END, START, StateGraph
from langgraph.types import interrupt

from .config import Settings
from .laravel import scrub
from .mcp_client import (
    McpClient, McpDenied, McpError, McpInvalid, McpOutputInvalid, McpTransient, ToolSpec, idempotency_key_for, validate_arguments,
)
from .workflow import now, step


class ToolRunState(TypedDict, total=False):
    # -- submitted (never contains a credential)
    run_id: str
    tenant_id: str
    user_id: str
    environment: str
    tool: str
    arguments: dict
    expected_version: str | None
    idempotency_key: str | None
    # -- progress
    spec: dict
    writes: bool
    preview: dict | None
    approved_by: str | None
    # -- outcome
    status: str  # running | completed | rejected | failed
    error: str | None
    error_kind: str | None  # denied | invalid | output_invalid | unavailable | refused | preview_changed
    result: dict | None
    trace: Annotated[list[dict], operator.add]
    audit: Annotated[list[dict], operator.add]


@dataclass
class ToolDeps:
    client_for: Callable[[str], McpClient]  # run_id -> the client holding that run's caller's bearer
    settings: Settings
    runtime: dict[str, dict] = field(default_factory=dict)  # run_id -> {"token": confirmation token}; memory only
    log: Callable[..., None] = lambda *a, **k: None


def _drain(client: McpClient) -> list[dict]:
    done = getattr(client, "_drained", 0)
    events = [e.as_dict() for e in client.audit[done:]]
    client._drained = len(client.audit)  # type: ignore[attr-defined]
    return events


def _kind(e: McpError) -> str:
    return (
        "denied" if isinstance(e, McpDenied) else "invalid" if isinstance(e, McpInvalid) else "output_invalid" if isinstance(e, McpOutputInvalid)
        else "unavailable" if isinstance(e, McpTransient) else "refused"
    )


def build_tool_graph(deps: ToolDeps, checkpointer: BaseCheckpointSaver | None):
    def guard(node: str):
        """A node that fails ends the run as ``failed`` with a reason and a kind; it never raises out of the graph."""

        def deco(fn: Callable[[ToolRunState], Awaitable[dict]]):
            async def run(state: ToolRunState) -> dict:
                client = deps.client_for(state["run_id"])
                try:
                    out = await fn(state)
                except McpError as e:
                    deps.log("tool_run_failed", run_id=state.get("run_id"), tool=state.get("tool"), node=node, kind=_kind(e), reason=e.message)
                    return {"error": f"{node}: {e.message}", "error_kind": _kind(e), "audit": _drain(client),
                            "trace": step(node, f"failed ({_kind(e)})")}
                return {**out, "audit": _drain(client)}

            run.__name__ = node
            return run

        return deco

    async def spec_of(state: ToolRunState) -> tuple[McpClient, ToolSpec]:
        client = deps.client_for(state["run_id"])
        return client, await client.spec(state["tool"], state.get("expected_version"))

    @guard("discover")
    async def discover(state: ToolRunState) -> dict:
        _, spec = await spec_of(state)
        return {"spec": spec.summary(), "writes": not spec.read_only, "status": "running",
                "trace": step("discover", f"{spec.name} v{spec.version} ({', '.join(spec.capabilities)}; scope {spec.tenant_scope})")}

    @guard("authorize")
    async def authorize(state: ToolRunState) -> dict:
        client, spec = await spec_of(state)
        client.policy.check(spec)
        probe = dict(state["arguments"])
        key = state.get("idempotency_key")
        if not spec.read_only:
            key = key or idempotency_key_for(state["run_id"], spec.name, state["arguments"])
            probe["idempotency_key"] = key
        validate_arguments(spec, probe)
        return {"idempotency_key": key, "trace": step("authorize", "on the pilot list; arguments match the published schema")}

    @guard("call_read")
    async def call_read(state: ToolRunState) -> dict:
        client = deps.client_for(state["run_id"])
        res = await client.call_tool(state["tool"], state["arguments"], expect="execute", expected_version=state["spec"]["version"])
        return {"result": _result(state, res), "status": "completed", "trace": step("call_read", "result validated")}

    @guard("preview")
    async def preview(state: ToolRunState) -> dict:
        client = deps.client_for(state["run_id"])
        res = await client.call_tool(state["tool"], state["arguments"], idempotency_key=state["idempotency_key"], expect="preview",
                                     expected_version=state["spec"]["version"])
        deps.runtime[state["run_id"]] = {"token": res.confirmation.token}  # type: ignore[union-attr]
        return {"preview": res.preview or {}, "trace": step("preview", "nothing has been done; waiting for a person")}

    async def approve(state: ToolRunState) -> dict:
        # Pause here: the caller resumes with {"decision": "approve"|"reject", "by": "<user id>"}.
        resumed = interrupt({"kind": "tool_approval", "run_id": state["run_id"], "tool": state["tool"], "version": state["spec"]["version"],
                             "preview": state.get("preview"), "idempotency_key": state.get("idempotency_key")})
        if resumed.get("decision") != "approve":
            deps.runtime.pop(state["run_id"], None)
            return {"status": "rejected", "trace": step("approve", f"rejected by user {resumed.get('by')}")}
        return {"approved_by": str(resumed.get("by") or ""), "trace": step("approve", f"approved by user {resumed.get('by')}")}

    @guard("confirm")
    async def confirm(state: ToolRunState) -> dict:
        client = deps.client_for(state["run_id"])
        token = (deps.runtime.get(state["run_id"]) or {}).get("token")
        if not token:
            # The process restarted since the preview. Ask again, but only proceed if it is exactly what the person approved.
            again = await client.call_tool(state["tool"], state["arguments"], idempotency_key=state["idempotency_key"], expect="preview",
                                           expected_version=state["spec"]["version"])
            if (again.preview or {}) != (state.get("preview") or {}):
                return {"error": "confirm: the preview changed since it was approved; nothing was done.",
                        "error_kind": "preview_changed", "trace": step("confirm", "preview changed after restart")}
            token = again.confirmation.token  # type: ignore[union-attr]
        res = await client.call_tool(state["tool"], state["arguments"], idempotency_key=state["idempotency_key"], confirmation_token=token,
                                     expect="execute", expected_version=state["spec"]["version"])
        deps.runtime.pop(state["run_id"], None)
        return {"result": _result(state, res), "status": "completed",
                "trace": step("confirm", "write confirmed" + (" (replayed from an earlier identical request)" if res.idempotent_replay else ""))}

    async def finalize(state: ToolRunState) -> dict:
        return {"trace": step("finalize", state.get("status", ""))}

    async def fail(state: ToolRunState) -> dict:
        deps.runtime.pop(state["run_id"], None)
        deps.log("tool_run_ended_failed", run_id=state.get("run_id"), kind=state.get("error_kind"))
        return {"status": "failed", "error": scrub(state.get("error")), "trace": step("fail", scrub(state.get("error")))}

    def failed(state: ToolRunState) -> bool:
        return bool(state.get("error"))  # only `fail` sets the terminal status, so a poller never sees "failed" before the run has finished

    g = StateGraph(ToolRunState)
    for name, fn in [("discover", discover), ("authorize", authorize), ("call_read", call_read), ("preview", preview), ("approve", approve),
                     ("confirm", confirm), ("finalize", finalize), ("fail", fail)]:
        g.add_node(name, fn)
    g.add_edge(START, "discover")
    g.add_conditional_edges("discover", lambda s: "fail" if failed(s) else "authorize", ["authorize", "fail"])
    g.add_conditional_edges("authorize", lambda s: "fail" if failed(s) else ("preview" if s.get("writes") else "call_read"), ["preview", "call_read", "fail"])
    g.add_conditional_edges("call_read", lambda s: "fail" if failed(s) else "finalize", ["finalize", "fail"])
    g.add_conditional_edges("preview", lambda s: "fail" if failed(s) else "approve", ["approve", "fail"])
    g.add_conditional_edges("approve", lambda s: END if s.get("status") == "rejected" else "confirm", ["confirm", END])
    g.add_conditional_edges("confirm", lambda s: "fail" if failed(s) else "finalize", ["finalize", "fail"])
    g.add_edge("finalize", END)
    g.add_edge("fail", END)
    return g.compile(checkpointer=checkpointer)


def _result(state: ToolRunState, res) -> dict:
    return {"tool": state["tool"], "version": state["spec"]["version"], "mode": res.mode, "result": res.result,
            "idempotent_replay": res.idempotent_replay, "at": now()}
