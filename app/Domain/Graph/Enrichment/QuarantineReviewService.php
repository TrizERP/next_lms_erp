<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use App\Domain\Graph\GraphQueryPort;
use App\Domain\Graph\GraphVocabulary;
use App\Domain\Graph\Sync\GraphOutbox;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Enforces authorized, tenant-scoped manual review (pending -> approved|rejected)
 * for quarantined ambiguous entities and dispatches approved entities to GraphOutbox.
 */
final class QuarantineReviewService
{
    private const TABLE = 'hpbrain_kg_enrichment_quarantine';

    public function __construct(
        private readonly QuarantineRepository $repository,
        private readonly GraphOutbox $outbox,
        private readonly ?GraphQueryPort $graphQuery = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function approve(
        string $tenantId,
        string $quarantineId,
        string $reviewerId,
        string $explicitTargetEntityId,
        bool $isAuthorized,
        ?string $notes = null,
    ): array {
        if (! $isAuthorized) {
            throw new RuntimeException('Unauthorized quarantine review attempt.');
        }

        if (trim($explicitTargetEntityId) === '') {
            throw new InvalidArgumentException('Explicit target entity ID is required for approval.');
        }

        $record = $this->repository->findForTenant($tenantId, $quarantineId);
        if ($record === null) {
            throw new InvalidArgumentException('Quarantine record not found for tenant.');
        }

        if ($record['status'] !== 'pending') {
            throw new InvalidArgumentException("Cannot approve quarantine record in status '{$record['status']}'.");
        }

        $label = (string) $record['entity_label'];
        if (! GraphVocabulary::isKnownLabel($label)) {
            throw new InvalidArgumentException("Unknown GraphVocabulary label: {$label}");
        }

        if ($this->graphQuery !== null) {
            $target = $this->graphQuery->detail($tenantId, $label, $explicitTargetEntityId);
            if ($target === null) {
                throw new InvalidArgumentException("Target entity {$label}:{$explicitTargetEntityId} not found in tenant {$tenantId}.");
            }
            $targetDomain = $target['domain_context'] ?? $target['attributes']['domain_context'] ?? null;
            if ($targetDomain !== null && $targetDomain !== $record['domain_context']) {
                throw new InvalidArgumentException("Target entity domain '{$targetDomain}' does not match quarantine domain '{$record['domain_context']}'.");
            }
        }

        $now = gmdate('Y-m-d H:i:s');

        DB::transaction(function () use ($tenantId, $quarantineId, $reviewerId, $explicitTargetEntityId, $notes, $label, $now): void {
            $locked = DB::table(self::TABLE)
                ->where('tenant_id', $tenantId)
                ->where('id', $quarantineId)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new InvalidArgumentException('Quarantine record not found for tenant.');
            }

            if ($locked->status !== 'pending') {
                throw new InvalidArgumentException("Cannot approve quarantine record in status '{$locked->status}'.");
            }

            $attributes = json_decode((string) $locked->entity_attributes, true) ?? [];
            $provenance = json_decode((string) $locked->provenance, true) ?? [];

            $this->outbox->node($tenantId, $label, $explicitTargetEntityId, [
                'name' => $locked->entity_name,
                'attributes' => $attributes,
                'provenance' => [$provenance],
                'domain_context' => $locked->domain_context,
                'approved_from_quarantine' => $quarantineId,
            ]);

            DB::table(self::TABLE)
                ->where('tenant_id', $tenantId)
                ->where('id', $quarantineId)
                ->update([
                    'status' => 'approved',
                    'reviewed_by' => $reviewerId,
                    'reviewed_at' => $now,
                    'review_notes' => $notes,
                    'updated_at' => $now,
                ]);
        });

        return $this->repository->findForTenant($tenantId, $quarantineId) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function reject(
        string $tenantId,
        string $quarantineId,
        string $reviewerId,
        bool $isAuthorized,
        ?string $notes = null,
    ): array {
        if (! $isAuthorized) {
            throw new RuntimeException('Unauthorized quarantine review attempt.');
        }

        $record = $this->repository->findForTenant($tenantId, $quarantineId);
        if ($record === null) {
            throw new InvalidArgumentException('Quarantine record not found for tenant.');
        }

        if ($record['status'] !== 'pending') {
            throw new InvalidArgumentException("Cannot reject quarantine record in status '{$record['status']}'.");
        }

        $now = gmdate('Y-m-d H:i:s');
        DB::transaction(function () use ($tenantId, $quarantineId, $reviewerId, $notes, $now): void {
            $locked = DB::table(self::TABLE)
                ->where('tenant_id', $tenantId)
                ->where('id', $quarantineId)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new InvalidArgumentException('Quarantine record not found for tenant.');
            }

            if ($locked->status !== 'pending') {
                throw new InvalidArgumentException("Cannot reject quarantine record in status '{$locked->status}'.");
            }

            DB::table(self::TABLE)
                ->where('tenant_id', $tenantId)
                ->where('id', $quarantineId)
                ->update([
                    'status' => 'rejected',
                    'reviewed_by' => $reviewerId,
                    'reviewed_at' => $now,
                    'review_notes' => $notes,
                    'updated_at' => $now,
                ]);
        });

        return $this->repository->findForTenant($tenantId, $quarantineId) ?? [];
    }
}
