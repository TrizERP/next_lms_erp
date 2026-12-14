"""Direct, tenant-safe access to the Autonomous Development calls that the requirement workflow does not drive itself.

Every route here maps one-to-one onto a route of the reference document (``{BASE}/api/ai/autonomous-dev``); nothing is invented
and nothing is served from this service's own storage: the answer is Laravel's. The caller's token is forwarded, Laravel decides
who may do what (administrators only, scoped to the token's institute), and state-changing calls re-check the session first.

``start``, ``advance``, ``cancel``, ``clarifications`` and approval ``decision`` are deliberately NOT here: they run agents or move
a run, so they go through ``/tasks`` where the checkpointed workflow, its gates and its retry bounds apply.
"""
from __future__ import annotations

import json
import re
from typing import Any, Awaitable, Callable

from fastapi import Depends, FastAPI, HTTPException, Request

from .laravel import AutonomousDevClient
from .service import Caller, TaskService

MAX_BODY_BYTES = 32_000
_QUERY_KEY = re.compile(r"^[a-z][a-z0-9_\[\]]{0,40}$")

Handler = Callable[[AutonomousDevClient, list[int], dict, dict], Awaitable[Any]]

# (method, pattern, handler). Pattern groups are numeric ids, in order. Together with the 14 calls the workflow makes itself,
# these are the 32 routes of the reference.
ROUTES: list[tuple[str, str, Handler]] = [
    ("GET", r"projects", lambda c, i, b, q: c.list_projects(q)),
    ("POST", r"projects", lambda c, i, b, q: c.create_project(b)),
    ("GET", r"projects/(\d+)", lambda c, i, b, q: c.get_project(i[0])),
    ("PATCH", r"projects/(\d+)", lambda c, i, b, q: c.update_project(i[0], b)),
    ("DELETE", r"projects/(\d+)", lambda c, i, b, q: c.delete_project(i[0])),
    ("GET", r"projects/(\d+)/repositories", lambda c, i, b, q: c.list_repositories(i[0], q)),
    ("POST", r"projects/(\d+)/repositories", lambda c, i, b, q: c.create_repository(i[0], b)),
    ("GET", r"repositories/(\d+)", lambda c, i, b, q: c.get_repository(i[0])),
    ("PATCH", r"repositories/(\d+)", lambda c, i, b, q: c.update_repository(i[0], b)),
    ("GET", r"requirements", lambda c, i, b, q: c.list_requirements(q)),
    ("GET", r"requirements/(\d+)", lambda c, i, b, q: c.get_requirement(i[0])),
    ("GET", r"requirements/(\d+)/progress", lambda c, i, b, q: c.progress(i[0])),
    ("GET", r"requirements/(\d+)/tasks", lambda c, i, b, q: c.tasks(i[0])),
    ("POST", r"requirements/(\d+)/tasks", lambda c, i, b, q: c.create_task(i[0], b)),
    ("GET", r"tasks/(\d+)", lambda c, i, b, q: c.get_task(i[0])),
    ("PATCH", r"tasks/(\d+)", lambda c, i, b, q: c.update_task(i[0], b)),
    ("POST", r"tasks/(\d+)/status", lambda c, i, b, q: c.set_task_status(i[0], b)),
    ("POST", r"tasks/(\d+)/dependencies", lambda c, i, b, q: c.add_dependency(i[0], b)),
    ("DELETE", r"tasks/(\d+)/dependencies/(\d+)", lambda c, i, b, q: c.remove_dependency(i[0], i[1])),
    ("POST", r"tasks/(\d+)/assignment", lambda c, i, b, q: c.assign(i[0], str(b.get("agent_key", "")), str(b.get("reason", "")))),
    ("DELETE", r"tasks/(\d+)/assignment", lambda c, i, b, q: c.release(i[0])),
    ("GET", r"tasks/(\d+)/executions", lambda c, i, b, q: c.executions(i[0])),
    ("GET", r"approvals", lambda c, i, b, q: c.list_approvals(q)),
    ("GET", r"approvals/(\d+)", lambda c, i, b, q: c.approval(i[0])),
]
_COMPILED = [(m, re.compile(p + "$"), h) for m, p, h in ROUTES]


def resolve(method: str, path: str) -> tuple[Handler, list[int]] | None:
    for m, rx, h in _COMPILED:
        if m == method.upper() and (hit := rx.match(path)):
            return h, [int(g) for g in hit.groups()]
    return None


def clean_query(raw: dict[str, str]) -> dict[str, str]:
    """Only plain filter keys and short values reach Laravel; the institute can never be chosen from here."""
    out: dict[str, str] = {}
    for k, v in raw.items():
        if k in {"sub_institute_id", "institute_id", "tenant_id"}:
            raise HTTPException(422, "The institute comes from your session and cannot be chosen.")
        if not _QUERY_KEY.match(k) or len(v) > 100:
            raise HTTPException(422, f"Unsupported filter '{k[:40]}'.")
        out[k] = v
    return out


def register(app: FastAPI, svc: TaskService, caller) -> None:
    @app.api_route("/backend/{path:path}", methods=["GET", "POST", "PATCH", "DELETE"])
    async def backend(path: str, request: Request, c: Caller = Depends(caller)):
        found = resolve(request.method, path.strip("/"))
        if not found:
            raise HTTPException(404, "Not found.")
        handler, ids = found

        body: dict = {}
        if request.method in ("POST", "PATCH"):
            raw = await request.body()
            if len(raw) > MAX_BODY_BYTES:
                raise HTTPException(413, "Request too large.")
            if raw:
                try:
                    body = json.loads(raw)
                except ValueError:
                    raise HTTPException(422, "The body must be JSON.")
                if not isinstance(body, dict):
                    raise HTTPException(422, "The body must be a JSON object.")
                for k in ("sub_institute_id", "institute_id", "tenant_id"):
                    if k in body:
                        raise HTTPException(422, "The institute comes from your session and cannot be set in the body.")
        query = clean_query(dict(request.query_params))

        client = svc.client_for(c)
        try:
            return await handler(client, ids, body, query)
        finally:
            await client.aclose()
