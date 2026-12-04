<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Per-institute on/off switch and memory for the orchestrator's autonomous cycles (cache only, no table).
 *
 * Off for every institute until an administrator starts it. It keeps the scope of the person who started it, so a
 * cycle runs as that person in that institute only, plus a bounded history of what each cycle observed and did.
 */
final class AutonomousMode
{
    public const INDEX_KEY = 'orch_auto:index';
    public const DEFAULT_INTERVAL = 300;
    public const MIN_INTERVAL = 60;
    public const MAX_INTERVAL = 86400;
    private const HISTORY = 20;

    public function start(McpRequestContext $scope, ?int $interval = null): array
    {
        $s = $this->raw($scope->selectedInstituteId);
        $s = array_merge($s, [
            'active' => true,
            'interval_seconds' => min(max($interval ?: (int) ($s['interval_seconds'] ?? self::DEFAULT_INTERVAL), self::MIN_INTERVAL), self::MAX_INTERVAL),
            'started_at' => now()->toIso8601String(),
            'started_by' => $scope->userId,
            'stopped_at' => null,
            'ctx' => $scope->toArray(),
            'next_run_at' => now()->toIso8601String(),
        ]);
        $this->save($scope->selectedInstituteId, $s);

        return $this->state($scope->selectedInstituteId);
    }

    public function stop(int $inst): array
    {
        $s = $this->raw($inst);
        $s['active'] = false;
        $s['stopped_at'] = now()->toIso8601String();
        $s['next_run_at'] = null;
        $this->save($inst, $s);

        return $this->state($inst);
    }

    /** @return array<string, mixed> what a caller may see (never the stored scope) */
    public function state(int $inst): array
    {
        $s = $this->raw($inst);

        return [
            'active' => (bool) ($s['active'] ?? false),
            'interval_seconds' => (int) ($s['interval_seconds'] ?? self::DEFAULT_INTERVAL),
            'started_at' => $s['started_at'] ?? null,
            'started_by' => $s['started_by'] ?? null,
            'stopped_at' => $s['stopped_at'] ?? null,
            'next_run_at' => $s['next_run_at'] ?? null,
            'last_cycle_at' => $s['last_cycle_at'] ?? null,
            'cycles' => (int) ($s['cycles'] ?? 0),
            'history' => array_reverse((array) ($s['history'] ?? [])),
        ];
    }

    /** @return array<int, int> institutes whose autonomous cycle is due now */
    public function due(): array
    {
        $out = [];
        foreach ($this->index() as $inst) {
            $s = $this->raw((int) $inst);
            if (! empty($s['active']) && ! empty($s['next_run_at']) && Carbon::parse($s['next_run_at'])->lte(now())) {
                $out[] = (int) $inst;
            }
        }

        return $out;
    }

    public function scopeOf(int $inst): ?McpRequestContext
    {
        $c = $this->raw($inst)['ctx'] ?? null;
        if (! is_array($c)) {
            return null;
        }

        return new McpRequestContext(
            (int) $c['user_id'], (string) $c['role'], (int) $c['selected_institute_id'],
            array_map('intval', (array) $c['allowed_institute_ids']), $c['user_profile_id'] ?? null,
            $c['client_id'] ?? null, $c['academic_year'] ?? null, $c['term_id'] ?? null,
            (bool) $c['is_admin'], (bool) $c['is_student']
        );
    }

    /** Recovery attempts for one agent inside the last $withinSeconds. @return array<int, int> unix times */
    public function attempts(int $inst, string $agentKey, int $withinSeconds): array
    {
        $all = (array) (($this->raw($inst)['attempts'] ?? [])[$agentKey] ?? []);

        return array_values(array_filter($all, static fn ($t) => $t >= time() - $withinSeconds));
    }

    public function recordAttempt(int $inst, string $agentKey): void
    {
        $s = $this->raw($inst);
        $list = (array) ($s['attempts'][$agentKey] ?? []);
        $list[] = time();
        $s['attempts'][$agentKey] = array_slice($list, -10);
        $this->save($inst, $s);
    }

    /** Close a cycle: store its summary and schedule the next one. */
    public function finishCycle(int $inst, array $summary): void
    {
        $s = $this->raw($inst);
        $history = (array) ($s['history'] ?? []);
        $history[] = $summary;
        $s['history'] = array_slice($history, -self::HISTORY);
        $s['cycles'] = (int) ($s['cycles'] ?? 0) + 1;
        $s['last_cycle_at'] = $summary['at'];
        $s['next_run_at'] = ! empty($s['active'])
            ? now()->addSeconds((int) ($s['interval_seconds'] ?? self::DEFAULT_INTERVAL))->toIso8601String()
            : null;
        $this->save($inst, $s);
    }

    private function raw(int $inst): array
    {
        $s = Cache::get('orch_auto:' . $inst);

        return is_array($s) ? $s : [];
    }

    private function save(int $inst, array $s): void
    {
        Cache::forever('orch_auto:' . $inst, $s);
        $index = $this->index();
        if (! in_array($inst, $index, true)) {
            $index[] = $inst;
            Cache::forever(self::INDEX_KEY, array_values($index));
        }
    }

    private function index(): array
    {
        $i = Cache::get(self::INDEX_KEY, []);

        return is_array($i) ? array_map('intval', $i) : [];
    }
}
