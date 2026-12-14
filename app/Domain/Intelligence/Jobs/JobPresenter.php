<?php

namespace App\Domain\Intelligence\Jobs;

use App\Domain\Intelligence\Gateway\ResultData;
use Carbon\Carbon;

/**
 * Shapes a Job (docs/intelligence-api/openapi.yaml, Job) from the stored job row and what the engine says now.
 *
 * A job is built only from fields chosen here. An engine's error text, a step's output and a run's stored state never
 * reach the caller: a failed job says WHAT kind of failure it was in a fixed, safe sentence, and the trace id on the
 * failed call is how support finds the rest.
 */
final class JobPresenter
{
    /** The only error sentences a job can carry. */
    private const ERRORS = [
        'workflow_failed' => 'The workflow could not be completed.',
        'timed_out' => 'The workflow ran out of time.',
        'approval_rejected' => 'An approver rejected the workflow.',
        'orchestration_failed' => 'The request could not be completed.',
        'start_interrupted' => 'The job was interrupted while it was starting. Start it again with a new Idempotency-Key.',
        'job_unavailable' => 'The job is no longer available.',
    ];

    /**
     * @param  array<string, mixed>  $job
     * @param  array{status: string, progress?: array<string, mixed>, approval?: array<string, string>|null, result?: array<string, mixed>|null, error_code?: string|null}  $live
     * @return array<string, mixed>
     */
    public static function present(array $job, array $live): array
    {
        $data = [
            'job_id' => (string) $job['job_id'],
            'kind' => (string) $job['kind'],
            'status' => $live['status'],
            'created_at' => self::iso((string) $job['created_at']),
            'updated_at' => self::iso((string) $job['updated_at']),
        ];

        if (($live['progress'] ?? []) !== []) {
            $data['progress'] = $live['progress'];
        }

        $data['awaiting_approval'] = $live['status'] === JobStatus::AWAITING_APPROVAL ? ($live['approval'] ?? null) : null;
        $data['result'] = $live['status'] === JobStatus::COMPLETED ? ($live['result'] ?? null) : null;

        $code = $live['status'] === JobStatus::FAILED ? ($live['error_code'] ?? 'workflow_failed') : null;
        $data['error'] = $code === null ? null : [
            'code' => isset(self::ERRORS[$code]) ? $code : 'workflow_failed',
            'message' => self::ERRORS[$code] ?? self::ERRORS['workflow_failed'],
        ];

        return $data;
    }

    /**
     * @param  array<int, array{key: string, label: ?string, type: string, status: string}>  $steps
     * @return array<string, mixed>
     */
    public static function workflowResult(string $workflowKey, array $steps, ?int $caseId, ?int $recommendationId): array
    {
        $result = [
            'workflow_key' => $workflowKey,
            'steps' => array_map(static fn (array $s): array => ['key' => $s['key'], 'label' => $s['label'], 'status' => $s['status']], $steps),
        ];
        $sources = [];

        // Only references the caller can resolve in its own product; the engine's step outputs stay behind.
        if ($caseId !== null) {
            $result['case'] = 'case:' . $caseId;
            $sources[] = ['type' => 'record', 'ref' => 'case:' . $caseId];
        }
        if ($recommendationId !== null) {
            $result['recommendation'] = 'recommendation:' . $recommendationId;
            $sources[] = ['type' => 'record', 'ref' => 'recommendation:' . $recommendationId];
        }

        return ResultData::make($result, $sources, null);
    }

    /** @return array<string, mixed> */
    public static function goalResult(?string $summary): array
    {
        return ResultData::make(['summary' => $summary], [], null);
    }

    public static function iso(string $timestamp): string
    {
        return Carbon::parse($timestamp)->toIso8601String();
    }
}
