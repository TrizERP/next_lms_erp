<?php

namespace App\Domain\Intelligence\Jobs;

use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The job index (table `intelligence_jobs`, see its migration).
 *
 * It holds the pointer to an engine's own record and the last status the gateway saw, never a result or any engine
 * text. Every lookup a caller can trigger is by job id AND tenant AND product, so a job id that belongs to another
 * school or another product is indistinguishable from one that does not exist.
 */
class JobStore
{
    private const TABLE = 'intelligence_jobs';

    /**
     * Records a job before any engine is touched, so a retried request finds it instead of starting a second one.
     * Two requests racing on the same Idempotency-Key cannot both insert: the database's unique index decides.
     *
     * @return array{job: array<string, mixed>, created: bool}
     */
    public function reserve(
        int $tenant,
        string $product,
        string $kind,
        string $engine,
        ?string $workflowKey,
        ?string $idempotencyKey,
        ?string $requestHash,
        string $traceId,
        ?int $userId,
    ): array {
        $jobId = 'job_' . bin2hex(random_bytes(12));
        $now = Carbon::now();

        try {
            DB::table(self::TABLE)->insert([
                'job_id' => $jobId,
                'sub_institute_id' => $tenant,
                'product' => $product,
                'kind' => $kind,
                'engine' => $engine,
                'engine_ref' => null,
                'status' => JobStatus::QUEUED,
                'workflow_key' => $workflowKey,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'trace_id' => $traceId,
                'created_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $exception) {
            $existing = $idempotencyKey === null ? null : $this->findByKey($tenant, $product, $idempotencyKey);
            if ($existing === null) {
                throw $exception;
            }

            return ['job' => $existing, 'created' => false];
        }

        return ['job' => $this->find($jobId, $tenant, $product) ?? [], 'created' => true];
    }

    /** @return array<string, mixed>|null */
    public function find(string $jobId, int $tenant, string $product): ?array
    {
        $row = DB::table(self::TABLE)
            ->where('job_id', $jobId)
            ->where('sub_institute_id', $tenant)
            ->where('product', $product)
            ->first();

        return $row === null ? null : $this->toArray($row);
    }

    public function attach(string $jobId, string $engineRef, string $status): void
    {
        DB::table(self::TABLE)->where('job_id', $jobId)->update([
            'engine_ref' => $engineRef,
            'status' => $status,
            'updated_at' => Carbon::now(),
        ]);
    }

    public function markStatus(string $jobId, string $status): void
    {
        DB::table(self::TABLE)->where('job_id', $jobId)->update(['status' => $status, 'updated_at' => Carbon::now()]);
    }

    /** Drops a reservation whose start was refused, so the same Idempotency-Key can be used again once the request is fixed. */
    public function release(string $jobId): void
    {
        DB::table(self::TABLE)->whereNull('engine_ref')->where('job_id', $jobId)->delete();
    }

    /** @return array<string, mixed>|null */
    private function findByKey(int $tenant, string $product, string $key): ?array
    {
        $row = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)
            ->where('product', $product)
            ->where('idempotency_key', $key)
            ->first();

        return $row === null ? null : $this->toArray($row);
    }

    /** @return array<string, mixed> */
    private function toArray(object $row): array
    {
        return [
            'job_id' => (string) $row->job_id,
            'tenant' => (int) $row->sub_institute_id,
            'product' => (string) $row->product,
            'kind' => (string) $row->kind,
            'engine' => (string) $row->engine,
            'engine_ref' => $row->engine_ref === null ? null : (string) $row->engine_ref,
            'status' => (string) $row->status,
            'workflow_key' => $row->workflow_key === null ? null : (string) $row->workflow_key,
            'request_hash' => $row->request_hash === null ? null : (string) $row->request_hash,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }
}
