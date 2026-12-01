<?php

namespace App\Services\Queue;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The persistent lifecycle of one AI generation (`ai_generation_runs`). The jobs, the queued-job event and the recovery sweep report to
 * it; nothing reads it back to make a decision (the cache heartbeat, the queue rows and the failure notes still drive behaviour), so a
 * tracking problem can never change what a generation does.
 *
 *   queued     the job was really pushed (JobQueued): one row per run_id, however often the same job is delivered
 *   running    a worker began an attempt (attempts only goes up)
 *   retrying   a transient failure: the same run will start again at retry_at
 *   completed  the result is STORED (the caller passes the stored row's id; nothing is marked completed earlier)
 *   failed     a permanent failure, or the retries ran out
 *   abandoned  the recovery sweep found the worker gone (a document is then put back and runs again; a draft is final)
 *
 * RULES, each enforced inside the UPDATE itself (so two workers cannot interleave a read and a write):
 *   - completed and failed are FINAL: no later call changes them, whatever its order or its worker.
 *   - a run's id never changes; a missing row is created by the next update from the job's own context (self-healing).
 *   - nothing here throws. A table that is missing, a database that is down or a deadlock is logged (once a minute at most) and the
 *     generation carries on.
 */
class GenerationRunTracker
{
    public const TABLE = 'ai_generation_runs';

    private const FINAL = ['completed', 'failed'];

    /** @var array<string,int> last time a given tracking problem was logged, so a broken table does not flood the log */
    private static array $loggedAt = [];

    /** The run id of a job queued before tracking existed: stable for that queue row, from what both the job and the sweep know. */
    public static function legacyRunId(string $uniqueId, mixed $queueJobId): string
    {
        return 'legacy-' . substr(sha1($uniqueId . '|' . (string) $queueJobId), 0, 24);
    }

    /** The job was pushed to the queue. Idempotent: a redelivery or a second event for the same run adds nothing. */
    public function queued(RunContext $c, mixed $queueJobId = null, ?string $uuid = null): void
    {
        $this->safely(function () use ($c, $queueJobId, $uuid) {
            $now = $this->now();
            DB::table(self::TABLE)->insertOrIgnore($this->attributes($c) + [
                'queue_job_id' => $queueJobId === null ? null : (string) $queueJobId,
                'job_uuid' => $uuid,
                'status' => 'queued',
                'attempts' => 0,
                'queued_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // A row a worker created first (tracking was down at dispatch) learns its queue ids now.
            if ($queueJobId !== null) {
                DB::table(self::TABLE)->where('run_id', $c->runId)->whereNull('queue_job_id')
                    ->update(['queue_job_id' => (string) $queueJobId, 'job_uuid' => $uuid]);
            }
        });
    }

    public function running(RunContext $c, int $attempt): void
    {
        $this->transition($c, 'running', $attempt, function (array $set) {
            return $set + ['started_at' => DB::raw('COALESCE(started_at, ' . $this->quote($this->now()) . ')'), 'retry_at' => null];
        });
    }

    /** A transient failure: the same run will run again at $retryAt. */
    public function retrying(RunContext $c, int $attempt, int $retryAt, string $error, string $kind): void
    {
        $this->transition($c, 'retrying', $attempt, fn (array $set) => $set + [
            'retry_at' => Carbon::now()->setTimestamp($retryAt)->format('Y-m-d H:i:s'),
            'error_kind' => mb_substr($kind, 0, 32),
            'last_error' => ErrorSummary::clean($error, 500),
        ]);
    }

    /**
     * The result is stored. $contentId is the stored row's id: callers verify the row exists before saying so.
     * An abandoned run that turns out to have finished is completed (the work was done); a failed or completed one is left alone.
     */
    public function completed(RunContext $c, ?int $contentId = null, ?int $attempt = null): void
    {
        $this->transition($c, 'completed', $attempt, fn (array $set) => $set + [
            'completed_at' => $this->now(),
            'content_id' => $contentId,
            'retry_at' => null,
        ]);
    }

    public function failed(RunContext $c, string $kind, string $error, ?int $attempt = null): void
    {
        $this->transition($c, 'failed', $attempt, fn (array $set) => $set + [
            'failed_at' => $this->now(),
            'retry_at' => null,
            'error_kind' => mb_substr($kind, 0, 32),
            'last_error' => ErrorSummary::clean($error, 500),
        ]);
    }

    /**
     * The recovery sweep found this run's worker gone. $retryAt is set when the same job is being put back for another attempt (a
     * document); null when nothing will run it again (a draft).
     */
    public function abandoned(RunContext $c, string $reason, ?int $attempt = null, ?int $retryAt = null): void
    {
        $this->transition($c, 'abandoned', $attempt, fn (array $set) => $set + [
            'retry_at' => $retryAt === null ? null : Carbon::now()->setTimestamp($retryAt)->format('Y-m-d H:i:s'),
            'error_kind' => 'abandoned',
            'last_error' => ErrorSummary::clean($reason, 500),
        ]);
    }

    // ---------------------------------------------------------------------

    /**
     * One guarded UPDATE: it applies only while the run is not in a final state, so the check and the write are one atomic statement.
     *
     * @param callable(array<string,mixed>): array<string,mixed> $extra adds the columns of this particular transition
     */
    private function transition(RunContext $c, string $status, ?int $attempt, callable $extra): void
    {
        $this->safely(function () use ($c, $status, $attempt, $extra) {
            $now = $this->now();
            // A row that is missing (queued before tracking, or tracking was down) is created now, from the job's own context.
            DB::table(self::TABLE)->insertOrIgnore($this->attributes($c) + ['status' => 'queued', 'attempts' => 0, 'queued_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

            $set = ['status' => $status, 'updated_at' => $now];

            if ($attempt !== null) {
                $n = max(0, $attempt);
                // attempts only ever goes up, whichever worker reports last.
                $set['attempts'] = DB::raw("CASE WHEN attempts < {$n} THEN {$n} ELSE attempts END");
            }

            DB::table(self::TABLE)
                ->where('run_id', $c->runId)
                ->whereNotIn('status', self::FINAL)
                ->update($extra($set));
        });
    }

    /** @return array<string,mixed> */
    private function attributes(RunContext $c): array
    {
        return [
            'run_id' => $c->runId,
            'generation_type' => $c->type,
            'sub_institute_id' => $c->tenant,
            'chapter_id' => $c->chapter,
            'entity_kind' => $c->entityKind,
            'queue_connection' => $c->connection,
            'queue' => $c->queue,
        ];
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /** Run a tracking step; whatever goes wrong is logged (rarely) and swallowed. */
    private function safely(callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            $key = substr(md5($e::class . $e->getMessage()), 0, 12);
            $now = time();

            if (($now - (self::$loggedAt[$key] ?? 0)) >= 60) {
                self::$loggedAt[$key] = $now;

                try {
                    Log::warning('AI generation run tracking failed; the generation itself is unaffected', ['error' => ErrorSummary::clean($e->getMessage(), 200)]);
                } catch (Throwable) {
                }
            }
        }
    }
}
