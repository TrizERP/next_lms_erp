"""Tool runs: submission, the background driver, approval, resume and views for governed MCP tool calls, plus their HTTP routes.

A run belongs to one institute and one user, both taken from the caller's token. Another institute's run is a plain 404; the user who
started a write is the only one who can approve it (the server's confirmation token is bound to that user as well).
"""
from __future__ import annotations

import asyncio
import hashlib
import json
import logging
import uuid
from typing import Annotated, Any, Callable, Literal

import httpx
from fastapi import Depends, FastAPI, HTTPException, Query
from langgraph.types import Command
from pydantic import BaseModel, ConfigDict, Field

from .config import Settings
from .laravel import scrub
from .logging_setup import log
from .mcp_client import AuditEvent, McpClient, McpError, ToolPolicy
from .mcp_graph import ToolDeps, ToolRunState, build_tool_graph
from .service import Caller, ConflictError, TaskService
from .workflow import now, step

TERMINAL = {"completed", "rejected", "failed"}


class ToolRunRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")
    run_id: str | None = Field(default=None, pattern=r"^[A-Za-z0-9_-]{1,64}$")
    tenant_id: str | None = Field(default=None, max_length=32)  # optional echo; must equal the caller's own institute
    tool: str = Field(pattern=r"^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$", max_length=100)
    arguments: dict[str, Any] = Field(default_factory=dict)
    expected_version: str | None = Field(default=None, pattern=r"^\d+\.\d+\.\d+$")
    idempotency_key: str | None = Field(default=None, pattern=r"^[A-Za-z0-9._:\-]{1,128}$")


class ToolDecision(BaseModel):
    model_config = ConfigDict(extra="forbid")
    decision: Literal["approve", "reject"]


class ToolRunService:
    def __init__(self, svc: TaskService, transport: httpx.AsyncBaseTransport | None = None, sleep: Callable | None = None):
        self.svc = svc
        self.settings: Settings = svc.settings
        self.transport = transport
        self._sleep = sleep
        self.live: dict[str, asyncio.Task] = {}
        self.callers: dict[str, Caller] = {}  # run_id -> the caller driving it now (bearer lives here, in memory, only while it runs)
        self.clients: dict[str, McpClient] = {}
        self.runtime: dict[str, dict] = {}
        self._lock = asyncio.Lock()

    async def setup(self) -> None:
        await self.svc.conn.execute(  # type: ignore[union-attr]
            """CREATE TABLE IF NOT EXISTS tool_runs (
                 run_id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, user_id TEXT NOT NULL, tool TEXT NOT NULL,
                 request_hash TEXT NOT NULL, created_at TEXT NOT NULL, environment TEXT NOT NULL)"""
        )
        await self.svc.conn.commit()  # type: ignore[union-attr]

    # ------------------------------------------------------------------------------------------------------------ client wiring
    def policy(self) -> ToolPolicy:
        return ToolPolicy(frozenset(self.settings.mcp_allowed_tools), self.settings.mcp_sandbox_only)

    def make_client(self, caller: Caller, run_id: str | None = None) -> McpClient:
        def on_audit(e: AuditEvent) -> None:  # the structured line; the durable record is Laravel's mcp_audit_logs
            d = e.as_dict()
            log("mcp_audit", run_id=run_id, op=d.pop("event"), **d)

        kw: dict[str, Any] = {}
        if self._sleep:
            kw["sleep"] = self._sleep
        return McpClient(
            self.settings.mcp_url(caller.environment), caller.bearer, self.policy(),
            client_name=self.settings.mcp_client_name, client_secret=self.settings.mcp_client_secret, tenant_id=caller.institute_id, user_id=caller.user_id,
            max_retries=min(self.settings.mcp_max_retries, self.settings.max_retries), backoff_seconds=self.settings.retry_backoff_seconds,
            default_timeout=self.settings.mcp_default_timeout_seconds, max_timeout=self.settings.mcp_max_timeout_seconds,
            max_result_bytes=self.settings.mcp_max_result_bytes, catalog_ttl=self.settings.mcp_catalog_ttl_seconds,
            transport=self.transport, on_audit=on_audit, **kw,
        )

    def _deps(self) -> ToolDeps:
        def client_for(run_id: str) -> McpClient:
            try:
                return self.clients[run_id]
            except KeyError:  # a read-only graph (views) never calls a node, so this only trips on a bug
                raise RuntimeError("no MCP client is attached to this run")

        return ToolDeps(client_for, self.settings, self.runtime, log)

    def _graph(self):
        return build_tool_graph(self._deps(), self.svc.saver)  # type: ignore[arg-type]

    @staticmethod
    def _config(run_id: str) -> dict:
        return {"configurable": {"thread_id": f"mcp:{run_id}"}}

    # ---------------------------------------------------------------------------------------------------------------- discovery
    async def discover(self, caller: Caller) -> dict:
        client = self.make_client(caller)
        try:
            catalog = await client.discover(force=True)
            allowed = client.allowed(catalog)
            return {
                "environment": caller.environment,
                "tools": [s.summary() | {"description": s.description} for s in allowed],
                "published_but_not_permitted_for_the_pilot": sorted(set(catalog) - {s.name for s in allowed}),
                "allow_list": sorted(self.settings.mcp_allowed_tools),
                "sandbox_only": self.settings.mcp_sandbox_only,
            }
        finally:
            await client.aclose()

    # ------------------------------------------------------------------------------------------------------------- submissions
    _COLS = ("run_id", "tenant_id", "user_id", "tool", "request_hash", "created_at", "environment")

    async def submission(self, run_id: str) -> dict | None:
        cur = await self.svc.conn.execute(f"SELECT {','.join(self._COLS)} FROM tool_runs WHERE run_id=?", (run_id,))  # type: ignore[union-attr]
        row = await cur.fetchone()
        return dict(zip(self._COLS, row)) if row else None

    async def submit(self, body: dict, caller: Caller) -> tuple[dict, bool]:
        run_id = body.get("run_id") or uuid.uuid4().hex[:24]
        body = {**body, "run_id": run_id}
        body.pop("tenant_id", None)
        digest = hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()

        async with self._lock:
            existing = await self.submission(run_id)
            if existing:
                if existing["request_hash"] != digest or existing["tenant_id"] != caller.institute_id or existing["user_id"] != caller.user_id:
                    raise ConflictError("That run_id was already used with different content.")
                return await self.view(run_id), False
            await self.svc.conn.execute(  # type: ignore[union-attr]
                "INSERT INTO tool_runs VALUES (?,?,?,?,?,?,?)",
                (run_id, caller.institute_id, caller.user_id, body["tool"], digest, now(), caller.environment),
            )
            await self.svc.conn.commit()  # type: ignore[union-attr]

        state: ToolRunState = {
            "run_id": run_id, "tenant_id": caller.institute_id, "user_id": caller.user_id, "environment": caller.environment,
            "tool": body["tool"], "arguments": body.get("arguments") or {}, "expected_version": body.get("expected_version"),
            "idempotency_key": body.get("idempotency_key"), "status": "running", "error": None, "error_kind": None, "result": None,
            "trace": step("submitted", f"by user {caller.user_id}"),
        }
        log("tool_run_submitted", run_id=run_id, institute=caller.institute_id, tool=body["tool"])
        self._drive(run_id, state, caller)
        return await self.view(run_id), True

    # ---------------------------------------------------------------------------------------------------------------- driving
    def _drive(self, run_id: str, payload: Any, caller: Caller) -> None:
        self.clients[run_id] = self.make_client(caller, run_id)

        async def run() -> None:
            graph = self._graph()
            try:
                await graph.ainvoke(payload, self._config(run_id))
            except asyncio.CancelledError:
                raise
            except Exception as e:
                log("tool_run_crashed", logging.ERROR, run_id=run_id, error=f"{type(e).__name__}: {scrub(e)}")
                await graph.aupdate_state(self._config(run_id), {"status": "failed", "error_kind": "crashed", "error": f"Unexpected error: {type(e).__name__}: {scrub(e)}"})
            finally:
                client = self.clients.pop(run_id, None)
                if client:
                    await client.aclose()

        t = asyncio.create_task(run())
        self.live[run_id] = t
        t.add_done_callback(lambda _t, rid=run_id: self.live.pop(rid, None))

    async def decide(self, run_id: str, decision: str, caller: Caller) -> dict:
        v = await self.view(run_id)
        sub = await self.submission(run_id)
        if v["status"] != "awaiting_approval":
            raise ConflictError("This run is not waiting for approval.")
        if sub and sub["user_id"] != caller.user_id:
            raise PermissionError("Only the user who started this run can approve or reject its write.")
        if run_id in self.live:
            raise ConflictError("This run is still working; try again when it pauses.")
        log("tool_run_decided", run_id=run_id, decision=decision, user=caller.user_id)
        self._drive(run_id, Command(resume={"decision": decision, "by": caller.user_id}), caller)
        return await self.view(run_id)

    async def resume(self, run_id: str, caller: Caller) -> dict:
        v = await self.view(run_id)
        if v["status"] != "interrupted":
            raise ConflictError(f"The run is {v['status']}; only an interrupted run can be resumed.")
        sub = await self.submission(run_id)
        if sub and sub["user_id"] != caller.user_id:
            raise PermissionError("Only the user who started this run can resume it.")
        self._drive(run_id, None, caller)
        return await self.view(run_id)

    # ------------------------------------------------------------------------------------------------------------------ views
    async def view(self, run_id: str) -> dict:
        sub = await self.submission(run_id)
        snap = await self._graph().aget_state(self._config(run_id))
        v = snap.values or {}
        pending = next((i.value for t in snap.tasks for i in t.interrupts), None)
        status = v.get("status", "running")
        if status not in TERMINAL:
            if pending:
                status = "awaiting_approval"
            elif run_id in self.live:
                status = "running"
            elif snap.next:
                status = "interrupted"
        return {
            "run_id": run_id, "tenant_id": sub["tenant_id"] if sub else None, "tool": v.get("tool") or (sub or {}).get("tool"),
            "environment": sub["environment"] if sub else None, "status": status, "spec": v.get("spec"), "pending": pending,
            "result": v.get("result"), "error": v.get("error"), "error_kind": v.get("error_kind"), "trace": v.get("trace", []),
            "audit": v.get("audit", []), "created_at": sub["created_at"] if sub else None,
        }


# ------------------------------------------------------------------------------------------------------------------- routes
def register(app: FastAPI, runs: ToolRunService, caller_dep: Callable) -> None:
    async def own_run(run_id: str, c: Caller = Depends(caller_dep)) -> str:
        sub = await runs.submission(run_id)
        if not sub or sub["tenant_id"] != c.institute_id:
            raise HTTPException(404, "Run not found.")  # another institute's run is a plain 404
        return run_id

    @app.get("/mcp/tools")
    async def tools(c: Caller = Depends(caller_dep)):
        """The tools this caller may use: what the server publishes, intersected with the pilot allow-list."""
        try:
            return await runs.discover(c)
        except McpError as e:
            raise HTTPException(403 if e.__class__.__name__ == "McpDenied" else 502, e.message)

    @app.post("/mcp/runs", status_code=202)
    async def submit(req: ToolRunRequest, c: Caller = Depends(caller_dep)):
        if req.tenant_id is not None and req.tenant_id != c.institute_id:
            raise HTTPException(403, "tenant_id does not match the institute of the authenticated user.")
        view, _created = await runs.submit(req.model_dump(), c)
        return view

    @app.get("/mcp/runs")
    async def list_runs(limit: int = Query(20, ge=1, le=100), offset: int = Query(0, ge=0), c: Caller = Depends(caller_dep)):
        cur = await runs.svc.conn.execute("SELECT run_id FROM tool_runs WHERE tenant_id=? ORDER BY created_at DESC, rowid DESC", (c.institute_id,))  # type: ignore[union-attr]
        ids = [r[0] for r in await cur.fetchall()]
        items = []
        for rid in ids[offset : offset + limit]:
            v = await runs.view(rid)
            items.append({k: v[k] for k in ("run_id", "tool", "status", "error_kind", "created_at")})
        return {"items": items, "total": len(ids), "limit": limit, "offset": offset}

    @app.get("/mcp/runs/{run_id}")
    async def status(run_id: str = Depends(own_run)):
        return await runs.view(run_id)

    @app.post("/mcp/runs/{run_id}/decision", status_code=202)
    async def decision(body: ToolDecision, run_id: str = Depends(own_run), c: Caller = Depends(caller_dep)):
        try:
            return await runs.decide(run_id, body.decision, c)
        except PermissionError as e:
            raise HTTPException(403, str(e))

    @app.post("/mcp/runs/{run_id}/resume", status_code=202)
    async def resume(run_id: str = Depends(own_run), c: Caller = Depends(caller_dep)):
        try:
            return await runs.resume(run_id, c)
        except PermissionError as e:
            raise HTTPException(403, str(e))
