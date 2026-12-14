"""The MCP client: discovery, validation both ways, the pilot allow-list, retries, timeouts, idempotency, secret isolation, audit.

Runs against tests/fake_mcp.py (a test double serving the REAL tools/list metadata). These tests exercise this client, not Laravel."""
import json

import httpx
import pytest

from app.mcp_client import (
    McpClient, McpDenied, McpInvalid, McpOutputInvalid, McpTransient, McpToolRefused, ToolPolicy, idempotency_key_for,
)
from tests.fake_laravel import make_token
from tests.fake_mcp import ALLOWED_FOR_ORCHESTRATOR, FakeMcpServer

TOKEN = make_token(user=7, institute="259")
POLICY = ToolPolicy(frozenset(ALLOWED_FOR_ORCHESTRATOR), sandbox_only=True)
COMMENT = {"repository": "acme/sandbox", "issue_number": 7, "body": "Build is green."}


def make(server: FakeMcpServer, token: str = TOKEN, policy: ToolPolicy = POLICY, **kw):
    slept: list[float] = []

    async def sleep(s: float) -> None:
        slept.append(s)

    c = McpClient("http://laravel.test/api/mcp", token, policy, tenant_id="259", user_id="7", transport=server.transport(), sleep=sleep, **kw)
    return c, slept


# ------------------------------------------------------------------------------------------------------------ discovery
async def test_discovery_reads_the_real_registry_metadata_and_applies_the_allow_list():
    s = FakeMcpServer()
    c, _ = make(s)
    catalog = await c.discover()

    issue = catalog["github.issue.comment"]
    assert (issue.version, issue.tenant_scope) == ("1.0.0", "platform")
    assert {"write", "confirm", "external:github"} <= set(issue.capabilities)
    assert issue.sandbox_only and issue.requires_confirmation and not issue.read_only
    assert issue.permissions["required_permission"] == "github.comment"
    assert len(issue.fingerprint) == 64 and issue.timeout_seconds > 0

    allowed = {t.name for t in c.allowed(catalog)}
    assert allowed == ALLOWED_FOR_ORCHESTRATOR
    assert "attendance.daily" in catalog and "attendance.daily" not in allowed  # published, but not for the pilot
    assert "admissions.confirm" not in allowed
    await c.aclose()


async def test_a_tool_without_a_valid_version_is_not_accepted_from_the_registry():
    s = FakeMcpServer()
    s.catalog["github.repository.get"]["_meta"]["lms/version"] = "latest"
    c, _ = make(s)
    with pytest.raises(McpOutputInvalid, match="version"):
        await c.discover()


async def test_expected_version_pins_the_tool():
    c, _ = make(FakeMcpServer())
    with pytest.raises(McpInvalid, match="version 1.0.0, not the expected 2.0.0"):
        await c.call_tool("github.repository.get", {"repository": "acme/widgets"}, expected_version="2.0.0")


async def test_the_session_id_from_initialize_is_sent_on_later_calls():
    s = FakeMcpServer()
    c, _ = make(s)
    await c.call_tool("github.repository.get", {"repository": "acme/widgets"})
    later = [r for r in s.requests if r["method"] == "tools/call"]
    assert later[0]["headers"]["mcp-session-id"] == "sess-1"
    assert later[0]["headers"]["x-mcp-client"] == "orchestrator"


# ------------------------------------------------------------------------------------------------------ input validation
@pytest.mark.parametrize("args", [
    {},                                                         # required repository missing
    {"repository": "acme/widgets", "evil": 1},                  # additionalProperties:false
    {"repository": 5},                                          # wrong type
    {"repository": "a"},                                        # minLength
])
async def test_arguments_that_break_the_published_schema_never_leave_the_process(args):
    s = FakeMcpServer()
    c, _ = make(s)
    with pytest.raises(McpInvalid, match="do not match its schema"):
        await c.call_tool("github.repository.get", args)
    assert s.calls() == []


async def test_a_bad_argument_value_is_not_echoed_into_the_error():
    c, _ = make(FakeMcpServer())
    with pytest.raises(McpInvalid) as e:
        await c.call_tool("github.pulls.list", {"repository": "acme/widgets", "limit": 9999, "state": "SECRET-LOOKING-VALUE"})
    assert "SECRET-LOOKING-VALUE" not in e.value.message and "9999" not in e.value.message


# ----------------------------------------------------------------------------------------------------- output validation
@pytest.mark.parametrize("garbage, why", [
    ({"tool": "github.pulls.list", "result": {"mode": "execute", "requires_confirmation": False, "result": {}}}, "names"),   # wrong tool
    ({"tool": "github.repository.get", "result": {"mode": "execute"}}, "unexpected shape"),                               # missing fields
    ({"tool": "github.repository.get", "result": {"mode": "execute", "requires_confirmation": False, "result": {"repository": "x"}}}, "missing or mistyped"),
    ({"tool": "github.repository.get", "result": {"mode": "preview", "requires_confirmation": True}}, "'preview' mode where 'execute' was required"),
    ("not an object", "unexpected shape"),
])
async def test_an_answer_outside_the_contract_is_rejected_before_any_graph_sees_it(garbage, why):
    s = FakeMcpServer()
    s.garbage_for["github.repository.get"] = garbage
    c, _ = make(s)
    with pytest.raises(McpOutputInvalid, match=why):
        await c.call_tool("github.repository.get", {"repository": "acme/widgets"}, expect="execute")


async def test_a_preview_without_a_confirmation_token_is_rejected():
    s = FakeMcpServer()
    s.garbage_for["github.issue.comment"] = {"tool": "github.issue.comment", "result": {"mode": "preview", "requires_confirmation": True, "preview": {}}}
    c, _ = make(s)
    with pytest.raises(McpOutputInvalid, match="without a confirmation token"):
        await c.call_tool("github.issue.comment", COMMENT, expect="preview")


async def test_a_malformed_confirmation_token_is_rejected():
    s = FakeMcpServer()
    s.garbage_for["github.issue.comment"] = {"tool": "github.issue.comment", "result": {"mode": "preview", "requires_confirmation": True,
                                                                                       "confirmation": {"token": "not-a-uuid"}, "preview": {}}}
    c, _ = make(s)
    with pytest.raises(McpOutputInvalid, match="unexpected shape"):
        await c.call_tool("github.issue.comment", COMMENT, expect="preview")


async def test_an_oversize_answer_is_rejected():
    s = FakeMcpServer()
    c, _ = make(s, max_result_bytes=50)
    with pytest.raises(McpOutputInvalid, match="limit is 50"):
        await c.call_tool("github.repository.get", {"repository": "acme/widgets"})


async def test_the_wrong_mode_is_rejected():
    c, _ = make(FakeMcpServer())
    with pytest.raises(McpOutputInvalid, match="'execute' mode where 'preview' was required"):
        await c.call_tool("github.repository.get", {"repository": "acme/widgets"}, expect="preview")


async def test_a_non_json_answer_is_rejected():
    def handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(200, text="<html>proxy error</html>", headers={"content-type": "text/html"})

    c = McpClient("http://x/api/mcp", TOKEN, POLICY, transport=httpx.MockTransport(handler))
    with pytest.raises(McpOutputInvalid, match="not JSON"):
        await c.discover()


# ----------------------------------------------------------------------------------------------------- the pilot allow-list
async def test_a_tool_off_the_pilot_list_is_denied_before_any_call():
    s = FakeMcpServer()
    c, _ = make(s)
    with pytest.raises(McpDenied, match="not on the approved pilot list"):
        await c.call_tool("attendance.daily", {})
    assert s.calls() == []


async def test_a_listed_write_that_is_not_sandbox_restricted_is_denied():
    s = FakeMcpServer()
    c, _ = make(s, policy=ToolPolicy(frozenset({"admissions.confirm"}), sandbox_only=True))
    with pytest.raises(McpDenied, match="only approved, confirmed sandbox actions"):
        await c.call_tool("admissions.confirm", {"enquiry_id": 1}, idempotency_key="k")
    assert s.calls() == []


async def test_the_server_refusing_a_repository_is_surfaced_as_denied():
    c, _ = make(FakeMcpServer())
    with pytest.raises(McpDenied, match="not on the approved list"):
        await c.call_tool("github.repository.get", {"repository": "someone/else"})


async def test_a_write_to_a_non_sandbox_repository_is_refused_by_the_server():
    c, _ = make(FakeMcpServer())
    with pytest.raises(McpDenied, match="sandbox"):
        await c.call_tool("github.issue.comment", {**COMMENT, "repository": "acme/widgets"}, idempotency_key="k1", expect="preview")


async def test_a_non_administrator_is_refused_by_the_server():
    s = FakeMcpServer()
    c, _ = make(s, token=make_token(user=8, institute="259", admin=0))
    with pytest.raises(McpDenied, match="administrators only"):
        await c.call_tool("github.repository.get", {"repository": "acme/widgets"})


@pytest.mark.parametrize("status", [401, 403])
async def test_http_auth_failures_are_denied_and_not_retried(status):
    calls = []

    def handler(request):
        calls.append(1)
        return httpx.Response(status, json={"message": "no"})

    c = McpClient("http://x/api/mcp", TOKEN, POLICY, transport=httpx.MockTransport(handler), sleep=lambda s: _noop())
    with pytest.raises(McpDenied):
        await c.discover()
    assert len(calls) == 1


async def _noop():
    return None


async def test_a_forged_token_is_refused():
    s = FakeMcpServer()
    c, _ = make(s, token=make_token(signature="forged"))
    with pytest.raises(McpDenied):
        await c.discover()


# ----------------------------------------------------------------------------------------------------- retries and timeouts
async def test_transient_failures_are_retried_with_exponential_backoff_then_succeed():
    s = FakeMcpServer()
    c, slept = make(s, backoff_seconds=0.5, max_retries=3)
    await c.discover()
    s.fail_next = [503, 429]
    res = await c.call_tool("github.repository.get", {"repository": "acme/widgets"})

    assert res.result["default_branch"] == "main"
    assert slept == [0.5, 1.0]
    outcomes = [e.outcome for e in c.audit if e.event == "mcp.call"]
    assert outcomes == ["retry", "retry", "ok"]


async def test_retries_are_bounded_and_the_final_failure_is_reported():
    s = FakeMcpServer()
    c, slept = make(s, max_retries=2)
    await c.discover()
    s.fail_next = [503] * 10
    with pytest.raises(McpTransient, match="gave up after 3 attempt"):
        await c.call_tool("github.repository.get", {"repository": "acme/widgets"})
    assert len(slept) == 2 and len(s.fail_next) == 7  # 3 attempts used, never more
    assert [e.outcome for e in c.audit if e.event == "mcp.call"] == ["retry", "retry", "failed"]


async def test_a_client_error_is_not_retried():
    s = FakeMcpServer()
    c, slept = make(s)
    await c.discover()
    s.fail_next = [422]
    with pytest.raises(McpInvalid):
        await c.call_tool("github.repository.get", {"repository": "acme/widgets"})
    assert slept == []


async def test_a_timeout_is_retried_a_bounded_number_of_times():
    s = FakeMcpServer()
    c, slept = make(s, max_retries=2)
    await c.discover()
    s.fail_next = ["timeout", "timeout", "timeout", "timeout"]
    with pytest.raises(McpTransient, match="unreachable"):
        await c.call_tool("github.repository.get", {"repository": "acme/widgets"})
    assert len(slept) == 2 and s.fail_next == ["timeout"]


async def test_each_call_gets_the_servers_declared_timeout_within_the_ceiling():
    s = FakeMcpServer()
    c, _ = make(s, default_timeout=5, max_timeout=40)
    await c.call_tool("github.repository.get", {"repository": "acme/widgets"})
    timeout = s.calls("github.repository.get")[0]["timeout"]
    declared = s.catalog["github.repository.get"]["_meta"]["lms/timeout_seconds"]
    assert timeout["read"] == min(declared + 5, 40)

    c2, _ = make(s, default_timeout=5, max_timeout=12)
    await c2.call_tool("github.repository.get", {"repository": "acme/widgets"})
    assert s.calls("github.repository.get")[-1]["timeout"]["read"] == 12  # clamped to the ceiling


async def test_a_tool_reported_internal_error_is_transient_but_a_refusal_is_not():
    s = FakeMcpServer()
    c, slept = make(s)
    await c.discover()

    s.garbage_for.clear()
    orig = s.handler

    def failing(request):
        resp = orig(request)
        if json.loads(request.content).get("method") == "tools/call":
            return FakeMcpServer._error_result(1, "An internal server error occurred.")
        return resp

    c2 = McpClient("http://x/api/mcp", TOKEN, POLICY, transport=httpx.MockTransport(failing), sleep=lambda s_: _noop(), max_retries=1)
    with pytest.raises(McpTransient):
        await c2.call_tool("github.repository.get", {"repository": "acme/widgets"})

    def refusing(request):
        if json.loads(request.content).get("method") == "tools/call":
            return FakeMcpServer._error_result(1, "GitHub has no such repository, path or item (HTTP 404)")
        return orig(request)

    c3 = McpClient("http://x/api/mcp", TOKEN, POLICY, transport=httpx.MockTransport(refusing), sleep=lambda s_: _noop())
    with pytest.raises(McpToolRefused, match="404"):
        await c3.call_tool("github.repository.get", {"repository": "acme/widgets"})


# --------------------------------------------------------------------------------------------------------- idempotency
async def test_a_write_without_a_key_is_refused_before_it_is_sent():
    s = FakeMcpServer()
    c, _ = make(s)
    prev = await c.call_tool("github.issue.comment", COMMENT, idempotency_key="k", expect="preview")
    with pytest.raises(McpInvalid, match="idempotency key"):
        await c.call_tool("github.issue.comment", COMMENT, confirmation_token=prev.confirmation.token)
    assert s.executions == []


async def test_a_preview_needs_no_key_and_acts_on_nothing():
    s = FakeMcpServer()
    c, _ = make(s)
    prev = await c.call_tool("github.issue.comment", COMMENT, expect="preview")
    assert prev.mode == "preview" and prev.confirmation.token and s.executions == []


async def test_the_idempotency_key_is_deterministic_per_run_tool_and_arguments():
    a = idempotency_key_for("run1", "github.issue.comment", COMMENT)
    assert a == idempotency_key_for("run1", "github.issue.comment", dict(reversed(list(COMMENT.items()))))
    assert a != idempotency_key_for("run2", "github.issue.comment", COMMENT)
    assert a != idempotency_key_for("run1", "github.issue.comment", {**COMMENT, "body": "other"})
    assert len(a) <= 128


async def test_a_lost_reply_after_a_write_is_retried_with_the_same_key_and_the_write_happens_once():
    s = FakeMcpServer()
    c, slept = make(s)
    key = idempotency_key_for("run9", "github.issue.comment", COMMENT)
    prev = await c.call_tool("github.issue.comment", COMMENT, idempotency_key=key, expect="preview")
    s.fail_next = ["timeout_after"]  # the server performs the write, then the reply is lost

    done = await c.call_tool("github.issue.comment", COMMENT, idempotency_key=key, confirmation_token=prev.confirmation.token, expect="execute")

    assert len(s.executions) == 1
    assert done.idempotent_replay is True and done.result["posted"] is True
    assert len(slept) == 1
    sent = s.calls("github.issue.comment")[-1]
    assert sent["headers"]["idempotency-key"] == key and sent["params"]["arguments"]["idempotency_key"] == key


async def test_a_confirmation_token_cannot_be_spent_twice():
    s = FakeMcpServer()
    c, _ = make(s)
    prev = await c.call_tool("github.issue.comment", COMMENT, idempotency_key="k-a", expect="preview")
    await c.call_tool("github.issue.comment", COMMENT, idempotency_key="k-a", confirmation_token=prev.confirmation.token)
    with pytest.raises(McpToolRefused, match="already been used"):
        await c.call_tool("github.issue.comment", COMMENT, idempotency_key="k-b", confirmation_token=prev.confirmation.token)
    assert len(s.executions) == 1


# ---------------------------------------------------------------------------------------------------------- tenant isolation
async def test_a_confirmation_token_from_another_institute_or_user_is_refused_by_the_server():
    s = FakeMcpServer()
    a, _ = make(s)
    prev = await a.call_tool("github.issue.comment", COMMENT, idempotency_key="k", expect="preview")

    for other_token in (make_token(user=7, institute="260"), make_token(user=9, institute="259")):
        b, _ = make(s, token=other_token)
        with pytest.raises(McpToolRefused, match="invalid"):
            await b.call_tool("github.issue.comment", COMMENT, idempotency_key="k", confirmation_token=prev.confirmation.token)
    assert s.executions == []


# ---------------------------------------------------------------------------------------------------------- secret isolation
async def test_the_bearer_token_is_in_the_authorization_header_only_never_in_audit_events_or_errors():
    s = FakeMcpServer()
    c, _ = make(s)
    await c.call_tool("github.repository.get", {"repository": "acme/widgets"})
    s.fail_next = [503] * 5
    with pytest.raises(McpTransient) as e:
        await c.call_tool("github.pulls.list", {"repository": "acme/widgets"})

    blob = json.dumps([ev.as_dict() for ev in c.audit]) + e.value.message
    secret = TOKEN.split(".")[1]
    assert TOKEN not in blob and secret not in blob
    assert s.requests[0]["headers"]["authorization"] == f"Bearer {TOKEN}"
    assert TOKEN not in repr(c.audit)


async def test_a_bearer_token_echoed_by_an_upstream_error_is_scrubbed():
    def handler(request):
        return httpx.Response(422, json={"message": f"bad request for Bearer {TOKEN}"})

    c = McpClient("http://x/api/mcp", TOKEN, POLICY, transport=httpx.MockTransport(handler))
    with pytest.raises(McpInvalid) as e:
        await c.discover()
    assert TOKEN not in e.value.message and "Bearer ***" in e.value.message


async def test_audit_events_carry_tenant_user_tool_version_and_argument_names_but_no_values():
    s = FakeMcpServer()
    c, _ = make(s)
    await c.call_tool("github.issue.comment", COMMENT, idempotency_key="my-secret-run-key", expect="preview")
    ev = next(e for e in c.audit if e.event == "mcp.call").as_dict()

    assert (ev["tenant"], ev["user"], ev["tool"], ev["tool_version"], ev["outcome"]) == ("259", "7", "github.issue.comment", "1.0.0", "ok")
    assert ev["arguments"] == ["body", "issue_number", "repository"]
    blob = json.dumps(ev)
    assert "Build is green." not in blob and "my-secret-run-key" not in blob  # values and the raw key are not recorded
    assert ev["idempotency_key_sha"] and ev["request_id"]


# ------------------------------------------------------------------------------------------------- signed client identity
async def test_requests_are_signed_when_a_secret_is_configured_and_the_server_accepts_them():
    s = FakeMcpServer()
    s.client_secret = "shared-secret"
    c, _ = make(s, client_secret="shared-secret")
    res = await c.call_tool("github.repository.get", {"repository": "acme/widgets"})
    assert res.result["default_branch"] == "main"
    h = s.calls("github.repository.get")[0]["headers"]
    assert len(h["x-mcp-client-signature"]) == 64 and h["x-mcp-client-timestamp"].isdigit()
    assert "shared-secret" not in json.dumps([e.as_dict() for e in c.audit]) and "shared-secret" not in repr(h)


async def test_a_wrong_or_missing_secret_is_refused_as_an_unverified_identity():
    for secret in ("wrong-secret", ""):
        s = FakeMcpServer()
        s.client_secret = "shared-secret"
        c, _ = make(s, client_secret=secret)
        with pytest.raises(McpDenied, match="could not be verified"):
            await c.call_tool("github.repository.get", {"repository": "acme/widgets"})
        assert s.executions == []
        await c.aclose()


async def test_a_signature_cannot_be_reused_with_another_users_token():
    s = FakeMcpServer()
    s.client_secret = "shared-secret"
    a, _ = make(s, client_secret="shared-secret")
    await a.call_tool("github.repository.get", {"repository": "acme/widgets"})
    stolen = s.calls("github.repository.get")[0]["headers"]
    handler = s.handler

    def replay(request: httpx.Request) -> httpx.Response:  # another user's token, with the first user's signature headers
        request.headers["x-mcp-client-signature"] = stolen["x-mcp-client-signature"]
        request.headers["x-mcp-client-timestamp"] = stolen["x-mcp-client-timestamp"]
        return handler(request)

    b = McpClient("http://x/api/mcp", make_token(user=9, institute="259"), POLICY, transport=httpx.MockTransport(replay))
    with pytest.raises(McpDenied, match="could not be verified"):
        await b.call_tool("github.repository.get", {"repository": "acme/widgets"})
