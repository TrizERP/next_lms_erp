"""TEST DOUBLE ONLY (never imported by the service). An in-process stand-in for Laravel's ``/api/mcp`` JSON-RPC endpoint.

What is real and what is not:
* ``tests/fixtures/mcp_tools_list.json`` is the REAL ``tools/list`` metadata, dumped from the Laravel tool classes
  (version, capabilities, tenant scope, permissions, schemas, fingerprints). The client is tested against the genuine contract.
* The *behaviour* here (token claims, the pilot allow-list, single-use confirmation tokens, idempotency replay, GitHub results) is
  a re-statement of what the PHP side does, so the Python client and graph can be exercised without a database or a network.
  The PHP side proves its own behaviour in ``tests/Feature/McpCentralServerTest.php``. This file proves nothing about Laravel or
  GitHub, and no test here should be read as a live integration.
"""
from __future__ import annotations

import base64
import hashlib
import hmac
import json
import time
import uuid
from pathlib import Path

import httpx

from tests.fake_laravel import valid_signature


def _claims(token: str) -> dict:
    """Stands in for Laravel's JWT validation: the signature must be the fixture's, else the token is refused."""
    head, payload, sig = token.split(".")
    if not valid_signature(token):
        raise ValueError("bad signature")
    return json.loads(base64.urlsafe_b64decode(payload + "=" * (-len(payload) % 4)))


FIXTURE = Path(__file__).parent / "fixtures" / "mcp_tools_list.json"
SANDBOX = {"acme/sandbox"}
READABLE = {"acme/widgets"} | SANDBOX
ALLOWED_FOR_ORCHESTRATOR = {"github.repository.get", "github.pulls.list", "github.file.read", "github.issue.comment", "orchestration.agents", "orchestration.run_status"}


def tools_list() -> dict:
    return json.loads(FIXTURE.read_text(encoding="utf-8"))


class FakeMcpServer:
    def __init__(self, institutes: str = "259,260"):
        self.catalog = {t["name"]: t for t in tools_list()["tools"]}
        self.institutes = institutes
        self.requests: list[dict] = []  # every JSON-RPC request seen: {method, params, headers, timeout}
        self.executions: list[dict] = []  # writes that really happened
        self.audit: list[dict] = []
        self.fail_next: list[object] = []  # each: an HTTP status int, "timeout", or "timeout_after" (executes, then loses the reply)
        self.tokens: dict[str, dict] = {}
        self.idem: dict[str, dict] = {}
        self.previews_changed = False
        self.client_secret = ""  # when set, a request naming the orchestrator must be signed, as Laravel does
        self.garbage_for: dict[str, object] = {}  # tool -> a raw structuredContent to return instead of the real one

    # -------------------------------------------------------------------------------------------------------------- helpers
    def calls(self, tool: str | None = None) -> list[dict]:
        return [r for r in self.requests if r["method"] == "tools/call" and (tool is None or r["params"]["name"] == tool)]

    @staticmethod
    def _rpc(id_, result=None, error=None) -> httpx.Response:
        body = {"jsonrpc": "2.0", "id": id_}
        body.update({"error": error} if error else {"result": result})
        return httpx.Response(200, json=body)

    @staticmethod
    def _error_result(id_, text: str) -> httpx.Response:
        return FakeMcpServer._rpc(id_, {"content": [{"type": "text", "text": text}], "isError": True})

    @staticmethod
    def _ok(id_, tool: str, payload: dict) -> httpx.Response:
        structured = {"tool": tool, "result": payload}
        return FakeMcpServer._rpc(id_, {"content": [{"type": "text", "text": json.dumps(structured)}], "structuredContent": structured, "isError": False})

    # ---------------------------------------------------------------------------------------------------------------- handler
    def handler(self, request: httpx.Request) -> httpx.Response:
        auth = request.headers.get("authorization", "")
        try:
            claims = _claims(auth.removeprefix("Bearer ").strip())
        except Exception:
            return httpx.Response(401, json={"success": False, "message": "MCP authentication token is invalid or expired."})
        body = json.loads(request.content or b"{}")
        method = body.get("method", "")
        if self.client_secret and request.headers.get("x-mcp-client") and method == "tools/call":  # Laravel verifies on tool calls
            ts = request.headers.get("x-mcp-client-timestamp", "0")
            bearer_sha = hashlib.sha256(auth.removeprefix("Bearer ").strip().encode()).hexdigest()
            want = hmac.new(self.client_secret.encode(), f"{request.headers['x-mcp-client'].lower()}.{ts}.{bearer_sha}".encode(), hashlib.sha256).hexdigest()
            if not hmac.compare_digest(want, request.headers.get("x-mcp-client-signature", "")) or abs(time.time() - int(ts or 0)) > 300:
                return httpx.Response(200, json={"jsonrpc": "2.0", "id": body.get("id"), "result": {"content": [{"type": "text", "text": "The client identity could not be verified."}], "isError": True}})
        if method.startswith("notifications/"):
            return httpx.Response(202)
        tenant, user = str(claims["sub_institute_id"]).split(",")[0], str(claims["id"])
        is_admin = int(claims.get("is_admin", 0)) >= 1
        self.requests.append({"method": method, "params": body.get("params", {}), "headers": dict(request.headers), "tenant": tenant, "user": user,
                              "timeout": request.extensions.get("timeout")})
        rid = body.get("id")

        if method == "initialize":
            return httpx.Response(200, json={"jsonrpc": "2.0", "id": rid, "result": {"protocolVersion": "2025-06-18", "capabilities": {"tools": {}},
                                                                                     "serverInfo": {"name": "fake", "version": "1"}}}, headers={"MCP-Session-Id": "sess-1"})
        if method == "tools/list":
            if self.fail_next and self.fail_next[0] in (500, 502, 503, 429):
                return httpx.Response(int(self.fail_next.pop(0)), json={"message": "down"})
            return self._rpc(rid, {"tools": list(self.catalog.values())})
        if method != "tools/call":
            return self._rpc(rid, error={"code": -32601, "message": f"The method [{method}] was not found."})

        if self.fail_next:
            nxt = self.fail_next[0]
            if isinstance(nxt, int):
                self.fail_next.pop(0)
                return httpx.Response(nxt, json={"message": "failure injected"})
            if nxt == "timeout":
                self.fail_next.pop(0)
                raise httpx.ReadTimeout("timed out", request=request)

        name, args = body["params"]["name"], dict(body["params"].get("arguments") or {})
        header_key = request.headers.get("idempotency-key")
        client = request.headers.get("x-mcp-client")
        tool = self.catalog.get(name)
        if tool is None:
            return self._rpc(rid, error={"code": -32602, "message": f"Tool [{name}] not found."})

        def audit(outcome: str, status: int = 200) -> None:
            self.audit.append({"tool": name, "tenant": tenant, "user": user, "outcome": outcome, "status": status, "client": client,
                               "args": sorted(k for k in args if k not in ("confirmation_token", "idempotency_key"))})

        meta = tool["_meta"]
        writes = not tool["annotations"]["readOnlyHint"]
        if client == "orchestrator":
            if name not in ALLOWED_FOR_ORCHESTRATOR:
                audit("error", 403)
                return self._error_result(rid, "This tool is not on the approved list for this client.")
            if writes and not meta["lms/permissions"]["sandbox_only"]:
                audit("error", 403)
                return self._error_result(rid, "Only approved sandbox actions are available to this client.")
            if writes and args.get("confirmation_token") and not (header_key or args.get("idempotency_key")):
                audit("error", 422)
                return self._error_result(rid, "A write from this client must carry an idempotency key.")
        if "admin" in meta["lms/permissions"]["roles"] and "staff" not in meta["lms/permissions"]["roles"] and not is_admin:
            audit("error", 403)
            return self._error_result(rid, "This tool is available to administrators only.")

        if name in self.garbage_for:
            audit("success")
            return self._rpc(rid, {"content": [], "structuredContent": self.garbage_for[name], "isError": False})

        repo = str(args.get("repository", "")).lower()
        if name.startswith("github.") and repo not in READABLE:
            audit("error", 403)
            return self._error_result(rid, "This repository is not on the approved list for MCP access.")

        if not writes:
            audit("success")
            return self._ok(rid, name, {"mode": "execute", "requires_confirmation": False, "result": self._read(name, repo)})

        # ---- the one write: github.issue.comment (confirmable, sandbox only, idempotent)
        if repo not in SANDBOX:
            audit("error", 403)
            return self._error_result(rid, "Writes are limited to approved sandbox repositories, and this is not one.")
        token = args.get("confirmation_token")
        if not token:
            preview = {"action": "Post a comment", "repository": repo, "issue_number": args["issue_number"], "body": args["body"] + (" (changed)" if self.previews_changed else ""),
                       "sandbox": True}
            tok = str(uuid.uuid4())
            self.tokens[tok] = {"tenant": tenant, "user": user, "used": False, "args": args}
            audit("preview")
            return self._ok(rid, name, {"mode": "preview", "requires_confirmation": True, "confirmation": {"token": tok, "expires_at": "2099-01-01T00:00:00+00:00"}, "preview": preview})

        key = header_key or args.get("idempotency_key")
        scope = f"{tenant}|{user}|{name}|{key}"
        if key and scope in self.idem:
            audit("replayed")
            return self._ok(rid, name, {**self.idem[scope], "idempotent_replay": True})
        rec = self.tokens.get(token)
        if not rec or rec["tenant"] != tenant or rec["user"] != user:
            audit("error", 422)
            return self._error_result(rid, "Confirmation token is invalid.")
        if rec["used"]:
            audit("error", 422)
            return self._error_result(rid, "Confirmation token has already been used.")
        rec["used"] = True
        self.executions.append({"tenant": tenant, "user": user, "args": {k: v for k, v in rec["args"].items() if k not in ("confirmation_token", "idempotency_key")}})
        payload = {"mode": "execute", "requires_confirmation": False, "confirmed": True,
                   "result": {"repository": repo, "issue_number": args["issue_number"], "comment_id": 1000 + len(self.executions), "html_url": "https://github.invalid/c",
                              "posted": True, "already_posted": False}}
        if key:
            self.idem[scope] = payload
        audit("success")
        if self.fail_next and self.fail_next[0] == "timeout_after":  # the write happened; the reply never arrives
            self.fail_next.pop(0)
            raise httpx.ReadTimeout("timed out after the write", request=request)
        return self._ok(rid, name, payload)

    @staticmethod
    def _read(name: str, repo: str) -> dict:
        if name == "github.repository.get":
            return {"repository": repo, "description": "d", "default_branch": "main", "private": True, "archived": False, "open_issues_count": 1, "pushed_at": None,
                    "html_url": "u", "sandbox": repo in SANDBOX}
        if name == "github.pulls.list":
            return {"repository": repo, "state": "open", "count": 1, "pulls": [{"number": 3, "title": "Fix"}]}
        if name == "github.file.read":
            return {"repository": repo, "path": "README.md", "sha": "abc", "size": 5, "content": "hello"}
        return {"agents": []}

    def transport(self) -> httpx.MockTransport:
        return httpx.MockTransport(self.handler)
