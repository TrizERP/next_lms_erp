<?php

namespace App\Domain\Intelligence\Metering;

use App\Domain\Intelligence\Gateway\GatewayException;
use Illuminate\Cache\RateLimiter;
use Throwable;

/**
 * Per-tenant, per-product, per-endpoint quotas for the gateway (limits live in config/intelligence.php).
 *
 * It runs in addition to McpRateLimit, which still applies per user and per school. Three independent
 * limits, each checked before any is spent, so a refused call costs the caller nothing:
 *
 *   minute  tenant + product + endpoint     protects an engine from one tenant's burst
 *   day     tenant + endpoint               the paid-key budget, across products
 *   hour    user + role + endpoint          mirrors AiCompletionController, so the gateway is no way round it
 */
final class QuotaGuard
{
    /**
     * @param  array{default_per_minute: int, per_minute: array<string, int>, per_day: array<string, int>, per_user_hour: array<string, array<string, int>>, on_store_failure?: string}  $quota
     */
    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly array $quota,
    ) {
    }

    /**
     * @throws GatewayException rate_limited or quota_exceeded, with Retry-After
     */
    public function admit(int $tenantId, string $product, string $endpoint, string $userKey, string $role): void
    {
        try {
            $this->check($tenantId, $product, $endpoint, $userKey, $role);
        } catch (GatewayException $refusal) {
            throw $refusal;
        } catch (Throwable $fault) {
            // The counter store (the cache) is down. Say so to operators either way; what the CALLER gets is a deployment choice:
            // refuse (default: an unmetered call could spend a paid provider key) or admit (keeps read endpoints up).
            report($fault);

            if (($this->quota['on_store_failure'] ?? 'closed') !== 'open') {
                throw GatewayException::limitsUnavailable();
            }
        }
    }

    private function check(int $tenantId, string $product, string $endpoint, string $userKey, string $role): void
    {
        $limits = [];

        $limits[] = ['key' => "intel:m:{$tenantId}:{$product}:{$endpoint}", 'max' => $this->perMinute($endpoint), 'decay' => 60, 'daily' => false];

        $perDay = $this->quota['per_day'][$endpoint] ?? null;
        if ($perDay !== null) {
            $limits[] = ['key' => "intel:d:{$tenantId}:{$endpoint}", 'max' => $perDay, 'decay' => 86400, 'daily' => true];
        }

        $perHour = $this->quota['per_user_hour'][$endpoint][$role] ?? null;
        if ($perHour !== null) {
            $limits[] = ['key' => "intel:h:{$tenantId}:{$userKey}:{$endpoint}", 'max' => $perHour, 'decay' => 3600, 'daily' => true];
        }

        // Check every limit first, then spend them all: one refusal must not leave the other counters moved.
        foreach ($limits as $limit) {
            if ($this->limiter->tooManyAttempts($limit['key'], $limit['max'])) {
                $retryAfter = $this->limiter->availableIn($limit['key']);

                throw $limit['daily'] ? GatewayException::quotaExceeded($retryAfter) : GatewayException::rateLimited($retryAfter);
            }
        }

        foreach ($limits as $limit) {
            $this->limiter->hit($limit['key'], $limit['decay']);
        }
    }

    private function perMinute(string $endpoint): int
    {
        return $this->quota['per_minute'][$endpoint] ?? $this->quota['default_per_minute'];
    }
}
