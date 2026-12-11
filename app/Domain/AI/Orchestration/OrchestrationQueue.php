<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Durable queue of orchestration requests.
 *
 * Storage (config ai.orchestration.queue_store):
 *
 *   database (default)  one `workflow_runs` row per ticket, no new table. The ticket is the row's run_reference; the
 *                       request, options and the caller's scope live in `input.queue`; status is the row's status
 *                       (pending = queued). A worker takes a ticket with an atomic UPDATE (pending -> running), and
 *                       `timeout_at` is its lease, renewed at every checkpoint. A running row whose lease has lapsed
 *                       belongs to a dead worker. Because the run adopts the same row, its checkpointed state survives
 *                       a worker's death and the retry resumes it instead of starting over.
 *   cache               the earlier implementation, used only if workflow_runs is unavailable or the setting says so.
 *
 * A submitted request keeps the caller's scope so a later tick runs it as that person in that institute only. The
 * queue never executes anything; AutonomousSupervisor does.
 */
final class OrchestrationQueue
{
    public const INDEX_KEY = 'orch_queue:index';
    public const MAX_ATTEMPTS = 2;
    public const RUN_TIMEOUT_SECONDS = 900;
    private const KEEP_FINISHED = 100;

    private static ?bool $dbAvailable = null;

    private const TO_ROW = ['queued' => 'pending', 'running' => 'running', 'completed' => 'completed', 'failed' => 'failed', 'cancelled' => 'cancelled'];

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

        if ($this->insertRow($entry, $scope)) {
            $entry['run_reference'] = $ticket;

            return $this->public($entry);
        }

        $this->save($entry);
        $index = $this->index();
        $index[] = $ticket;
        Cache::forever(self::INDEX_KEY, array_values($index));

        return $this->public($entry);
    }

    public function find(string $ticket, ?int $inst = null): ?array
    {
        if ($this->db()) {
            $row = $this->row($ticket, $inst);
            if ($row !== null) {
                return $this->toEntry($row);
            }
        }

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

        if ($this->db()) {
            $rows = $this->base()->where('sub_institute_id', $inst)->orderByDesc('id')->limit($limit)->get();
            foreach ($rows as $row) {
                $out[] = $this->public($this->toEntry($row));
            }
        }

        foreach (array_reverse($this->index()) as $ticket) {
            if (count($out) >= $limit) {
                break;
            }
            $e = Cache::get($this->key($ticket));
            if (is_array($e) && (int) $e['sub_institute_id'] === $inst) {
                $out[] = $this->public($e);
            }
        }

        return array_slice($out, 0, $limit);
    }

    /** Queued entries, oldest first, across institutes (supervisor only). */
    public function pending(int $limit = 5): array
    {
        $out = [];

        if ($this->db()) {
            foreach ($this->base()->where('status', 'pending')->orderBy('id')->limit($limit)->get() as $row) {
                $out[] = $this->toEntry($row);
            }
        }

        foreach ($this->index() as $ticket) {
            if (count($out) >= $limit) {
                break;
            }
            $e = Cache::get($this->key($ticket));
            if (is_array($e) && $e['status'] === 'queued') {
                $out[] = $e;
            }
        }

        return array_slice($out, 0, $limit);
    }

    /** Entries whose lease expired while running: the worker that held them is gone. */
    public function expired(): array
    {
        $out = [];

        if ($this->db()) {
            foreach ($this->base()->where('status', 'running')->whereNotNull('timeout_at')->where('timeout_at', '<', now())->get() as $row) {
                $out[] = $this->toEntry($row);
            }
        }

        foreach ($this->index() as $ticket) {
            $e = Cache::get($this->key($ticket));
            if (is_array($e) && $e['status'] === 'running' && ($e['lease_until'] ?? 0) < time()) {
                $out[] = $e;
            }
        }

        return $out;
    }

    /** Take an entry for execution. Null when something else already took it. */
    public function claim(string $ticket): ?array
    {
        if ($this->db() && $this->row($ticket) !== null) {
            $lease = OrchestrationPolicy::fromConfig()->leaseSeconds();
            $taken = $this->base()->where('run_reference', $ticket)->where('status', 'pending')->update([
                'status' => 'running',
                'attempt' => DB::raw('attempt + 1'),
                'started_at' => now(),
                'finished_at' => null,
                'timeout_at' => now()->addSeconds($lease),
                'updated_at' => now(),
            ]);

            return $taken === 1 ? $this->find($ticket) : null;
        }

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
        if ($this->db() && $this->row($ticket) !== null) {
            $this->base()->where('run_reference', $ticket)->update([
                'status' => self::TO_ROW[$status] ?? $status,
                'error_message' => $error,
                'finished_at' => now(),
                'timeout_at' => null,
                'updated_at' => now(),
            ]);

            return;
        }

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

        $max = $this->db() && $this->row($ticket) !== null ? OrchestrationPolicy::fromConfig()->maxAttempts() : self::MAX_ATTEMPTS;
        if ((int) $e['attempts'] >= $max) {
            $this->finish($ticket, 'failed', $e['run_reference'], $reason);

            return 'failed';
        }

        if ($this->db() && $this->row($ticket) !== null) {
            $this->base()->where('run_reference', $ticket)->update([
                'status' => 'pending', 'error_message' => $reason, 'timeout_at' => null, 'updated_at' => now(),
            ]);

            return 'queued';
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

        if ($this->db()) {
            $q = $this->base();
            if ($inst !== null) {
                $q->where('sub_institute_id', $inst);
            }
            $flip = array_flip(self::TO_ROW);
            foreach ($q->selectRaw('status, count(*) as c')->groupBy('status')->get() as $r) {
                $key = $flip[$r->status] ?? null;
                if ($key !== null) {
                    $c[$key] += (int) $r->c;
                }
            }
        }

        foreach ($this->index() as $ticket) {
            $e = Cache::get($this->key($ticket));
            if (is_array($e) && ($inst === null || (int) $e['sub_institute_id'] === $inst)) {
                $c[$e['status']] = ($c[$e['status']] ?? 0) + 1;
            }
        }

        return $c;
    }

    public function scopeOf(array $entry): McpRequestContext
    {
        return self::scopeFromContext((array) $entry['ctx']);
    }

    /** @param array<string, mixed> $c McpRequestContext::toArray() */
    public static function scopeFromContext(array $c): McpRequestContext
    {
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

    // --- database backend -------------------------------------------------------------------------------------

    private function db(): bool
    {
        if ((string) config('ai.orchestration.queue_store', 'database') !== 'database') {
            return false;
        }

        return self::$dbAvailable ??= $this->probe();
    }

    private function probe(): bool
    {
        try {
            return Schema::hasTable('workflow_runs') && Schema::hasTable('workflow_definitions');
        } catch (Throwable) {
            return false;
        }
    }

    private function base(): \Illuminate\Database\Query\Builder
    {
        return DB::table('workflow_runs')->where('workflow_key', CentralAgentRegistry::MASTER_AGENT_KEY)->where('trigger_type', 'queue');
    }

    private function row(string $ticket, ?int $inst = null): ?object
    {
        $q = $this->base()->where('run_reference', $ticket);
        if ($inst !== null) {
            $q->where('sub_institute_id', $inst);
        }

        return $q->first() ?: null;
    }

    private function insertRow(array $entry, McpRequestContext $scope): bool
    {
        if (! $this->db()) {
            return false;
        }

        try {
            $def = DB::table('workflow_definitions')->where('workflow_key', CentralAgentRegistry::MASTER_AGENT_KEY)->first();
            if (! $def) {
                return false;
            }

            DB::table('workflow_runs')->insert([
                'run_reference' => $entry['ticket'],
                'definition_id' => (int) $def->id,
                'version_id' => (int) ($def->active_version_id ?: 1),
                'workflow_key' => CentralAgentRegistry::MASTER_AGENT_KEY,
                'trigger_type' => 'queue',
                'input' => json_encode(['queue' => [
                    'request' => $entry['request'],
                    'options' => $entry['options'],
                    'ctx' => $entry['ctx'],
                    'submitted_at' => $entry['submitted_at'],
                ]]),
                'status' => 'pending',
                'attempt' => 0,
                'initiated_by' => $scope->userId,
                'sub_institute_id' => $scope->selectedInstituteId,
                'client_id' => $scope->clientId,
                'academic_year' => $scope->academicYear,
                'term_id' => $scope->termId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private function toEntry(object $row): array
    {
        $input = json_decode((string) $row->input, true);
        $q = is_array($input['queue'] ?? null) ? $input['queue'] : [];
        $flip = array_flip(self::TO_ROW);
        $iso = static fn ($v) => $v ? date('c', strtotime((string) $v)) : null;

        return [
            'ticket' => $row->run_reference,
            'sub_institute_id' => (int) $row->sub_institute_id,
            'request' => (string) ($q['request'] ?? ''),
            'options' => (array) ($q['options'] ?? []),
            'ctx' => (array) ($q['ctx'] ?? []),
            'status' => $flip[$row->status] ?? (string) $row->status,
            'attempts' => (int) $row->attempt,
            'run_reference' => $row->run_reference,
            'error' => $row->error_message,
            'submitted_at' => $q['submitted_at'] ?? $iso($row->created_at),
            'started_at' => $iso($row->started_at),
            'finished_at' => $iso($row->finished_at),
            'lease_until' => $row->timeout_at ? strtotime((string) $row->timeout_at) : null,
        ];
    }

    // --- cache backend (fallback) -----------------------------------------------------------------------------

    private function trim(): void
    {
        $index = $this->index();
        $finished = [];
        foreach ($index as $ticket) {
            $e = Cache::get($this->key($ticket));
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
