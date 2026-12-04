<?php

namespace App\Domain\AI\Orchestration;

use App\Services\AI\Pipeline\ModuleAgentPipeline;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The "how does this module work" view: for ONE module, every agent assigned to it, why it is assigned, who drives it,
 * how it receives work, what it depends on, what happens after it finishes and where its output lands.
 *
 * Nothing here is a copy. Agents come from CentralAgentRegistry, health from FleetMonitor, a pipeline's internal agents
 * (purpose, inputs, outputs, storage, hand-off) are read from the pipeline class itself, and the run/case/recommendation
 * counts come from ai_agent_runs. The only prose written here explains the mechanism of each kind of agent, which is
 * the same for every agent of that kind.
 */
final class ModuleWorkflowService
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly FleetMonitor $fleet,
        private readonly Container $container,
    ) {
    }

    /** @return array<int, array{module: string, agents: int}> every module that has agents, for the module picker */
    public function modules(int $inst): array
    {
        $out = [];
        foreach ($this->registry->all($inst) as $d) {
            if ($d->product === 'k12' && $d->key !== CentralAgentRegistry::MASTER_AGENT_KEY) {
                $out[$d->module] = ($out[$d->module] ?? 0) + 1;
            }
        }
        ksort($out);

        return array_map(static fn ($m, $n) => ['module' => $m, 'agents' => $n], array_keys($out), $out);
    }

    /** @return array<string, mixed>|null null when the module has no agents */
    public function workflow(string $module, int $inst, string $product = 'k12'): ?array
    {
        $all = $this->registry->all($inst);
        $members = array_values(array_filter($all, static fn (AgentDescriptor $d) => $d->product === $product
            && $d->module === $module && $d->key !== CentralAgentRegistry::MASTER_AGENT_KEY));
        if ($members === []) {
            return null;
        }

        $byKey = [];
        foreach ($all as $d) {
            $byKey[$d->key] = $d;
        }
        $health = [];
        foreach ($this->fleet->snapshotCached($inst)['agents'] as $row) {
            $health[$row['agent_key']] = $row;
        }
        $governedKeys = [];
        foreach ($members as $d) {
            foreach ($d->source === 'state_pipeline' ? StatePipelineCatalog::governedAgents($d->key) : [$d->key] as $k) {
                $governedKeys[$k] = $k;
            }
        }
        $activity = $this->activity($inst, array_values($governedKeys));

        $governed = [];
        $automations = [];
        foreach ($members as $d) {
            $entry = $this->entry($d, $byKey, $health[$d->key] ?? [], $activity, $product);
            if (in_array($d->source, ['module_pipeline', 'state_pipeline'], true)) {
                $automations[] = $entry;
            } else {
                $governed[] = $entry;
            }
        }
        $governed = $this->inDependencyOrder($governed);

        $counts = [];
        foreach (array_merge($governed, $automations) as $e) {
            $counts[$e['health']] = ($counts[$e['health']] ?? 0) + 1;
        }

        return [
            'module' => $module,
            'product' => $product,
            'sub_institute_id' => $inst,
            'counts' => $counts,
            'governed' => $governed,
            'automations' => $automations,
            'flow' => $this->flow(array_merge($governed, $automations), $byKey, $module),
            'related' => $this->related($members, $all, $module, $product),
        ];
    }

    /** @param array<int, array<string, mixed>> $entries */
    private function inDependencyOrder(array $entries): array
    {
        $keys = array_column($entries, 'agent_key');
        $placed = [];
        $out = [];
        $guard = count($entries) + 1;
        while ($entries !== [] && $guard-- > 0) {
            foreach ($entries as $i => $e) {
                $needs = array_filter(array_column($e['depends_on'], 'agent_key'), static fn ($k) => in_array($k, $keys, true));
                if (array_diff($needs, $placed) === []) {
                    $out[] = $e;
                    $placed[] = $e['agent_key'];
                    unset($entries[$i]);
                }
            }
        }

        return array_merge($out, array_values($entries));
    }

    /**
     * @param array<string, AgentDescriptor> $byKey
     * @param array<string, mixed>           $row
     * @param array<string, array<string, mixed>> $activity
     * @return array<string, mixed>
     */
    private function entry(AgentDescriptor $d, array $byKey, array $row, array $activity, string $product): array
    {
        $control = $row['control'] ?? 'governed_agent';
        $depends = [];
        foreach ($d->dependencies as $k) {
            $depends[] = ['agent_key' => $k, 'name' => $byKey[$k]->name ?? $k, 'module' => $byKey[$k]->module ?? null];
        }
        $feeds = [];
        foreach ($byKey as $c) {
            if ($c->product === $product && in_array($d->key, $c->dependencies, true)) {
                $feeds[] = ['agent_key' => $c->key, 'name' => $c->name, 'module' => $c->module];
            }
        }

        $internal = $d->source === 'module_pipeline' ? $this->internalAgents($d) : [];
        $runs = $d->source === 'state_pipeline' ? array_map(
            static fn ($k) => ['agent_key' => $k, 'name' => $byKey[$k]->name ?? $k, 'module' => $byKey[$k]->module ?? null],
            StatePipelineCatalog::governedAgents($d->key)
        ) : [];
        $runBy = $d->source === 'ai_agents' ? array_values(array_map(
            static fn ($k) => ['agent_key' => $k, 'name' => $byKey[$k]->name ?? $k],
            array_filter(array_keys(StatePipelineCatalog::STACKS), static fn ($k) => in_array($d->key, StatePipelineCatalog::governedAgents($k), true))
        )) : [];

        $own = array_values(array_filter(
            $d->source === 'state_pipeline' ? StatePipelineCatalog::governedAgents($d->key) : [$d->key],
            static fn ($k) => isset($activity[$k])
        ));
        $stats = [];
        foreach ($own as $k) {
            $stats[] = ['agent_key' => $k] + $activity[$k];
        }

        return [
            'agent_key' => $d->key,
            'name' => $d->name,
            'source' => $d->source,
            'control' => $control,
            'health' => $row['health'] ?? ($d->available ? 'idle' : 'unavailable'),
            'detail' => $row['detail'] ?? $d->unavailableReason,
            'available' => $d->available,
            'automation' => $row['automation'] ?? null,
            'outputs' => $row['outputs'] ?? null,
            'last_run' => $row['last_run'] ?? null,
            'responsibility' => $d->purpose,
            'capabilities' => $d->capabilities,
            'why_here' => $this->whyHere($d, $runBy),
            'receives' => $this->receives($d, $row, $stats),
            'on_completion' => $this->onCompletion($d, count($internal)),
            'stores' => $this->stores($d, $internal),
            'orchestrator_role' => $this->orchestratorRole($d),
            'depends_on' => $depends,
            'feeds' => $feeds,
            'runs_agents' => $runs,
            'run_by_stacks' => $runBy,
            'internal_agents' => $internal,
            'activity' => $stats,
        ];
    }

    private function whyHere(AgentDescriptor $d, array $runBy): string
    {
        return match ($d->source) {
            'ai_agents' => sprintf(
                "Registered in the ai_agents table (domain '%s') and mapped to the '%s' module by the central registry%s.",
                $d->domain, $d->module,
                $runBy !== [] ? '; it is run by ' . implode(', ', array_column($runBy, 'name')) : ''
            ),
            'code_agent' => "A code-backed agent that the central registry assigns to the '{$d->module}' module (it has no ai_agents row).",
            'module_pipeline' => sprintf("Its pipeline class (%s) reports module '%s'.", class_basename($d->runnerClass), $d->metadata['pipeline_module'] ?? $d->module),
            'state_pipeline' => sprintf(
                "Declared for the '%s' module in the pipeline catalogue; it keeps its own state in %s.",
                $d->module, ($d->metadata['state_table'] ?? null) ? 'table ' . $d->metadata['state_table'] : 'no table (it runs on demand only)'
            ),
            default => 'Assigned by the central registry.',
        };
    }

    /** @param array<int, array<string, mixed>> $stats */
    private function receives(AgentDescriptor $d, array $row, array $stats): string
    {
        $interval = $row['automation']['interval_seconds'] ?? null;
        switch ($d->source) {
            case 'module_pipeline':
                return 'Work starts when someone presses Start on the module\'s automation'
                    . ($interval ? " (cycle every {$interval}s)" : '')
                    . ' and then repeats on its own; the pipeline worker (ai:pipeline-worker) ticks it even with the browser closed. '
                    . 'Each cycle runs every internal agent in order, one request per agent, and an agent only starts when the previous one passed its gate.';
            case 'state_pipeline':
                return ($d->metadata['invoke'] ?? '') === 'observe'
                    ? 'Nothing is pushed to it by the orchestrator. The module\'s own screen or scheduler runs it; the orchestrator only reads its state.'
                    : 'Started from the module\'s own Start button, then repeated on its interval by the module\'s scheduler. Its state is read from '
                        . (($d->metadata['state_table'] ?? null) ?: 'its run result') . '.';
            default:
                $types = [];
                foreach ($stats as $s) {
                    foreach ($s['by_trigger'] ?? [] as $t => $n) {
                        $types[$t] = ($types[$t] ?? 0) + $n;
                    }
                }
                arsort($types);
                $seen = $types === [] ? 'No run yet in this institute.' : 'Seen in this institute: ' . implode(', ', array_map(static fn ($t, $n) => "{$t} ({$n})", array_keys($types), $types)) . '.';

                return 'On demand: the governed agent runner starts it when chat, the module\'s AI Stack, a pipeline that includes it, or a queued orchestration plan asks. '
                    . "It reads only the entities/signals its manifest allows (verb limit: {$d->maxVerb}). " . $seen;
        }
    }

    private function onCompletion(AgentDescriptor $d, int $internal): string
    {
        switch ($d->source) {
            case 'module_pipeline':
                return "The last of its {$internal} internal agents produces a final report; drafts and approval requests are saved for a person to review, "
                    . 'nothing in the module is changed or sent automatically. The cycle is recorded, the next one is scheduled, and the orchestrator watches for a stalled or failing cycle.';
            case 'state_pipeline':
                return 'The run result and counters are written back to its state row, the next run is scheduled, and the governed agents it called record their own runs, cases and recommendations.';
            case 'brain_intelligence':
                return 'Returns a read-only analysis. Nothing is stored.';
            default:
                return 'The run is logged (ai_agent_runs, ai_audit_logs). Findings become cases with evidence and recommendations that wait for a human to approve'
                    . ($d->mayExecuteActions ? '; this agent may also execute approved actions.' : '; this agent cannot execute actions itself.');
        }
    }

    /**
     * @param array<int, array<string, mixed>> $internal
     * @return array<int, array{what: string, where: string}>
     */
    private function stores(AgentDescriptor $d, array $internal): array
    {
        $out = [];
        switch ($d->source) {
            case 'module_pipeline':
                $out[] = ['what' => 'Automation state (on/off, interval, last cycle)', 'where' => 'cache entry pipeline_auto:' . ($d->metadata['pipeline_module'] ?? $d->module) . ':<institute>'];
                $out[] = ['what' => 'Step and final-report audit rows', 'where' => 'ai_audit_logs (module.*.pipeline_step / pipeline_final)'];
                foreach ($internal as $a) {
                    if (! empty($a['stored']) && stripos((string) $a['stored'], 'nothing is written') !== 0) {
                        $out[] = ['what' => $a['name'] . ' writes', 'where' => (string) $a['stored']];
                    }
                }
                break;
            case 'state_pipeline':
                $out[] = ['what' => 'Automation state and last-run summary', 'where' => ($d->metadata['state_table'] ?? null) ?: 'returned to the caller only (no state table)'];
                $out[] = ['what' => 'Cases and recommendations from the governed agents it runs', 'where' => 'ai_cases, ai_recommendations'];
                break;
            case 'brain_intelligence':
                break;
            default:
                $out[] = ['what' => 'Run record', 'where' => 'ai_agent_runs'];
                $out[] = ['what' => 'Cases (' . implode(', ', $d->produces) . ')', 'where' => 'ai_cases'];
                $out[] = ['what' => 'Recommendations awaiting approval', 'where' => 'ai_recommendations'];
                $out[] = ['what' => 'Evidence and audit trail', 'where' => 'ai_evidence, ai_audit_logs'];
        }

        return $out;
    }

    private function orchestratorRole(AgentDescriptor $d): string
    {
        return match (true) {
            $d->source === 'module_pipeline' => 'Watches it (health from its own automation state). It never runs this pipeline itself, because the pipeline worker owns it; the orchestrator only keeps that worker alive and escalates if the pipeline stalls.',
            $d->source === 'state_pipeline' && ($d->metadata['invoke'] ?? '') === 'observe' => 'Observe-only: reports its state and escalates if it stalls. It is never run by the orchestrator.',
            $d->source === 'state_pipeline' => 'Watches it. If it stalls and autonomous mode is on, re-runs it through its own entry point as a tracked run (at most 3 times per 6 hours), then escalates.',
            $d->source === 'brain_intelligence' => 'Can include it as a read-only task in a queued plan.',
            default => 'Can include it as a task in a queued plan (in dependency order). It does not change the agent or its manifest.',
        };
    }

    /** @return array<int, array<string, mixed>> the pipeline's own agents, as the pipeline describes them */
    private function internalAgents(AgentDescriptor $d): array
    {
        try {
            /** @var ModuleAgentPipeline $p */
            $p = $this->container->make($d->runnerClass);
            $out = [];
            foreach ($p->agents() as $a) {
                $out[] = [
                    'order' => $a['order'] ?? null,
                    'name' => $a['name'] ?? ($a['agent_id'] ?? 'agent'),
                    'agent_id' => $a['agent_id'] ?? null,
                    'purpose' => $a['purpose'] ?? null,
                    'tasks' => $a['tasks'] ?? [],
                    'receives' => $a['receives'] ?? null,
                    'produces' => $a['produces'] ?? null,
                    'stored' => $a['stored'] ?? null,
                    'passes_to' => $a['passes_to'] ?? null,
                    'tables' => $a['tables'] ?? [],
                    'validation' => $a['validation'] ?? [],
                    'safeguards' => $a['safeguards'] ?? [],
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Run, case and recommendation totals per governed agent in this institute.
     *
     * @param array<int, string> $keys
     * @return array<string, array<string, mixed>>
     */
    private function activity(int $inst, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        try {
            if (! Schema::hasTable('ai_agent_runs')) {
                return [];
            }
            $out = [];
            $rows = DB::table('ai_agent_runs')->where('sub_institute_id', $inst)->whereIn('agent_key', $keys)
                ->selectRaw('agent_key, trigger_type, count(*) as runs, coalesce(sum(cases_opened),0) as cases, coalesce(sum(recommendations_drafted),0) as recs, max(started_at) as last_at')
                ->groupBy('agent_key', 'trigger_type')->get();
            foreach ($rows as $r) {
                $a = $out[$r->agent_key] ?? ['runs' => 0, 'cases_opened' => 0, 'recommendations_drafted' => 0, 'last_run_at' => null, 'by_trigger' => []];
                $a['runs'] += (int) $r->runs;
                $a['cases_opened'] += (int) $r->cases;
                $a['recommendations_drafted'] += (int) $r->recs;
                $a['by_trigger'][$r->trigger_type] = (int) $r->runs;
                if ($r->last_at && (! $a['last_run_at'] || (string) $r->last_at > $a['last_run_at'])) {
                    $a['last_run_at'] = (string) $r->last_at;
                }
                $out[$r->agent_key] = $a;
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Who hands work to whom, as edges: dependency (needs output of), runs (a stack calls a governed agent) and
     * step (internal order inside a pipeline).
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, AgentDescriptor>   $byKey
     */
    private function flow(array $entries, array $byKey, string $module): array
    {
        $edges = [];
        foreach ($entries as $e) {
            foreach ($e['depends_on'] as $dep) {
                $edges[] = ['from' => $dep['agent_key'], 'from_name' => $dep['name'], 'to' => $e['agent_key'], 'to_name' => $e['name'], 'kind' => 'dependency', 'external' => ($dep['module'] ?? $module) !== $module];
            }
            foreach ($e['runs_agents'] as $r) {
                $edges[] = ['from' => $e['agent_key'], 'from_name' => $e['name'], 'to' => $r['agent_key'], 'to_name' => $r['name'], 'kind' => 'runs', 'external' => ($r['module'] ?? $module) !== $module];
            }
            $prev = null;
            foreach ($e['internal_agents'] as $a) {
                if ($prev !== null) {
                    $edges[] = ['from' => $prev, 'from_name' => $prev, 'to' => $a['name'], 'to_name' => $a['name'], 'kind' => 'step', 'external' => false, 'pipeline' => $e['agent_key']];
                }
                $prev = $a['name'];
            }
        }

        return $edges;
    }

    /**
     * Agents of OTHER modules that this module's agents depend on or feed.
     *
     * @param array<int, AgentDescriptor> $members
     * @param array<int, AgentDescriptor> $all
     */
    private function related(array $members, array $all, string $module, string $product): array
    {
        $mine = array_map(static fn ($d) => $d->key, $members);
        $out = [];
        foreach ($all as $c) {
            if ($c->product !== $product || $c->module === $module || $c->key === CentralAgentRegistry::MASTER_AGENT_KEY) {
                continue;
            }
            foreach ($members as $m) {
                if (in_array($c->key, $m->dependencies, true)) {
                    $out[] = ['direction' => 'upstream', 'agent_key' => $c->key, 'name' => $c->name, 'module' => $c->module, 'with' => $m->name];
                }
                if (in_array($m->key, $c->dependencies, true)) {
                    $out[] = ['direction' => 'downstream', 'agent_key' => $c->key, 'name' => $c->name, 'module' => $c->module, 'with' => $m->name];
                }
            }
        }

        return $out;
    }
}
