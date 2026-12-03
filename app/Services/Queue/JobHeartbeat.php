<?php

namespace App\Services\Queue;

use Illuminate\Support\Facades\Cache;

/**
 * A running AI generation job's sign of life, kept in the cache (no table: see config/ai_queue.php).
 *
 * The record says WHO is running the job (host and process id) and WHEN it last beat. Judging a job abandoned needs both: a beat that is
 * old AND an owner that is gone. A job cannot beat while it waits on one long model call, so an old beat alone never fails a slow
 * generation: on the host that runs the worker the owner process is looked up, and a live process is never judged abandoned.
 *
 * The cache must be one every web and worker host can read (database or redis; `file` is only right when everything runs on one host).
 */
class JobHeartbeat
{
    /** @var array<string,float> last write per job in this process, so a burst of model calls writes the cache once per interval */
    private static array $lastWrite = [];

    /** @var array<string,string> last stage written per job in this process */
    private static array $lastStage = [];

    public static function key(string $jobKey): string
    {
        return 'ai-job:hb:' . $jobKey;
    }

    /**
     * Take the job for this process, or refuse because ANOTHER process is demonstrably running it.
     *
     * This is what stops a job that the queue delivered a second time (retry_after passed while the first worker still runs) from being
     * generated twice. A heartbeat that is old, or whose owner is gone, is taken over.
     */
    public function claim(string $jobKey, string $pool, int $attempt, ?int $staleAfter = null): bool
    {
        $staleAfter ??= (int) config("ai_queue.{$pool}.heartbeat_stale_seconds", 900);
        $current = $this->read($jobKey);

        if ($current !== null && ! $this->isMine($current)) {
            $age = $this->age($current);

            if ($age <= $staleAfter) {
                return false;
            }

            if ($this->ownerAlive($current) === true) {
                return false;
            }
        }

        $this->beat($jobKey, $pool, $attempt, 'started', true);

        return true;
    }

    public function beat(string $jobKey, string $pool, int $attempt = 1, string $stage = '', bool $force = false): void
    {
        $min = (int) config('ai_queue.heartbeat.min_interval_seconds', 5);
        $now = microtime(true);

        // A change of stage is always written: the screen shows the stage, and a skipped write would show an old one. Only a repeat of
        // the same stage inside the interval is skipped.
        $stageChanged = (self::$lastStage[$jobKey] ?? null) !== $stage;

        if (! $force && ! $stageChanged && isset(self::$lastWrite[$jobKey]) && $now - self::$lastWrite[$jobKey] < $min) {
            return;
        }

        self::$lastWrite[$jobKey] = $now;
        self::$lastStage[$jobKey] = $stage;

        try {
            $previous = $this->read($jobKey);
            Cache::put(self::key($jobKey), [
                'pid' => getmypid(),
                'host' => gethostname(),
                'pool' => $pool,
                'attempt' => $attempt,
                'stage' => $stage,
                'started_at' => $previous['started_at'] ?? time(),
                'beat_at' => time(),
                // How many model calls have FINISHED in this run (an `after` beat is one finished call).
                'calls' => (int) ($previous['calls'] ?? 0) + ($stage === 'model:after' ? 1 : 0),
            ], (int) config('ai_queue.heartbeat.ttl_seconds', 21600));
        } catch (\Throwable) {
            // A cache outage must not fail a generation: the job simply looks unreported (and is then left alone, never failed).
        }
    }

    /** @return array{pid:int,host:string,pool:string,attempt:int,stage:string,started_at:int,beat_at:int}|null */
    public function read(string $jobKey): ?array
    {
        try {
            $value = Cache::get(self::key($jobKey));
        } catch (\Throwable) {
            return null;
        }

        return is_array($value) && isset($value['beat_at']) ? $value : null;
    }

    public function clear(string $jobKey): void
    {
        unset(self::$lastWrite[$jobKey], self::$lastStage[$jobKey]);

        try {
            Cache::forget(self::key($jobKey));
        } catch (\Throwable) {
        }
    }

    public function age(array $heartbeat): int
    {
        return max(0, time() - (int) ($heartbeat['beat_at'] ?? 0));
    }

    public function isMine(array $heartbeat): bool
    {
        return (int) ($heartbeat['pid'] ?? 0) === getmypid() && ($heartbeat['host'] ?? '') === gethostname();
    }

    /** Whether ANOTHER process holds a fresh heartbeat for the job (its failure must then not be recorded by a duplicate delivery). */
    public function activeElsewhere(string $jobKey, string $pool): bool
    {
        $current = $this->read($jobKey);

        return $current !== null
            && ! $this->isMine($current)
            && $this->age($current) <= (int) config("ai_queue.{$pool}.heartbeat_stale_seconds", 900);
    }

    /**
     * Whether the process that wrote the heartbeat is still running: true / false on the host that runs it, null when this host cannot
     * tell (another host, or no way to look a process up). Null is never treated as "alive".
     */
    public function ownerAlive(array $heartbeat): ?bool
    {
        $pid = (int) ($heartbeat['pid'] ?? 0);

        if ($pid <= 0 || ($heartbeat['host'] ?? '') !== gethostname()) {
            return null;
        }

        if ($pid === getmypid()) {
            return true;
        }

        if (function_exists('posix_kill')) {
            // Signal 0 only asks; EPERM (1) means the process exists but belongs to another user.
            return @posix_kill($pid, 0) || posix_get_last_error() === 1;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $out = (string) @shell_exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH 2>NUL');

            if (str_contains($out, '"' . $pid . '"')) {
                return true;
            }

            // Gone only when tasklist SAYS no such process. An empty answer (the lookup itself failed under load) is "unknown", never "dead":
            // calling a live worker dead would let its slot or its job be taken from it.
            return stripos($out, 'no tasks') !== false ? false : null;
        }

        return null;
    }
}
