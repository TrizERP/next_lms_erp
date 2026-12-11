<?php

namespace App\Domain\Intelligence\Gateway;

use App\Services\Mcp\McpRequestContext;

/**
 * Endpoints that read named students' risks, signals or graph records are never served to a student account,
 * whether the token, the hydrated scope or the calling product's `user_context.role` says the end user is one.
 * Mirrors RequiresFeesStaffAccess (the Fees screens' rule), applied here to every such endpoint.
 */
final class StaffOnly
{
    /**
     * @throws GatewayException forbidden
     */
    public static function assert(?Envelope $envelope, McpRequestContext $scope, string $what): void
    {
        // A call with no envelope (a job lookup) has only the token's own scope to go by.
        if ($scope->role === 'student' || $scope->isStudent || ($envelope !== null && $envelope->userContext['role'] === 'student')) {
            throw GatewayException::forbidden($what . ' are not available to student accounts.');
        }
    }
}
