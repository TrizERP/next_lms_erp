<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lets PipelineStageRunner checkpoint an EXISTING single-call stack that has a real boundary inside it, without
 * re-implementing or changing any of that stack's logic.
 *
 * It owns no business behaviour. The three closures it is given call the stack's OWN methods:
 *   plan()   the units the stack really loops over (Fees Governed: its two governed agents; Teach/Learn: one pass per standard),
 *   step()   run ONE unit through the stack's own method,
 *   finish() the stack's own closing step (summary / state), run once after the last unit.
 *
 * Progress lives in the cache (as every ModuleAgentPipeline does) and is snapshotted by the stage ledger after each unit, so a
 * cache flush or a restart resumes at the first unfinished unit and a finished unit is never run again.
 * A unit that RETURNS a failed result is recorded as that unit's own outcome (the stack's sweeps tolerate that and carry on);
 * only a thrown error stops the stage.
 */
final class SweepStageAdapter
{
    /**
     * @param \Closure(int, McpRequestContext, array): array<int, string>            $plan   labels of the units, in order
     * @param \Closure(int, McpRequestContext, array, int, string): array<string,mixed> $step   one unit's result
     * @param \Closure(int, array): array<string,mixed>                              $finish the stack's closing result
     * @param \Closure(array): array<string,mixed>|null                              $compact what to keep of a unit's result in the checkpoint
     */
    public function __construct(
        public readonly string $module,
        private readonly \Closure $plan,
        private readonly \Closure $step,
        private readonly \Closure $finish,
        private readonly ?\Closure $compact = null,
    ) {
    }

    public function stateKey(int $inst, string $runId): string
    {
        return 'sweep_stage:' . $this->module . ':' . $inst . ':' . preg_replace('/[^a-f0-9-]/', '', $runId);
    }

    /** @return array<int, string> the units, 1-based */
    public function units(int $inst, McpRequestContext $ctx, array $options): array
    {
        $labels = array_values(($this->plan)($inst, $ctx, $options));

        return $labels === [] ? [] : array_combine(range(1, count($labels)), $labels);
    }

    /**
     * Same contract as ModuleAgentPipeline::runStep(): step 1 opens a run, later steps continue it.
     *
     * @return array<string, mixed>
     */
    public function runStep(int $inst, McpRequestContext $ctx, int $n, array $options = []): array
    {
        if ($n === 1) {
            $units = $this->units($inst, $ctx, $options);
            if ($units === []) {
                return ['success' => false, 'error' => 'There is nothing for this stack to work on: no unit was found for this institute.'];
            }
            $state = ['run_id' => (string) Str::uuid(), 'inst' => $inst, 'user' => $ctx->userId, 'units' => $units, 'results' => [], 'next_step' => 1];
        } else {
            $state = Cache::get($this->stateKey($inst, (string) ($options['run_id'] ?? '')));
            if (! is_array($state) || (int) ($state['inst'] ?? 0) !== $inst || ($state['user'] ?? null) !== $ctx->userId) {
                return ['success' => false, 'error' => 'This run was not found or has expired. Start again from Agent 1.'];
            }
            if (($state['next_step'] ?? null) !== $n) {
                return ['success' => false, 'error' => "Agent {$n} cannot run yet: the pipeline expects Agent " . ($state['next_step'] ?? '?') . ' next.', 'run_id' => $state['run_id']];
            }
        }

        $units = $state['units'];
        $count = count($units);
        if ($n < 1 || $n > $count) {
            return ['success' => false, 'error' => 'There is no such stage in this run.', 'run_id' => $state['run_id']];
        }

        $label = (string) $units[$n];
        try {
            // The runner's own bookkeeping keys are not the stack's options; pass it exactly what the stack always received.
            $own = array_diff_key($options, ['run_id' => 1, 'persist' => 1]);
            $result = ($this->step)($inst, $ctx, $own, $n, $label);
            $state['results'][$n] = $this->compact !== null ? ($this->compact)($result) : $result;
            $final = null;
            if ($n === $count) {
                $final = ($this->finish)($inst, $state['results']);
            }
        } catch (Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'run_id' => $state['run_id']];
        }

        $state['next_step'] = $n < $count ? $n + 1 : null;
        Cache::put($this->stateKey($inst, $state['run_id']), $state, 3600);

        $status = (string) ($result['status'] ?? (($result['success'] ?? true) === false ? 'failed' : 'completed'));

        return [
            'success' => true,
            'run_id' => $state['run_id'],
            'step_result' => [
                'step' => $n,
                'agent_name' => $label,
                'summary' => $label . ': ' . $status,
                'output' => ['unit' => $label, 'status' => $status],
            ],
            'next' => $n < $count ? ['agent' => $n + 1, 'name' => (string) $units[$n + 1], 'message' => 'Next: ' . $units[$n + 1]] : null,
            'handoff' => ['valid' => true],
            'report_complete' => $n === $count,
            'final' => $final,
            'summary' => $final['summary'] ?? null,
        ];
    }
}
