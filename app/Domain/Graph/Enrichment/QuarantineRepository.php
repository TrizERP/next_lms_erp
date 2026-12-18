<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Persistent, tenant-scoped repository for ambiguous entity matches
 * awaiting manual steward review.
 */
final class QuarantineRepository
{
    private const TABLE = 'hpbrain_kg_enrichment_quarantine';

    /**
     * @param  array<string, mixed>  $record
     */
    public function recordAmbiguous(array $record): string
    {
        $tenantId = (string) $record['tenant_id'];
        $entity = $record['entity'];
        $candidates = $record['candidates'] ?? [];

        $candidateKeys = array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $candidates);
        sort($candidateKeys);

        $dedupHash = hash('sha256', implode('|', [
            $tenantId,
            (string) $entity['label'],
            (string) $entity['external_id'],
            implode(',', $candidateKeys),
        ]));

        $id = Uuid::uuid4()->toString();

        DB::transaction(function () use ($id, $tenantId, $record, $entity, $candidates, $dedupHash): void {
            DB::table(self::TABLE)->insertOrIgnore([
                'id' => $id,
                'tenant_id' => $tenantId,
                'domain_context' => (string) ($record['domain_context'] ?? 'K-12'),
                'dedup_hash' => $dedupHash,
                'entity_label' => (string) $entity['label'],
                'external_id' => (string) $entity['external_id'],
                'entity_name' => (string) $entity['name'],
                'entity_attributes' => json_encode($entity['attributes'] ?? [], JSON_THROW_ON_ERROR),
                'candidates' => json_encode($candidates, JSON_THROW_ON_ERROR),
                'provenance' => json_encode($record['provenance'] ?? [], JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
        });

        return $id;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listPending(string $tenantId): array
    {
        return DB::table(self::TABLE)
            ->where('tenant_id', $tenantId)
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findForTenant(string $tenantId, string $id): ?array
    {
        $row = DB::table(self::TABLE)
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();

        return $row !== null ? (array) $row : null;
    }
}
