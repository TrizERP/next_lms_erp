<?php

namespace App\Domain\Intelligence\Gateway;

use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\Request;

/**
 * The scope the engines read, as the gateway authorised it.
 *
 * McpContextHydrator builds it from the narrowed token; this refuses to hand it over unless it is for exactly
 * the tenant IntelligenceAuth admitted, so an engine can never run under another school's scope.
 */
final class EngineScope
{
    /**
     * @throws GatewayException internal_error when the context is missing or for another tenant
     */
    public static function from(Request $request, int $tenant): McpRequestContext
    {
        $scope = $request->attributes->get('mcp_context');

        if (! $scope instanceof McpRequestContext || $scope->selectedInstituteId !== $tenant) {
            throw GatewayException::internal();
        }

        return $scope;
    }
}
