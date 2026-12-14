"""Signature, expiry, issuer and audience checks for the session token (app/auth.py), and the MCP routes' refusal to trust unverified claims."""
import base64
import json
import time

import httpx
import pytest

from app.auth import AuthError, verify_claims
from app.config import Settings
from app.main import create_app
from tests.fake_laravel import TEST_JWT_SECRET, make_token, sign
from tests.fake_mcp import FakeMcpServer


def b64(d) -> str:
    return base64.urlsafe_b64encode(json.dumps(d).encode()).rstrip(b"=").decode()


def tok(payload: dict, alg="HS256", secret=TEST_JWT_SECRET) -> str:
    si = f"{b64({'typ': 'JWT', 'alg': alg})}.{b64(payload)}"
    return f"{si}.{sign(si, secret)}"


def good(**over):
    p = {"id": 7, "sub_institute_id": "259", "exp": int(time.time()) + 600}
    p.update(over)
    return p


def v(token, **kw):
    return verify_claims(token, TEST_JWT_SECRET, **kw)


def test_a_correctly_signed_unexpired_token_is_accepted():
    c = v(tok(good()))
    assert (c.user_id, c.institute_id) == ("7", "259")


@pytest.mark.parametrize("make", [
    lambda: tok(good(), secret="another-secret"),                                         # wrong key
    lambda: make_token(signature="forged"),                                               # junk signature
    lambda: tok(good(), alg="none"),                                                      # alg=none
    lambda: tok(good(), alg="HS512"),                                                     # algorithm swap
    lambda: tok(good(exp=int(time.time()) - 5)),                                          # expired
    lambda: tok({"id": 7, "sub_institute_id": "259"}),                                    # no exp
    lambda: tok(good(nbf=int(time.time()) + 600)),                                        # not yet valid
])
def test_bad_tokens_are_refused(make):
    with pytest.raises(AuthError):
        v(make())


def test_an_edited_payload_with_the_original_signature_is_refused():
    head, payload, sig = tok(good()).split(".")
    edited = b64(good(sub_institute_id="1"))
    with pytest.raises(AuthError):
        v(f"{head}.{edited}.{sig}")


def test_issuer_and_audience_are_enforced_when_configured():
    assert v(tok(good(iss="lms", aud="orchestrator")), issuer="lms", audience="orchestrator")
    assert v(tok(good(iss="lms", aud=["a", "orchestrator"])), audience="orchestrator")
    with pytest.raises(AuthError):
        v(tok(good(iss="evil")), issuer="lms")
    with pytest.raises(AuthError):
        v(tok(good(aud="someone-else")), audience="orchestrator")
    with pytest.raises(AuthError):
        v(tok(good()), audience="orchestrator")  # configured but absent


def test_leeway_allows_small_clock_skew_only():
    assert v(tok(good(exp=int(time.time()) - 5)), leeway=30)
    with pytest.raises(AuthError):
        v(tok(good(exp=int(time.time()) - 60)), leeway=30)


def test_no_secret_means_verification_is_refused_not_skipped():
    with pytest.raises(AuthError) as e:
        verify_claims(tok(good()), "")
    assert e.value.status == 503


async def _client(tmp_path, **settings):
    s = Settings(sqlite_path=str(tmp_path / "cp.sqlite"), retry_backoff_seconds=0, backend_environments={"local": "http://local.test"}, backend_env="local", **settings)
    app = create_app(s, transport=FakeMcpServer().transport())
    ctx = app.router.lifespan_context(app)
    await ctx.__aenter__()
    return app, ctx, httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url="http://svc")


@pytest.mark.asyncio
async def test_mcp_run_routes_refuse_to_run_unverified_when_no_secret_is_configured(tmp_path):
    app, ctx, http = await _client(tmp_path)
    try:
        r = await http.get("/mcp/runs", headers={"Authorization": f"Bearer {make_token()}"})
        assert r.status_code == 503
    finally:
        await http.aclose()
        await ctx.__aexit__(None, None, None)


@pytest.mark.asyncio
async def test_mcp_run_routes_refuse_a_forged_or_edited_token_and_accept_a_signed_one(tmp_path):
    app, ctx, http = await _client(tmp_path, jwt_secret=TEST_JWT_SECRET)
    try:
        h = lambda t: {"Authorization": f"Bearer {t}"}
        assert (await http.get("/mcp/runs", headers=h(make_token(signature="forged")))).status_code == 401
        head, payload, sig = make_token(institute="259").split(".")
        edited = f"{head}.{b64(good(sub_institute_id='1'))}.{sig}"
        assert (await http.get("/mcp/runs", headers=h(edited))).status_code == 401
        assert (await http.get("/mcp/runs", headers=h(make_token(institute="259")))).status_code == 200
    finally:
        await http.aclose()
        await ctx.__aexit__(None, None, None)
