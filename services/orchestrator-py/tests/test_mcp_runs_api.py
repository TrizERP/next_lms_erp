"""LangGraph <-> MCP: governed tool runs through the HTTP API, against tests/fake_mcp.py (a test double; see its docstring).

Covers discovery, an authorised read, the write approval gate, denial, tenant and user isolation, retries inside a run, restart
recovery, and that no secret is checkpointed."""
import asyncio
import sqlite3

import httpx
import pytest

from app.config import Settings
from app.main import create_app
from tests.fake_laravel import TEST_JWT_SECRET, make_token
from tests.fake_mcp import FakeMcpServer

TOKEN = make_token(user=7, institute="259")
H = {"Authorization": f"Bearer {TOKEN}"}
COMMENT = {"repository": "acme/sandbox", "issue_number": 7, "body": "Build is green."}


def as_user(**kw):
    return {"Authorization": f"Bearer {make_token(**kw)}"}


class Harness:
    def __init__(self, tmp_path, server: FakeMcpServer | None = None, **settings):
        self.server = server or FakeMcpServer()
        self.sqlite = str(tmp_path / "cp.sqlite")
        self.settings = Settings(sqlite_path=self.sqlite, retry_backoff_seconds=0, backend_environments={"local": "http://local.test"}, backend_env="local", jwt_secret=TEST_JWT_SECRET, **settings)

    async def __aenter__(self):
        self.app = create_app(self.settings, transport=self.server.transport())
        self.ctx = self.app.router.lifespan_context(self.app)
        await self.ctx.__aenter__()
        self.http = httpx.AsyncClient(transport=httpx.ASGITransport(app=self.app), base_url="http://svc")
        return self

    async def __aexit__(self, *a):
        await self.http.aclose()
        await self.ctx.__aexit__(*a)

    async def submit(self, body, headers=H):
        r = await self.http.post("/mcp/runs", json=body, headers=headers)
        assert r.status_code == 202, r.text
        return r.json()

    async def until(self, want, run="R1", headers=H):
        for _ in range(300):
            v = (await self.http.get(f"/mcp/runs/{run}", headers=headers)).json()
            if v["status"] in want:
                return v
            await asyncio.sleep(0.02)
        raise AssertionError(f"never reached {want}; last {v['status']} error={v['error']}")


def read_body(**over):
    b = {"run_id": "R1", "tool": "github.repository.get", "arguments": {"repository": "acme/widgets"}}
    b.update(over)
    return b


def write_body(**over):
    b = {"run_id": "R1", "tool": "github.issue.comment", "arguments": COMMENT}
    b.update(over)
    return b


# ------------------------------------------------------------------------------------------------------------------ discovery
async def test_tool_discovery_returns_the_registry_entries_the_pilot_may_use(tmp_path):
    async with Harness(tmp_path) as h:
        v = (await h.http.get("/mcp/tools", headers=H)).json()
        names = {t["name"] for t in v["tools"]}
        assert names == {"github.repository.get", "github.pulls.list", "github.file.read", "github.issue.comment", "orchestration.agents", "orchestration.run_status"}
        assert "attendance.daily" in v["published_but_not_permitted_for_the_pilot"] and "admissions.confirm" in v["published_but_not_permitted_for_the_pilot"]
        issue = next(t for t in v["tools"] if t["name"] == "github.issue.comment")
        assert issue["version"] == "1.0.0" and issue["sandbox_only"] and issue["requires_confirmation"] and issue["tenant_scope"] == "platform"
        assert v["sandbox_only"] is True
        assert (await h.http.get("/mcp/tools")).status_code == 401  # no token, no catalogue


async def test_discovery_reports_a_server_that_refuses_the_token(tmp_path):
    async with Harness(tmp_path) as h:
        r = await h.http.get("/mcp/tools", headers={"Authorization": f"Bearer {make_token(signature='forged')}"})
        assert r.status_code == 401  # the forged signature is now refused by this service itself, before the MCP server is asked


# ------------------------------------------------------------------------------------------------------------ authorised read
async def test_an_authorised_read_runs_through_the_graph_and_its_result_is_validated(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(read_body())
        v = await h.until({"completed", "failed"})
        assert v["status"] == "completed", v["error"]
        assert v["result"]["result"]["default_branch"] == "main" and v["result"]["version"] == "1.0.0"
        assert [t["node"] for t in v["trace"]] == ["submitted", "discover", "authorize", "call_read", "finalize"]
        calls = h.server.calls("github.repository.get")
        assert len(calls) == 1 and calls[0]["headers"]["authorization"] == f"Bearer {TOKEN}"  # the caller's own token, forwarded
        assert calls[0]["headers"]["x-mcp-client"] == "orchestrator"
        # audit events travel with the run and name the tenant, user, tool and version
        ev = next(e for e in v["audit"] if e["event"] == "mcp.call")
        assert (ev["tenant"], ev["user"], ev["tool"], ev["tool_version"], ev["outcome"]) == ("259", "7", "github.repository.get", "1.0.0", "ok")


async def test_the_tenant_comes_from_the_token_not_the_request(tmp_path):
    async with Harness(tmp_path) as h:
        r = await h.http.post("/mcp/runs", json=read_body(tenant_id="260"), headers=H)
        assert r.status_code == 403
        r = await h.http.post("/mcp/runs", json=read_body(), headers={**H, "X-MCP-Institute-Id": "260"})
        assert r.status_code == 403
        assert h.server.calls() == []


# ---------------------------------------------------------------------------------------------------------------- denial
@pytest.mark.parametrize("tool, args, kind", [
    ("attendance.daily", {}, "denied"),                                                         # off the pilot list
    ("admissions.confirm", {"enquiry_id": 1}, "denied"),                                        # a write that is not sandbox-restricted
    ("github.repository.get", {"repository": "someone/else"}, "denied"),                        # the server refuses the repository
    ("github.issue.comment", {**COMMENT, "repository": "acme/widgets"}, "denied"),              # a write outside the sandbox
    ("github.repository.get", {"repository": "acme/widgets", "x": 1}, "invalid"),              # breaks the schema
    ("nonexistent.tool", {}, "invalid"),                                                        # not published
])
async def test_a_run_that_is_not_permitted_fails_with_a_reason_and_does_nothing(tmp_path, tool, args, kind):
    async with Harness(tmp_path) as h:
        await h.submit({"run_id": "R1", "tool": tool, "arguments": args})
        v = await h.until({"failed", "completed"})
        assert v["status"] == "failed" and v["error_kind"] == kind, v
        assert h.server.executions == []
        assert [t["node"] for t in v["trace"]][-1] == "fail"


async def test_a_non_administrator_is_denied_by_the_server(tmp_path):
    async with Harness(tmp_path) as h:
        headers = as_user(user=8, institute="259", admin=0)
        await h.submit(read_body(), headers)
        v = await h.until({"failed", "completed"}, headers=headers)
        assert v["status"] == "failed" and v["error_kind"] == "denied"


async def test_a_pinned_version_that_does_not_match_fails_the_run(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(read_body(expected_version="9.9.9"))
        v = await h.until({"failed", "completed"})
        assert v["status"] == "failed" and "9.9.9" in v["error"]


# ------------------------------------------------------------------------------------------------------- the write approval gate
async def test_a_write_previews_waits_for_a_person_and_then_acts_exactly_once(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(write_body())
        v = await h.until({"awaiting_approval", "failed"})
        assert v["status"] == "awaiting_approval", v["error"]
        assert v["pending"]["preview"]["body"] == "Build is green." and v["pending"]["preview"]["sandbox"] is True
        assert h.server.executions == []  # a preview acted on nothing

        await asyncio.sleep(0.1)
        assert (await h.http.get("/mcp/runs/R1", headers=H)).json()["status"] == "awaiting_approval"  # still waiting; nothing approves on its own
        assert h.server.executions == []

        r = await h.http.post("/mcp/runs/R1/decision", json={"decision": "approve"}, headers=H)
        assert r.status_code == 202
        v = await h.until({"completed", "failed"})
        assert v["status"] == "completed", v["error"]
        assert v["result"]["result"]["posted"] is True
        assert len(h.server.executions) == 1
        confirm = h.server.calls("github.issue.comment")[-1]
        assert confirm["headers"]["idempotency-key"].startswith("R1:github.issue.comment:")
        assert confirm["params"]["arguments"]["confirmation_token"] and confirm["params"]["arguments"]["idempotency_key"]
        assert (await h.http.post("/mcp/runs/R1/decision", json={"decision": "approve"}, headers=H)).status_code == 409  # not waiting any more


async def test_rejecting_a_write_does_nothing(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(write_body())
        await h.until({"awaiting_approval"})
        await h.http.post("/mcp/runs/R1/decision", json={"decision": "reject"}, headers=H)
        v = await h.until({"rejected", "failed"})
        assert v["status"] == "rejected" and v["result"] is None
        assert h.server.executions == []


async def test_only_the_user_who_started_a_write_can_approve_it(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(write_body())
        await h.until({"awaiting_approval"})
        other_admin = as_user(user=9, institute="259")
        r = await h.http.post("/mcp/runs/R1/decision", json={"decision": "approve"}, headers=other_admin)
        assert r.status_code == 403
        assert h.server.executions == []
        assert (await h.http.get("/mcp/runs/R1", headers=H)).json()["status"] == "awaiting_approval"


async def test_a_lost_reply_after_the_confirmed_write_is_retried_inside_the_run_without_a_second_write(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(write_body())
        await h.until({"awaiting_approval"})
        h.server.fail_next = ["timeout_after"]
        await h.http.post("/mcp/runs/R1/decision", json={"decision": "approve"}, headers=H)
        v = await h.until({"completed", "failed"})
        assert v["status"] == "completed", v["error"]
        assert len(h.server.executions) == 1
        outcomes = [e["outcome"] for e in v["audit"] if e["event"] == "mcp.call" and e["tool"] == "github.issue.comment"]
        assert outcomes == ["ok", "retry", "ok"]  # preview, lost confirm, replayed confirm


async def test_retries_inside_a_run_are_bounded_and_a_persistent_outage_fails_it_cleanly(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(read_body())
        await h.until({"completed"})
        h.server.fail_next = [503] * 20
        await h.submit(read_body(run_id="R2"))
        v = await h.until({"failed", "completed"}, run="R2")
        assert v["status"] == "failed" and v["error_kind"] == "unavailable" and "gave up" in v["error"]
        assert 20 - len(h.server.fail_next) <= 1 + h.settings.mcp_max_retries


# --------------------------------------------------------------------------------------------------------------- restart
async def test_a_restart_while_waiting_for_approval_loses_nothing_and_still_acts_once(tmp_path):
    server = FakeMcpServer()
    async with Harness(tmp_path, server) as h1:
        await h1.submit(write_body())
        await h1.until({"awaiting_approval"})
    # the process is gone; a new one starts on the same checkpoint database
    async with Harness(tmp_path, server) as h2:
        v = await h2.until({"awaiting_approval"})
        assert v["pending"]["preview"]["body"] == "Build is green."
        assert server.executions == []
        await h2.http.post("/mcp/runs/R1/decision", json={"decision": "approve"}, headers=H)
        v = await h2.until({"completed", "failed"})
        assert v["status"] == "completed", v["error"]
        assert len(server.executions) == 1


async def test_after_a_restart_a_preview_that_changed_is_not_executed(tmp_path):
    server = FakeMcpServer()
    async with Harness(tmp_path, server) as h1:
        await h1.submit(write_body())
        await h1.until({"awaiting_approval"})
    server.previews_changed = True  # what would be done is no longer what the person approved
    async with Harness(tmp_path, server) as h2:
        await h2.until({"awaiting_approval"})
        await h2.http.post("/mcp/runs/R1/decision", json={"decision": "approve"}, headers=H)
        v = await h2.until({"failed", "completed"})
        assert v["status"] == "failed" and v["error_kind"] == "preview_changed"
        assert server.executions == []


# ------------------------------------------------------------------------------------------------- tenant and run isolation
async def test_another_institutes_run_is_a_404_and_cannot_be_decided(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(write_body())
        await h.until({"awaiting_approval"})
        other = as_user(user=7, institute="260")
        assert (await h.http.get("/mcp/runs/R1", headers=other)).status_code == 404
        assert (await h.http.post("/mcp/runs/R1/decision", json={"decision": "approve"}, headers=other)).status_code == 404
        assert (await h.http.post("/mcp/runs/R1/resume", headers=other)).status_code == 404
        assert (await h.http.get("/mcp/runs", headers=other)).json()["total"] == 0
        assert (await h.http.get("/mcp/runs", headers=H)).json()["total"] == 1
        assert h.server.executions == []


async def test_the_same_run_id_in_two_institutes_is_two_runs_is_refused_not_merged(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(read_body())
        r = await h.http.post("/mcp/runs", json=read_body(), headers=as_user(user=7, institute="260"))
        assert r.status_code == 409  # the id is globally unique; the other institute cannot touch or reuse the first run


async def test_resubmitting_the_same_run_is_idempotent_and_a_different_body_conflicts(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(read_body())
        await h.until({"completed"})
        again = await h.http.post("/mcp/runs", json=read_body(), headers=H)
        assert again.status_code == 202 and again.json()["status"] == "completed"
        assert len(h.server.calls("github.repository.get")) == 1  # nothing ran twice
        r = await h.http.post("/mcp/runs", json=read_body(arguments={"repository": "acme/sandbox"}), headers=H)
        assert r.status_code == 409


# ------------------------------------------------------------------------------------------------------- secret isolation
async def test_no_bearer_or_confirmation_token_is_ever_written_to_the_checkpoint_database(tmp_path):
    async with Harness(tmp_path) as h:
        await h.submit(write_body())
        await h.until({"awaiting_approval"})
        token = next(iter(h.server.tokens))
        await h.http.post("/mcp/runs/R1/decision", json={"decision": "approve"}, headers=H)
        v = await h.until({"completed"})
        body = str(v)
    assert TOKEN not in body and TOKEN.split(".")[1] not in body and token not in body

    con = sqlite3.connect(str(tmp_path / "cp.sqlite"))
    dump = "\n".join(str(row) for table in ("checkpoints", "writes", "tool_runs") for row in con.execute(f"SELECT * FROM {table}"))
    con.close()
    assert TOKEN not in dump and TOKEN.split(".")[1] not in dump
    assert token not in dump  # the confirmation token stays in memory


async def test_request_bodies_with_unknown_fields_or_bad_tool_names_are_rejected(tmp_path):
    async with Harness(tmp_path) as h:
        for bad in ({"tool": "github.repository.get", "arguments": {}, "bearer": "x"}, {"tool": "Not A Tool"}, {"tool": "a.b", "idempotency_key": "has spaces"}):
            assert (await h.http.post("/mcp/runs", json=bad, headers=H)).status_code == 422
