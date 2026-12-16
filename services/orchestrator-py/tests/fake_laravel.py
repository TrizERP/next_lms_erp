"""TEST DOUBLE ONLY (never imported by the service). An in-process stand-in for the Autonomous Development API, built from the reference document's contract (status codes, envelope,
phases, approval gates). It exists so the sample workflow and the tests run without touching a real database or model.
Only the language model is "scripted": the analyst's plan is canned. Not used by the service itself."""
from __future__ import annotations

import asyncio
import base64
import json
import re
import time

import httpx

ALL_AGENTS = ["dev_manager", "dev_requirement_analyst", "dev_code_development", "dev_testing", "dev_code_review", "dev_github_integration"]
DEFAULT_AGENT = {"analysis": "dev_requirement_analyst", "coding": "dev_code_development", "testing": "dev_testing", "review": "dev_code_review", "integration": "dev_github_integration"}


TEST_JWT_SECRET = "unit-test-only-secret-not-a-credential"  # a fixture; production secrets come from the environment only
SIGNATURE = None  # kept for imports: the default signature is now a real HS256 HMAC over header.payload


def sign(signing_input: str, secret: str = TEST_JWT_SECRET) -> str:
    import hashlib
    import hmac
    return base64.urlsafe_b64encode(hmac.new(secret.encode(), signing_input.encode(), hashlib.sha256).digest()).rstrip(b"=").decode()


def valid_signature(token: str) -> bool:
    parts = token.split(".")
    return len(parts) == 3 and parts[2] == sign(f"{parts[0]}.{parts[1]}")


def make_token(user: int = 7, institute: str = "259", admin: int = 1, exp_in: int = 3600, signature: str | None = None, student: bool = False, **extra) -> str:
    """A JWT-shaped string for tests against the test double. It is only ever accepted by tests/fake_laravel.py."""
    enc = lambda d: base64.urlsafe_b64encode(json.dumps(d).encode()).rstrip(b"=").decode()
    payload = {"id": user, "sub_institute_id": institute, "is_admin": admin, "exp": int(time.time()) + exp_in}
    if student:
        payload["is_student"] = True
    payload.update(extra)
    signing_input = f"{enc({'typ': 'JWT', 'alg': 'HS256'})}.{enc(payload)}"
    return f"{signing_input}.{signature if signature is not None else sign(signing_input)}"


class FakeAutonomousDev:
    def __init__(self, institute: str = "", unavailable: list[str] | None = None):
        self.institute = institute
        self.unavailable = unavailable or []
        self.requirements: dict[int, dict] = {}
        self.tasks: dict[int, dict] = {}
        self.approvals: dict[int, dict] = {}
        self.calls: list[str] = []
        self.seen_headers: list[dict] = []
        self.revoked = False  # simulates a session that ends while a run is in progress
        self.institute_of_last_call = ""
        self.fail_next: dict[str, int] = {}  # "POST /advance" -> number of 503s to return first
        self.projects = {1}
        self.hold: asyncio.Event | None = None  # when set, POST advance waits on it (simulates a long run)

    # -- helpers
    def _ok(self, data, status=200, message="OK"):
        return httpx.Response(status, json={"success": True, "message": message, "data": data, "errors": None})

    def _err(self, status, message, errors=None):
        return httpx.Response(status, json={"success": False, "message": message, "data": None, "errors": errors})

    def _approval(self, kind, subject_id, summary):
        aid = len(self.approvals) + 1
        self.approvals[aid] = {"id": aid, "subject_type": kind, "subject_id": subject_id, "kind": kind, "status": "pending", "summary": summary}
        return aid

    def _pending(self, rid):
        out = []
        for a in self.approvals.values():
            if a["status"] != "pending":
                continue
            owner = a["subject_id"] if a["kind"] == "task_plan" else self.tasks[a["subject_id"]]["requirement_id"]
            if owner == rid:
                out.append({k: a[k] for k in ("id", "subject_type", "subject_id", "kind", "summary")})
        return out

    def _progress(self, rid):
        r = self.requirements[rid]
        tasks = [t for t in self.tasks.values() if t["requirement_id"] == rid]
        by = {}
        for t in tasks:
            by[t["status"]] = by.get(t["status"], 0) + 1
        pending = self._pending(rid)
        stuck = [{"reference": t["reference"], "title": t["title"], "status": "blocked", "reason": "A person rejected the task."} for t in tasks if t["status"] == "blocked"]
        phase = {"needs_clarification": "awaiting_clarification", "rejected": "plan_rejected", "done": "done", "cancelled": "cancelled", "draft": "draft"}.get(r["status"])
        if not phase and stuck:
            phase = "blocked"
        if not phase:
            phase = "awaiting_approval" if any(p["kind"] == "task" for p in pending) else "awaiting_plan_approval" if pending else "executing"
        return {
            "requirement": {"id": rid, "reference": r["reference"], "title": r["title"], "status": r["status"]},
            "phase": phase, "questions": r.get("questions", []), "tasks": {"total": len(tasks), "by_status": by},
            "pending_approvals": pending, "startable": [], "stuck": stuck,
        }

    def _task_view(self, t):
        deps = [d for d in t["depends_on"]]
        assigned = t.get("agent")
        return {**{k: t[k] for k in ("id", "requirement_id", "reference", "title", "task_type", "status", "requires_approval", "approval_status")},
                "depends_on": deps, "assignment": {"agent_key": assigned} if assigned and t["status"] != "completed" else None, "subtasks": []}

    # -- the transport handler
    async def handle(self, request: httpx.Request) -> httpx.Response:
        path = request.url.path.split("/autonomous-dev", 1)[-1]
        method = request.method
        self.calls.append(f"{method} {path}")
        body = json.loads(request.content) if request.content else {}

        auth = request.headers.get("authorization", "")
        if not auth.startswith("Bearer "):
            return self._err(401, "MCP authentication token is required.")
        token = auth[7:].split(".")
        try:
            claims = json.loads(base64.urlsafe_b64decode(token[1] + "=" * (-len(token[1]) % 4)))
        except Exception:
            return self._err(401, "MCP authentication token is invalid or expired.")
        if self.revoked or not valid_signature(auth[7:]) or claims.get("exp", 0) <= time.time():
            return self._err(401, "MCP authentication token is invalid or expired.")
        self.seen_headers.append(dict(request.headers))
        # Laravel's guard: administrators only (is_admin >= 1), never a student.
        if claims.get("is_student") or int(claims.get("is_admin") or 0) < 1:
            return self._err(403, "Autonomous Development is for administrators only.")
        self.institute_of_last_call = str(claims["sub_institute_id"]).split(",")[0]
        for key, left in list(self.fail_next.items()):
            if left > 0 and key == f"{method} {re.sub(r'/[0-9]+', '', path)}":
                self.fail_next[key] -= 1
                return self._err(503, "The request could not be completed.")

        if path == "/workflow":
            return self._ok(CONTRACT)
        if path == "/agents":
            return self._ok([{"agent_key": k, "registered": k not in self.unavailable, "available": k not in self.unavailable} for k in ALL_AGENTS])

        if m := re.fullmatch(r"/projects/(\d+)/requirements", path):
            if int(m[1]) not in self.projects:
                return self._err(404, "The project was not found.")
            if len(body.get("body", "")) < 5:
                return self._err(422, "The request was not valid.", {"body": ["The body must be at least 5 characters."]})
            rid = len(self.requirements) + 1
            self.requirements[rid] = {"id": rid, "reference": f"REQ-2026-{rid:04d}", "title": body["title"], "body": body["body"], "status": "draft", "analysed": False}
            return self._ok(self.requirements[rid], 201)

        if m := re.fullmatch(r"/requirements/(\d+)(?:/(\w+))?", path):
            rid, action = int(m[1]), m[2]
            r = self.requirements.get(rid)
            if not r:
                return self._err(404, "The requirement was not found.")
            if (method, action) == ("GET", None):
                return self._ok(r)
            if (method, action) == ("GET", "progress"):
                return self._ok(self._progress(rid))
            if (method, action) == ("GET", "tasks"):
                return self._ok([self._task_view(t) for t in self.tasks.values() if t["requirement_id"] == rid])
            if (method, action) == ("POST", "start"):
                if r["status"] not in ("draft", "needs_clarification", "analysed", "rejected"):
                    return self._err(409, f"Requirement {r['reference']} is {r['status']}; continue its run instead of starting a new one.")
                if "TBD" in r["body"] and not r.get("answers"):
                    r.update(status="needs_clarification", questions=["Which report formats are needed?", "Who can view the reports?"])
                else:
                    self._plan(r)
                return self._ok({"run": {"status": "awaiting_approval"}, "progress": self._progress(rid)})
            if (method, action) == ("POST", "clarifications"):
                if r["status"] != "needs_clarification":
                    return self._err(409, "This requirement is not waiting for clarification.")
                if len(body["answers"]) != len(r["questions"]):
                    return self._err(422, f"Answer each of the {len(r['questions'])} question(s).")
                r["answers"] = body["answers"]
                return self._ok(self._progress(rid))
            if (method, action) == ("POST", "advance"):
                if self.hold:
                    await self.hold.wait()
                return self._advance(r)
            if (method, action) == ("POST", "cancel"):
                if r["status"] in ("done", "cancelled"):
                    return self._err(409, f"Requirement {r['reference']} is already {r['status']}.")
                r["status"] = "cancelled"
                for a in self.approvals.values():
                    if a["status"] == "pending":
                        a["status"] = "rejected"
                return self._ok(r)

        if m := re.fullmatch(r"/tasks/(\d+)/assignment", path) and method == "POST":
            t = self.tasks[int(re.search(r"\d+", path)[0])]
            t["agent"] = body["agent_key"]
            return self._ok({"task_id": t["id"], "agent_key": body["agent_key"]}, 201)
        if m := re.fullmatch(r"/tasks/(\d+)/executions", path):
            t = self.tasks[int(m[1])]
            return self._ok([{"agent_key": t.get("agent"), "attempt": 1, "status": "completed", "duration_ms": 120, "safe_error": None, "output": {"summary": f"{t['task_type']} finished"}}])
        if m := re.fullmatch(r"/approvals/(\d+)(?:/decision)?", path):
            a = self.approvals.get(int(m[1]))
            if not a:
                return self._err(404, "The approval was not found.")
            if method == "GET":
                return self._ok(a)
            if a["status"] != "pending":
                return self._err(409, f"This approval was already {a['status']}.")
            a["status"] = "approved" if body["decision"] == "approve" else "rejected"
            if a["kind"] == "task_plan":
                self.requirements[a["subject_id"]]["status"] = "approved" if a["status"] == "approved" else "rejected"
            else:
                self.tasks[a["subject_id"]]["approval_status"] = a["status"]
                if a["status"] == "rejected":
                    self.tasks[a["subject_id"]]["status"] = "blocked"
            return self._ok(a)
        return self._err(404, "Not found.")

    def _plan(self, r):
        rid = r["id"]
        r["status"] = "awaiting_approval"
        r["plan"] = [
            {"title": "Add multiply and divide", "task_type": "coding", "files": ["src/Calculator.php", "composer.json"], "depends_on": []},
            {"title": "Run the tests", "task_type": "testing", "files": [], "depends_on": [0]},
            {"title": "Review the change", "task_type": "review", "files": [], "depends_on": [1]},
        ]
        self._approval("task_plan", rid, f"Approve the plan for {r['reference']}: 3 task(s).")

    def _advance(self, r):
        rid = r["id"]
        if r["status"] in ("done", "cancelled"):
            return self._err(409, f"Requirement {r['reference']} is {r['status']}; there is nothing left to run.")
        if r["status"] == "needs_clarification" and r.get("answers"):
            self._plan(r)
        elif r["status"] == "approved" and not any(t["requirement_id"] == rid for t in self.tasks.values()):
            ids = []
            for i, p in enumerate(r["plan"]):
                tid = len(self.tasks) + 1
                ids.append(tid)
                self.tasks[tid] = {"id": tid, "requirement_id": rid, "reference": f"TSK-2026-{tid:04d}", "title": p["title"], "task_type": p["task_type"], "status": "assigned",
                                   "requires_approval": "composer.json" in p["files"], "approval_status": None, "depends_on": [ids[d] for d in p["depends_on"]], "agent": DEFAULT_AGENT[p["task_type"]]}
            r["status"] = "in_progress"
        if r["status"] in ("approved", "in_progress"):
            for t in sorted(self.tasks.values(), key=lambda t: t["id"]):
                if t["requirement_id"] != rid or t["status"] == "completed":
                    continue
                if any(self.tasks[d]["status"] != "completed" for d in t["depends_on"]):
                    break
                if t["requires_approval"] and t["approval_status"] != "approved":
                    if t["approval_status"] is None:
                        t["approval_status"] = "pending"
                        t["status"] = "awaiting_approval"
                        self._approval("task", t["id"], f"Run {t['reference']}: it changes sensitive files: composer.json")
                    break
                t["status"] = "completed"
            if all(t["status"] == "completed" for t in self.tasks.values() if t["requirement_id"] == rid):
                r["status"] = "done"
        return self._ok({"run": {"status": "completed"}, "progress": self._progress(rid)})


CONTRACT = {
    "version": "1.0",
    "graph": {
        "planning": {"nodes": [{"id": "intake", "agent_key": "dev_manager"}, {"id": "analyse", "agent_key": "dev_requirement_analyst"}, {"id": "delegate", "agent_key": "dev_manager"}], "edges": []},
        "execution": {"agent_by_task_type": DEFAULT_AGENT},
    },
    "agents": {
        "dev_manager": {"role": "manager", "name": "Development Manager Agent", "purpose": "Delegates tasks."},
        "dev_requirement_analyst": {"role": "analyst", "name": "Requirement Analyst Agent", "purpose": "Analyses requirements."},
        "dev_code_development": {"role": "coding", "name": "Code Development Agent", "purpose": "Writes code."},
        "dev_testing": {"role": "testing", "name": "Testing Agent", "purpose": "Runs tests."},
        "dev_code_review": {"role": "review", "name": "Code Review Agent", "purpose": "Reviews changes."},
        "dev_github_integration": {"role": "integration", "name": "GitHub Integration Agent", "purpose": "Records a PR."},
    },
}


def fake_transport(fake: FakeAutonomousDev) -> httpx.MockTransport:
    return httpx.MockTransport(fake.handle)
