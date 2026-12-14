<?php

namespace App\Domain\Intelligence\Client;

use Closure;

/**
 * Where the gateway is and who is calling it. Every value comes from configuration: there is no default origin,
 * so a staging build cannot reach production by accident.
 */
final class IntelligenceClientConfig
{
    /**
     * @param  string|Closure():?string  $baseUrl  Origin of the backend that hosts the gateway.
     * @param  string  $product  k12, g2g or eb. The gateway checks it against the token.
     * @param  string|int|Closure():(string|int|null)|null  $tenantId  Default tenant; K-12 uses the institute id.
     * @param  string|Closure():?string  $token  Bearer token (a product service token, or a user token for K-12).
     * @param  array<int, string>|null  $allowedOrigins  When set, the base URL must have one of these origins, so a value
     *                                                    taken from a session or a request cannot receive the token.
     */
    public function __construct(
        public readonly string|Closure $baseUrl,
        public readonly string $product,
        public readonly string|int|Closure|null $tenantId,
        public readonly string|Closure $token,
        public readonly ?array $allowedOrigins = null,
        public readonly string $apiPath = '/api/intelligence/v1',
        public readonly int $timeoutSeconds = 30,
        public readonly int $connectTimeoutSeconds = 5,
    ) {
    }

    /**
     * Build from `config('intelligence.client')`. The values are read when a call is made, not when the container
     * builds the client, so a missing setting only matters to a product that actually calls the gateway.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function fromArray(array $settings): self
    {
        $origins = $settings['allowed_origins'] ?? null;
        if (is_string($origins)) {
            $origins = array_values(array_filter(array_map('trim', explode(',', $origins)), static fn (string $item): bool => $item !== ''));
        }

        return new self(
            baseUrl: (string) ($settings['base_url'] ?? ''),
            product: (string) ($settings['product'] ?? ''),
            tenantId: $settings['tenant_id'] ?? null,
            token: (string) ($settings['token'] ?? ''),
            allowedOrigins: is_array($origins) && $origins !== [] ? $origins : null,
            apiPath: (string) ($settings['api_path'] ?? '/api/intelligence/v1'),
            timeoutSeconds: max(1, (int) ($settings['timeout'] ?? 30)),
        );
    }
}
