"""Runs workflows: submission, the background driver, resume after a person acts or a restart, cancel, list, status and result."""
from __future__ import annotations

import asyncio
import hashlib
import json
import logging
import os
import time
import uuid
from dataclasses import dataclass
from typing import Any

import aiosqlite
import httpx
from langgraph.checkpoint.sqlite.aio import AsyncSqliteSaver
from langgraph.types import Command

from .config import Settings
from .discovery import ADMIN_PERMISSION
from .laravel import AutonomousDevClient, scrub
from .logging_setup import log
from .registry import AgentDefinition, AgentRegistry
from .workflow import Deps, WorkflowState, build_graph, now, step

TERMINAL = {"completed", "rejected", "cancelled", "failed"}


class ConflictError(Exception):
    pass


class RateLimited(Exception):
    pass


@dataclass
class Caller:
    """The authenticated requester. ``institute_id`` and ``user_id`` come from the caller's token (see app/auth.py), never from
    the request body or a header. ``bearer`` lives only for this request: it is never persisted, logged or checkpointed."""

    bearer: str
    institute_id: str
    user_id: str
    environment: str

    def __repr__(self) -> str:  # a stray log of a Caller must not leak the token
        return f"Caller(user={self.user_id}, institute={self.institute_id}, environment={self.environment})"


class TaskService:
    def __init__(self, settings: Settings, transport: httpx.AsyncBaseTransport | None = None):
        self.settings = settings
        self.transport = transport  # None in production; tests that exercise HTTP handling inject one
        self.conn: aiosqlite.Connection | None = None
        self.saver: AsyncSqliteSaver | None = None
        self.live: dict[str, asyncio.Task] = {}
        self.registries: dict[tuple[str, str], AgentRegistry] = {}  # (environment, institute)
        self._auth_cache: dict[str, float] = {}
        self._hits: dict[str, list[float]] = {}
        self._submit_lock = asyncio.Lock()

    # ---------------------------------------------------------------------------------------------------- lifecycle
    async def start(self) -> None:
        os.makedirs(os.path.dirname(os.path.abspath(self.settings.sqlite_path)), exist_ok=True)
        self.conn = await aiosqlite.connect(self.settings.sqlite_path)
        await self.conn.execute("PRAGMA journal_mode=WAL")
        await self.conn.execute(
            """CREATE TABLE IF NOT EXISTS submissions (
                 task_id TEXT PRIMARY KEY, tenant_id TEXT NOT NULL, product TEXT NOT NULL, requested_by TEXT NOT NULL,
                 request_hash TEXT NOT NULL, created_at TEXT NOT NULL, environment TEXT NOT NULL)"""
        )
        await self.conn.execute(
            """CREATE TABLE IF NOT EXISTS agent_registry (
                 environment TEXT NOT NULL, institute TEXT NOT NULL, agent_key TEXT NOT NULL, version TEXT NOT NULL,
                 definition TEXT NOT NULL, PRIMARY KEY (environment, institute, agent_key, version))"""
        )
        await self.conn.commit()
        self.saver = AsyncSqliteSaver(self.conn)
        await self.saver.setup()

        cur = await self.conn.execute("SELECT environment, institute, definition FROM agent_registry")
        for env, inst, definition in await cur.fetchall():
            self.registries.setdefault((env, inst), AgentRegistry()).register(AgentDefinition.model_validate_json(definition))

        interrupted = [t for t in await self._all_task_ids() if (await self.view(t))["status"] == "interrupted"]
        log("service_started", environment=self.settings.active_environment, interrupted_tasks=interrupted)

    async def stop(self) -> None:
        for t in self.live.values():
            t.cancel()  # the checkpoint survives; POST /tasks/{id}/resume continues it
        await asyncio.gather(*self.live.values(), return_exceptions=True)
        if self.conn:
            await self.conn.close()

    async def ready(self) -> bool:
        try:
            await self.conn.execute("SELECT 1")  # type: ignore[union-attr]
            return True
        except Exception:
            return False

    # ---------------------------------------------------------------------------------------------------- environment / auth
    def environment_for(self, requested: str | None) -> str:
        env = requested or self.settings.active_environment
        if env not in self.settings.backend_environments:
            raise ValueError(f"Unknown backend environment {env!r}.")
        return env

    def client_for(self, caller: Caller) -> AutonomousDevClient:
        return AutonomousDevClient(
            self.settings.autonomous_dev_url(caller.environment), caller.bearer, None,  # Laravel selects the institute from the token itself
            self.settings.http_timeout_seconds, self.settings.run_timeout_seconds, self.transport,
        )

    async def verify_caller(self, caller: Caller, fresh: bool = False) -> None:
        """Laravel is the authority: McpAuth validates the token and the guard demands an administrator (GET /workflow is administrators-only)."""
        key = hashlib.sha256(f"{caller.environment}|{caller.bearer}|{caller.institute_id}".encode()).hexdigest()
        t = time.monotonic()
        if not fresh and self._auth_cache.get(key, 0) > t:  # reads may use a 60 s cache; state-changing calls never do
            return
        client = self.client_for(caller)
        try:
            await client.workflow()
        finally:
            await client.aclose()
        self._auth_cache = {k: v for k, v in self._auth_cache.items() if v > t}
        self._auth_cache[key] = t + 60

    def rate_limit(self, institute: str) -> None:
        t = time.monotonic()
        hits = [h for h in self._hits.get(institute, []) if t - h < 60]
        if len(hits) >= self.settings.rate_limit_per_minute:
            raise RateLimited()
        self._hits[institute] = hits + [t]

    # ---------------------------------------------------------------------------------------------------- registry
    def registry_for(self, caller_or_env: Caller | tuple[str, str]) -> AgentRegistry:
        key = (caller_or_env.environment, caller_or_env.institute_id) if isinstance(caller_or_env, Caller) else caller_or_env
        return self.registries.setdefault(key, AgentRegistry())

    async def persist_registry(self, key: tuple[str, str]) -> None:
        reg = self.registries[key]
        await self.conn.executemany(  # type: ignore[union-attr]
            "INSERT OR REPLACE INTO agent_registry VALUES (?,?,?,?,?)",
            [(key[0], key[1], a.agent_key, a.version, a.model_dump_json()) for a in reg.list(include_old_versions=True)],
        )
        await self.conn.commit()  # type: ignore[union-attr]

    async def sync_registry(self, caller: Caller) -> list[dict]:
        """Discover agents from the backend now (contract + this institute's registrations) and persist the result."""
        from .discovery import definitions_from_contract, unavailable_from_agents
        from .registry import sync_agents

        client = self.client_for(caller)
        try:
            contract, agents = await client.workflow(), await client.agents()
        finally:
            await client.aclose()
        reg = self.registry_for(caller)
        sync_agents(reg, definitions_from_contract(contract, self.settings.product_scope))
        await self.persist_registry((caller.environment, caller.institute_id))
        down = set(unavailable_from_agents(agents))
        return [a.model_dump() | {"available_for_institute": a.agent_key not in down} for a in reg.list()]

    # ---------------------------------------------------------------------------------------------------- submissions
    @staticmethod
    def _config(task_id: str) -> dict:
        return {"configurable": {"thread_id": task_id}}

    _COLS = ("task_id", "tenant_id", "product", "requested_by", "request_hash", "created_at", "environment")

    async def submission(self, task_id: str) -> dict | None:
        cur = await self.conn.execute(f"SELECT {','.join(self._COLS)} FROM submissions WHERE task_id=?", (task_id,))  # type: ignore[union-attr]
        row = await cur.fetchone()
        return dict(zip(self._COLS, row)) if row else None

    async def _all_task_ids(self) -> list[str]:
        cur = await self.conn.execute("SELECT task_id FROM submissions ORDER BY created_at DESC")  # type: ignore[union-attr]
        return [r[0] for r in await cur.fetchall()]

    async def submit(self, body: dict, caller: Caller) -> tuple[dict, bool]:
        task_id = body.get("task_id") or uuid.uuid4().hex[:24]
        body = {**body, "task_id": task_id}
        body.pop("tenant_id", None)  # an optional echo of the caller's own institute; it is checked at the API edge and not stored
        digest = hashlib.sha256(json.dumps(body, sort_keys=True).encode()).hexdigest()

        async with self._submit_lock:  # check-then-insert must be atomic, or two simultaneous identical submits race
            existing = await self.submission(task_id)
            if existing:
                if existing["request_hash"] != digest or existing["tenant_id"] != caller.institute_id:
                    raise ConflictError("That task_id was already used with different content.")
                return await self.view(task_id), False

            await self.conn.execute(  # type: ignore[union-attr]
                "INSERT INTO submissions VALUES (?,?,?,?,?,?,?)",
                (task_id, caller.institute_id, body["product"], f"user:{caller.user_id}", digest, now(), caller.environment),
            )
            await self.conn.commit()  # type: ignore[union-attr]

        body.pop("tenant_id", None)
        policy, inp = body.get("execution_policy") or {}, body["input"]
        state: WorkflowState = {
            "task_id": task_id, "tenant_id": caller.institute_id, "product": body["product"],
            "project_id": inp["project_id"], "repository_id": inp.get("repository_id"),
            "requirement": {k: inp.get(k) for k in ("title", "body", "type", "priority")},
            "max_retries": policy.get("max_retries", 2),
            "granted_permissions": [ADMIN_PERMISSION],  # verify_caller proved the caller is an administrator
            "status": "running", "error": None, "cycles": 0,
            "trace": step("submitted", f"by user {caller.user_id}"),
        }
        log("task_submitted", task_id=task_id, institute=caller.institute_id, environment=caller.environment, product=body["product"])
        self._drive(task_id, state, caller)
        return await self.view(task_id), True

    # ---------------------------------------------------------------------------------------------------- driving
    def _deps(self, client: AutonomousDevClient | None, key: tuple[str, str]) -> Deps:
        async def persist(_reg: AgentRegistry) -> None:
            await self.persist_registry(key)

        return Deps(client, self.registries.setdefault(key, AgentRegistry()), self.settings, persist_registry=persist, log=log)  # type: ignore[arg-type]

    def _drive(self, task_id: str, payload: Any, caller: Caller) -> None:
        async def run() -> None:
            client = self.client_for(caller)
            graph = build_graph(self._deps(client, (caller.environment, caller.institute_id)), self.saver)  # type: ignore[arg-type]
            try:
                await graph.ainvoke(payload, self._config(task_id))
                log("task_run_ended", task_id=task_id)
            except asyncio.CancelledError:
                raise
            except Exception as e:
                log("task_run_crashed", logging.ERROR, task_id=task_id, error=f"{type(e).__name__}: {scrub(e)}")
                await graph.aupdate_state(self._config(task_id), {"status": "failed", "error": f"Unexpected error: {type(e).__name__}: {scrub(e)}"})
            finally:
                await client.aclose()

        t = asyncio.create_task(run())
        self.live[task_id] = t
        t.add_done_callback(lambda _t, tid=task_id: self.live.pop(tid, None))

    async def resume(self, task_id: str, value: Any, caller: Caller) -> None:
        if task_id in self.live:
            raise ConflictError("This task is still running; try again when it pauses.")
        log("task_resumed", task_id=task_id, user=caller.user_id, institute=caller.institute_id)
        self._drive(task_id, Command(resume=value) if value is not None else None, caller)

    async def cancel(self, task_id: str, caller: Caller) -> dict:
        v = await self.view(task_id)
        if v["status"] in TERMINAL:
            raise ConflictError(f"The task is already {v['status']}.")
        rid = v["requirement"]["id"]
        if rid:  # the backend decides first: it refuses while an agent call is running, and rejects pending approvals
            client = self.client_for(caller)
            try:
                await client.cancel(rid)
            finally:
                await client.aclose()
        t = self.live.get(task_id)
        if t:
            t.cancel()
            await asyncio.gather(t, return_exceptions=True)
        graph = build_graph(self._deps(None, (caller.environment, caller.institute_id)), self.saver)  # type: ignore[arg-type]
        await graph.aupdate_state(self._config(task_id), {"status": "cancelled", "error": None, "pending_approvals": [], "trace": step("cancelled", f"cancelled by user {caller.user_id}")})
        log("task_cancelled", task_id=task_id)
        return await self.view(task_id)

    # ---------------------------------------------------------------------------------------------------- views
    def _graph_for_reading(self):
        return build_graph(Deps(None, AgentRegistry(), self.settings), self.saver)  # type: ignore[arg-type]

    async def view(self, task_id: str) -> dict:
        sub = await self.submission(task_id)
        snap = await self._graph_for_reading().aget_state(self._config(task_id))
        v = snap.values or {}

        pending = next((i.value for t in snap.tasks for i in t.interrupts), None)
        status = v.get("status", "running")
        if status not in TERMINAL:
            if pending:
                status = "awaiting_clarification" if pending["kind"] == "clarification" else "awaiting_approval"
            elif task_id in self.live:
                status = "running"
            elif snap.next:
                status = "interrupted"  # the process stopped mid-run; POST /tasks/{id}/resume continues from the checkpoint

        return {
            "task_id": task_id, "tenant_id": sub["tenant_id"] if sub else None, "product": sub["product"] if sub else None,
            "environment": sub["environment"] if sub else None, "status": status, "phase": v.get("phase"),
            "requirement": {"id": v.get("requirement_id"), "reference": v.get("reference")},
            "pending": pending, "tasks": v.get("tasks", []), "ready_tasks": v.get("ready_tasks", []),
            "error": v.get("error"), "cycles": v.get("cycles", 0), "trace": v.get("trace", []),
            "created_at": sub["created_at"] if sub else None,
        }

    async def result(self, task_id: str) -> dict | None:
        snap = await self._graph_for_reading().aget_state(self._config(task_id))
        return (snap.values or {}).get("result")

    LIST_SCAN_CAP = 500  # newest submissions examined when a status filter forces a look at each run's checkpoint

    async def list(self, institute: str, status: str | None, limit: int, offset: int) -> dict:
        """One institute's tasks, newest first. Without a status filter only the requested page is read (SQL LIMIT/OFFSET) and the
        total is a COUNT; the status of a run lives in its checkpoint, so a status filter has to look at runs, but never at more than
        LIST_SCAN_CAP of the newest (`truncated` says when more exist)."""
        keys = ("task_id", "status", "phase", "product", "environment", "requirement", "error", "created_at")

        if not status:
            cur = await self.conn.execute("SELECT COUNT(*) FROM submissions WHERE tenant_id=?", (institute,))  # type: ignore[union-attr]
            total = (await cur.fetchone())[0]
            cur = await self.conn.execute(  # type: ignore[union-attr]
                "SELECT task_id FROM submissions WHERE tenant_id=? ORDER BY created_at DESC, rowid DESC LIMIT ? OFFSET ?", (institute, limit, offset)
            )
            items = []
            for (tid,) in await cur.fetchall():
                v = await self.view(tid)
                items.append({k: v[k] for k in keys})
            return {"items": items, "total": total, "limit": limit, "offset": offset, "truncated": False}

        cur = await self.conn.execute(  # type: ignore[union-attr]
            "SELECT task_id FROM submissions WHERE tenant_id=? ORDER BY created_at DESC, rowid DESC LIMIT ?", (institute, self.LIST_SCAN_CAP + 1)
        )
        ids = [r[0] for r in await cur.fetchall()]
        truncated = len(ids) > self.LIST_SCAN_CAP
        matched = []
        for tid in ids[: self.LIST_SCAN_CAP]:
            v = await self.view(tid)
            if v["status"] == status:
                matched.append({k: v[k] for k in keys})
        return {"items": matched[offset : offset + limit], "total": len(matched), "limit": limit, "offset": offset, "truncated": truncated}
