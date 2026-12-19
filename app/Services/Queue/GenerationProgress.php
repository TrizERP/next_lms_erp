<?php

namespace App\Services\Queue;

use App\Jobs\GenerateStudyDocumentJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What a background generation is doing right now, for the AI Stack screen. READ-ONLY: it changes nothing and decides nothing, it only
 * puts together what is really recorded:
 *
 *   ai_generation_runs   when the run was queued, started, finished; its attempts; the last error     (GenerationRunTracker)
 *   the heartbeat        which stage the worker last reported (loading, calling the model, saving) and when
 *   the jobs table       whether the job is still waiting, and how many jobs are ahead of it
 *   completed runs       how long this kind of document has really taken, which is the only basis of an estimate
 *
 * Nothing is invented. A time that is not recorded is null, and an estimate that history cannot support is null with the reason, so the
 * screen says "no estimate yet" instead of showing a number that was never measured.
 */
final class GenerationProgress
{
    /** Phase => [steps finished, label]. The steps are the real stages of a generation, in order. */
    public const STEPS = [
        'waiting' => 'Waiting for a worker',
        'loading' => 'Loading the chapter data',
        'model' => 'Generating with Gemini',
        'validating' => 'Checking the result',
        'saving' => 'Saving to the database',
    ];

    public const AGENT = 'Agent 3 · Content generation & classroom resources';

    public const KIND_LABELS = [
        'activities' => 'Classroom Activity',
        'remedial' => 'Remedial Class',
        'revision_notes' => 'Revision Notes',
        'assessment' => 'Assessment',
    ];

    /** A worker counts as "seen" when it reserved a job, or reported on a run, within this many seconds. */
    private const WORKER_SEEN_SECONDS = 600;

    /** @var array<string,array{seconds:?int,samples:int}> */
    private array $typicalCache = [];

    /**
     * @param array<string,mixed> $status the item's state as the server already decided it: state, error, content_id, retry_at ...
     * @return array<string,mixed>
     */
    public function forItem(int $tenant, int $chapterId, string $kind, array $status): array
    {
        $now = time();
        $state = (string) ($status['state'] ?? 'running');

        try {
            $run = $this->latestRun($tenant, $chapterId, $kind);
            $hb = (new JobHeartbeat())->read(GenerateStudyDocumentJob::heartbeatKey($tenant, $chapterId, $kind));
            $worker = $this->worker();

            $queuedAt = $this->ts($run->queued_at ?? null);
            $startedAt = $this->ts($run->started_at ?? null) ?? (is_array($hb) ? (int) ($hb['started_at'] ?? 0) ?: null : null);
            $finishedAt = $this->ts($run->completed_at ?? null) ?? $this->ts($run->failed_at ?? null);
            $retryAt = $this->ts($run->retry_at ?? null);
            $attempts = (int) ($run->attempts ?? 0);

            $phase = $this->phase($state, $run, $hb, $retryAt, $now);
            $typical = $this->typical($kind, $tenant);
            // The Assessment tops the Question Master up: its own counts (how many valid questions, how many generated now) are the progress.
            $fill = $kind === 'assessment' ? $this->fill($tenant, $chapterId) : null;

            $elapsed = $startedAt !== null ? max(0, ($finishedAt ?? $now) - $startedAt) : null;
            $queueWait = ($queuedAt !== null && ($startedAt ?? $now) >= $queuedAt) ? max(0, ($startedAt ?? $now) - $queuedAt) : null;

            $ahead = $phase === 'waiting_for_worker' ? $this->jobsAhead($run) : null;

            return [
                'phase' => $phase,
                'phase_label' => $this->phaseLabel($phase),
                'detail' => $this->detail($phase, $kind, $status, $worker, $queueWait, $ahead, $retryAt, $attempts, $hb, $now, $fill),
                'agent' => self::AGENT,
                'worker' => [
                    'seen_recently' => $worker['seen_recently'],
                    'last_activity_at' => $this->iso($worker['last_activity_at']),
                    'jobs_running_now' => $worker['running_now'],
                    'host' => is_array($hb) ? ($hb['host'] ?? null) : null,
                ],
                'steps' => $this->steps($phase),
                'steps_done' => $this->stepsDone($phase),
                'steps_total' => count(self::STEPS),
                'attempt' => $attempts > 0 ? $attempts : null,
                'max_attempts' => (int) config('ai_queue.docs.max_attempts', 3),
                'model_calls_done' => is_array($hb) ? (int) ($hb['calls'] ?? 0) : null,
                'queued_at' => $this->iso($queuedAt),
                'started_at' => $this->iso($startedAt),
                'finished_at' => $this->iso($finishedAt),
                'elapsed_seconds' => $elapsed,
                'queue_wait_seconds' => $queueWait,
                'last_sign_of_life_seconds' => is_array($hb) ? max(0, $now - (int) ($hb['beat_at'] ?? $now)) : null,
                'jobs_ahead' => $ahead,
                'queue_job_id' => is_numeric($run->queue_job_id ?? null) ? (int) $run->queue_job_id : null,
                'estimate' => $this->estimate($phase, $typical, $elapsed, $worker['seen_recently'], $ahead, $now, $kind, $fill),
                'question_master' => $fill,
                'persisted' => $state === 'stored' ? $this->persisted($tenant, $chapterId, $kind, (int) ($status['content_id'] ?? 0)) : null,
                'others' => $this->others($tenant, $chapterId, $kind, $now),
                'generated_at' => $this->iso($now),
            ];
        } catch (Throwable) {
            // Tracking is only a window onto the run: a problem reading it must never break the status the screen already shows.
            return [];
        }
    }

    // ---------------------------------------------------------------------
    // The whole line of open tasks

    /**
     * The open tasks (queued or running) in the order they will run, which one is running now, and when each and the whole line are
     * expected to finish. Tasks of a school run one at a time, in the order they were queued (OneAfterAnother), so the estimate is a chain:
     * the running task's remaining time, then each waiting task's usual time, one after another. A step of the chain that cannot be
     * measured (no earlier run of that kind, or no worker) ends the chain there: the rest get no time, with the reason, never a guess.
     *
     * @param array<int,array<string,mixed>> $rows the items as the screen asked for them, each with `state` and (documents) `progress`
     * @return array{queue:array<string,mixed>,positions:array<string,array<string,mixed>>}
     */
    public function overview(int $tenant, array $rows): array
    {
        $now = time();
        $worker = $this->worker();
        $tasks = [];

        foreach ($rows as $r) {
            if (! in_array($r['state'] ?? '', ['queued', 'running'], true)) {
                continue;
            }
            $isDeck = ($r['kind'] ?? '') === 'presentation';
            $p = $r['progress'] ?? null;
            $key = $isDeck ? 'p:' . ($r['chapter_id'] ?? 0) . ':' . ($r['run'] ?? '') : 'd:' . ($r['chapter_id'] ?? 0) . ':' . ($r['document_kind'] ?? '');
            $entity = $isDeck ? 'presentation' : (string) ($r['document_kind'] ?? '');

            if ($isDeck) {
                $run = DB::table(GenerationRunTracker::TABLE)->where('run_id', (string) ($r['run'] ?? ''))->first(['queue_job_id', 'queued_at', 'started_at', 'status']);
                $queuedAt = $this->ts($run->queued_at ?? null);
                $startedAt = $this->ts($run->started_at ?? null);
                $jobId = is_numeric($run->queue_job_id ?? null) ? (int) $run->queue_job_id : null;
                $running = ($r['state'] ?? '') === 'running' || ($run->status ?? '') === 'running';
                $label = 'Presentation';
                $phaseLabel = $running ? 'Running' : 'Waiting for a worker';
            } else {
                $queuedAt = $this->ts($p['queued_at'] ?? null);
                $startedAt = $this->ts($p['started_at'] ?? null);
                $jobId = $p['queue_job_id'] ?? null;
                $running = in_array($p['phase'] ?? '', ['loading', 'calling_model', 'processing', 'saving'], true);
                $label = self::KIND_LABELS[$entity] ?? ucfirst($entity);
                $phaseLabel = $p['phase_label'] ?? ($running ? 'Running' : 'Waiting for a worker');
            }

            // An Assessment's length depends on how many questions the chapter still lacks: earlier runs say nothing about this one.
            $typical = $entity === 'assessment' ? ['seconds' => null, 'samples' => 0] : $this->typical($entity, $tenant);
            $tasks[] = [
                'key' => $key, 'pool' => $isDeck ? 'decks' : 'docs', 'chapter_id' => (int) ($r['chapter_id'] ?? 0), 'kind' => $label,
                'state' => $running ? 'running' : 'waiting', 'phase_label' => $phaseLabel,
                'queued_at' => $queuedAt, 'started_at' => $startedAt, 'job_id' => $jobId, 'typical' => $typical['seconds'], 'samples' => $typical['samples'], 'entity' => $entity,
            ];
        }

        // Names, one query.
        $names = $tasks === [] ? collect() : DB::table('chapter_master as c')
            ->leftJoin('standard as st', 'st.id', '=', 'c.standard_id')->leftJoin('subject as su', 'su.id', '=', 'c.subject_id')
            ->whereIn('c.id', array_values(array_unique(array_column($tasks, 'chapter_id'))))
            ->get(['c.id', 'c.chapter_name', 'st.name as standard_name', 'su.subject_name'])->keyBy('id');

        $positions = [];
        $out = [];
        $chainEnds = [];
        $reason = null;
        if ($worker['applicable'] && ! $worker['seen_recently']) {
            $reason = 'No worker has taken any generation job recently, so none of these has started and there is no finish time to give.';
        }

        foreach (['docs', 'decks'] as $pool) {
            $line = array_values(array_filter($tasks, fn ($t) => $t['pool'] === $pool));
            // The order they run in: running ones first, then the order they were queued (the queue's own id).
            usort($line, fn ($a, $b) => [$a['state'] === 'running' ? 0 : 1, $a['job_id'] ?? PHP_INT_MAX, $a['queued_at'] ?? PHP_INT_MAX] <=> [$b['state'] === 'running' ? 0 : 1, $b['job_id'] ?? PHP_INT_MAX, $b['queued_at'] ?? PHP_INT_MAX]);

            $cursor = $reason === null ? $now : null;
            $position = 0;
            foreach ($line as $t) {
                $position++;
                $start = null;
                $end = null;
                if ($t['state'] === 'running') {
                    $start = $t['started_at'];
                    $end = ($t['typical'] !== null && $t['started_at'] !== null && $t['started_at'] + $t['typical'] > $now) ? $t['started_at'] + $t['typical'] : null;
                    $why = $end === null ? ($t['entity'] === 'assessment' ? 'Its length depends on how many questions the chapter still lacks.' : ($t['typical'] === null ? 'No earlier run of this kind to measure against.' : 'Taking longer than usual; its end cannot be predicted.')) : null;
                } else {
                    $start = $cursor;
                    $end = ($cursor !== null && $t['typical'] !== null) ? $cursor + $t['typical'] : null;
                    $why = $reason ?? ($cursor === null ? 'It starts after a task whose end cannot be predicted.' : ($t['typical'] === null ? ($t['entity'] === 'assessment' ? 'Its length depends on how many questions the chapter still lacks.' : 'No earlier run of this kind to measure against.') : null));
                }
                $cursor = $end;

                $n = $names->get($t['chapter_id']);
                $positions[$t['key']] = [
                    'position' => $position, 'of' => count($line),
                    'expected_start_at' => $t['state'] === 'waiting' ? $this->iso($start) : null,
                    'expected_completion_at' => $this->iso($end),
                    'reason' => $end === null ? $why : null,
                ];
                $out[] = [
                    'key' => $t['key'], 'position' => $position, 'kind' => $t['kind'], 'chapter_id' => $t['chapter_id'],
                    'chapter_name' => $n->chapter_name ?? null, 'standard' => $n->standard_name ?? null, 'subject' => $n->subject_name ?? null,
                    'state' => $t['state'], 'phase_label' => $t['phase_label'], 'queued_at' => $this->iso($t['queued_at']), 'started_at' => $this->iso($t['started_at']),
                    'typical_seconds' => $t['typical'], 'based_on_runs' => $t['samples'], 'expected_start_at' => $positions[$t['key']]['expected_start_at'],
                    'expected_completion_at' => $positions[$t['key']]['expected_completion_at'], 'reason' => $positions[$t['key']]['reason'],
                ];
            }
            if ($line !== []) {
                $chainEnds[$pool] = $cursor;
            }
        }

        $current = array_values(array_filter($out, fn ($t) => $t['state'] === 'running'));
        $allEnd = ($chainEnds === [] || in_array(null, $chainEnds, true)) ? null : max($chainEnds);

        return [
            'positions' => $positions,
            'queue' => [
                'sequential' => true,
                'worker' => ['seen_recently' => $worker['seen_recently'], 'last_activity_at' => $this->iso($worker['last_activity_at']), 'jobs_running_now' => $worker['running_now'], 'applicable' => $worker['applicable']],
                'open_tasks' => count($out),
                'running_tasks' => count($current),
                'waiting_tasks' => count($out) - count($current),
                'current' => $current[0] ?? null,
                'tasks' => $out,
                'expected_completion_at' => $this->iso($allEnd),
                'expected_completion_reason' => $out === [] ? null : ($allEnd === null ? ($reason ?? 'At least one task in the line has no measurable time (no earlier run of its kind, or it is running longer than usual), so the finish of the whole line cannot be predicted.') : null),
            ],
        ];
    }

    // ---------------------------------------------------------------------

    private function latestRun(int $tenant, int $chapterId, string $kind): ?object
    {
        if (! Schema::hasTable(GenerationRunTracker::TABLE)) {
            return null;
        }

        return DB::table(GenerationRunTracker::TABLE)
            ->where('generation_type', 'document')
            ->where('sub_institute_id', $tenant)
            ->where('chapter_id', $chapterId)
            ->where('entity_kind', $kind)
            ->orderByDesc('id')
            ->first();
    }

    /** @param array<string,mixed>|null $hb */
    private function phase(string $state, ?object $run, ?array $hb, ?int $retryAt, int $now): string
    {
        if ($state === 'stored') {
            return 'completed';
        }
        if ($state === 'failed') {
            return 'failed';
        }
        if ($state === 'queued') {
            return ($run->status ?? '') === 'retrying' || ($retryAt !== null && $retryAt > $now) ? 'waiting_to_retry' : 'waiting_for_worker';
        }

        return match ((string) ($hb['stage'] ?? '')) {
            'waiting_turn' => 'waiting_for_turn',
            'model:before' => 'calling_model',
            'model:after' => 'processing',
            'model:saving' => 'saving',
            default => 'loading',
        };
    }

    private function phaseLabel(string $phase): string
    {
        return match ($phase) {
            'waiting_for_worker' => 'Waiting for a worker',
            'waiting_to_retry' => 'Waiting to retry',
            'waiting_for_turn' => 'Waiting for its turn (tasks run one at a time)',
            'loading' => 'Running: loading the chapter data',
            'calling_model' => 'Running: calling Gemini',
            'processing' => 'Running: processing and checking the result',
            'saving' => 'Running: saving to the database',
            'completed' => 'Completed and saved',
            default => 'Failed',
        };
    }

    /**
     * What it means, in words. "Queued" alone says nothing: this says whether anything has started and what it is waiting for.
     *
     * @param array<string,mixed> $status
     * @param array{seen_recently:bool,last_activity_at:?int,running_now:int,applicable:bool} $worker
     * @param array<string,mixed>|null $hb
     */
    private function detail(string $phase, string $kind, array $status, array $worker, ?int $queueWait, ?int $ahead, ?int $retryAt, int $attempts, ?array $hb, int $now, ?array $fill = null): string
    {
        $label = self::KIND_LABELS[$kind] ?? 'This item';

        if ($kind === 'assessment' && $fill !== null && in_array($phase, ['calling_model', 'processing'], true)) {
            return 'Question Master: ' . (int) $fill['valid'] . ' of ' . (int) $fill['target'] . ' valid questions for this chapter; ' . (int) $fill['generated'] . ' generated in this run'
                . (! empty($fill['concept']) ? '. Now writing questions for the concept "' . $fill['concept'] . '"' . (! empty($fill['formats']) ? ' (' . implode(', ', $fill['formats']) . ')' : '') : '') . '.';
        }

        return match ($phase) {
            'waiting_for_worker' => $this->waitingDetail($label, $worker, $queueWait, $ahead),
            'waiting_to_retry' => 'The last attempt hit a temporary problem' . (! empty($status['last_error']) ? ' (' . $this->short((string) $status['last_error']) . ')' : '')
                . '. It will run again' . ($retryAt !== null ? ' at ' . date('H:i', $retryAt) : ' shortly') . ' (attempt ' . max(1, $attempts + 1) . ' of ' . (int) config('ai_queue.docs.max_attempts', 3) . ').',
            'waiting_for_turn' => 'A worker has picked this up, but this school\'s tasks run one at a time, in the order they were queued. It starts as soon as the task ahead of it has finished (or failed and been recorded).',
            'loading' => 'A worker has the job and is reading the chapter, its concepts and its question bank.',
            'calling_model' => 'Waiting for Gemini to answer'
                . (is_array($hb) && ! empty($hb['calls']) ? ' (' . (int) $hb['calls'] . ' model call(s) finished so far)' : '')
                . '. Long chapters need several calls.',
            'processing' => 'Gemini has answered; the result is being assembled and checked against the chapter before it is saved.',
            'saving' => 'The checked ' . strtolower($label) . ' is being written to the database. It is marked completed only once the saved row is found.',
            'completed' => $label . ' is saved and can be opened from Classroom Resource.',
            default => (string) ($status['error'] ?? 'It could not be generated.'),
        };
    }

    /** @param array{seen_recently:bool,last_activity_at:?int,running_now:int,applicable:bool} $worker */
    private function waitingDetail(string $label, array $worker, ?int $queueWait, ?int $ahead): string
    {
        if (! $worker['applicable']) {
            return 'Starting; this server runs generation right after the request instead of in a queue.';
        }
        $waited = $queueWait !== null ? ' It has waited ' . $this->human($queueWait) . '.' : '';

        if ($worker['seen_recently']) {
            return 'In the queue behind ' . (int) $ahead . ' other job(s). A worker is active (last activity '
                . ($worker['last_activity_at'] ? date('H:i', $worker['last_activity_at']) : 'just now') . ') and will take it in turn.' . $waited;
        }

        return 'In the queue, but no worker has picked up any generation job for the last ' . $this->human(self::WORKER_SEEN_SECONDS)
            . ($worker['last_activity_at'] ? ' (last activity ' . date('H:i', $worker['last_activity_at']) . ')' : '')
            . '. The generation worker may not be running, so nothing is being generated yet and there is no finish time to give.' . $waited;
    }

    /** @return array<int,array{key:string,label:string,status:string}> */
    private function steps(string $phase): array
    {
        $done = $this->stepsDone($phase);
        $out = [];
        $i = 0;
        foreach (self::STEPS as $key => $label) {
            $status = $phase === 'failed' ? 'pending' : ($i < $done ? 'done' : ($i === $done ? 'active' : 'pending'));
            $out[] = ['key' => $key, 'label' => $label, 'status' => $status];
            $i++;
        }

        return $out;
    }

    private function stepsDone(string $phase): int
    {
        return match ($phase) {
            'loading' => 1,
            'calling_model' => 2,
            'processing' => 3,
            'saving' => 4,
            'completed' => 5,
            default => 0,
        };
    }

    // ---------------------------------------------------------------------
    // Estimates: only from how long this kind of document really took before.

    /** @return array{seconds:?int,samples:int} the median real run time of completed runs of this kind (this school's when it has two or more) */
    private function typical(string $kind, int $tenant): array
    {
        $cacheKey = $kind . '|' . $tenant;
        if (isset($this->typicalCache[$cacheKey])) {
            return $this->typicalCache[$cacheKey];
        }

        $result = ['seconds' => null, 'samples' => 0];

        if (Schema::hasTable(GenerationRunTracker::TABLE)) {
            $rows = DB::table(GenerationRunTracker::TABLE)
                ->where('generation_type', $kind === 'presentation' ? 'presentation' : 'document')
                ->when($kind !== 'presentation', fn ($q) => $q->where('entity_kind', $kind))
                ->where('status', 'completed')
                ->whereNotNull('started_at')->whereNotNull('completed_at')
                ->orderByDesc('id')->limit(30)->get(['sub_institute_id', 'started_at', 'completed_at']);

            $all = [];
            $own = [];
            foreach ($rows as $r) {
                $d = (int) $this->ts($r->completed_at) - (int) $this->ts($r->started_at);
                if ($d <= 0) {
                    continue;
                }
                $all[] = $d;
                if ((int) $r->sub_institute_id === $tenant) {
                    $own[] = $d;
                }
            }
            $pool = count($own) >= 2 ? $own : $all;
            if ($pool !== []) {
                sort($pool);
                $mid = intdiv(count($pool), 2);
                $result = ['seconds' => count($pool) % 2 ? $pool[$mid] : (int) round(($pool[$mid - 1] + $pool[$mid]) / 2), 'samples' => count($pool)];
            }
        }

        return $this->typicalCache[$cacheKey] = $result;
    }

    /**
     * @param array{seconds:?int,samples:int} $typical
     * @return array<string,mixed>
     */
    private function estimate(string $phase, array $typical, ?int $elapsed, bool $workerSeen, ?int $ahead, int $now, string $kind = '', ?array $fill = null): array
    {
        // An Assessment's length depends on how many questions the chapter still lacks, so earlier runs (of any size) say nothing about it.
        if ($kind === 'assessment') {
            $typical = ['seconds' => null, 'samples' => 0];
        }
        $base = ['typical_seconds' => $typical['seconds'], 'based_on_runs' => $typical['samples'], 'remaining_seconds' => null, 'expected_completion_at' => null, 'reason' => null];

        if ($kind === 'assessment' && in_array($phase, ['loading', 'calling_model', 'processing'], true)) {
            $todo = max(0, (int) ($fill['to_generate'] ?? 0) - (int) ($fill['generated'] ?? 0));
            $spent = $fill !== null ? max(1, $now - (int) $fill['started_at']) : 0;
            if ($fill === null || (int) $fill['generated'] < 1) {
                return ['reason' => 'No question has been generated in this run yet, so there is no speed to estimate from.'] + $base;
            }
            $remaining = (int) round($todo * ($spent / (int) $fill['generated']));

            return ['remaining_seconds' => $remaining, 'expected_completion_at' => $this->iso($now + $remaining),
                'reason' => 'From this run\'s own speed: ' . (int) $fill['generated'] . ' question(s) in ' . $this->human($spent) . ', ' . $todo . ' still to generate.'] + $base;
        }

        if (in_array($phase, ['completed', 'failed'], true)) {
            return $base;
        }
        if ($typical['seconds'] === null) {
            return ['reason' => 'No finished run of this kind has been recorded yet, so there is nothing to base an estimate on.'] + $base;
        }
        if ($phase === 'waiting_for_worker') {
            if (! $workerSeen) {
                return ['reason' => 'It has not started: no worker has taken it, so no completion time can be given.'] + $base;
            }
            $remaining = ((int) $ahead + 1) * $typical['seconds'];

            return ['remaining_seconds' => $remaining, 'expected_completion_at' => $this->iso($now + $remaining),
                'reason' => 'Assumes one worker takes the ' . (int) $ahead . ' job(s) ahead first, each about as long as past runs.'] + $base;
        }
        if ($phase === 'waiting_for_turn') {
            return ['reason' => 'It starts when the task ahead of it has finished; see the queue summary for the expected time.'] + $base;
        }
        if ($phase === 'waiting_to_retry') {
            return ['reason' => 'Waiting for the retry; the time depends on when the provider recovers.'] + $base;
        }

        $remaining = $typical['seconds'] - (int) $elapsed;
        if ($remaining <= 0) {
            return ['reason' => 'Taking longer than the usual ' . $this->human($typical['seconds']) . '; it is still running.'] + $base;
        }

        return ['remaining_seconds' => $remaining, 'expected_completion_at' => $this->iso($now + $remaining), 'reason' => null] + $base;
    }

    // ---------------------------------------------------------------------
    // The queue

    /** @return array{applicable:bool,seen_recently:bool,last_activity_at:?int,running_now:int} */
    private function worker(): array
    {
        $out = ['applicable' => false, 'seen_recently' => false, 'last_activity_at' => null, 'running_now' => 0];
        if (config('queue.default') === 'sync' || config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.driver') !== 'database') {
            return $out;
        }
        $out['applicable'] = true;

        try {
            $table = (string) config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.table', 'jobs');
            $queue = (string) config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.queue', 'ai-docs');
            $running = (int) DB::table($table)->where('queue', $queue)->whereNotNull('reserved_at')->count();
            $out['running_now'] = $running;

            $last = null;
            if (Schema::hasTable(GenerationRunTracker::TABLE)) {
                $last = $this->ts(DB::table(GenerationRunTracker::TABLE)->where('queue_connection', GenerateStudyDocumentJob::CONNECTION)
                    ->whereIn('status', ['running', 'retrying', 'completed', 'failed'])->whereNotNull('started_at')->max('updated_at'));
            }
            $out['last_activity_at'] = $running > 0 ? time() : $last;
            $out['seen_recently'] = $running > 0 || ($last !== null && time() - $last <= self::WORKER_SEEN_SECONDS);
        } catch (Throwable) {
        }

        return $out;
    }

    private function jobsAhead(?object $run): ?int
    {
        if ($run === null || ! is_numeric($run->queue_job_id ?? null)) {
            return null;
        }

        try {
            $table = (string) config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.table', 'jobs');
            $queue = (string) config('queue.connections.' . GenerateStudyDocumentJob::CONNECTION . '.queue', 'ai-docs');
            $jobId = (int) $run->queue_job_id;
            $tenant = (int) ($run->sub_institute_id ?? 0);
            $chapterId = (int) ($run->chapter_id ?? 0);

            if ($tenant > 0 && $chapterId > 0 && \App\Services\AI\Pipeline\BackgroundTick::isPriorityChapter($tenant, $chapterId)) {
                $priorityChapters = \App\Services\AI\Pipeline\BackgroundTick::activePriorityChapterIds($tenant);
                $rows = DB::table($table)
                    ->where('queue', $queue)
                    ->whereNull('reserved_at')
                    ->where('id', '<', $jobId)
                    ->get(['payload']);

                $ahead = 0;
                foreach ($rows as $row) {
                    $meta = AiJobRecovery::parseScope((string) $row->payload);
                    if ($meta !== null && $meta['tenant'] === $tenant && in_array($meta['chapter'], $priorityChapters, true)) {
                        $ahead++;
                    }
                }

                return $ahead;
            }

            return (int) DB::table($table)->where('queue', $queue)->whereNull('reserved_at')->where('id', '<', $jobId)->count();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Other generations of the same school that are queued or running, newest state per chapter and kind: what else is in the queue,
     * and how long each is expected to take.
     *
     * @return array<int,array<string,mixed>>
     */
    private function others(int $tenant, int $chapterId, string $kind, int $now): array
    {
        if (! Schema::hasTable(GenerationRunTracker::TABLE)) {
            return [];
        }

        $rows = DB::table(GenerationRunTracker::TABLE . ' as r')
            ->leftJoin('chapter_master as c', 'c.id', '=', 'r.chapter_id')
            ->leftJoin('standard as st', 'st.id', '=', 'c.standard_id')
            ->leftJoin('subject as su', 'su.id', '=', 'c.subject_id')
            ->where('r.sub_institute_id', $tenant)
            ->where('r.generation_type', 'document')
            ->where('r.created_at', '>=', Carbon::now()->subDay()->format('Y-m-d H:i:s'))
            ->orderByDesc('r.id')
            ->limit(200)
            ->get(['r.id', 'r.chapter_id', 'r.entity_kind', 'r.status', 'r.queued_at', 'r.started_at', 'c.chapter_name', 'st.name as standard_name', 'su.subject_name']);

        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            $key = $r->chapter_id . '|' . $r->entity_kind;
            if (isset($seen[$key])) {
                continue; // only the newest run of a chapter and kind says where it stands
            }
            $seen[$key] = true;
            if (! in_array($r->status, ['queued', 'running', 'retrying'], true) || ((int) $r->chapter_id === $chapterId && $r->entity_kind === $kind)) {
                continue;
            }
            $started = $this->ts($r->started_at);
            $typical = $this->typical((string) $r->entity_kind, $tenant);
            $elapsed = $started !== null ? max(0, $now - $started) : null;
            $remaining = ($started !== null && $typical['seconds'] !== null && $typical['seconds'] - $elapsed > 0) ? $typical['seconds'] - $elapsed : null;

            $out[] = [
                'kind' => self::KIND_LABELS[$r->entity_kind] ?? (string) $r->entity_kind,
                'chapter_id' => (int) $r->chapter_id,
                'chapter_name' => $r->chapter_name,
                'standard' => $r->standard_name,
                'subject' => $r->subject_name,
                'state' => $r->status,
                'queued_at' => $this->iso($this->ts($r->queued_at)),
                'started_at' => $this->iso($started),
                'elapsed_seconds' => $elapsed,
                'typical_seconds' => $typical['seconds'],
                'remaining_seconds' => $remaining,
                'expected_completion_at' => $remaining !== null ? $this->iso($now + $remaining) : null,
            ];
            if (count($out) >= 6) {
                break;
            }
        }

        return $out;
    }

    /**
     * Proof of saving: the rows are looked up again here, so "saved" is what the database holds, not what a job claimed.
     *
     * @return array<string,mixed>
     */
    /** @return array<string,mixed>|null the live counts of the running Assessment (read from the run's own record) */
    private function fill(int $tenant, int $chapterId): ?array
    {
        $p = \Illuminate\Support\Facades\Cache::get(\App\Services\Lms\ChapterQuestionBankFiller::progressKey($tenant, $chapterId));

        return is_array($p) ? $p + ['target' => 0, 'valid' => 0, 'generated' => 0, 'to_generate' => 0, 'concept' => null, 'formats' => [], 'started_at' => time()] : null;
    }

    private function persisted(int $tenant, int $chapterId, string $kind, int $contentId): array
    {
        $row = $contentId > 0 ? DB::table('content_master')->where('id', $contentId)->where('chapter_id', $chapterId)->where('sub_institute_id', $tenant)->first(['id', 'title', 'content_category']) : null;
        $out = ['content_master' => $row ? ['id' => (int) $row->id, 'title' => $row->title, 'category' => $row->content_category] : null];

        if ($kind === 'assessment' && $row) {
            // The paper's own questions, each looked up in the Question Bank: "saved" is what is found there, not what was intended.
            $html = (string) DB::table('content_master')->where('id', $contentId)->value('description');
            preg_match_all('~<div class="question-title"><span>(.*?)</span>~s', $html, $m);
            $texts = array_values(array_unique(array_map(fn ($t) => trim(html_entity_decode((string) $t, ENT_QUOTES, 'UTF-8')), $m[1] ?? [])));
            $out['question_bank_valid'] = app(\App\Services\Lms\ChapterQuestionBankFiller::class)->validCount($chapterId);
            $out['paper_questions'] = count($texts);
            $out['question_bank_questions'] = $texts === [] ? 0 : (int) DB::table('lms_question_master')->where('chapter_id', $chapterId)->whereIn('question_title', $texts)->count();
        }

        return $out;
    }

    // ---------------------------------------------------------------------

    private function ts(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $t = is_numeric($value) ? (int) $value : strtotime((string) $value);

        return $t === false ? null : $t;
    }

    private function iso(?int $timestamp): ?string
    {
        return $timestamp === null ? null : Carbon::createFromTimestamp($timestamp)->toIso8601String();
    }

    private function human(int $seconds): string
    {
        if ($seconds < 90) {
            return $seconds . ' s';
        }

        return $seconds < 5400 ? round($seconds / 60) . ' min' : round($seconds / 3600, 1) . ' h';
    }

    private function short(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return mb_strlen($text) > 140 ? mb_substr($text, 0, 137) . '...' : $text;
    }
}
