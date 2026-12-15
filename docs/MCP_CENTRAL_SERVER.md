# Central MCP server: registry, GitHub, and governed execution

One MCP server (`/api/mcp`, Laravel) publishes every approved tool. Clients (the chat panel, external MCP clients, the LangGraph
orchestrator in `services/orchestrator-py`) call it; none of them holds a credential for anything the server fronts.

## Server / client boundary

| | Server (Laravel, `app/Mcp`) | Client (`services/orchestrator-py/app/mcp_client.py`) |
|---|---|---|
| Authenticates the caller | **Yes** (`McpAuth`, JWT). Every call. | Forwards the *caller's own* bearer; never mints or stores one |
| Tenant scope | **Yes**: from the verified token (`McpContextHydrator`); no tool accepts an institute argument | Sends no institute; refuses a request naming another one |
| Roles / permissions | **Yes**: per-tool `allowed_roles`, administrator check | Cannot grant anything |
| Upstream secrets (GitHub token) | **Held here only** (`GITHUB_MCP_TOKEN`), never returned, logged or audited | Never sees them |
| Pilot allow-list + sandbox rule | **Enforced** (`config/mcp.php` `clients.orchestrator`, `McpClientPolicy`) | Enforced again (`ToolPolicy`); neither trusts the other |
| Idempotency | **Enforced** (`McpIdempotency`, cache; scoped to tool + user + institute) | Generates a deterministic key per run/tool/arguments |
| Durable audit | **`mcp_audit_logs`** for REST *and* JSON-RPC calls | Structured `mcp_audit` log lines + per-run audit trail |
| Input validation | Tool validators | Published JSON Schema, before sending |
| Output validation | n/a | Envelope + per-tool payload models + size cap, before a graph sees it |
| Timeouts / retries | Per-tool `timeoutSeconds()`, GitHub client bounded retries (reads only) | Per-call timeout from the tool's declared bound; bounded, transient-only retries |

## Registry

Each tool publishes (in `tools/list` under `_meta`, and in `ToolRegistry::catalogue()`): `lms/version` (per tool, semver, bump on
contract change), `lms/capabilities` (`read`/`write`/`confirm`/`module:x`/`external:github`), `lms/tenant_scope`
(`institute` | `platform`), `lms/permissions` (roles, `required_permission`, `risk`, `requires_confirmation`, `sandbox_only`),
`lms/timeout_seconds`, and `lms/fingerprint` (hash of version + schema + capabilities + permissions, to detect a tool that changed).
Override `version()`, `capabilities()`, `tenantScope()`, `timeoutSeconds()` on a tool; the defaults are derived.

## GitHub tools (real integration, default-deny)

`github.repository.get`, `github.pulls.list`, `github.file.read` (reads: repository in `MCP_GITHUB_ALLOWED_REPOS` or
`MCP_GITHUB_SANDBOX_REPOS`) and `github.issue.comment` (write: sandbox repositories only, preview then confirm, idempotent, posts
once even if the reply is lost, via a hidden marker found on GitHub). They are administrator-only. **Nothing is reachable until
`GITHUB_MCP_TOKEN` and the repository lists are configured.** There is no commit, push or branch tool.

## Handing over / using the orchestrator adapter (for Vivek)

* `GET /mcp/tools` lists what the caller may use (published ∩ pilot allow-list), with version/capabilities/scope.
* `POST /mcp/runs {"tool": "...", "arguments": {...}, "expected_version": "1.0.0"}` starts a LangGraph run
  (`discover → authorize → call | preview → approve → confirm`). `GET /mcp/runs/{id}` shows status, the pending preview, the validated
  result, the trace and the audit events. A write waits at `awaiting_approval`; `POST /mcp/runs/{id}/decision {"decision":"approve"}`
  (only by the user who started it) performs it once.
* Send `Authorization: Bearer <the user's LMS session token>`. Python reads only the institute/user from it; Laravel verifies it.
* In code: `McpClient(...).call_tool(name, args, idempotency_key=..., confirmation_token=...)`; see `app/mcp_graph.py`.
* Laravel must permit the same tools (`MCP_ORCHESTRATOR_ALLOWED_TOOLS`). The client sends `X-MCP-Client: orchestrator`.
* **Signed identity.** Set the same secret in Laravel (`MCP_ORCHESTRATOR_SECRET`) and Python (`MCP_CLIENT_SECRET`). Every request then
  carries `X-MCP-Client-Timestamp` and `X-MCP-Client-Signature` = HMAC-SHA256(`orchestrator.<time>.<sha256(bearer)>`). Laravel refuses a
  call that names the orchestrator without a valid, fresh (±5 min) signature for *that* bearer token, so nobody can pose as the
  orchestrator or lift a signature onto another user's token, and the audit row records `client_verified`. With no secret set the name
  is accepted unverified (local development only).
* **What this does not do.** A caller that sends no client name is not held to the pilot list; it keeps what its own user may do. A
  signature proves who is asking, it cannot make a user's own token stop working. Closing that needs the orchestrator to hold its own
  credential instead of forwarding the user's, which is a separate change.

## Tests

PHP: `vendor/bin/phpunit tests/Feature/McpCentralServerTest.php` (no DB, no network; `Http::fake`, in-memory confirmations, captured
audit). Python: `services/orchestrator-py/.venv/Scripts/python -m pytest` (a test double serving the REAL `tools/list` metadata).
Regenerate the fixture after changing a tool: see `tests/fixtures/mcp_tools_list.json` (dumped from `ToolRegistry::tools()->toArray()`).
