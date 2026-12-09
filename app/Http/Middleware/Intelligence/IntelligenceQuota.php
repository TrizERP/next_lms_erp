<?php

namespace App\Http\Middleware\Intelligence;

use App\Domain\Intelligence\Auth\Principal;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Metering\QuotaGuard;
use Closure;
use Illuminate\Http\Request;

/**
 * Applies the gateway's per-tenant, per-product, per-endpoint quotas (config/intelligence.php).
 *
 * Runs after IntelligenceAuth, because the quota is keyed on the tenant the token allowed, and before
 * McpRateLimit, which keeps enforcing the existing per-user and per-school limits on the same call.
 */
final class IntelligenceQuota
{
    public function __construct(private readonly QuotaGuard $quota)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $call = $request->attributes->get('intelligence.call');
        $principal = $request->attributes->get('intelligence.principal');

        // IntelligenceAuth sets both or refuses the call first. If either is missing the stack was
        // wired wrongly, and failing closed beats serving an unmetered call.
        if (! is_array($call) || ! $principal instanceof Principal) {
            return GatewayResponder::failure(GatewayException::internal(), (string) $request->attributes->get('intelligence.trace_id', ''));
        }

        $envelope = $request->attributes->get('intelligence.envelope');
        [$userKey, $role] = $this->userAndRole($principal, $envelope instanceof Envelope ? $envelope : null);

        try {
            $this->quota->admit((int) $call['tenant_id'], (string) $call['product'], (string) $call['endpoint'], $userKey, $role);
        } catch (GatewayException $exception) {
            return GatewayResponder::failure($exception, (string) $call['trace_id']);
        }

        return $next($request);
    }

    /**
     * Who the per-user hourly limit applies to. A user token is that user. A service token is the product's
     * single service account, so the person behind the call is the envelope's `user_context`; and if the
     * product says that person is a student, the stricter student limit applies. A product can only make its
     * own limits tighter this way, never looser.
     *
     * @return array{0: string, 1: string}
     */
    private function userAndRole(Principal $principal, ?Envelope $envelope): array
    {
        if (! $principal->isService()) {
            return [(string) $principal->userId, $principal->role()];
        }

        $person = $envelope?->userContext['user_id'] ?? '';
        $role = ($envelope?->userContext['role'] ?? '') === 'student' ? 'student' : $principal->role();

        return ['svc' . $principal->userId . ':' . $person, $role];
    }
}
