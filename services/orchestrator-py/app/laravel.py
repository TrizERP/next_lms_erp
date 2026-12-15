"""Client for the Autonomous Development API (``{BASE}/api/ai/autonomous-dev``), exactly as the reference document describes it.

Every call carries the *caller's* bearer token and institute header, so Laravel decides who may do what. The token lives only in
this object (one per request); it is never written to a checkpoint, a log line or an error message.
"""
from __future__ import annotations

import re
from typing import Any

import httpx

_BEARER = re.compile(r"Bearer\s+[A-Za-z0-9._~+/=-]+", re.I)


def scrub(text: Any) -> str:
    return _BEARER.sub("Bearer ***", str(text or ""))[:400]


class ApiError(Exception):
    """Laravel refused the call and retrying will not change that (401/403/404/409/422...)."""

    def __init__(self, status: int, message: str, errors: dict | None = None):
        super().__init__(f"{status}: {message}")
        self.status = status
        self.message = message
        self.errors = errors


class TransientError(Exception):
    """A failure that may pass: 5xx, 429, a timeout, a dropped connection, or another run holding the requirement."""


class AutonomousDevClient:
    def __init__(
        self,
        base_url: str,
        bearer: str,
        institute_id: str | None = None,
        timeout: float = 60.0,
        run_timeout: float = 1900.0,
        transport: httpx.AsyncBaseTransport | None = None,
    ):
        headers = {"Authorization": f"Bearer {bearer}", "Accept": "application/json", "Content-Type": "application/json"}
        if institute_id:
            headers["X-MCP-Institute-Id"] = str(institute_id)
        self._http = httpx.AsyncClient(base_url=base_url.rstrip("/"), headers=headers, timeout=timeout, transport=transport)
        self._run_timeout = run_timeout

    async def aclose(self) -> None:
        await self._http.aclose()

    async def _call(self, method: str, path: str, body: dict | None = None, long: bool = False, params: dict | None = None) -> Any:
        try:
            res = await self._http.request(method, path, json=body, params=params or None, timeout=self._run_timeout if long else httpx.USE_CLIENT_DEFAULT)
        except httpx.HTTPError as e:  # timeouts, refused or dropped connections
            raise TransientError(f"Autonomous Development API unreachable ({type(e).__name__}).") from None

        try:
            payload = res.json()
        except ValueError:
            payload = {}
        message = scrub(payload.get("message") if isinstance(payload, dict) else "") or f"HTTP {res.status_code}"

        if res.status_code >= 500 or res.status_code == 429:
            raise TransientError(f"{res.status_code}: {message}")
        if res.status_code == 409 and "already being worked on" in message:
            raise TransientError(f"409: {message}")
        if res.status_code >= 400 or not (isinstance(payload, dict) and payload.get("success")):
            raise ApiError(res.status_code, message, payload.get("errors") if isinstance(payload, dict) else None)
        return payload.get("data")

    # -- contract and agents (1-2)
    async def workflow(self) -> dict:
        return await self._call("GET", "/workflow")

    async def agents(self) -> list[dict]:
        return await self._call("GET", "/agents")

    # -- requirements and the workflow (12, 14-19)
    async def create_requirement(self, project_id: int, req: dict) -> dict:
        return await self._call("POST", f"/projects/{int(project_id)}/requirements", req)

    async def get_requirement(self, requirement_id: int) -> dict:
        return await self._call("GET", f"/requirements/{int(requirement_id)}")

    async def clarify(self, requirement_id: int, answers: list[str]) -> dict:
        return await self._call("POST", f"/requirements/{int(requirement_id)}/clarifications", {"answers": answers})

    async def start(self, requirement_id: int) -> dict:
        return await self._call("POST", f"/requirements/{int(requirement_id)}/start", long=True)

    async def advance(self, requirement_id: int) -> dict:
        return await self._call("POST", f"/requirements/{int(requirement_id)}/advance", long=True)

    async def progress(self, requirement_id: int) -> dict:
        return await self._call("GET", f"/requirements/{int(requirement_id)}/progress")

    async def cancel(self, requirement_id: int) -> dict:
        return await self._call("POST", f"/requirements/{int(requirement_id)}/cancel")

    # -- tasks, assignments and executions (20, 27, 29)
    async def tasks(self, requirement_id: int) -> list[dict]:
        return await self._call("GET", f"/requirements/{int(requirement_id)}/tasks")

    async def assign(self, task_id: int, agent_key: str, reason: str) -> dict:
        return await self._call("POST", f"/tasks/{int(task_id)}/assignment", {"agent_key": agent_key, "reason": reason[:300]})

    async def executions(self, task_id: int) -> list[dict]:
        return await self._call("GET", f"/tasks/{int(task_id)}/executions")

    # -- approvals (31-32)
    async def approval(self, approval_id: int) -> dict:
        return await self._call("GET", f"/approvals/{int(approval_id)}")

    async def decide(self, approval_id: int, decision: str, note: str | None = None) -> dict:
        body: dict[str, Any] = {"decision": decision}
        if note:
            body["note"] = note[:300]
        return await self._call("POST", f"/approvals/{int(approval_id)}/decision", body)

    # -- the remaining calls of the reference (every route of the document is wrapped; paths are the document's, unchanged).
    # Projects (3-7) and repositories (8-9, 11-12)
    async def list_projects(self, params: dict | None = None) -> Any:
        return await self._call("GET", "/projects", params=params)

    async def create_project(self, body: dict) -> Any:
        return await self._call("POST", "/projects", body)

    async def get_project(self, project_id: int) -> Any:
        return await self._call("GET", f"/projects/{int(project_id)}")

    async def update_project(self, project_id: int, body: dict) -> Any:
        return await self._call("PATCH", f"/projects/{int(project_id)}", body)

    async def delete_project(self, project_id: int) -> Any:
        return await self._call("DELETE", f"/projects/{int(project_id)}")

    async def list_repositories(self, project_id: int, params: dict | None = None) -> Any:
        return await self._call("GET", f"/projects/{int(project_id)}/repositories", params=params)

    async def create_repository(self, project_id: int, body: dict) -> Any:
        return await self._call("POST", f"/projects/{int(project_id)}/repositories", body)

    async def get_repository(self, repository_id: int) -> Any:
        return await self._call("GET", f"/repositories/{int(repository_id)}")

    async def update_repository(self, repository_id: int, body: dict) -> Any:
        return await self._call("PATCH", f"/repositories/{int(repository_id)}", body)

    # Requirements list (13) and task management (21-26, 28)
    async def list_requirements(self, params: dict | None = None) -> Any:
        return await self._call("GET", "/requirements", params=params)

    async def create_task(self, requirement_id: int, body: dict) -> Any:
        return await self._call("POST", f"/requirements/{int(requirement_id)}/tasks", body)

    async def get_task(self, task_id: int) -> Any:
        return await self._call("GET", f"/tasks/{int(task_id)}")

    async def update_task(self, task_id: int, body: dict) -> Any:
        return await self._call("PATCH", f"/tasks/{int(task_id)}", body)

    async def set_task_status(self, task_id: int, body: dict) -> Any:
        return await self._call("POST", f"/tasks/{int(task_id)}/status", body)

    async def add_dependency(self, task_id: int, body: dict) -> Any:
        return await self._call("POST", f"/tasks/{int(task_id)}/dependencies", body)

    async def remove_dependency(self, task_id: int, depends_on: int) -> Any:
        return await self._call("DELETE", f"/tasks/{int(task_id)}/dependencies/{int(depends_on)}")

    async def release(self, task_id: int) -> Any:
        return await self._call("DELETE", f"/tasks/{int(task_id)}/assignment")

    # Approvals list (30)
    async def list_approvals(self, params: dict | None = None) -> Any:
        return await self._call("GET", "/approvals", params=params)
