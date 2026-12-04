<?php

namespace App\Domain\AI\Orchestration;

use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use Carbon\Carbon;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only, live view of every existing agent, read straight from the store each one already writes to.
 *
 * Nothing is copied, so nothing can drift: the module pipelines are read from their own automation state, the
 * governed agents from ai_agent_runs. The monitor never starts, stops or runs an agent.
 */
final class FleetMonitor
{
    /** A cycle overdue by more than this many intervals is reported as stalled. */
    private const STALL_INTERVALS = 3;

    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly Container $container,
        private readonly StatePipelineCatalog $states,
    ) {
    }

    /** @return array<string, mixed> */
    public function snapshot(int $inst): array
    {
        $agents = [];
        foreach ($this->registry->all($inst) as $d) {
            if ($d->key === CentralAgentRegistry::MASTER_AGENT_KEY) {
                continue;
            }
            $agents[] = match ($d->source) {
                'module_pipeline' => $this->pipeline($d, $inst),
                'state_pipeline' => $this->statePipeline($d, $inst),
                'ai_agents' => $this->manifest($d, $inst),
                default => $this->passive($d),
            };
        }

        $counts = [];
        foreach ($agents as $a) {
            $counts[$a['health']] = ($counts[$a['health']] ?? 0) + 1;
        }
        $beat = Cache::get(BackgroundTick::HEARTBEAT_KEY);

        return [
            'sub_institute_id' => $inst,
            'generated_at' => now()->toIso8601String(),
            'worker' => [
                'alive' => $beat !== null,
                'pid' => $beat !== null ? (int) $beat : null,
                'automations_active' => $this->activeAutomations($inst),
            ],
            'counts' => $counts,
            'agents' => $agents,
        ];
    }

    /**
     * The same snapshot, reused for a few seconds. The console, the module view and the agent drawer all poll, and a
     * snapshot reads every agent's own store; sharing one read keeps a slow backend from queueing behind its own
     * dashboard. Read-only views only: the supervisor and anything that must see a change uses snapshot().
     *
     * @return array<string, mixed>
     */
    public function snapshotCached(int $inst, int $ttlSeconds = 5): array
    {
        return Cache::remember('orch_fleet_snapshot:' . $inst, $ttlSeconds, fn () => $this->snapshot($inst));
    }

    /** @var array<int, AgentDescriptor>|null */
    private ?array $pipelineDescriptors = null;

    /** @return array<int, AgentDescriptor> */
    private function watchedDescriptors(): array
    {
        return $this->pipelineDescriptors ??= array_values(array_filter(
            $this->registry->all(null),
            static fn (AgentDescriptor $d) => in_array($d->source, ['module_pipeline', 'state_pipeline'], true)
        ));
    }

    private function modulePipeline(string $agentKey): ?ModuleAgentPipeline
    {
        foreach ($this->watchedDescriptors() as $d) {
            if ($d->key === $agentKey && $d->source === 'module_pipeline' && $d->available) {
                try {
                    return $this->container->make($d->runnerClass);
                } catch (Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /** @return array{active: bool, has_credentials: bool, indexed: bool}|null null when the pipeline cannot be inspected */
    public function diagnosePipeline(string $agentKey, int $inst): ?array
    {
        return $this->modulePipeline($agentKey)?->autoDiagnosis($inst);
    }

    public function repairPipelineIndex(string $agentKey, int $inst): bool
    {
        return $this->modulePipeline($agentKey)?->repairAutoIndex($inst) ?? false;
    }

    /**
     * Health of the continuously running pipelines only, for the supervisor's per-minute watch. Descriptors are
     * built once and reused for every institute, and the governed-agent run history is not read at all.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pipelineHealth(int $inst): array
    {
        $out = [];
        foreach ($this->watchedDescriptors() as $d) {
            $out[] = $d->source === 'module_pipeline' ? $this->pipeline($d, $inst) : $this->statePipeline($d, $inst);
        }

        return $out;
    }

    /** Active module automations for one institute (cache index, no agent is run). */
    public function activeAutomations(?int $inst = null): int
    {
        $n = 0;
        foreach ($this->autoIndex() as $entry) {
            [, $i] = array_pad(explode(':', (string) $entry, 2), 2, null);
            if ($inst === null || (int) $i === $inst) {
                $n++;
            }
        }

        return $n;
    }

    /** @return array<int, int> institutes that have at least one active automation */
    public function activeInstitutes(): array
    {
        $out = [];
        foreach ($this->autoIndex() as $entry) {
            [, $i] = array_pad(explode(':', (string) $entry, 2), 2, null);
            if ($i) {
                $out[(int) $i] = (int) $i;
            }
        }
        foreach ($this->states->activeInstitutes() as $i) {
            $out[$i] = $i;
        }

        return array_values($out);
    }

    private function autoIndex(): array
    {
        $i = Cache::get(ModuleAgentPipeline::AUTO_INDEX, []);

        return is_array($i) ? $i : [];
    }

    private function pipeline(AgentDescriptor $d, int $inst): array
    {
        $row = $this->base($d);
        if (! $d->available) {
            return $row + ['health' => 'unavailable', 'detail' => $d->unavailableReason];
        }

        try {
            /** @var ModuleAgentPipeline $p */
            $p = $this->container->make($d->runnerClass);
            $s = $p->autoState($inst);
        } catch (Throwable $e) {
            return $row + ['health' => 'unavailable', 'detail' => $e->getMessage()];
        }

        $health = $this->classify($s);

        return $row + [
            'health' => $health,
            'automation' => [
                'active' => $s['active'],
                'interval_seconds' => $s['interval_seconds'],
                'cycle_running' => $s['cycle_running'],
                'cycles' => $s['cycles'],
                'last_cycle_at' => $s['last_cycle_at'],
                'last_cycle_status' => $s['last_cycle_status'],
                'last_error' => $s['last_error'],
                'next_run_at' => $s['next_run_at'],
            ],
            'detail' => $s['last_error'],
        ];
    }

    private function statePipeline(AgentDescriptor $d, int $inst): array
    {
        $row = $this->base($d) + ['stack' => 'state_pipeline', 'run_mode' => StatePipelineCatalog::STACKS[$d->key]['invoke'] ?? null];
        if (! $d->available) {
            return $row + ['health' => 'unavailable', 'detail' => $d->unavailableReason];
        }

        return $row + $this->states->observe($d->key, $inst);
    }

    /** @param array<string, mixed> $s a pipeline's autoState() */
    public function classify(array $s): string
    {
        if (empty($s['active'])) {
            return 'stopped';
        }
        if (! empty($s['cycle_running'])) {
            return 'running';
        }
        if (! empty($s['last_error']) || in_array($s['last_cycle_status'] ?? null, ['failed', 'error'], true)) {
            return 'failing';
        }
        $next = $s['next_run_at'] ?? null;
        $interval = max(60, (int) ($s['interval_seconds'] ?? 300));
        if ($next && Carbon::parse($next)->addSeconds($interval * self::STALL_INTERVALS)->lt(Carbon::now())) {
            return 'stalled';
        }

        return 'active';
    }

    private function manifest(AgentDescriptor $d, int $inst): array
    {
        $row = $this->base($d);
        if (! $d->available) {
            return $row + ['health' => 'unavailable', 'detail' => $d->unavailableReason];
        }

        $last = null;
        try {
            if (Schema::hasTable('ai_agent_runs')) {
                $last = DB::table('ai_agent_runs')
                    ->where('sub_institute_id', $inst)
                    ->where('agent_key', $d->key)
                    ->orderByDesc('id')
                    ->first(['run_reference', 'status', 'trigger_type', 'error_message', 'started_at', 'finished_at', 'duration_ms']);
            }
        } catch (Throwable) {
        }

        if (! $last) {
            return $row + ['health' => 'idle', 'last_run' => null, 'detail' => null];
        }

        $health = match ((string) $last->status) {
            'running', 'queued' => 'running',
            'failed', 'timed_out', 'rejected' => 'failing',
            default => 'idle',
        };

        return $row + [
            'health' => $health,
            'last_run' => [
                'run_reference' => $last->run_reference,
                'status' => $last->status,
                'trigger_type' => $last->trigger_type,
                'started_at' => $last->started_at,
                'finished_at' => $last->finished_at,
                'duration_ms' => $last->duration_ms,
            ],
            'detail' => $last->error_message,
        ];
    }

    private function passive(AgentDescriptor $d): array
    {
        return $this->base($d) + [
            'health' => $d->available ? 'idle' : 'unavailable',
            'detail' => $d->unavailableReason,
        ];
    }

    /** Who drives this agent day to day. */
    private static function control(string $source): string
    {
        return match ($source) {
            'module_pipeline', 'state_pipeline' => 'module_automation',
            'ai_agents', 'code_agent' => 'governed_agent',
            'brain_intelligence' => 'analytics',
            default => 'orchestrator',
        };
    }

    private function base(AgentDescriptor $d): array
    {
        return [
            'agent_key' => $d->key,
            'name' => $d->name,
            'module' => $d->module,
            'product' => $d->product,
            'source' => $d->source,
            'purpose' => $d->purpose,
            'control' => self::control($d->source),
            'depends_on' => $d->dependencies,
        ];
    }
}
