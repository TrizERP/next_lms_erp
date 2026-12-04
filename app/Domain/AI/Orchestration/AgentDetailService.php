<?php

namespace App\Domain\AI\Orchestration;

use App\Services\AI\Pipeline\ModuleAgentPipeline;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Everything the module view shows about ONE agent, read live from the stores that already hold it:
 * its own run history, its automation state, the orchestration tasks that invoked it, and what the
 * orchestrator did about it. Read-only.
 */
final class AgentDetailService
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly FleetMonitor $fleet,
        private readonly StatePipelineCatalog $states,
        private readonly OrchestrationRunStore $runs,
        private readonly AutonomousMode $mode,
        private readonly Container $container,
    ) {
    }

    /** @return array<string, mixed>|null null when the agent is unknown */
    public function detail(string $agentKey, int $inst): ?array
    {
        $all = $this->registry->all($inst);
        $d = null;
        foreach ($all as $c) {
            if ($c->key === $agentKey) {
                $d = $c;
            }
        }
        if ($d === null) {
            return null;
        }

        $upstream = [];
        $downstream = [];
        foreach ($all as $c) {
            if (in_array($c->key, $d->dependencies, true)) {
                $upstream[] = ['agent_key' => $c->key, 'name' => $c->name];
            }
            if (in_array($d->key, $c->dependencies, true)) {
                $downstream[] = ['agent_key' => $c->key, 'name' => $c->name];
            }
        }

        $row = collect($this->fleet->snapshotCached($inst)['agents'])->firstWhere('agent_key', $agentKey) ?? [];

        return [
            'agent' => $row + ['purpose' => $d->purpose],
            'capabilities' => $d->capabilities,
            'produces' => $d->produces,
            'tools' => $d->tools,
            'runs_agents' => $d->source === 'state_pipeline' ? $this->agentKeysOfStack($d->key) : [],
            'run_by_stacks' => $d->source === 'ai_agents' ? $this->stacksRunning($d->key) : [],
            'upstream' => $upstream,
            'downstream' => $downstream,
            'own_runs' => $this->ownRuns($d, $inst),
            'orchestration_tasks' => $this->orchestrationTasks($agentKey, $inst),
            'recovery' => $this->recovery($agentKey, $inst),
        ];
    }

    /** @return array<int, array<string, mixed>> the agent's own recent runs, newest first */
    private function ownRuns(AgentDescriptor $d, int $inst): array
    {
        try {
            if ($d->source === 'module_pipeline') {
                /** @var ModuleAgentPipeline $p */
                $p = $this->container->make($d->runnerClass);

                return array_map(static fn ($r) => [
                    'reference' => $r['run_reference'], 'status' => $r['status'], 'label' => 'step ' . $r['step'],
                    'started_at' => $r['started_at'], 'duration_ms' => $r['duration_ms'], 'error' => null,
                ], $p->recentRuns($inst, 15));
            }
            if (! Schema::hasTable('ai_agent_runs')) {
                return [];
            }
            $keys = $d->source === 'ai_agents' ? [$d->key] : $this->agentKeysOfStack($d->key);
            if ($keys === []) {
                return [];
            }

            return DB::table('ai_agent_runs')->where('sub_institute_id', $inst)->whereIn('agent_key', $keys)
                ->orderByDesc('id')->limit(15)
                ->get(['run_reference', 'agent_key', 'status', 'trigger_type', 'started_at', 'duration_ms', 'error_message'])
                ->map(static fn ($r) => [
                    'reference' => $r->run_reference, 'status' => $r->status, 'label' => $r->agent_key . ' / ' . $r->trigger_type,
                    'started_at' => $r->started_at, 'duration_ms' => $r->duration_ms, 'error' => $r->error_message,
                ])->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int, string> stack keys whose own entry point runs this governed agent */
    private function stacksRunning(string $agentKey): array
    {
        return array_values(array_filter(array_keys(StatePipelineCatalog::STACKS), fn ($k) => in_array($agentKey, $this->agentKeysOfStack($k), true)));
    }

    /** The governed agents a table-state stack runs, so its history can be read from ai_agent_runs. */
    private function agentKeysOfStack(string $stackKey): array
    {
        return StatePipelineCatalog::governedAgents($stackKey);
    }

    /** Orchestration runs in this institute whose tasks invoked the agent. @return array<int, array<string, mixed>> */
    private function orchestrationTasks(string $agentKey, int $inst): array
    {
        $out = [];
        foreach ($this->runs->listRuns($inst, 40) as $r) {
            $run = $this->runs->find((string) $r['run_reference'], $inst);
            foreach ((array) ($run['tasks'] ?? []) as $t) {
                if (($t['agent_key'] ?? null) === $agentKey) {
                    $out[] = [
                        'run_reference' => $r['run_reference'], 'task_id' => $t['task_id'], 'status' => $t['status'],
                        'summary' => $t['summary'] ?? null, 'error' => $t['error'] ?? null, 'attempts' => $t['attempts'] ?? 0,
                        'depends_on' => $t['depends_on'] ?? [], 'started_at' => $t['started_at'] ?? null, 'duration_ms' => $t['duration_ms'] ?? null,
                    ];
                }
            }
            if (count($out) >= 15) {
                break;
            }
        }

        return $out;
    }

    /** What the orchestrator did about this agent: autonomous recoveries/escalations and audited health changes. */
    private function recovery(string $agentKey, int $inst): array
    {
        $events = [];
        foreach ($this->mode->state($inst)['history'] as $cycle) {
            foreach ((array) ($cycle['actions'] ?? []) as $a) {
                if (($a['agent_key'] ?? null) === $agentKey) {
                    $events[] = ['at' => $cycle['at'], 'kind' => 'recovery_run', 'status' => $a['status'] ?? null, 'run_reference' => $a['run_reference'] ?? null, 'note' => $a['error'] ?? null];
                }
            }
            foreach ((array) ($cycle['escalations'] ?? []) as $e) {
                if (($e['agent_key'] ?? null) === $agentKey) {
                    $events[] = ['at' => $cycle['at'], 'kind' => 'escalated', 'status' => $e['health'] ?? null, 'run_reference' => null, 'note' => $e['reason'] ?? null];
                }
            }
        }
        try {
            if (Schema::hasTable('ai_audit_logs')) {
                $rows = DB::table('ai_audit_logs')->where('sub_institute_id', $inst)->where('event_type', 'orchestration.fleet.transition')
                    ->where('payload', 'like', '%' . $agentKey . '%')->orderByDesc('id')->limit(10)->get(['created_at', 'message', 'payload']);
                foreach ($rows as $r) {
                    $p = json_decode((string) $r->payload, true);
                    if (($p['agent_key'] ?? null) === $agentKey) {
                        $events[] = ['at' => (string) $r->created_at, 'kind' => 'health_change', 'status' => $p['to'] ?? null, 'run_reference' => null, 'note' => $r->message];
                    }
                }
            }
        } catch (Throwable) {
        }
        usort($events, static fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return array_slice($events, 0, 15);
    }
}
