"""MCP client for the central LMS MCP server (``{BACKEND}/api/mcp``, JSON-RPC over HTTP).

This is how the LangGraph workflows reach tools. It is deliberately the *client* half of a strict boundary:

* The server (Laravel) owns authentication, the role and tenant checks, the pilot allow-list, idempotency and the durable audit
  trail. Nothing here can grant anything: a call is forwarded with the *caller's own* bearer token, and Laravel decides.
* This client adds the controls that belong on the calling side: it validates every argument against the tool's published JSON
  Schema before sending and every result against a response contract before the graph sees it, holds its own copy of the pilot
  allow-list (defence in depth), bounds time and retries, and records an audit event for every attempt.
* Secrets: the bearer token lives in this object's HTTP client only. It is never put in a checkpoint, a log line, an audit event or
  an error message (``scrub``). GitHub (or any other upstream) credentials never reach this process at all: they stay on the server.
"""
from __future__ import annotations

import asyncio
import hashlib
import hmac
import json
import re
import time
import uuid
from dataclasses import dataclass, field
from typing import Any, Awaitable, Callable, Literal

import httpx
from jsonschema import Draft202012Validator
from pydantic import BaseModel, ConfigDict, Field, ValidationError, field_validator

from .laravel import scrub

PROTOCOL_VERSION = "2025-06-18"
MAX_BACKOFF = 30.0


# ------------------------------------------------------------------------------------------------------------------ errors
class McpError(Exception):
    """Base class. ``retryable`` says whether the same call may be repeated; only :class:`McpTransient` is."""

    retryable = False

    def __init__(self, message: str):
        super().__init__(scrub(message))
        self.message = scrub(message)


class McpDenied(McpError):
    """The call was refused: not authenticated, not permitted, not on the allow-list, or outside the sandbox."""


class McpInvalid(McpError):
    """The request was malformed, or the server refused it as invalid (a client-side schema failure is also this)."""


class McpOutputInvalid(McpError):
    """The server answered, but the answer is not in the contract this client accepts. Never passed on to a graph."""


class McpTransient(McpError):
    """May pass: a timeout, a dropped connection, 429/5xx, an internal error, or the same idempotency key still in flight."""

    retryable = True


class McpToolRefused(McpError):
    """The tool ran and reported a failure that repeating will not change (not found, invalid, refused by the upstream)."""


_DENIED_TEXT = re.compile(r"permission|approved|administrator|not allowed|sandbox|limited to|not authorised|not authorized|unauthor|could not be verified", re.I)
_TRANSIENT_TEXT = re.compile(r"internal server error|something went wrong|timed out|could not be reached|rate limit|try again", re.I)


# ------------------------------------------------------------------------------------------------------------------- contract
@dataclass(frozen=True)
class ToolSpec:
    """One tool as the server's registry publishes it (tools/list)."""

    name: str
    description: str
    input_schema: dict
    version: str
    capabilities: tuple[str, ...]
    tenant_scope: str
    permissions: dict
    timeout_seconds: int
    fingerprint: str
    read_only: bool

    @property
    def requires_confirmation(self) -> bool:
        return bool(self.permissions.get("requires_confirmation"))

    @property
    def sandbox_only(self) -> bool:
        return bool(self.permissions.get("sandbox_only"))

    def summary(self) -> dict:
        return {"name": self.name, "version": self.version, "fingerprint": self.fingerprint, "capabilities": list(self.capabilities),
                "tenant_scope": self.tenant_scope, "read_only": self.read_only, "requires_confirmation": self.requires_confirmation,
                "sandbox_only": self.sandbox_only, "timeout_seconds": self.timeout_seconds}


def parse_tool(item: dict) -> ToolSpec:
    meta = item.get("_meta") or {}
    name = item.get("name")
    schema = item.get("inputSchema")
    if not isinstance(name, str) or not isinstance(schema, dict):
        raise McpOutputInvalid("tools/list returned an entry without a name or input schema.")
    version = str(meta.get("lms/version", ""))
    if not re.fullmatch(r"\d+\.\d+\.\d+", version):
        raise McpOutputInvalid(f"Tool {name} publishes no valid version; the registry contract requires one.")
    return ToolSpec(
        name=name,
        description=str(item.get("description") or ""),
        input_schema=schema,
        version=version,
        capabilities=tuple(meta.get("lms/capabilities") or ()),
        tenant_scope=str(meta.get("lms/tenant_scope") or ""),
        permissions=dict(meta.get("lms/permissions") or {}),
        timeout_seconds=int(meta.get("lms/timeout_seconds") or 0),
        fingerprint=str(meta.get("lms/fingerprint") or ""),
        read_only=bool((item.get("annotations") or {}).get("readOnlyHint", True)),
    )


@dataclass(frozen=True)
class ToolPolicy:
    """The pilot allow-list as this client holds it. Laravel enforces the same rule from ``config/mcp.php``; neither relies on the other."""

    allowed_tools: frozenset[str]
    sandbox_only: bool = True

    def check(self, spec: ToolSpec) -> None:
        if spec.name not in self.allowed_tools:
            raise McpDenied(f"Tool {spec.name} is not on the approved pilot list.")
        if not spec.read_only and self.sandbox_only:
            if not (spec.sandbox_only and spec.requires_confirmation):
                raise McpDenied(f"Tool {spec.name} writes, and only approved, confirmed sandbox actions are available in the pilot.")


class _Confirmation(BaseModel):
    model_config = ConfigDict(extra="allow")
    token: str
    expires_at: str | None = None

    @field_validator("token")
    @classmethod
    def _uuid(cls, v: str) -> str:
        uuid.UUID(v)
        return v


class _Result(BaseModel):
    model_config = ConfigDict(extra="allow")
    mode: Literal["execute", "preview"]
    requires_confirmation: bool
    confirmed: bool = False
    idempotent_replay: bool = False
    confirmation: _Confirmation | None = None
    preview: dict | None = None
    result: Any = None


class _Envelope(BaseModel):
    model_config = ConfigDict(extra="allow")
    tool: str
    result: _Result


# What each pilot tool's *result payload* must look like. A tool not listed here is held to the envelope only.
class _Repo(BaseModel):
    model_config = ConfigDict(extra="allow")
    repository: str
    default_branch: str | None
    sandbox: bool


class _Pulls(BaseModel):
    model_config = ConfigDict(extra="allow")
    repository: str
    count: int = Field(ge=0)
    pulls: list[dict]


class _File(BaseModel):
    model_config = ConfigDict(extra="allow")
    repository: str
    path: str
    content: str


class _Comment(BaseModel):
    model_config = ConfigDict(extra="allow")
    repository: str
    issue_number: int
    posted: bool
    already_posted: bool


PAYLOAD_MODELS: dict[str, type[BaseModel]] = {
    "github.repository.get": _Repo,
    "github.pulls.list": _Pulls,
    "github.file.read": _File,
    "github.issue.comment": _Comment,
}


def validate_arguments(spec: ToolSpec, arguments: dict) -> None:
    """Reject the call before it leaves this process when it does not satisfy the tool's published schema."""
    errors = sorted(Draft202012Validator(spec.input_schema).iter_errors(arguments), key=lambda e: list(e.absolute_path))
    if errors:
        # Path and rule only: the offending value is not echoed, so a bad argument cannot smuggle text into logs.
        detail = "; ".join(f"{'.'.join(str(p) for p in e.absolute_path) or '(arguments)'}: fails '{e.validator}'" for e in errors[:5])
        raise McpInvalid(f"Arguments for {spec.name} do not match its schema ({detail}).")


def validate_result(spec: ToolSpec, structured: Any, max_bytes: int, expect_mode: Literal["execute", "preview", "any"] = "any") -> _Result:
    """The server's answer must be the documented envelope for *this* tool, within the size cap, before anything else sees it."""
    try:
        size = len(json.dumps(structured, ensure_ascii=False).encode())
    except (TypeError, ValueError):
        raise McpOutputInvalid(f"{spec.name} returned something that is not JSON.") from None
    if size > max_bytes:
        raise McpOutputInvalid(f"{spec.name} returned {size} bytes; the limit is {max_bytes}.")
    try:
        env = _Envelope.model_validate(structured)
    except ValidationError as e:
        raise McpOutputInvalid(f"{spec.name} returned an unexpected shape ({e.error_count()} problem(s) at {[list(x['loc']) for x in e.errors()][:3]}).") from None
    if env.tool != spec.name:
        raise McpOutputInvalid(f"Asked {spec.name} but the answer names {env.tool}.")
    res = env.result
    if expect_mode != "any" and res.mode != expect_mode:
        raise McpOutputInvalid(f"{spec.name} answered in '{res.mode}' mode where '{expect_mode}' was required.")
    if res.mode == "preview" and (res.confirmation is None or not res.requires_confirmation):
        raise McpOutputInvalid(f"{spec.name} previewed without a confirmation token.")
    model = PAYLOAD_MODELS.get(spec.name)
    if model is not None and res.mode == "execute":
        try:
            model.model_validate(res.result)
        except ValidationError as e:
            raise McpOutputInvalid(f"{spec.name} result is missing or mistyped: {[list(x['loc']) for x in e.errors()][:3]}.") from None
    return res


def args_digest(arguments: dict) -> str:
    return hashlib.sha256(json.dumps(arguments, sort_keys=True, separators=(",", ":"), default=str).encode()).hexdigest()


def idempotency_key_for(run_id: str, tool: str, arguments: dict) -> str:
    """Deterministic: the same step of the same run asking for the same thing always yields the same key, so a retry or a re-driven
    graph repeats the key instead of inventing a new one, which is what lets the server recognise it."""
    return f"{run_id}:{tool}:{args_digest(arguments)[:16]}"[:128]


# --------------------------------------------------------------------------------------------------------------------- client
@dataclass
class AuditEvent:
    at: float
    event: str
    tool: str
    outcome: str
    attempt: int = 0
    ms: int = 0
    status: int | None = None
    detail: str = ""
    extra: dict = field(default_factory=dict)

    def as_dict(self) -> dict:
        return {"at": round(self.at, 3), "event": self.event, "tool": self.tool, "outcome": self.outcome, "attempt": self.attempt,
                "ms": self.ms, "status": self.status, "detail": self.detail[:200], **self.extra}


class McpClient:
    """One instance per request/run: it holds that caller's bearer token and nothing shared."""

    def __init__(
        self,
        base_url: str,
        bearer: str,
        policy: ToolPolicy,
        *,
        client_name: str = "orchestrator",
        client_secret: str = "",
        tenant_id: str = "",
        user_id: str = "",
        max_retries: int = 2,
        backoff_seconds: float = 0.5,
        default_timeout: float = 30.0,
        max_timeout: float = 120.0,
        max_result_bytes: int = 262144,
        catalog_ttl: float = 60.0,
        transport: httpx.AsyncBaseTransport | None = None,
        sleep: Callable[[float], Awaitable[None]] = asyncio.sleep,
        on_audit: Callable[[AuditEvent], None] | None = None,
    ):
        self._http = httpx.AsyncClient(
            base_url=base_url.rstrip("/"),
            headers={"Authorization": f"Bearer {bearer}", "Accept": "application/json, text/event-stream", "Content-Type": "application/json",
                     "X-MCP-Client": client_name},
            timeout=default_timeout,
            transport=transport,
        )
        self.policy = policy
        self._client_name = client_name
        self._client_secret = client_secret
        self._bearer_sha = hashlib.sha256(bearer.encode()).hexdigest()
        self.tenant_id, self.user_id = tenant_id, user_id
        self.max_retries, self.backoff = max_retries, backoff_seconds
        self.default_timeout, self.max_timeout, self.max_result_bytes = default_timeout, max_timeout, max_result_bytes
        self.catalog_ttl = catalog_ttl
        self._sleep = sleep
        self._on_audit = on_audit
        self._session: str | None = None
        self._initialised = False
        self._catalog: dict[str, ToolSpec] = {}
        self._catalog_at = 0.0
        self.audit: list[AuditEvent] = []

    async def aclose(self) -> None:
        await self._http.aclose()

    # ------------------------------------------------------------------------------------------------------------ plumbing
    def _record(self, event: AuditEvent) -> None:
        event.extra = {"tenant": self.tenant_id, "user": self.user_id, **event.extra}
        self.audit.append(event)
        if self._on_audit:
            self._on_audit(event)

    async def _post(self, body: dict, timeout: float, extra_headers: dict | None = None, notification: bool = False) -> Any:
        headers = dict(extra_headers or {})
        if self._client_secret:  # proves the caller really is this client; bound to this bearer token and this moment
            ts = str(int(time.time()))
            headers["X-MCP-Client-Timestamp"] = ts
            headers["X-MCP-Client-Signature"] = hmac.new(self._client_secret.encode(), f"{self._client_name.lower()}.{ts}.{self._bearer_sha}".encode(), hashlib.sha256).hexdigest()
        if self._session:
            headers["MCP-Session-Id"] = self._session
        try:
            res = await self._http.post("", json=body, headers=headers, timeout=timeout)
        except httpx.HTTPError as e:  # timeouts, refused or dropped connections
            raise McpTransient(f"The MCP server is unreachable ({type(e).__name__}).") from None

        if sid := res.headers.get("mcp-session-id"):
            self._session = sid
        status = res.status_code
        if status in (401, 403):
            raise McpDenied(f"The MCP server refused the request ({status}).")
        if status == 409:
            raise McpTransient("409: a request with this idempotency key is still being processed.")
        if status == 429 or status >= 500:
            raise McpTransient(f"{status}: the MCP server is not available right now.")
        if status in (400, 404, 422):
            msg = ""
            try:
                msg = str((res.json() or {}).get("message") or "")
            except ValueError:
                pass
            raise McpInvalid(f"{status}: {msg or 'the MCP server rejected the request.'}")
        if notification:
            return None
        if status >= 400:
            raise McpInvalid(f"HTTP {status} from the MCP server.")

        payload = self._decode(res)
        if "error" in payload:
            err = payload["error"] or {}
            code, message = err.get("code"), str(err.get("message") or "")
            if code == -32603:
                raise McpTransient(f"The MCP server failed internally: {message}")
            if code in (-32602, -32601, -32600):
                raise McpInvalid(message or "invalid request")
            raise McpToolRefused(message or f"MCP error {code}")
        return payload.get("result")

    @staticmethod
    def _decode(res: httpx.Response) -> dict:
        ctype = res.headers.get("content-type", "")
        text = res.text
        if "text/event-stream" in ctype:
            datas = [line[5:].strip() for line in text.splitlines() if line.startswith("data:")]
            text = datas[-1] if datas else ""
        try:
            payload = json.loads(text)
        except ValueError:
            raise McpOutputInvalid("The MCP server answered with something that is not JSON.") from None
        if not isinstance(payload, dict) or payload.get("jsonrpc") != "2.0":
            raise McpOutputInvalid("The MCP server answered with something that is not a JSON-RPC 2.0 message.")
        return payload

    async def _rpc(self, method: str, params: dict | None, timeout: float, headers: dict | None = None) -> Any:
        return await self._post({"jsonrpc": "2.0", "id": uuid.uuid4().hex[:12], "method": method, "params": params or {}}, timeout, headers)

    async def _retrying(self, tool: str, op: str, fn: Callable[[], Awaitable[Any]], retries: int, extra: dict | None = None) -> Any:
        attempts = 1 + max(0, min(retries, self.max_retries))
        for n in range(1, attempts + 1):
            t0 = time.monotonic()
            try:
                out = await fn()
            except McpTransient as e:
                ms = int((time.monotonic() - t0) * 1000)
                last = n == attempts
                self._record(AuditEvent(time.time(), op, tool, "failed" if last else "retry", n, ms, None, e.message, dict(extra or {})))
                if last:
                    raise McpTransient(f"{e.message} (gave up after {attempts} attempt(s))") from None
                await self._sleep(min(self.backoff * (2 ** (n - 1)), MAX_BACKOFF))
            except McpError as e:
                outcome = "denied" if isinstance(e, McpDenied) else "invalid" if isinstance(e, (McpInvalid, McpOutputInvalid)) else "refused"
                self._record(AuditEvent(time.time(), op, tool, outcome, n, int((time.monotonic() - t0) * 1000), None, e.message, dict(extra or {})))
                raise
            else:
                self._record(AuditEvent(time.time(), op, tool, "ok", n, int((time.monotonic() - t0) * 1000), 200, "", dict(extra or {})))
                return out
        raise AssertionError("unreachable")  # pragma: no cover

    # ------------------------------------------------------------------------------------------------------------- protocol
    async def initialise(self) -> None:
        if self._initialised:
            return

        async def go() -> Any:
            return await self._rpc("initialize", {"protocolVersion": PROTOCOL_VERSION, "capabilities": {}, "clientInfo": {"name": "triz-orchestrator-py", "version": "1"}}, self.default_timeout)

        await self._retrying("-", "mcp.initialize", go, self.max_retries)
        try:  # the spec's follow-up notification; a server may answer 202 or 200 with an empty body
            await self._post({"jsonrpc": "2.0", "method": "notifications/initialized"}, self.default_timeout, notification=True)
        except McpTransient:
            pass
        self._initialised = True

    async def discover(self, force: bool = False) -> dict[str, ToolSpec]:
        """The tools this caller can see, from the server's registry. Cached briefly; ``force`` refreshes (used to catch a tool that changed)."""
        if self._catalog and not force and time.monotonic() - self._catalog_at < self.catalog_ttl:
            return self._catalog
        await self.initialise()

        async def go() -> Any:
            return await self._rpc("tools/list", {}, self.default_timeout)

        result = await self._retrying("-", "mcp.discover", go, self.max_retries)
        tools = (result or {}).get("tools")
        if not isinstance(tools, list):
            raise McpOutputInvalid("tools/list did not return a tools array.")
        catalog = {}
        for item in tools:
            spec = parse_tool(item)
            catalog[spec.name] = spec
        self._catalog, self._catalog_at = catalog, time.monotonic()
        return catalog

    async def spec(self, name: str, expected_version: str | None = None) -> ToolSpec:
        spec = (await self.discover()).get(name)
        if spec is None:
            raise McpInvalid(f"The server does not publish a tool named {name}.")
        if expected_version and spec.version != expected_version:
            raise McpInvalid(f"Tool {name} is at version {spec.version}, not the expected {expected_version}.")
        return spec

    def allowed(self, specs: dict[str, ToolSpec]) -> list[ToolSpec]:
        """What this client may actually use: published by the server AND on its own allow-list."""
        return sorted((s for s in specs.values() if s.name in self.policy.allowed_tools), key=lambda s: s.name)

    # ---------------------------------------------------------------------------------------------------------------- calls
    async def call_tool(
        self,
        name: str,
        arguments: dict,
        *,
        idempotency_key: str | None = None,
        confirmation_token: str | None = None,
        expect: Literal["execute", "preview", "any"] = "any",
        expected_version: str | None = None,
    ) -> _Result:
        spec = await self.spec(name, expected_version)
        writes = not spec.read_only
        executing = (not writes) or bool(confirmation_token) or not spec.requires_confirmation
        self.policy.check(spec)
        if writes and executing and not idempotency_key:
            raise McpInvalid(f"A write to {name} needs an idempotency key.")

        sent = dict(arguments)
        if confirmation_token:
            sent["confirmation_token"] = confirmation_token
        if writes and idempotency_key:
            sent["idempotency_key"] = idempotency_key
        validate_arguments(spec, sent)  # before anything leaves this process

        timeout = float(min(max(spec.timeout_seconds + 5, self.default_timeout), self.max_timeout)) if spec.timeout_seconds else self.default_timeout
        headers = {"X-Request-Id": uuid.uuid4().hex[:12]}
        if writes and idempotency_key:
            headers["Idempotency-Key"] = idempotency_key
        extra = {"tool_version": spec.version, "fingerprint": spec.fingerprint[:12], "arguments": sorted(arguments.keys()),
                 "idempotency_key_sha": hashlib.sha256(idempotency_key.encode()).hexdigest()[:12] if idempotency_key else None,
                 "request_id": headers["X-Request-Id"]}

        async def go() -> _Result:
            raw = await self._rpc("tools/call", {"name": name, "arguments": sent}, timeout, headers)
            return self._interpret(spec, raw, expect)

        # Repeating is safe for a read, for a preview, and for a confirmed write only because the same key makes the server replay.
        retries = self.max_retries if (not writes or not executing or idempotency_key) else 0
        res = await self._retrying(name, "mcp.call", go, retries, extra)
        return res

    def _interpret(self, spec: ToolSpec, raw: Any, expect: Literal["execute", "preview", "any"]) -> _Result:
        if not isinstance(raw, dict):
            raise McpOutputInvalid(f"{spec.name} returned no result object.")
        if raw.get("isError"):
            text = " ".join(str(c.get("text", "")) for c in (raw.get("content") or []) if isinstance(c, dict))[:300] or "The tool reported an error."
            if _DENIED_TEXT.search(text):
                raise McpDenied(text)
            if _TRANSIENT_TEXT.search(text):
                raise McpTransient(text)
            raise McpToolRefused(text)
        structured = raw.get("structuredContent")
        if structured is None:
            raise McpOutputInvalid(f"{spec.name} returned no structured content.")
        return validate_result(spec, structured, self.max_result_bytes, expect)
