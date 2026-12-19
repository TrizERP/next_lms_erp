<?php

namespace App\Console\Commands;

use App\Jobs\GenerateCoursePresentationJob;
use App\Jobs\GenerateStudyDocumentJob;
use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\Queue\AiJobRecovery;
use Illuminate\Console\Command;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\DatabaseJobRecord;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Drain queued AI generation jobs for specific priority chapter(s) immediately ahead of any queue backlog.
 *
 * Claiming rows via atomic `reserved_at` compare-and-swap and delegating execution to Laravel's Queue Worker
 * preserves OneAfterAnother, WithoutOverlapping, JobHeartbeat, GenerationRunTracker, retries, and deletes.
 */
class AiRunPriorityScopeCommand extends Command
{
    protected $signature = 'ai:run-priority-scope
        {tenant : The sub_institute_id whose priority chapters should run}
        {--chapters= : Comma-separated chapter IDs to prioritize}
        {--pool=all : Pool to process (docs, decks, or all)}';

    protected $description = 'Immediately process queued AI jobs for selected frontend chapter(s) ahead of backlog';

    public function handle(): int
    {
        @set_time_limit(0);

        $tenant = (int) $this->argument('tenant');
        if ($tenant <= 0) {
            $this->error('A positive tenant ID is required.');

            return self::FAILURE;
        }

        $cliChapters = array_values(array_unique(array_filter(
            array_map('intval', explode(',', (string) $this->option('chapters'))),
            static fn ($id) => $id > 0
        )));
        if ($cliChapters !== []) {
            BackgroundTick::markPriorityChapters($tenant, $cliChapters);
        }

        $pool = strtolower(trim((string) $this->option('pool') ?: 'all'));
        $processed = 0;

        if ($pool === 'all') {
            if (! config('ai_queue.disable_auto_spawn', false) && $cliChapters !== []) {
                BackgroundTick::dispatchPriorityScope($tenant, $cliChapters, 'decks');
                $processed += $this->runPool($tenant, $cliChapters, 'docs');
            } else {
                $processed += $this->runPool($tenant, $cliChapters, 'decks');
                $processed += $this->runPool($tenant, $cliChapters, 'docs');
            }
        } elseif (in_array($pool, ['docs', 'decks'], true)) {
            $processed += $this->runPool($tenant, $cliChapters, $pool);
        } else {
            $this->error("Invalid pool '{$pool}'. Use docs, decks, or all.");

            return self::FAILURE;
        }

        $this->info("Processed {$processed} priority job(s) for tenant {$tenant}.");

        return self::SUCCESS;
    }

    /** Run all available priority jobs in one pool (`docs` or `decks`) under a per-tenant-pool lock. */
    public function runPool(int $tenant, array $cliChapters, string $pool): int
    {
        $cfg = $this->poolConfig($pool);
        if (! Schema::hasTable($cfg['table'])) {
            return 0;
        }

        $lock = Cache::lock("ai_priority_runner:{$tenant}:{$pool}", max(300, $cfg['timeout']));
        if (! $lock->get()) {
            return 0;
        }

        $processed = 0;
        $emptyChecks = 0;

        try {
            while (true) {
                $priorityChapters = array_values(array_unique(array_merge(
                    $cliChapters,
                    BackgroundTick::activePriorityChapterIds($tenant)
                )));
                if ($priorityChapters === []) {
                    break;
                }

                try {
                    (new AiJobRecovery())->sweep();
                } catch (Throwable) {
                    // Recovery failures must not halt priority execution.
                }

                $row = $this->findNextPriorityRow($tenant, $priorityChapters, $cfg['table'], $cfg['queues']);
                if ($row === null) {
                    $emptyChecks++;
                    if ($emptyChecks === 1) {
                        usleep(150000);
                        continue;
                    }
                    break;
                }

                $emptyChecks = 0;
                if ($this->claimAndProcess($row, $cfg)) {
                    $processed++;
                }
            }
        } finally {
            optional($lock)->release();
        }

        return $processed;
    }

    /** Find the next unreserved, available job matching `$tenant` and `$priorityChapters`. */
    private function findNextPriorityRow(int $tenant, array $priorityChapters, string $table, array $queues): ?object
    {
        $now = time();
        $chapterOrder = array_flip(array_values($priorityChapters));

        $rows = DB::table($table)
            ->whereIn('queue', $queues)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $now)
            ->orderBy('id', 'asc')
            ->get(['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']);

        $best = null;
        $bestScore = null;

        foreach ($rows as $row) {
            $meta = AiJobRecovery::parseScope((string) $row->payload);
            if ($meta === null || $meta['tenant'] !== $tenant) {
                continue;
            }
            if (! isset($chapterOrder[$meta['chapter']])) {
                continue;
            }

            $score = [$chapterOrder[$meta['chapter']], (int) $row->id];
            if ($bestScore === null || $score < $bestScore) {
                $bestScore = $score;
                $best = $row;
            }
        }

        return $best;
    }

    /** Atomically reserve the job row and execute it through Laravel's queue worker pipeline. */
    private function claimAndProcess(object $row, array $cfg): bool
    {
        $now = time();
        $claimed = DB::table($cfg['table'])
            ->where('id', $row->id)
            ->whereNull('reserved_at')
            ->update([
                'reserved_at' => $now,
                'attempts' => ((int) $row->attempts) + 1,
            ]);

        if ($claimed !== 1) {
            return false;
        }

        $freshRow = DB::table($cfg['table'])->where('id', $row->id)->first();
        if ($freshRow === null) {
            return false;
        }

        try {
            $connectionName = $cfg['connection'];
            $queueConnection = app('queue')->connection($connectionName);
            $databaseJob = new DatabaseJob(
                app(),
                $queueConnection,
                new DatabaseJobRecord($freshRow),
                $connectionName,
                (string) $freshRow->queue
            );
            $options = new WorkerOptions(
                'priority-' . $cfg['pool'],
                0,
                512,
                $cfg['timeout'],
                0,
                $cfg['max_tries'],
                false,
                true
            );

            app(Worker::class)->process($connectionName, $databaseJob, $options);
        } catch (Throwable $e) {
            Log::warning('Priority scope job execution failed', [
                'job_id' => $freshRow->id,
                'pool' => $cfg['pool'],
                'error' => $e->getMessage(),
            ]);
        }

        return true;
    }

    /** @return array{pool:string,connection:string,table:string,queues:list<string>,timeout:int,max_tries:int} */
    private function poolConfig(string $pool): array
    {
        if ($pool === 'decks') {
            $connection = GenerateCoursePresentationJob::CONNECTION;

            return [
                'pool' => 'decks',
                'connection' => $connection,
                'table' => (string) config("queue.connections.{$connection}.table", 'jobs'),
                'queues' => array_values(array_unique(array_filter([
                    (string) config("queue.connections.{$connection}.queue", 'ai-decks'),
                    (string) config('queue.connections.course_presentation.queue', 'course-presentation'),
                ]))),
                'timeout' => 7200,
                'max_tries' => 3,
            ];
        }

        $connection = GenerateStudyDocumentJob::CONNECTION;

        return [
            'pool' => 'docs',
            'connection' => $connection,
            'table' => (string) config("queue.connections.{$connection}.table", 'jobs'),
            'queues' => [(string) config("queue.connections.{$connection}.queue", 'ai-docs')],
            'timeout' => 3600,
            'max_tries' => max(1, (int) config('ai_queue.docs.max_attempts', 3)),
        ];
    }
}
