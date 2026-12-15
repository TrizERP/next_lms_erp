<?php

namespace App\Mcp;

use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Every LMS tool is an official Laravel MCP tool.
 *
 * The base class extends Laravel\Mcp\Server\Tool, so the package's own transport,
 * tools/list and tools/call machinery reaches the same object the lifecycle calls.
 * There is no adapter and no second breed of tool: one class is simultaneously the
 * thing App\Mcp\ToolRegistry registers and the thing the MCP server publishes.
 *
 * What stays ours is the part MCP has no opinion about — the institute-scoped request
 * context, the role gate, and the preview/confirm handshake for consequential writes.
 * Those live in ToolRegistry, and handle() below routes the official transport through
 * it rather than around it, so an external MCP client cannot reach a write tool by a
 * path that skips the confirmation the chat UI has to go through.
 */
abstract class AbstractMcpTool extends Tool implements McpToolInterface
{
    /**
     * The tool's JSON Schema, hand-written per tool and published verbatim by toArray().
     *
     * Note also what is *not* declared here: every tool overrides the public name() and
     * description() that Laravel\Mcp\Server\Primitive derives from the class name. They
     * cannot be re-declared abstract in this class, because PHP forbids making an
     * inherited concrete method abstract — so McpToolBindingsTest is what holds tools to
     * giving both a real value, which matters because the registry keys on name().
     *
     * @return array<string, mixed>
     */
    abstract protected function inputSchema(): array;

    /**
     * Governance metadata for this platform — risk class, required permission.
     *
     * Deliberately not called annotations(): that name belongs to Laravel MCP's
     * HasAnnotations trait, which publishes the protocol's own client hints. Keeping
     * the two apart means our risk vocabulary never has to pretend to be an MCP hint.
     *
     * @return array<string, mixed>
     */
    protected function toolAnnotations(): array
    {
        return [];
    }

    /**
     * @return array<int, string>
     */
    protected function allowedRoles(): array
    {
        // Tools that change data, and tools that read fees, payroll, leave, staff attendance or
        // student medical records, are for administrators. Any other staff member (a teacher or
        // librarian) used to reach all of them through the AI. A tool can still override this.
        $sensitive = (bool) preg_match('/^(Fees|Payroll|Leave|StaffAttendance|StudentMedical)/', class_basename(static::class));

        return (! $this->isReadOnly() || $sensitive) ? ['admin'] : ['admin', 'staff'];
    }

    protected function isReadOnly(): bool
    {
        return true;
    }

    public function title(): string
    {
        return $this->name();
    }

    /**
     * This tool's own contract version (semver). Bump it when the input schema or the result shape changes in a way
     * a client could notice; the registry publishes it, and a client pins or checks it. Independent per tool — it is
     * not the server version.
     */
    public function version(): string
    {
        return '1.0.0';
    }

    /**
     * What the tool can do, as a short list a client can filter on: `read` or `write`, `confirm` when a write needs a
     * confirmation, and `module:<name>` from the tool's name. A tool may add its own (for example `external:github`).
     *
     * @return array<int, string>
     */
    public function capabilities(): array
    {
        $capabilities = [$this->isReadOnly() ? 'read' : 'write'];

        if ($this instanceof ConfirmableMcpToolInterface) {
            $capabilities[] = 'confirm';
        }

        $capabilities[] = 'module:'.strtok($this->name(), '.');

        return $capabilities;
    }

    /**
     * Whose data the tool reaches. `institute`: only the caller's selected institute, taken from the verified token
     * (a tool never accepts an institute as an argument). `platform`: not institute data at all — an external system
     * the platform itself owns, such as GitHub — so the tool carries its own allow-list instead.
     */
    public function tenantScope(): string
    {
        return 'institute';
    }

    /** The longest this tool may run, in seconds. A per-tool override in config wins. */
    public function timeoutSeconds(): int
    {
        // Serialising a tool must not need a booted application (the schema unit tests build tools without one).
        if (! \Illuminate\Container\Container::getInstance()->bound('config')) {
            return 60;
        }

        $overrides = (array) config('mcp.execution.tool_timeouts', []);

        return (int) ($overrides[$this->name()] ?? config('mcp.execution.default_timeout_seconds', 60));
    }

    /**
     * Permission metadata, one shape for every tool: who may call it, which named permission it maps to, and its risk.
     *
     * @return array<string, mixed>
     */
    public function permissions(): array
    {
        $annotations = $this->toolAnnotations();
        $confirmable = $this instanceof ConfirmableMcpToolInterface;

        return [
            'roles' => $this->allowedRoles(),
            'required_permission' => (string) ($annotations['required_permission'] ?? $this->name()),
            'risk' => (string) ($annotations['risk'] ?? ($this->isReadOnly() ? 'read' : ($confirmable ? 'approval' : 'write'))),
            'requires_confirmation' => $confirmable,
            'idempotent_writes' => ! $this->isReadOnly(),
            'sandbox_only' => (bool) ($annotations['sandbox_only'] ?? false),
        ];
    }

    /**
     * The registry's whole description of this tool beyond its schema: what clients read to discover, pin and gate it.
     *
     * @return array<string, mixed>
     */
    public function registryEntry(): array
    {
        return [
            'name' => $this->name(),
            'version' => $this->version(),
            'capabilities' => $this->capabilities(),
            'tenant_scope' => $this->tenantScope(),
            'permissions' => $this->permissions(),
            'timeout_seconds' => $this->timeoutSeconds(),
            // Changes whenever the contract does, so a client can detect a tool that changed under it.
            'fingerprint' => hash('sha256', json_encode([$this->version(), $this->normalisedSchema(), $this->capabilities(), $this->permissions()], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * The registry-facing definition, unchanged from before the migration.
     *
     * The lifecycle planner, the module bindings test and the compatibility façade all
     * read this shape, so it keeps snake_case `input_schema` and the platform's own
     * annotation keys. toArray() below is the protocol-facing view of the same tool.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->description(),
            'input_schema' => $this->normalisedSchema(),
            'version' => $this->version(),
            'capabilities' => $this->capabilities(),
            'tenant_scope' => $this->tenantScope(),
            'permissions' => $this->permissions(),
            'annotations' => array_merge(
                [
                    'read_only' => $this->isReadOnly(),
                    'allowed_roles' => $this->allowedRoles(),
                    'requires_confirmation' => $this instanceof ConfirmableMcpToolInterface,
                ],
                $this->toolAnnotations()
            ),
        ];
    }

    /**
     * `inputSchema()` with an empty properties map encoded as an object, not a list.
     *
     * PHP has one array type for both, and `json_encode([])` is `[]` while
     * `json_encode((object) [])` is `{}`. JSON Schema requires `properties` to be an
     * object, and `toArray()` below already casts it for the protocol — so a tool whose
     * properties map is EMPTY published `{}` over MCP while declaring `[]` here, and the
     * two views of one tool disagreed.
     *
     * Every tool with at least one argument is unaffected: a non-empty associative array
     * encodes as an object either way, which is why this went unnoticed until
     * `utility.rollover_scope` became the first tool that takes no arguments at all.
     * `OfficialMcpServerTest::test_the_published_schemas_match_each_tool_definition` is
     * what caught it.
     *
     * Normalised here rather than in the one tool, so the next argument-free tool is
     * correct without anybody remembering this.
     *
     * @return array<string, mixed>
     */
    private function normalisedSchema(): array
    {
        $schema = $this->inputSchema();

        if (array_key_exists('properties', $schema)) {
            $properties = $schema['properties'];
            $properties = is_object($properties) ? get_object_vars($properties) : (array) $properties;

            // Cast only when empty. A populated map is already an object once encoded, and
            // casting it would make every `definition()` consumer handle stdClass for no
            // reason — `ReportDataSourceCatalog::argumentsOf()` iterates it as an array.
            $schema['properties'] = $properties === [] ? (object) [] : $properties;
        }

        return $schema;
    }

    /**
     * The official MCP entry point for this tool.
     *
     * ToolRegistry is injected as a method argument because Laravel MCP invokes
     * handlers through the container. Resolving it here rather than in the constructor
     * also avoids a cycle: the registry is built from the tools it registers.
     */
    public function handle(Request $request, ToolRegistry $registry): ResponseFactory
    {
        $context = request()->attributes->get('mcp_context');

        if (! $context instanceof McpRequestContext) {
            throw new AuthorizationException('MCP request context was not established.');
        }

        $arguments = $request->all();

        // The token authorises a call; it is never business input, so it is taken off
        // before the arguments reach a service and its validator. The idempotency key
        // is the same kind of thing: it names the attempt, not the business request.
        $confirmationToken = $arguments['confirmation_token'] ?? null;
        $idempotencyKey = $arguments['idempotency_key'] ?? null;
        unset($arguments['confirmation_token'], $arguments['idempotency_key']);

        $http = request();
        $idempotencyKey = is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : $http->header('Idempotency-Key');

        try {
            [$client, $clientVerified] = app(\App\Services\Mcp\McpClientPolicy::class)->identify(
                $http->header('X-MCP-Client'), $http->header('X-MCP-Client-Timestamp'), $http->header('X-MCP-Client-Signature'), $http->bearerToken(),
            );
            $result = $registry->execute(
                $this->name(),
                $arguments,
                $context,
                is_string($confirmationToken) ? $confirmationToken : null,
                is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : null,
                is_string($client) && $client !== '' ? $client : null,
            );
        } catch (\Throwable $e) {
            $this->audit($http, $context, $arguments, null, $client ?? $http->header('X-MCP-Client'), $e, $clientVerified ?? false);

            throw $e;
        }

        $this->audit($http, $context, $arguments, $result, $client, null, $clientVerified);

        return Response::structured([
            'tool' => $this->name(),
            'result' => $result,
        ]);
    }

    /**
     * One audit row per call over the official transport — success, replay, denial or failure. The REST shim writes
     * its own rows; this closes the gap for the JSON-RPC path, which used to leave no trace at all.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>|null  $result
     */
    private function audit(\Illuminate\Http\Request $http, McpRequestContext $context, array $arguments, ?array $result, ?string $client, ?\Throwable $error, bool $clientVerified = false): void
    {
        $status = 200;
        $code = null;

        if ($error !== null) {
            [$status, $code] = match (true) {
                $error instanceof AuthorizationException => [403, 'forbidden'],
                $error instanceof \Illuminate\Validation\ValidationException => [422, 'invalid_parameters'],
                $error instanceof \Symfony\Component\HttpKernel\Exception\ConflictHttpException => [409, 'conflict'],
                default => [500, 'internal_error'],
            };
        }

        $outcome = $error !== null ? 'error' : (($result['idempotent_replay'] ?? false) ? 'replayed' : (($result['mode'] ?? '') === 'preview' ? 'preview' : 'success'));

        app(\App\Services\Mcp\McpAuditService::class)->log([
            'request_id' => $http->headers->get('X-Request-Id'),
            'endpoint' => $http->path().'#tools/call',
            'tool_name' => $this->name(),
            'user_id' => $context->userId,
            'sub_institute_id' => $context->selectedInstituteId,
            'status_code' => $status,
            'outcome' => $outcome,
            'input_payload' => ['arguments' => $arguments, 'client' => $client, 'client_verified' => $clientVerified, 'version' => $this->version()],
            'response_payload' => $result,
            'error_code' => $code,
            'error_message' => $error?->getMessage(),
        ]);
    }

    /**
     * Publish the tool's own JSON Schema verbatim.
     *
     * Laravel MCP normally builds inputSchema from schema(JsonSchema), but these tools
     * already carry hand-written schemas whose `required` lists and
     * additionalProperties=false are what stop a planner inventing arguments.
     * Re-expressing them through the fluent builder would be a rewrite of 25 contracts
     * for no gain, so toArray() hands the package the existing schema instead.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $schema = $this->inputSchema();

        if (! isset($schema['type'])) {
            $schema['type'] = 'object';
        }

        $properties = $schema['properties'] ?? [];
        $properties = is_object($properties) ? get_object_vars($properties) : (array) $properties;
        $properties['confirmation_token'] = [
            'type' => 'string',
            'format' => 'uuid',
            'description' => 'Confirmation token returned by a previous preview for a consequential tool.',
        ];
        if (! $this->isReadOnly()) {
            $properties['idempotency_key'] = [
                'type' => 'string',
                'maxLength' => 128,
                'description' => 'Names this attempt. The same key repeats the first result instead of acting again.',
            ];
        }
        // An object, as Laravel MCP normalises its own schemas: a properties map that
        // happens to be empty must still serialise as {} rather than [].
        $schema['properties'] = (object) $properties;

        $readOnly = $this->isReadOnly();

        // The registry entry rides in the protocol's own `_meta` slot, so a standard MCP client discovers version,
        // capabilities, tenant scope and permissions from tools/list without a second endpoint.
        $entry = $this->registryEntry();
        $this->meta = array_merge($this->meta ?? [], [
            'lms/version' => $entry['version'],
            'lms/capabilities' => $entry['capabilities'],
            'lms/tenant_scope' => $entry['tenant_scope'],
            'lms/permissions' => $entry['permissions'],
            'lms/timeout_seconds' => $entry['timeout_seconds'],
            'lms/fingerprint' => $entry['fingerprint'],
        ]);

        return $this->mergeMeta($this->mergeIcons([
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $schema,
            'annotations' => [
                'readOnlyHint' => $readOnly,
                'destructiveHint' => ! $readOnly,
                'openWorldHint' => $this->tenantScope() === 'platform',
            ],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        // toArray() publishes inputSchema() directly; nothing to build here.
        return [];
    }

    protected function authorize(McpRequestContext $context): void
    {
        if ($context->isAdmin) {
            return;
        }

        // `tbluser.is_admin` is empty for every user in this estate, so `$context->isAdmin` is false
        // even for the school's real administrators and they were classed as "staff" and refused
        // every admin-only tool (fees, payroll, leave, all writes). ToolRegistry::execute() already
        // lets such a person through using AdministratorCheck; this makes the tool's own check
        // agree with it. Only a profile that chains up to profile 1 passes — teachers, clerks and
        // librarians are still refused.
        if (app(AdministratorCheck::class)->isAdministrator($context)) {
            return;
        }

        $allowed = array_map('strtolower', $this->allowedRoles());
        if (! in_array(strtolower($context->role), $allowed, true)) {
            throw new AuthorizationException('You do not have permission to use this MCP tool.');
        }
    }
}
