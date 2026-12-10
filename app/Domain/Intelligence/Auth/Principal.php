<?php

namespace App\Domain\Intelligence\Auth;

/**
 * Who is calling the gateway, as the token says (never as the body says).
 *
 * `auth` is in the shape McpAuth puts on the request (`mcp_auth`), so the existing McpRateLimit and
 * McpContextHydrator, and every engine controller behind them, work on a gateway call unchanged.
 */
final class Principal
{
    public const USER = 'user';
    public const SERVICE = 'service';

    /**
     * @param  array<int, int>  $allowedTenants  Institutes this token may act for.
     * @param  array<string, mixed>  $auth  The `mcp_auth` attribute, before the tenant is narrowed.
     */
    public function __construct(
        public readonly string $kind,
        public readonly int $userId,
        public readonly ?string $product,
        public readonly array $allowedTenants,
        public readonly bool $superAdmin,
        public readonly array $auth,
    ) {
    }

    public function isService(): bool
    {
        return $this->kind === self::SERVICE;
    }

    public function role(): string
    {
        return (string) ($this->auth['role'] ?? 'staff');
    }
}
