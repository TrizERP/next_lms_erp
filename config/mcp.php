<?php

use Laravel\Mcp\Enums\ProtocolVersion;

/*
 * The MCP protocol versions this deployment offers, most preferred first.
 *
 * Derived from laravel/mcp rather than written out by hand. The previous hard-coded
 * '2025-06-18' was not what the server actually spoke: the package supports four
 * versions and negotiates down from 2025-11-25, so the REST shim's /health and
 * /initialize were advertising a version the real endpoint had already moved past, and
 * nothing on the official path read the setting at all.
 *
 * MCP_PROTOCOL_VERSIONS (comma-separated) can only *narrow* this set — a value the
 * package cannot speak is dropped rather than advertised, because a protocol version is
 * a promise about wire behaviour and config must not be able to make one the code
 * cannot keep. Narrow it only to hold older clients on an older shape deliberately.
 */
$configuredProtocolVersions = array_values(array_filter(
    array_map('trim', explode(',', (string) env('MCP_PROTOCOL_VERSIONS', ''))),
    static fn (string $version): bool => $version !== '' && in_array($version, ProtocolVersion::supported(), true)
));

$protocolVersions = $configuredProtocolVersions !== []
    ? $configuredProtocolVersions
    : ProtocolVersion::supported();

/*
 * A comma-separated environment value as a lower-cased list. Repository names and tool names are
 * compared case-insensitively, so they are normalised once, here.
 */
$csv = static fn (mixed $value): array => array_values(array_filter(array_map(
    static fn (string $item): string => strtolower(trim($item)),
    explode(',', (string) $value)
), static fn (string $item): bool => $item !== ''));

return [
    'route_prefix' => env('MCP_ROUTE_PREFIX', 'api/mcp'),

    'server' => [
        'name' => env('MCP_SERVER_NAME', env('APP_NAME', 'Laravel') . ' MCP Server'),
        'version' => env('MCP_SERVER_VERSION', '1.0.0'),

        // Every version offered, and the one negotiated when a client states no
        // preference. Both are read from the same list, so the REST shim cannot drift
        // from what the JSON-RPC endpoint answers.
        'protocol_versions' => $protocolVersions,
        'protocol_version' => $protocolVersions[0],
    ],

    'rate_limit' => [
        'per_minute' => (int) env('MCP_RATE_LIMIT_PER_MINUTE', 60),
        // Whole-school caps, on top of the per-user one (see McpRateLimit).
        'school_per_minute' => (int) env('MCP_SCHOOL_RATE_PER_MINUTE', 600),
        'school_per_day' => (int) env('MCP_SCHOOL_RATE_PER_DAY', 20000),
    ],

    /*
     * The REST façade under /api/mcp/* — health, initialize, tools, tools/call.
     *
     * It is a compatibility shim, not a second API: it delegates to the same
     * App\Mcp\ToolRegistry the official JSON-RPC endpoint publishes, so the two can
     * never disagree about which tools exist or what they return. It stays so the
     * frontend is not blocked on the JSON-RPC migration, and it announces its own
     * retirement on every response via Deprecation, Sunset and Link headers.
     *
     * `sunset` is the advertised removal date and is deliberately a configuration
     * value: moving it is a product decision, not a code change. Set MCP_REST_SUNSET
     * once the frontend cutover date is agreed.
     */
    'rest_shim' => [
        'sunset' => env('MCP_REST_SUNSET', '2027-03-01'),
        'successor' => env('MCP_REST_SUCCESSOR', '/api/mcp'),
        'docs' => env('MCP_REST_DOCS', 'https://modelcontextprotocol.io/specification'),
    ],

    'confirmation' => [
        'ttl_minutes' => (int) env('MCP_CONFIRMATION_TTL_MINUTES', 10),
    ],

    /*
     * GitHub, published to MCP clients by this server and by no one else.
     *
     * The token exists only here (read from the environment, sent only to api_url) and is never
     * placed in a tool result, an audit row or an error message. Nothing is reachable by default:
     * a repository has to be named in `allowed_repositories` to be read at all, and in
     * `sandbox_repositories` for a write. Both lists are `owner/name`, comma-separated.
     */
    'github' => [
        'api_url' => rtrim((string) env('GITHUB_API_URL', 'https://api.github.com'), '/'),
        'token' => env('GITHUB_MCP_TOKEN'),
        'allowed_repositories' => $csv(env('MCP_GITHUB_ALLOWED_REPOS')),
        'sandbox_repositories' => $csv(env('MCP_GITHUB_SANDBOX_REPOS')),
        'timeout_seconds' => (float) env('MCP_GITHUB_TIMEOUT_SECONDS', 10),
        // Reads only. A write is attempted once: GitHub has no idempotency key for comments, so a blind retry
        // of a request whose reply was lost could post twice (see the marker check in GithubIssueCommentTool).
        'read_retries' => (int) env('MCP_GITHUB_READ_RETRIES', 2),
        'retry_backoff_ms' => (int) env('MCP_GITHUB_RETRY_BACKOFF_MS', 250),
        'max_file_bytes' => (int) env('MCP_GITHUB_MAX_FILE_BYTES', 200000),
    ],

    /*
     * How long one tool call may run. Tools that call out (GitHub) pass this to their HTTP client; the
     * registry also sets PHP's own limit to it so a runaway tool is stopped rather than left to hold a worker.
     */
    'execution' => [
        'default_timeout_seconds' => (int) env('MCP_TOOL_TIMEOUT_SECONDS', 60),
        // Overrides per tool name, e.g. ['fees.arrears' => 180]. A tool's own timeoutSeconds() is used when absent.
        'tool_timeouts' => [],
    ],

    /*
     * Write idempotency. A client sends `idempotency_key` with a confirmed write; the same key from the same
     * user, institute and tool replays the first result instead of acting again. Stored in the cache, so no schema.
     */
    'idempotency' => [
        'ttl_minutes' => (int) env('MCP_IDEMPOTENCY_TTL_MINUTES', 1440),
        'lock_seconds' => (int) env('MCP_IDEMPOTENCY_LOCK_SECONDS', 120),
    ],

    /*
     * Audit events for calls over the official transport (the REST shim already audits its own). Switch off only
     * where the database must not be touched, e.g. a test run against a shared estate.
     */
    'audit' => [
        'enabled' => (bool) env('MCP_AUDIT_ENABLED', ! in_array(env('APP_ENV'), ['testing'], true)),
    ],

    /*
     * Named MCP clients with a restricted tool set — the pilot allow-list.
     *
     * A caller identified as one of these (JWT `client_id` claim or the `X-MCP-Client` header) may call ONLY the
     * tools listed, and with `sandbox_only` a write tool is further limited to a sandbox target (GitHub: the
     * sandbox repositories above). The LangGraph orchestrator identifies itself as `orchestrator`. The header can
     * only narrow what a caller may do — a caller that omits it keeps exactly the access its own user already has.
     */
    'clients' => [
        'orchestrator' => [
            'sandbox_only' => true,
            // Shared with the orchestrator (MCP_CLIENT_SECRET there). When set, a request naming this client must be signed.
            'secret' => env('MCP_ORCHESTRATOR_SECRET'),
            'allowed_tools' => $csv(env('MCP_ORCHESTRATOR_ALLOWED_TOOLS', implode(',', [
                'github.repository.get',
                'github.pulls.list',
                'github.file.read',
                'github.issue.comment',
                'orchestration.agents',
                'orchestration.run_status',
            ]))),
        ],
    ],
];
