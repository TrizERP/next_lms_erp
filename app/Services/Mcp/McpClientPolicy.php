<?php

namespace App\Services\Mcp;

use App\Mcp\AbstractMcpTool;
use App\Mcp\ConfirmableMcpToolInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * The pilot allow-list: what a named MCP client (the LangGraph orchestrator) may call.
 *
 * A caller that names a configured client is held to that client's list; a caller that names nobody, or somebody
 * not configured, is not affected — it keeps the access its own user already has. So the header can only ever
 * narrow access, which is what makes it safe to trust without a signature.
 *
 * `sandbox_only` adds the second half: a write tool is allowed only if it declares that it is itself restricted to
 * a sandbox target (`sandbox_only` in its annotations) AND it is confirmable, so no unconfirmed write and no write
 * with a production target can be reached through a restricted client.
 */
class McpClientPolicy
{
    /** How far a signed identity's timestamp may be from now, in seconds. */
    private const SKEW_SECONDS = 300;

    /**
     * The client this request is, after checking its proof.
     *
     * A request that names a configured client AND that client has a `secret` must carry a valid signature:
     * HMAC-SHA256 of "<client>.<unix time>.<sha256 of the bearer token>" with the shared secret, in
     * X-MCP-Client-Signature and X-MCP-Client-Timestamp. Binding it to the bearer token means a signature cannot be lifted
     * and replayed with a different user's token, and the timestamp bounds replay of the same one. Without a secret
     * configured the name is accepted as before (it can only narrow access).
     *
     * What this does not do: a caller that sends no client name is unrestricted by this policy and keeps whatever its own user
     * may do. Signing stops anyone *claiming* to be the orchestrator (so the audit trail can be trusted); it cannot make a
     * user's own token stop working. That needs the orchestrator to hold its own credential, which is a separate change.
     *
     * @return array{0: ?string, 1: bool} the client name to enforce (null: none) and whether its identity was verified
     * @throws AuthorizationException when a signature is required and is missing, wrong or stale
     */
    public function identify(?string $client, ?string $timestamp, ?string $signature, ?string $bearer): array
    {
        $policy = $this->policyFor($client);
        if ($policy === null) {
            return [null, false];
        }

        $name = strtolower(trim((string) $client));
        $secret = (string) ($policy['secret'] ?? '');
        if ($secret === '') {
            return [$name, false];
        }

        $ts = (int) $timestamp;
        $expected = hash_hmac('sha256', $name.'.'.$ts.'.'.hash('sha256', (string) $bearer), $secret);

        if ($ts <= 0 || abs(time() - $ts) > self::SKEW_SECONDS || ! hash_equals($expected, strtolower(trim((string) $signature)))) {
            throw new AuthorizationException('The client identity could not be verified.');
        }

        return [$name, true];
    }

    public function isRestricted(?string $client): bool
    {
        return $this->policyFor($client) !== null;
    }

    /** @return array<string, mixed>|null */
    private function policyFor(?string $client): ?array
    {
        $client = strtolower(trim((string) $client));
        if ($client === '') {
            return null;
        }

        $clients = array_change_key_case((array) config('mcp.clients', []), CASE_LOWER);

        return isset($clients[$client]) && is_array($clients[$client]) ? $clients[$client] : null;
    }

    /**
     * @throws AuthorizationException when the client may not call the tool
     * @param  bool  $executing  false for a preview, which acts on nothing
     * @throws ValidationException when a restricted client's write carries no idempotency key
     */
    public function authorize(?string $client, AbstractMcpTool $tool, ?string $idempotencyKey, bool $executing = true): void
    {
        $policy = $this->policyFor($client);
        if ($policy === null) {
            return;
        }

        $allowed = array_map('strtolower', (array) ($policy['allowed_tools'] ?? []));
        if (! in_array(strtolower($tool->name()), $allowed, true)) {
            throw new AuthorizationException('This tool is not on the approved list for this client.');
        }

        $definition = $tool->definition();
        $writes = ($definition['annotations']['read_only'] ?? true) !== true;

        if (! $writes) {
            return;
        }

        if (($policy['sandbox_only'] ?? true) === true
            && (! ($definition['annotations']['sandbox_only'] ?? false) || ! $tool instanceof ConfirmableMcpToolInterface)) {
            throw new AuthorizationException('Only approved sandbox actions are available to this client.');
        }

        // A preview changes nothing, so only the call that actually performs the write needs a key.
        if ($executing && trim((string) $idempotencyKey) === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => ['A write from this client must carry an idempotency key.'],
            ]);
        }
    }
}
