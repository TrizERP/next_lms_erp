import asyncio
import sqlite3

import httpx
import pytest

from app.config import Settings
from tests.fake_laravel import FakeAutonomousDev, fake_transport, make_token
from app.main import create_app

TOKEN = make_token(user=7, institute="259")
H = {"Authorization": f"Bearer {TOKEN}"}  # the logged-in administrator of institute 259; no institute header is needed or trusted


def as_user(**kw):
    return {"Authorization": f"Bearer {make_token(**kw)}"}


def body(**over):
    b = {"task_id": "T1", "product": "k12", "task_type": "development_requirement", 
         "input": {"project_id": 1, "title": "Arithmetic", "body": "Add multiply and divide to the calculator."}}
    b.update(over)
    return b


class Harness:
    def __init__(self, tmp_path, fake=None, **settings):
        self.fake = fake or FakeAutonomousDev(institute="259,260")
        self.settings = Settings(sqlite_path=str(tmp_path / "cp.sqlite"), retry_backoff_seconds=0, backend_environments={"local": "http://local.test", "live": "https://live.test"}, backend_env="local", **settings)

    async def __aenter__(self):
        self.app = create_app(self.settings, transport=fake_transport(self.fake))
        self.ctx = self.app.router.lifespan_context(self.app)
        await self.ctx.__aenter__()
        self.http = httpx.AsyncClient(transport=httpx.ASGITransport(app=self.app), base_url="http://svc")
        return self

    async def __aexit__(self, *a):
        await self.http.aclose()
        await self.ctx.__aexit__(*a)

    async def until(self, want, task="T1", headers=H):
        for _ in range(200):
            v = (await self.http.get(f"/tasks/{task}", headers=headers)).json()
            if v["status"] in want:
                return v
            await asyncio.sleep(0.02)
        raise AssertionError(f"never reached {want}; last {v['status']} error={v['error']}")

    async def decide(self, decision="approve", task="T1"):
        ids = await self.pending_ids(task)
        r = await self.http.post(f"/tasks/{task}/decision", json={"decision": decision, "approval_ids": ids}, headers=H)
        assert r.status_code == 202, r.text

    async def pending_ids(self, task="T1", headers=H):
        v = (await self.http.get(f"/tasks/{task}", headers=headers)).json()
        return [a["id"] for a in (v.get("pending") or {}).get("approvals", [])]


async def test_health_and_registry_discovery_endpoints(tmp_path):
    async with Harness(tmp_path) as h:
        assert (await h.http.get("/health")).json()["status"] == "ok"
        ready = (await h.http.get("/health/ready")).json()
        assert ready["checkpoint_store"] == "ok" and ready["environment"] == "local"
        assert (await h.http.get("/agents")).status_code == 401  # the registry is per institute, so it needs a caller
        agents = (await h.http.get("/agents", headers=H)).json()  # first call discovers from the backend
        assert len(agents) == 6 and all(a["available_for_institute"] for a in agents)
        r = await h.http.post("/agents/route", json={"capability": "task.review", "product": "g2g"}, headers=H)
        assert r.json()["agent_key"] == "dev_code_review"
        assert (await h.http.get("/agents/dev_testing", headers=H)).json()["capabilities"] == ["task.testing"]


async def test_registry_is_persisted_and_survives_a_restart(tmp_path):
    fake = FakeAutonomousDev(institute="259")
    async with Harness(tmp_path, fake) as h:
        await h.http.get("/agents", headers=H)
    fake.calls.clear()
    async with Harness(tmp_path, fake) as h2:
        agents = (await h2.http.get("/agents", headers=H)).json()
        assert len(agents) == 6 and "GET /workflow" in fake.calls  # only the caller check, no rediscovery needed
        assert fake.calls.count("GET /agents") == 0


async def test_backend_url_comes_from_the_named_environment_and_unknown_ones_are_refused(tmp_path):
    seen = []
    fake = FakeAutonomousDev(institute="259")
    inner = fake_transport(fake)

    class Spy(httpx.AsyncBaseTransport):
        async def handle_async_request(self, request):
            seen.append(str(request.url.host))
            return await inner.handle_async_request(request)

    h = Harness(tmp_path, fake)
    h.fake = fake
    h.app_transport = Spy()
    h.settings = h.settings
    app = create_app(h.settings, transport=Spy())
    async with app.router.lifespan_context(app), httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url="http://svc") as http:
        await http.get("/agents", headers=H)
        await http.get("/agents", headers={**H, "X-Backend-Environment": "live"})
        bad = await http.get("/agents", headers={**H, "X-Backend-Environment": "http://evil.example"})
    assert seen[0] == "local.test" and "live.test" in seen and bad.status_code == 422


async def test_rejecting_a_task_approval_ends_the_run_with_the_backends_reason(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.until({"awaiting_approval"}); await h.decide()
        await h.until({"awaiting_approval"}); await h.decide("reject")
        v = await h.until({"failed"})
        assert "blocked" in v["error"] and "A person rejected the task." in v["error"]


async def test_cancel_and_list(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.http.post("/tasks", json=body(task_id="T9", input={"project_id": 1, "title": "Other", "body": "Another requirement text."}), headers=H)
        await h.until({"awaiting_approval"}); await h.until({"awaiting_approval"}, task="T9")
        r = await h.http.post("/tasks/T1/cancel", headers=H)
        assert r.status_code == 200 and r.json()["status"] == "cancelled"
        assert (await h.http.post("/tasks/T1/cancel", headers=H)).status_code == 409
        assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": [1]}, headers=H)).status_code == 409
        lst = (await h.http.get("/tasks", headers=H)).json()
        assert lst["total"] == 2 and {i["task_id"]: i["status"] for i in lst["items"]} == {"T1": "cancelled", "T9": "awaiting_approval"}
        only = (await h.http.get("/tasks?status=cancelled", headers=H)).json()
        assert [i["task_id"] for i in only["items"]] == ["T1"]
        assert (await h.http.get("/tasks", headers=as_user(user=8, institute="260"))).json()["total"] == 0  # other institute sees nothing


async def test_crash_mid_run_is_recoverable_with_resume(tmp_path):
    fake = FakeAutonomousDev(institute="259")
    async with Harness(tmp_path, fake) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.until({"awaiting_approval"})
        fake.hold = asyncio.Event()  # the next advance call never returns: the process "dies" during it
        await h.decide()
        for _ in range(100):
            if "POST /requirements/1/advance" in fake.calls:
                break
            await asyncio.sleep(0.02)
    fake.hold = None
    async with Harness(tmp_path, fake) as h2:
        v = (await h2.http.get("/tasks/T1", headers=H)).json()
        assert v["status"] == "interrupted"
        assert (await h2.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": [1]}, headers=H)).status_code == 409
        assert (await h2.http.post("/tasks/T1/resume", headers=H)).status_code == 202
        await h2.until({"awaiting_approval"}); await h2.decide()
        await h2.until({"completed"})
        assert (await h2.http.post("/tasks/T1/resume", headers=H)).status_code == 409


async def test_rate_limit_and_log_scrubbing(tmp_path):
    async with Harness(tmp_path, rate_limit_per_minute=3) as h:
        codes = [(await h.http.get("/tasks", headers=H)).status_code for _ in range(5)]
        assert codes == [200, 200, 200, 429, 429]
    from app.logging_setup import clean
    assert "abc" not in clean("Authorization: Bearer abc.def.ghi") and "***" in clean("x eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3.SflKxwRJSMeKKF2QT4 y")


async def test_requirement_to_tasks_with_both_approval_gates(tmp_path):
    async with Harness(tmp_path) as h:
        r = await h.http.post("/tasks", json=body(), headers=H)
        assert r.status_code == 202
        v = await h.until({"awaiting_approval"})
        assert v["pending"]["approvals"][0]["kind"] == "task_plan"
        assert v["requirement"]["reference"] == "REQ-2026-0001"

        await h.decide()
        v = await h.until({"awaiting_approval"})
        assert v["pending"]["approvals"][0]["kind"] == "task"  # the coding task touches composer.json
        assert [t["agent"] for t in v["tasks"]] == ["dev_code_development", "dev_testing", "dev_code_review"]
        assert v["tasks"][1]["depends_on"] == [v["tasks"][0]["id"]]

        assert (await h.http.get("/tasks/T1/result", headers=H)).status_code == 409
        await h.decide()
        v = await h.until({"completed"})
        res = (await h.http.get("/tasks/T1/result", headers=H)).json()["result"]
        assert len(res["tasks"]) == 3 and all(t["status"] == "completed" for t in res["tasks"])
        assert [n["node"] for n in v["trace"]][:3] == ["submitted", "intake", "analyse"]
        assert TOKEN not in str(v) and TOKEN not in str(res)


async def test_bearer_token_is_never_written_to_the_checkpoint_store(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.until({"awaiting_approval"})
    raw = b"".join(c for c in [open(tmp_path / "cp.sqlite", "rb").read(), open(tmp_path / "cp.sqlite-wal", "rb").read() if (tmp_path / "cp.sqlite-wal").exists() else b""])
    assert TOKEN.encode() not in raw and TOKEN.split(".")[1].encode() not in raw and sqlite3.connect(tmp_path / "cp.sqlite").execute("select count(*) from checkpoints").fetchone()[0] > 0


async def test_clarification_path(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(input={"project_id": 1, "title": "Reports", "body": "Reports TBD for the school."}), headers=H)
        v = await h.until({"awaiting_clarification"})
        assert len(v["pending"]["questions"]) == 2
        assert (await h.http.post("/tasks/T1/clarifications", json={"answers": ["PDF"]}, headers=H)).status_code == 422
        assert (await h.http.post("/tasks/T1/clarifications", json={"answers": ["PDF and CSV.", "Admins."]}, headers=H)).status_code == 202
        v = await h.until({"awaiting_approval"})
        assert v["pending"]["approvals"][0]["kind"] == "task_plan"


async def test_rejecting_the_plan_ends_the_run_and_creates_no_tasks(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.until({"awaiting_approval"})
        await h.decide("reject")
        v = await h.until({"rejected"})
        assert v["tasks"] == [] and not [c for c in h.fake.calls if c.endswith("/advance")]


async def test_transient_failures_are_retried_within_the_bound(tmp_path):
    fake = FakeAutonomousDev(institute="259")
    fake.fail_next["POST /requirements/advance"] = 2
    async with Harness(tmp_path, fake) as h:
        await h.http.post("/tasks", json=body(execution_policy={"max_retries": 2}), headers=H)
        await h.until({"awaiting_approval"})
        await h.decide()
        await h.until({"awaiting_approval"})
        assert fake.calls.count("POST /requirements/1/advance") == 3  # two 503s, then success


async def test_retries_are_bounded_then_the_run_fails_readably(tmp_path):
    fake = FakeAutonomousDev(institute="259")
    fake.fail_next["POST /requirements/advance"] = 99
    async with Harness(tmp_path, fake) as h:
        await h.http.post("/tasks", json=body(execution_policy={"max_retries": 1}), headers=H)
        await h.until({"awaiting_approval"})
        await h.decide()
        v = await h.until({"failed"})
        assert "gave up after 2 attempt(s)" in v["error"]
        assert fake.calls.count("POST /requirements/1/advance") == 2


async def test_unavailable_agent_fails_before_anything_is_created(tmp_path):
    fake = FakeAutonomousDev(institute="259", unavailable=["dev_requirement_analyst"])
    async with Harness(tmp_path, fake) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        v = await h.until({"failed"})
        assert "not registered or available" in v["error"] and fake.requirements == {}


async def test_state_survives_a_restart_and_the_run_continues(tmp_path):
    fake = FakeAutonomousDev(institute="259")
    async with Harness(tmp_path, fake) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.until({"awaiting_approval"})
    async with Harness(tmp_path, fake) as h2:  # new process, same checkpoint file
        v = await h2.until({"awaiting_approval"})
        assert v["pending"]["approvals"][0]["kind"] == "task_plan"
        await h2.decide()
        await h2.until({"awaiting_approval"})
        await h2.decide()
        await h2.until({"completed"})


async def test_submission_is_idempotent_and_tenant_scoped(tmp_path):
    async with Harness(tmp_path) as h:
        assert (await h.http.post("/tasks", json=body(), headers=H)).status_code == 202
        assert (await h.http.post("/tasks", json=body(), headers=H)).status_code == 202
        assert len([c for c in h.fake.calls if c.endswith("/requirements") and c.startswith("POST /projects")]) <= 1
        assert (await h.http.post("/tasks", json=body(input={"project_id": 1, "title": "Changed", "body": "Different content entirely."}), headers=H)).status_code == 409
        assert (await h.http.post("/tasks", json=body(task_id="T2", tenant_id="260"), headers=H)).status_code == 403
        other = as_user(user=8, institute="260")
        assert (await h.http.get("/tasks/T1", headers=other)).status_code == 404
        assert (await h.http.get("/tasks/T1")).status_code == 401
        assert (await h.http.post("/tasks", json=body(task_id="T3", input={"project_id": 1, "title": "x", "body": "no"}), headers=H)).status_code == 422


# ---------------------------------------------------------------------------------------------------- authentication
async def test_missing_malformed_expired_and_forged_tokens_are_refused(tmp_path):
    async with Harness(tmp_path) as h:
        assert (await h.http.get("/tasks")).status_code == 401
        assert (await h.http.get("/tasks", headers={"Authorization": "Bearer not-a-jwt"})).status_code == 401
        assert (await h.http.get("/tasks", headers=as_user(exp_in=-10))).status_code == 401  # expired: refused locally
        forged = (await h.http.get("/tasks", headers=as_user(signature="forged")))
        assert forged.status_code == 401  # a well-formed token Laravel does not accept
        no_inst = as_user(institute="")
        assert (await h.http.get("/tasks", headers=no_inst)).status_code == 401  # no fallback institute
        assert not h.fake.calls or all(c.startswith("GET /workflow") for c in h.fake.calls)  # nothing but the auth probe reached the backend


async def test_non_admin_and_student_get_403_and_start_nothing(tmp_path):
    async with Harness(tmp_path) as h:
        for headers in (as_user(admin=0), as_user(student=True, admin=1)):
            assert (await h.http.get("/tasks", headers=headers)).status_code == 403
            assert (await h.http.post("/tasks", json=body(), headers=headers)).status_code == 403
        assert h.fake.requirements == {}


async def test_institute_is_derived_from_the_token_and_a_client_claim_is_never_trusted(tmp_path):
    async with Harness(tmp_path) as h:
        assert (await h.http.post("/tasks", json=body(), headers=H)).status_code == 202
        v = await h.until({"awaiting_approval"})
        assert v["tenant_id"] == "259" and v["trace"][0]["note"] == "by user 7"
        # a header or body naming another institute is refused, even from a valid administrator
        assert (await h.http.get("/tasks", headers={**H, "X-MCP-Institute-Id": "1"})).status_code == 403
        assert (await h.http.post("/tasks", json=body(task_id="T7", tenant_id="1"), headers=H)).status_code == 403
        assert (await h.http.post("/tasks", json=body(task_id="T8", requested_by="someone"), headers=H)).status_code == 422  # not client-supplied
        # the backend is never told an institute by this service: Laravel resolves it from the token
        assert all("x-mcp-institute-id" not in hd for hd in h.fake.seen_headers)
        # the same header equal to the token's institute is harmless
        assert (await h.http.get("/tasks", headers={**H, "X-MCP-Institute-Id": "259"})).status_code == 200


async def test_cross_institute_access_to_every_task_operation_is_a_404(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.until({"awaiting_approval"})
        other = as_user(user=9, institute="260")
        for method, path, kw in [("GET", "/tasks/T1", {}), ("GET", "/tasks/T1/result", {}), ("POST", "/tasks/T1/cancel", {}), ("POST", "/tasks/T1/resume", {}),
                                 ("POST", "/tasks/T1/decision", {"json": {"decision": "approve"}}), ("POST", "/tasks/T1/clarifications", {"json": {"answers": ["x"]}})]:
            assert (await h.http.request(method, path, headers=other, **kw)).status_code == 404, path
        assert (await h.http.get("/tasks/T1", headers=H)).json()["status"] == "awaiting_approval"  # untouched
        assert (await h.http.get("/agents", headers=other)).status_code == 200  # its own registry, separate from 259's
        assert {a["agent_key"] for a in (await h.http.get("/agents", headers=other)).json()} == {a["agent_key"] for a in (await h.http.get("/agents", headers=H)).json()}
        assert ("local", "259") in h.app.state.svc.registries and ("local", "260") in h.app.state.svc.registries


async def test_resume_cancel_and_decide_reauthenticate_the_requester(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.until({"awaiting_approval"})
        h.app.state.svc._auth_cache.clear()
        for headers, code in [({"Authorization": "Bearer x.y.z"}, 401), (as_user(exp_in=-1), 401), (as_user(admin=0), 403), (as_user(signature="forged"), 401)]:
            assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": [1]}, headers=headers)).status_code == code
            assert (await h.http.post("/tasks/T1/cancel", headers=headers)).status_code == code
            assert (await h.http.post("/tasks/T1/resume", headers=headers)).status_code == code
        assert (await h.http.get("/tasks/T1", headers=H)).json()["status"] == "awaiting_approval"  # none of that moved the run
        # a different administrator of the SAME institute may decide; the trace records who
        colleague = as_user(user=12, institute="259")
        assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": [1]}, headers=colleague)).status_code == 202
        v = await h.until({"awaiting_approval"})
        assert any("by user 12" in t["note"] for t in v["trace"])


async def test_no_token_is_in_the_database_the_logs_or_any_response(tmp_path, caplog):
    import io, logging
    from app.logging_setup import logger
    buf = io.StringIO()
    handler = logging.StreamHandler(buf)
    handler.setFormatter(logger.handlers[0].formatter if logger.handlers else logging.Formatter())
    async with Harness(tmp_path) as h:
        logger.addHandler(handler)
        r = await h.http.post("/tasks", json=body(), headers=H)
        v = await h.until({"awaiting_approval"})
        await h.decide()
        await h.until({"awaiting_approval"})
        await h.http.post("/tasks/T1/cancel", headers=H)
        listing = (await h.http.get("/tasks", headers=H)).text
        agents = (await h.http.get("/agents", headers=H)).text
        logger.removeHandler(handler)
    sig_free = TOKEN.rsplit(".", 1)[0]
    assert buf.getvalue() and TOKEN not in buf.getvalue() and sig_free not in buf.getvalue()
    for text in (r.text, str(v), listing, agents):
        assert TOKEN not in text
    db = sqlite3.connect(tmp_path / "cp.sqlite")
    dump = "\n".join(db.iterdump())
    wal = (tmp_path / "cp.sqlite-wal")
    assert TOKEN not in dump and sig_free not in dump and (not wal.exists() or TOKEN.encode() not in wal.read_bytes())
    from app.service import Caller
    assert TOKEN not in repr(Caller(TOKEN, "259", "7", "local"))


async def test_state_changing_calls_recheck_the_session_every_time(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.until({"awaiting_approval"})
        assert (await h.http.get("/tasks/T1", headers=H)).status_code == 200  # warms the 60 s read cache
        h.fake.revoked = True  # the user's session ends
        assert (await h.http.get("/tasks/T1", headers=H)).status_code == 200  # a cached read is still allowed to finish
        assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": [1]}, headers=H)).status_code == 401
        assert (await h.http.post("/tasks/T1/cancel", headers=H)).status_code == 401
        assert (await h.http.post("/tasks", json=body(task_id="T2"), headers=H)).status_code == 401
        h.fake.revoked = False
        assert (await h.http.get("/tasks/T1", headers=H)).json()["status"] == "awaiting_approval"


async def test_concurrent_tasks_and_simultaneous_duplicate_submissions(tmp_path):
    async with Harness(tmp_path) as h:
        same = await asyncio.gather(*[h.http.post("/tasks", json=body(), headers=H) for _ in range(5)])
        assert {r.status_code for r in same} == {202}  # one created, four recognised as the same submission
        others = await asyncio.gather(*[h.http.post("/tasks", json=body(task_id=f"C{i}", input={"project_id": 1, "title": f"Req {i}", "body": f"Requirement number {i} text."}), headers=H) for i in range(4)])
        assert {r.status_code for r in others} == {202}
        for tid in ["T1", "C0", "C1", "C2", "C3"]:
            await h.until({"awaiting_approval"}, task=tid)
        assert len(h.fake.requirements) == 5  # exactly one requirement per distinct task, none duplicated
        refs = {(await h.http.get(f"/tasks/{t}", headers=H)).json()["requirement"]["reference"] for t in ["T1", "C0", "C1", "C2", "C3"]}
        assert len(refs) == 5
        for tid in ["T1", "C0", "C1", "C2", "C3"]:
            await h.decide(task=tid)
        for tid in ["T1", "C0", "C1", "C2", "C3"]:
            await h.until({"awaiting_approval"}, task=tid)
            await h.decide(task=tid)
        for tid in ["T1", "C0", "C1", "C2", "C3"]:
            await h.until({"completed"}, task=tid)


async def test_decision_requires_explicit_approval_ids_and_only_those_of_this_task(tmp_path):
    async with Harness(tmp_path) as h:
        await h.http.post("/tasks", json=body(), headers=H)
        await h.http.post("/tasks", json=body(task_id="T9", input={"project_id": 1, "title": "Other", "body": "Another requirement text."}), headers=H)
        await h.until({"awaiting_approval"}); await h.until({"awaiting_approval"}, task="T9")
        mine, theirs = await h.pending_ids("T1"), await h.pending_ids("T9")
        assert mine and theirs and not set(mine) & set(theirs)

        # missing, empty and malformed ids are refused, and nothing is decided
        for payload in ({"decision": "approve"}, {"decision": "approve", "approval_ids": []}, {"decision": "approve", "approval_ids": None}, {"decision": "approve", "approval_ids": ["x"]}):
            assert (await h.http.post("/tasks/T1/decision", json=payload, headers=H)).status_code == 422, payload
        # another workflow's approval, and a mix of mine and theirs, are refused whole
        assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": theirs}, headers=H)).status_code == 422
        assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": mine + theirs}, headers=H)).status_code == 422
        assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": [987654]}, headers=H)).status_code == 422
        # a non-administrator of the same institute is refused before anything is read
        assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": mine}, headers=as_user(admin=0))).status_code == 403
        assert h.fake.approvals[mine[0]]["status"] == "pending" and h.fake.approvals[theirs[0]]["status"] == "pending"

        # one explicit decision moves only its own approval
        assert (await h.http.post("/tasks/T1/decision", json={"decision": "approve", "approval_ids": mine}, headers=H)).status_code == 202
        await h.until({"awaiting_approval", "running", "completed"}, task="T1")
        assert h.fake.approvals[theirs[0]]["status"] == "pending", "T9's approval must be untouched"


async def test_task_list_is_paginated_in_sql_and_never_crosses_institutes(tmp_path):
    async with Harness(tmp_path) as h:
        for n in range(1, 5):
            await h.http.post("/tasks", json=body(task_id=f"L{n}", input={"project_id": 1, "title": f"T{n}", "body": "A requirement text long enough."}), headers=H)
        for n in range(1, 5):
            await h.until({"awaiting_approval"}, task=f"L{n}")

        page = (await h.http.get("/tasks?limit=2&offset=0", headers=H)).json()
        assert page["total"] == 4 and len(page["items"]) == 2 and page["truncated"] is False
        rest = (await h.http.get("/tasks?limit=2&offset=2", headers=H)).json()
        assert {i["task_id"] for i in page["items"]}.isdisjoint({i["task_id"] for i in rest["items"]}) and len(rest["items"]) == 2
        assert (await h.http.get("/tasks?limit=2&offset=9", headers=H)).json()["items"] == []
        assert (await h.http.get("/tasks?status=awaiting_approval", headers=H)).json()["total"] == 4
        assert (await h.http.get("/tasks?status=completed", headers=H)).json()["total"] == 0
        other = as_user(user=9, institute="260")
        assert (await h.http.get("/tasks", headers=other)).json()["total"] == 0
        assert (await h.http.get("/tasks?status=awaiting_approval", headers=other)).json()["items"] == []
        assert (await h.http.get("/tasks?limit=0", headers=H)).status_code == 422
