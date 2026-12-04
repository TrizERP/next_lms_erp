<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Durable queue of orchestration requests (no table: schema changes are not allowed, so it lives in the cache,
 * the same store the module pipelines use for their automation state).
 *
 * A submitted request keeps the caller's scope so a later tick runs it as that person in that institute only.
 * The queue never executes anything; AutonomousSupervisor does.
 */
final class OrchestrationQueue
{
    public const INDEX_KEY = 'orch_queue:index';
    public const MAX_ATTEMPTS = 2;
    public const RUN_TIMEOUT_SECONDS = 900;
    private const KEEP_FINISHED = 100;

    /** @param array<string, mixed> $options */
    public function submit(string $request, McpRequestContext $scope, array $options = []): array
    {
        $ticket = 'QUEUE-' . strtoupper(Str::random(10));
        $entry = [
            'ticket' => $ticket,
            'sub_institute_id' => $scope->selectedInstituteId,
            'request' => $request,
            'options' => $options,
            'ctx' => $scope->toArray(),
            'status' => 'queued',
            'attempts' => 0,
            'run_reference' => null,
            'error' => null,
            'submitted_at' => now()->toIso8601String(),
            'started_at' => null,
            'finished_at' => null,
            'lease_until' => null,
        ];
        $this->save($entry);

        $index = $this->index();
        $index[] = $ticket;
        Cache::forever(self::INDEX_KEY, array_values($index));

        return $this->public($entry);
    }

    public function find(string $ticket, ?int $inst = null): ?array
    {
        $e = Cache::get($this->key($ticket));
        if (! is_array($e) || ($inst !== null && (int) $e['sub_institute_id'] !== $inst)) {
            return null;
        }

        return $e;
    }

    /** @return array<int, array<string, mixed>> newest first, one institute only */
    public function list(int $inst, int $limit = 50): array
    {
        $out = [];
        foreach (array_reverse($this->index()) as $ticket) {
            $e = $this->find($ticket, $inst);
            if ($e !== null) {
                $out[] = $this->public($e);
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** Queued entries, oldest first, across institutes (supervisor only). */
    public function pending(int $limit = 5): array
    {
        $out = [];
        foreach ($this->index() as $ticket) {
            $e = $this->find($ticket);
            if ($e !== null && $e['status'] === 'queued') {
                $out[] = $e;
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** Entries whose lease expired while running: the worker that held them is gone. */
    public function expired(): array
    {
        $out = [];
        foreach ($this->index() as $ticket) {
            $e = $this->find($ticket);
            if ($e !== null && $e['status'] === 'running' && ($e['lease_until'] ?? 0) < time()) {
                $out[] = $e;
            }
        }

        return $out;
    }

    /** Take an entry for execution. False when something else already took it. */
    public function claim(string $ticket): ?array
    {
        $lock = Cache::lock('orch_queue:claim:' . $ticket, 10);
        if (! $lock->get()) {
            return null;
        }
        try {
            $e = $this->find($ticket);
            if ($e === null || $e['status'] !== 'queued') {
                return null;
            }
            $e['status'] = 'running';
            $e['attempts'] = (int) $e['attempts'] + 1;
            $e['started_at'] = now()->toIso8601String();
            $e['lease_until'] = time() + self::RUN_TIMEOUT_SECONDS;
            $this->save($e);

            return $e;
        } finally {
            $lock->release();
        }
    }

    public function finish(string $ticket, string $status, ?string $runReference, ?string $error = null): void
    {
        $e = $this->find($ticket);
        if ($e === null) {
            return;
        }
        $e['status'] = $status;
        $e['run_reference'] = $runReference ?? $e['run_reference'];
        $e['error'] = $error;
        $e['finished_at'] = now()->toIso8601String();
        $e['lease_until'] = null;
        $this->save($e);
        $this->trim();
    }

    /** Put an expired or failed entry back, or fail it for good once attempts are used up. */
    public function requeueOrFail(string $ticket, string $reason): string
    {
        $e = $this->find($ticket);
        if ($e === null) {
            return 'missing';
        }
        if ((int) $e['attempts'] >= self::MAX_ATTEMPTS) {
            $this->finish($ticket, 'failed', $e['run_reference'], $reason);

            return 'failed';
        }
        $e['status'] = 'queued';
        $e['error'] = $reason;
        $e['lease_until'] = null;
        $this->save($e);

        return 'queued';
    }

    /** Only a queued entry can be cancelled; a running one is left to finish. */
    public function cancel(string $ticket, int $inst): ?array
    {
        $e = $this->find($ticket, $inst);
        if ($e === null) {
            return null;
        }
        if ($e['status'] === 'queued') {
            $this->finish($ticket, 'cancelled', null, 'Cancelled before it started.');
            $e = $this->find($ticket, $inst);
        }

        return $this->public($e);
    }

    public function counts(?int $inst = null): array
    {
        $c = ['queued' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0, 'cancelled' => 0];
        foreach ($this->index() as $ticket) {
            $e = $this->find($ticket, $inst);
            if ($e !== null) {
                $c[$e['status']] = ($c[$e['status']] ?? 0) + 1;
            }
        }

        return $c;
    }

    public function scopeOf(array $entry): McpRequestContext
    {
        $c = $entry['ctx'];

        return new McpRequestContext(
            (int) $c['user_id'],
            (string) $c['role'],
            (int) $c['selected_institute_id'],
            array_map('intval', (array) $c['allowed_institute_ids']),
            $c['user_profile_id'] ?? null,
            $c['client_id'] ?? null,
            $c['academic_year'] ?? null,
            $c['term_id'] ?? null,
            (bool) $c['is_admin'],
            (bool) $c['is_student'],
        );
    }

    /** What a caller may see: never the stored scope. */
    public function public(array $e): array
    {
        unset($e['ctx'], $e['lease_until']);

        return $e;
    }

    private function trim(): void
    {
        $index = $this->index();
        $finished = [];
        foreach ($index as $ticket) {
            $e = $this->find($ticket);
            if ($e === null || in_array($e['status'], ['completed', 'failed', 'cancelled'], true)) {
                $finished[] = $ticket;
            }
        }
        $drop = array_slice($finished, 0, max(0, count($finished) - self::KEEP_FINISHED));
        if ($drop !== []) {
            foreach ($drop as $t) {
                Cache::forget($this->key($t));
            }
            Cache::forever(self::INDEX_KEY, array_values(array_diff($index, $drop)));
        }
    }

    private function save(array $e): void
    {
        Cache::forever($this->key($e['ticket']), $e);
    }

    private function key(string $ticket): string
    {
        return 'orch_queue:item:' . $ticket;
    }

    private function index(): array
    {
        $i = Cache::get(self::INDEX_KEY, []);

        return is_array($i) ? $i : [];
    }
}
