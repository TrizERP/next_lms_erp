<?php

namespace App\Mcp;

use App\Services\Mcp\McpClientPolicy;
use App\Services\Mcp\McpConfirmationService;
use App\Services\Mcp\McpIdempotency;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The one place a tool is registered.
 *
 * Since the tools became official Laravel MCP tools, this registry holds the very
 * instances the MCP server publishes — `tools()` below is what LmsMcpServer registers.
 * That is the point of keeping it: the lifecycle and an external MCP client select from
 * the same list, so a tool cannot exist for one caller and not the other.
 *
 * It also owns the preview/confirm handshake, which the MCP protocol has no concept of.
 * Both entry points (the official transport and the compatibility façade) go through
 * execute(), so a consequential tool is gated the same way whoever calls it.
 */
class ToolRegistry
{
    /**
     * @var array<string, \App\Mcp\AbstractMcpTool>
     */
    private array $tools = [];

    /**
     * @param  iterable<\App\Mcp\AbstractMcpTool>  $tools
     */
    public function __construct(iterable $tools, private readonly McpConfirmationService $confirmationService)
    {
        foreach ($tools as $tool) {
            // Registering anything else would reintroduce a tool the MCP server cannot
            // publish — which is exactly the split this registry exists to prevent.
            if (! $tool instanceof AbstractMcpTool) {
                throw new InvalidArgumentException(sprintf(
                    'MCP tools must extend %s so they are publishable by the Laravel MCP server; got %s.',
                    AbstractMcpTool::class,
                    get_debug_type($tool)
                ));
            }

            $this->tools[$tool->name()] = $tool;
        }
    }

    /**
     * The registered tool instances, for the Laravel MCP server to publish.
     *
     * @return array<int, \App\Mcp\AbstractMcpTool>
     */
    public function tools(): array
    {
        return array_values($this->tools);
    }

    public function tool(string $name): ?AbstractMcpTool
    {
        return $this->tools[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function definitions(): array
    {
        return array_values(array_map(
            static fn (AbstractMcpTool $tool) => $tool->definition(),
            $this->tools
        ));
    }

    /**
     * The registry as a catalogue: one entry per tool with its version, capabilities, tenant scope, permissions,
     * timeout and a fingerprint of its contract. Same data the official transport publishes under `_meta`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function catalogue(): array
    {
        return array_values(array_map(
            static fn (AbstractMcpTool $tool) => $tool->registryEntry(),
            $this->tools
        ));
    }

    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @param array<string, mixed> $arguments */
    private function assertArgumentsMatchSchema(AbstractMcpTool $tool, array $arguments): void
    {
        $schema = $this->schemas[$tool->name()] ??= (array) ($tool->toArray()['inputSchema'] ?? []);

        if ($schema !== []) {
            ToolInputValidator::validate($schema, $arguments);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(
        string $toolName,
        array $arguments,
        McpRequestContext $context,
        ?string $confirmationToken = null,
        ?string $idempotencyKey = null,
        ?string $client = null,
    ): array {
        $tool = $this->tools[$toolName] ?? null;

        if (! $tool) {
            throw ValidationException::withMessages([
                'tool' => ['Unknown MCP tool requested.'],
            ]);
        }

        // A named client (the orchestrator) is held to its approved list before anything else is looked at.
        app(McpClientPolicy::class)->authorize(
            $client,
            $tool,
            $idempotencyKey,
            executing: ! ($tool instanceof ConfirmableMcpToolInterface) || (bool) $confirmationToken,
        );

        // Enforce the role the tool declares (the declaration alone did nothing).
        $roles = (array) ($tool->definition()['annotations']['allowed_roles'] ?? ['admin', 'staff']);
        if (! in_array('staff', $roles, true) && ! app(\App\Services\Mcp\AdministratorCheck::class)->isAdministrator($context)) {
            throw new \Illuminate\Auth\Access\AuthorizationException('This tool is available to administrators only.');
        }

        // A tool that acts on the platform itself (the GitHub tools hold the platform's token) is for a platform administrator.
        // Being an administrator of one school is not that: every school has one.
        if ($tool->tenantScope() === 'platform' && ! $context->isPlatformAdmin) {
            throw new \Illuminate\Auth\Access\AuthorizationException('This tool is available to platform administrators only.');
        }

        // The published input schema is enforced here, for every transport and every in-process caller.
        $this->assertArgumentsMatchSchema($tool, $arguments);

        // Bound how long this one call may hold a worker. Tools that call out also pass the same bound to their client. A transport may have
        // allowed more for a slow sweep (the REST controller allows 180 s); this only ever RAISES the limit, never cuts that allowance down.
        if (function_exists('set_time_limit') && $tool->timeoutSeconds() > 0) {
            $current = (int) ini_get('max_execution_time');
            if ($current > 0) {
                @set_time_limit(max($current, $tool->timeoutSeconds()));
            }
        }

        if ($tool instanceof ConfirmableMcpToolInterface) {
            if ($confirmationToken) {
                $confirmed = function () use ($tool, $toolName, $arguments, $context, $confirmationToken, $idempotencyKey): array {
                    $confirmation = $this->confirmationService->consume($confirmationToken, $toolName, $context);
                    if ($idempotencyKey) {
                        $confirmation['idempotency_key'] = $idempotencyKey;
                    }

                    // Enveloped like every other completed call. Returning the tool's array
                    // raw here used to make a confirmed write the one outcome callers could
                    // not read: McpToolCaller and AskService both switch on `mode`, so a
                    // real admission was traced as status "unknown" with an empty payload
                    // and AdmissionsFlow fell back to a generic success message instead of
                    // the one the ERP service returned.
                    //
                    // `requires_confirmation` is false because it describes this response,
                    // not the tool: the confirmation has already been supplied and consumed,
                    // and nothing further is being asked of the caller. `confirmed` is what
                    // distinguishes this from a plain read-only execution.
                    return [
                        'mode' => 'execute',
                        'requires_confirmation' => false,
                        'confirmed' => true,
                        'result' => $tool->executeConfirmed($arguments, $context, $confirmation),
                    ];
                };

                return $idempotencyKey
                    ? app(McpIdempotency::class)->once($toolName, $context, $idempotencyKey, $arguments, $confirmed)
                    : $confirmed();
            }

            $preview = $tool->preview($arguments, $context);
            $confirmation = $this->confirmationService->create($toolName, $arguments, $context, $preview);

            return [
                'mode' => 'preview',
                'requires_confirmation' => true,
                'confirmation' => $confirmation,
                'preview' => $preview,
            ];
        }

        // A one-shot write must be named by an idempotency key, so a double click or a retry cannot do it twice. (Confirmable writes are
        // already single-use through their token; no tool is a one-shot write today, so this holds the line for the next one.)
        $isWrite = ($tool->definition()['annotations']['read_only'] ?? true) !== true;
        if ($isWrite && trim((string) $idempotencyKey) === '') {
            throw ValidationException::withMessages(['idempotency_key' => ['This write must carry an idempotency key.']]);
        }

        $run = static fn (): array => [
            'mode' => 'execute',
            'requires_confirmation' => false,
            'result' => $tool->execute($arguments, $context),
        ];

        // A one-shot write (not confirmable) is made idempotent too when the caller supplies a key.
        $writes = ($tool->definition()['annotations']['read_only'] ?? true) !== true;

        return ($writes && $idempotencyKey)
            ? app(McpIdempotency::class)->once($toolName, $context, $idempotencyKey, $arguments, $run)
            : $run();
    }
}
