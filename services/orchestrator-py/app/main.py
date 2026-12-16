from __future__ import annotations

import asyncio
import time
import uuid
import re
from contextlib import asynccontextmanager
from typing import Annotated, Literal

import httpx
from fastapi import Depends, FastAPI, Header, HTTPException, Query, Request
from fastapi.responses import JSONResponse
from pydantic import BaseModel, ConfigDict, Field

from . import backend_api
from .auth import AuthError, read_claims, verify_claims
from .config import Settings, get_settings
from .laravel import ApiError, TransientError
from .logging_setup import log, setup_logging
from .registry import Product
from .router import AgentRouter, RoutingError
from . import tool_runs
from .service import Caller, ConflictError, RateLimited, TaskService
from .tool_runs import ToolRunService


# ------------------------------------------------------------------------------------------------------ request contracts
class Input(BaseModel):
    model_config = ConfigDict(extra="forbid")
    project_id: int = Field(gt=0)
    repository_id: int | None = Field(default=None, gt=0)
    title: str = Field(min_length=1, max_length=200)
    body: str = Field(min_length=5, max_length=4000)  # untrusted text; Laravel's analyst treats it as data
    type: Literal["functional", "technical"] = "functional"
    priority: int = Field(default=3, ge=1, le=4)


class ExecutionPolicy(BaseModel):
    model_config = ConfigDict(extra="forbid")
    max_retries: int = Field(default=2, ge=0, le=3)


class TaskRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")
    task_id: str | None = Field(default=None, pattern=r"^[A-Za-z0-9_-]{1,64}$")
    tenant_id: str | None = Field(default=None, max_length=32)  # optional echo; must equal the caller's own institute
    product: Product
    task_type: Literal["development_requirement"]
    input: Input
    execution_policy: ExecutionPolicy = ExecutionPolicy()


class Clarifications(BaseModel):
    answers: list[Annotated[str, Field(min_length=1, max_length=1000)]] = Field(min_length=1, max_length=5)


class Decision(BaseModel):
    decision: Literal["approve", "reject"]
    # Required: a decision names the approvals it covers. Omitting it used to decide every pending approval of the task at once.
    approval_ids: list[int] = Field(min_length=1, max_length=50)
    note: str | None = Field(default=None, max_length=300)


class RouteRequest(BaseModel):
    capability: str
    product: Product
    unavailable: list[str] = []


def create_app(settings: Settings | None = None, transport: httpx.AsyncBaseTransport | None = None) -> FastAPI:
    settings = settings or get_settings()
    setup_logging(settings.log_level)
    svc = TaskService(settings, transport)
    runs = ToolRunService(svc, transport)

    @asynccontextmanager
    async def lifespan(_: FastAPI):
        await svc.start()
        await runs.setup()
        yield
        for t in runs.live.values():
            t.cancel()  # the checkpoint survives; POST /mcp/runs/{id}/resume continues it
        await asyncio.gather(*runs.live.values(), return_exceptions=True)
        await svc.stop()

    app = FastAPI(title=settings.service_name, version=settings.service_version, lifespan=lifespan)
    app.state.svc = svc

    @app.middleware("http")
    async def access_log(request: Request, call_next):
        rid, t0 = request.headers.get("x-request-id") or uuid.uuid4().hex[:12], time.monotonic()
        response = await call_next(request)
        response.headers["X-Request-Id"] = rid
        log("request", method=request.method, path=request.url.path, status=response.status_code, ms=int((time.monotonic() - t0) * 1000), request_id=rid)
        return response

    # ---------------------------------------------------------------------------------------------------- errors
    @app.exception_handler(ApiError)
    async def _api_error(_: Request, e: ApiError):
        return JSONResponse({"detail": e.message}, status_code=e.status if e.status in (401, 403, 404, 409, 422) else 502)

    @app.exception_handler(TransientError)
    async def _transient(_: Request, e: TransientError):
        return JSONResponse({"detail": "The backend is not reachable right now."}, status_code=502)

    @app.exception_handler(ConflictError)
    async def _conflict(_: Request, e: ConflictError):
        return JSONResponse({"detail": str(e)}, status_code=409)

    @app.exception_handler(RateLimited)
    async def _limited(_: Request, e: RateLimited):
        return JSONResponse({"detail": "Too many requests; slow down."}, status_code=429, headers={"Retry-After": "60"})

    # ---------------------------------------------------------------------------------------------------- auth
    def identify(authorization: str | None, x_mcp_institute_id: str | None, x_backend_environment: str | None, *, require_verified: bool = False) -> Caller:
        m = re.fullmatch(r"Bearer\s+(\S+)", authorization or "")
        if not m:
            raise HTTPException(401, "A bearer token is required.")
        if require_verified and not settings.jwt_secret:
            # These routes never ask Laravel to re-check the token, so unverified claims would be forgeable authority.
            raise HTTPException(503, "Token signature verification is not configured for this route (JWT_SECRET).")
        try:
            if settings.jwt_secret:
                claims = verify_claims(
                    m.group(1), settings.jwt_secret, settings.jwt_algorithm, settings.jwt_issuer,
                    settings.jwt_audience, settings.jwt_leeway_seconds,
                )
            else:
                claims = read_claims(m.group(1))
        except AuthError as e:
            raise HTTPException(e.status, e.message)
        if x_mcp_institute_id and x_mcp_institute_id.strip() != claims.institute_id:
            # Never used as authority: the institute is the token's. A different claim from the client is refused outright.
            raise HTTPException(403, "The requested institute is not the institute of the authenticated user.")
        try:
            env = svc.environment_for(x_backend_environment)
        except ValueError as e:
            raise HTTPException(422, f"{e} Known: {', '.join(settings.backend_environments)}.")
        c = Caller(m.group(1), claims.institute_id, claims.user_id, env)
        svc.rate_limit(c.institute_id)
        return c

    async def caller(
        request: Request,
        authorization: Annotated[str | None, Header()] = None,
        x_mcp_institute_id: Annotated[str | None, Header()] = None,
        x_backend_environment: Annotated[str | None, Header()] = None,
    ) -> Caller:
        c = identify(authorization, x_mcp_institute_id, x_backend_environment)
        await svc.verify_caller(c, fresh=request.method != "GET")  # ApiError 401/403 when the backend refuses the token
        return c

    async def mcp_caller(
        authorization: Annotated[str | None, Header()] = None,
        x_mcp_institute_id: Annotated[str | None, Header()] = None,
        x_backend_environment: Annotated[str | None, Header()] = None,
    ) -> Caller:
        """Identity for MCP routes. Reads of run lists/results never reach Laravel, so the signature is verified HERE (JWT_SECRET; refused
        with 503 when unset). Writes are still validated again by the MCP server on every call (McpAuth + role and allow-list checks)."""
        return identify(authorization, x_mcp_institute_id, x_backend_environment, require_verified=True)

    async def own_task(task_id: str, c: Caller = Depends(caller)) -> str:
        sub = await svc.submission(task_id)
        if not sub or sub["tenant_id"] != c.institute_id:
            raise HTTPException(404, "Task not found.")  # another institute's task is a plain 404
        return task_id

    # ---------------------------------------------------------------------------------------------------- health
    @app.get("/health")
    async def health():
        return {"status": "ok", "service": settings.service_name, "version": settings.service_version}

    @app.get("/health/ready")
    async def ready():
        db = await svc.ready()
        env = settings.active_environment
        try:
            async with httpx.AsyncClient(timeout=3, transport=transport) as h:
                await h.get(settings.backend_environments[env])
            backend = "reachable"
        except httpx.HTTPError:
            backend = "unreachable"
        return JSONResponse({"status": "ready" if db else "not_ready", "checkpoint_store": "ok" if db else "down", "environment": env, "backend": backend}, status_code=200 if db else 503)

    # ---------------------------------------------------------------------------------------------------- reference calls
    backend_api.register(app, svc, caller)
    tool_runs.register(app, runs, mcp_caller)
    app.state.tool_runs = runs

    # ---------------------------------------------------------------------------------------------------- registry and router
    @app.get("/agents")
    async def agents(sync: bool = False, c: Caller = Depends(caller)):
        """The registry for this institute. ``sync=true`` (or the first call) discovers it from the backend; it is stored."""
        reg = svc.registry_for(c)
        if sync or not reg.list():
            return await svc.sync_registry(c)
        return [a.model_dump() for a in reg.list()]

    @app.get("/agents/{agent_key}")
    async def agent(agent_key: str, c: Caller = Depends(caller)):
        a = svc.registry_for(c).get(agent_key)
        if not a:
            raise HTTPException(404, "Agent not found.")
        return a.model_dump()

    @app.post("/agents/route")
    async def dry_run_route(req: RouteRequest, c: Caller = Depends(caller)):
        reg = svc.registry_for(c)
        if not reg.list():
            await svc.sync_registry(c)
        try:
            r = AgentRouter(reg).route(req.capability, req.product, unavailable=req.unavailable)
        except RoutingError as e:
            raise HTTPException(422, e.reason)
        return {"capability": r.capability, "agent_key": r.agent.agent_key, "version": r.agent.version, "considered": r.considered}

    # ---------------------------------------------------------------------------------------------------- tasks
    @app.post("/tasks", status_code=202)
    async def submit(req: TaskRequest, c: Caller = Depends(caller)):
        if req.tenant_id is not None and req.tenant_id != c.institute_id:
            raise HTTPException(403, "tenant_id does not match the institute of the authenticated user.")
        view, _created = await svc.submit(req.model_dump(), c)
        return view

    @app.get("/tasks")
    async def list_tasks(status: str | None = None, limit: int = Query(20, ge=1, le=100), offset: int = Query(0, ge=0), c: Caller = Depends(caller)):
        return await svc.list(c.institute_id, status, limit, offset)

    @app.get("/tasks/{task_id}")
    async def status(task_id: str = Depends(own_task)):
        return await svc.view(task_id)

    @app.get("/tasks/{task_id}/result")
    async def result(task_id: str = Depends(own_task)):
        v = await svc.view(task_id)
        if v["status"] == "completed":
            return {"task_id": task_id, "status": "completed", "result": await svc.result(task_id)}
        if v["status"] in ("failed", "rejected", "cancelled"):
            return {"task_id": task_id, "status": v["status"], "result": None, "error": v["error"]}
        raise HTTPException(409, f"The task is {v['status']}; there is no result yet.")

    @app.post("/tasks/{task_id}/clarifications", status_code=202)
    async def clarifications(body: Clarifications, task_id: str = Depends(own_task), c: Caller = Depends(caller)):
        v = await svc.view(task_id)
        if v["status"] != "awaiting_clarification":
            raise HTTPException(409, "This task is not waiting for clarification.")
        if len(body.answers) != len(v["pending"]["questions"]):
            raise HTTPException(422, f"Answer each of the {len(v['pending']['questions'])} question(s).")
        await svc.resume(task_id, body.answers, c)
        return await svc.view(task_id)

    @app.post("/tasks/{task_id}/decision", status_code=202)
    async def decision(body: Decision, task_id: str = Depends(own_task), c: Caller = Depends(caller)):
        v = await svc.view(task_id)
        if v["status"] != "awaiting_approval":
            raise HTTPException(409, "This task is not waiting for approval.")
        waiting = {str(a["id"]) for a in v["pending"]["approvals"]}
        chosen = {str(i) for i in body.approval_ids}
        if not chosen or not chosen <= waiting:
            raise HTTPException(422, "approval_ids must be among the approvals waiting for a decision.")
        await svc.resume(task_id, {"decisions": {i: {"decision": body.decision, "note": body.note} for i in chosen}, "by": c.user_id}, c)
        return await svc.view(task_id)

    @app.post("/tasks/{task_id}/resume", status_code=202)
    async def resume(task_id: str = Depends(own_task), c: Caller = Depends(caller)):
        v = await svc.view(task_id)
        if v["status"] != "interrupted":
            raise HTTPException(409, f"The task is {v['status']}; only an interrupted task can be resumed.")
        await svc.resume(task_id, None, c)
        return await svc.view(task_id)

    @app.post("/tasks/{task_id}/cancel")
    async def cancel(task_id: str = Depends(own_task), c: Caller = Depends(caller)):
        return await svc.cancel(task_id, c)

    return app


def app_factory() -> FastAPI:  # uvicorn --factory app.main:app_factory
    return create_app()
