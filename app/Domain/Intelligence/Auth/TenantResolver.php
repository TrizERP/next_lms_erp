<?php

namespace App\Domain\Intelligence\Auth;

use App\Domain\Intelligence\Gateway\GatewayException;

/**
 * Decides which tenant a call acts for. The token decides what is ALLOWED; the request only chooses among
 * what is allowed.
 *
 *  - A tenant the token does not list is `tenant_mismatch`, never "accepted anyway".
 *  - A token that lists exactly one tenant needs no request tenant, so `GET` calls (which have no body) work.
 *  - A token that lists several needs the request to say which one.
 *  - The one exception is the platform super-admin user token (`is_admin` = 2), which the existing
 *    McpContextResolver already lets select any institute. A service token is never that.
 */
final class TenantResolver
{
    /**
     * @throws GatewayException
     */
    public function resolve(Principal $principal, ?string $requested): int
    {
        if ($requested === null || $requested === '') {
            if (count($principal->allowedTenants) === 1) {
                return $principal->allowedTenants[0];
            }

            throw GatewayException::invalidRequest('This token covers more than one tenant. Say which one with tenant_id (or the X-Tenant-Id header on a GET).');
        }

        // Tenants are institute ids. A value that is not a positive integer can never match one.
        if (preg_match('/^[1-9][0-9]{0,18}$/D', $requested) !== 1) {
            throw GatewayException::tenantMismatch();
        }

        $tenant = (int) $requested;

        if (in_array($tenant, $principal->allowedTenants, true) || $principal->superAdmin) {
            return $tenant;
        }

        throw GatewayException::tenantMismatch();
    }
}
