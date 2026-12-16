"""All 32 routes of the Autonomous Development reference are covered, with the document's exact paths.

The coverage test reads the real Laravel route file (routes/ai.php in the ERP repo), so it fails if Laravel gains or changes a route
that this service does not know about. The routing tests use a recording transport: they prove what this service SENDS (method, path,
query, body, bearer) and that the session is checked first; they do not prove how Laravel answers (that needs the real backend).
"""
import json
import re
from pathlib import Path

import httpx
import pytest

from app import backend_api
from tests.fake_laravel import FakeAutonomousDev, make_token
from tests.test_api_workflow import Harness

ROUTES_FILE = Path(__file__).resolve().parents[3] / "routes" / "ai.php"

# The 14 calls the checkpointed workflow makes itself (app/laravel.py, first half) -- by (method, path template).
WORKFLOW_ROUTES = {
    ("GET", "/workflow"), ("GET", "/agents"), ("POST", "/projects/{}/requirements"), ("GET", "/requirements/{}"),
    ("POST", "/requirements/{}/clarifications"), ("POST", "/requirements/{}/start"), ("POST", "/requirements/{}/advance"),
    ("GET", "/requirements/{}/progress"), ("POST", "/requirements/{}/cancel"), ("GET", "/requirements/{}/tasks"),
    ("POST", "/tasks/{}/assignment"), ("GET", "/tasks/{}/executions"), ("GET", "/approvals/{}"), ("POST", "/approvals/{}/decision"),
}


def laravel_routes() -> set[tuple[str, str]]:
    src = ROUTES_FILE.read_text(encoding="utf-8")
    block = src[src.index("Route::prefix('autonomous-dev')"):]
    block = block[: block.index("});")]
    found = set()
    for verb, path in re.findall(r"Route::(get|post|patch|delete)\('([^']+)'", block):
        found.add((verb.upper(), re.sub(r"\{[^}]+\}", "{}", path)))
    return found


def our_routes() -> set[tuple[str, str]]:
    out = set(WORKFLOW_ROUTES)
    for method, pattern, _ in backend_api.ROUTES:
        out.add((method, "/" + re.sub(r"\(\\d\+\)", "{}", pattern)))
    return out


@pytest.mark.skipif(not ROUTES_FILE.exists(), reason="the ERP repo's routes file is not next to this service")
def test_every_route_of_the_reference_is_covered_exactly():
    laravel = laravel_routes()
    assert len(laravel) == 32
    assert our_routes() == laravel  # nothing missing, nothing invented


def test_the_workflow_routes_are_really_wrapped_by_the_client():
    from app.laravel import AutonomousDevClient

    src = Path(__file__).resolve().parents[1].joinpath("app", "laravel.py").read_text(encoding="utf-8")
    used = {(m, re.sub(r"\{[^}]+\}", "{}", p)) for m, p in re.findall(r'self\._call\("([A-Z]+)", f?"([^"]+)"', src)}
    assert WORKFLOW_ROUTES <= used and our_routes() == used
    assert AutonomousDevClient


class Recorder:
    """Records what reaches 'Laravel'. Auth and role checks reuse the fake's, so a bad session never gets as far as a route."""

    def __init__(self):
        self.fake = FakeAutonomousDev(institute="259")
        self.sent: list[dict] = []

    async def __call__(self, request: httpx.Request) -> httpx.Response:
        path = request.url.path.split("/autonomous-dev", 1)[-1]
        if path in ("/workflow", "/agents"):
            return await self.fake.handle(request)
        gate = await self.fake.handle(httpx.Request("GET", request.url.copy_with(path="/api/ai/autonomous-dev/workflow"), headers=request.headers))
        if gate.status_code in (401, 403):
            return gate
        self.sent.append({"method": request.method, "path": path, "query": dict(request.url.params), "body": json.loads(request.content) if request.content else None,
                          "auth": request.headers.get("authorization", "")})
        return httpx.Response(200, json={"success": True, "message": "OK", "data": {"echo": path}, "errors": None})


class RecHarness(Harness):
    def __init__(self, tmp_path):
        super().__init__(tmp_path)
        self.rec = Recorder()

    async def __aenter__(self):
        import app.main as main
        from app.config import Settings  # noqa: F401

        self.app = main.create_app(self.settings, transport=httpx.MockTransport(self.rec))
        self.ctx = self.app.router.lifespan_context(self.app)
        await self.ctx.__aenter__()
        self.http = httpx.AsyncClient(transport=httpx.ASGITransport(app=self.app), base_url="http://svc")
        return self


TOKEN = make_token(user=7, institute="259")
H = {"Authorization": f"Bearer {TOKEN}"}

CASES = [
    ("GET", "/backend/projects?status=active", None, "GET", "/projects", {"status": "active"}, None),
    ("POST", "/backend/projects", {"name": "P", "code": "p"}, "POST", "/projects", {}, {"name": "P", "code": "p"}),
    ("GET", "/backend/projects/5", None, "GET", "/projects/5", {}, None),
    ("PATCH", "/backend/projects/5", {"name": "Q"}, "PATCH", "/projects/5", {}, {"name": "Q"}),
    ("DELETE", "/backend/projects/5", None, "DELETE", "/projects/5", {}, None),
    ("GET", "/backend/projects/5/repositories", None, "GET", "/projects/5/repositories", {}, None),
    ("POST", "/backend/projects/5/repositories", {"name": "r"}, "POST", "/projects/5/repositories", {}, {"name": "r"}),
    ("GET", "/backend/repositories/9", None, "GET", "/repositories/9", {}, None),
    ("PATCH", "/backend/repositories/9", {"name": "r2"}, "PATCH", "/repositories/9", {}, {"name": "r2"}),
    ("GET", "/backend/requirements?status=draft", None, "GET", "/requirements", {"status": "draft"}, None),
    ("GET", "/backend/requirements/3", None, "GET", "/requirements/3", {}, None),
    ("GET", "/backend/requirements/3/progress", None, "GET", "/requirements/3/progress", {}, None),
    ("GET", "/backend/requirements/3/tasks", None, "GET", "/requirements/3/tasks", {}, None),
    ("POST", "/backend/requirements/3/tasks", {"title": "t"}, "POST", "/requirements/3/tasks", {}, {"title": "t"}),
    ("GET", "/backend/tasks/4", None, "GET", "/tasks/4", {}, None),
    ("PATCH", "/backend/tasks/4", {"title": "u"}, "PATCH", "/tasks/4", {}, {"title": "u"}),
    ("POST", "/backend/tasks/4/status", {"status": "in_progress"}, "POST", "/tasks/4/status", {}, {"status": "in_progress"}),
    ("POST", "/backend/tasks/4/dependencies", {"depends_on_task_id": 2}, "POST", "/tasks/4/dependencies", {}, {"depends_on_task_id": 2}),
    ("DELETE", "/backend/tasks/4/dependencies/2", None, "DELETE", "/tasks/4/dependencies/2", {}, None),
    ("POST", "/backend/tasks/4/assignment", {"agent_key": "dev_x", "reason": "fits"}, "POST", "/tasks/4/assignment", {}, {"agent_key": "dev_x", "reason": "fits"}),
    ("DELETE", "/backend/tasks/4/assignment", None, "DELETE", "/tasks/4/assignment", {}, None),
    ("GET", "/backend/tasks/4/executions", None, "GET", "/tasks/4/executions", {}, None),
    ("GET", "/backend/approvals?status=pending", None, "GET", "/approvals", {"status": "pending"}, None),
    ("GET", "/backend/approvals/6", None, "GET", "/approvals/6", {}, None),
]


@pytest.mark.parametrize("method,url,payload,want_method,want_path,want_query,want_body", CASES)
async def test_each_route_sends_the_documents_call_with_the_callers_own_token(tmp_path, method, url, payload, want_method, want_path, want_query, want_body):
    async with RecHarness(tmp_path) as h:
        r = await h.http.request(method, url, json=payload, headers=H)
        assert r.status_code == 200, r.text
        assert r.json() == {"echo": want_path}
        sent = h.rec.sent[-1]
        assert (sent["method"], sent["path"], sent["query"], sent["body"]) == (want_method, want_path, want_query, want_body)
        assert sent["auth"] == f"Bearer {TOKEN}"


async def test_the_institute_cannot_be_chosen_through_these_routes(tmp_path):
    async with RecHarness(tmp_path) as h:
        assert (await h.http.get("/backend/projects?sub_institute_id=1", headers=H)).status_code == 422
        assert (await h.http.post("/backend/projects", json={"name": "x", "sub_institute_id": 1}, headers=H)).status_code == 422
        assert (await h.http.get("/backend/projects", headers={**H, "X-MCP-Institute-Id": "1"})).status_code == 403
        assert h.rec.sent == []


async def test_unlisted_and_workflow_driving_calls_are_not_reachable_here(tmp_path):
    async with RecHarness(tmp_path) as h:
        for method, url in [("POST", "/backend/requirements/3/start"), ("POST", "/backend/requirements/3/advance"), ("POST", "/backend/requirements/3/cancel"),
                            ("POST", "/backend/approvals/6/decision"), ("POST", "/backend/requirements/3/clarifications"), ("GET", "/backend/workflow"),
                            ("GET", "/backend/projects/abc"), ("DELETE", "/backend/requirements/3"), ("GET", "/backend/%2e%2e/tasks"), ("GET", "/backend/projects/5%2f..%2f..")]:
            assert (await h.http.request(method, url, json={} if method == "POST" else None, headers=H)).status_code == 404, url
        assert h.rec.sent == []


async def test_missing_expired_non_admin_and_forged_sessions_reach_no_route(tmp_path):
    async with RecHarness(tmp_path) as h:
        bad = [{}, {"Authorization": "Bearer nonsense"}, {"Authorization": f"Bearer {make_token(exp_in=-10)}"},
               {"Authorization": f"Bearer {make_token(admin=0)}"}, {"Authorization": f"Bearer {make_token(signature='forged')}"}]
        wanted = [401, 401, 401, 403, 401]
        for headers, want in zip(bad, wanted):
            assert (await h.http.get("/backend/projects", headers=headers)).status_code == want
            assert (await h.http.delete("/backend/projects/5", headers=headers)).status_code == want
        assert h.rec.sent == []


async def test_a_session_that_ends_blocks_state_changing_calls_but_nothing_is_cached_for_them(tmp_path):
    async with RecHarness(tmp_path) as h:
        assert (await h.http.get("/backend/projects", headers=H)).status_code == 200
        h.rec.fake.revoked = True  # reads may use the 60 s cache; a write must ask Laravel again
        assert (await h.http.delete("/backend/projects/5", headers=H)).status_code == 401
        assert (await h.http.post("/backend/projects", json={"name": "x"}, headers=H)).status_code == 401
        assert [s["method"] for s in h.rec.sent] == ["GET"]


async def test_bad_bodies_are_refused_before_laravel_is_called(tmp_path):
    async with RecHarness(tmp_path) as h:
        assert (await h.http.post("/backend/projects", content=b"not json", headers={**H, "Content-Type": "application/json"})).status_code == 422
        assert (await h.http.post("/backend/projects", content=b"[1,2]", headers={**H, "Content-Type": "application/json"})).status_code == 422
        assert (await h.http.post("/backend/projects", content=b'{"a":"' + b"x" * 40000 + b'"}', headers={**H, "Content-Type": "application/json"})).status_code == 413
        assert (await h.http.get("/backend/projects?bad key=1", headers=H)).status_code == 422
        assert h.rec.sent == []


async def test_laravels_refusals_pass_through_as_their_own_status(tmp_path):
    fake = FakeAutonomousDev(institute="259")

    async def refuse(request: httpx.Request) -> httpx.Response:
        path = request.url.path.split("/autonomous-dev", 1)[-1]
        if path == "/workflow":
            return await fake.handle(request)
        code = {"/projects/1": 404, "/projects/2": 422, "/projects/3": 409, "/projects/4": 503}[path]
        return httpx.Response(code, json={"success": False, "message": "no", "data": None, "errors": {"name": ["bad"]}})

    h = Harness(tmp_path)
    import app.main as main

    app = main.create_app(h.settings, transport=httpx.MockTransport(refuse))
    async with app.router.lifespan_context(app):
        async with httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url="http://svc") as http:
            got = [(await http.get(f"/backend/projects/{i}", headers=H)).status_code for i in (1, 2, 3, 4)]
    assert got == [404, 422, 409, 502]  # a 5xx is reported as a gateway failure, never as success
