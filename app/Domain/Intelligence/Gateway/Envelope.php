<?php

namespace App\Domain\Intelligence\Gateway;

/**
 * The validated request envelope: who is asking, for which tenant, on behalf of which module and task.
 *
 * Built only by EnvelopeRules. `tenantId` is what the caller CLAIMS; it is checked against the token
 * (TenantResolver) before anything is scoped to it.
 */
final class Envelope
{
    /**
     * @param  array{user_id: string, role: string, locale: ?string, academic_year: ?string, term_id: ?string}  $userContext
     * @param  array{async: bool, include_sources: bool, language: ?string}  $options
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $product,
        public readonly string $module,
        public readonly array $userContext,
        public readonly string $taskType,
        public readonly string $traceId,
        public readonly array $options,
        public readonly array $input,
    ) {
    }
}
