<?php

namespace App\Domain\AI\Orchestration;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Durable, per-stage record of ONE module-pipeline task inside an orchestration run.
 *
 * It lives in the existing `workflow_steps.config` JSON of the task's own row (key `stage_ledger`), so it survives a
 * worker crash, a cache flush and a restart, needs no migration and is scoped by run_reference + sub_institute_id.
 * Tests inject two closures instead and touch no database.
 */
final class PipelineStageLedger
{
    /** @param Closure(int,string,string): ?array|null $load @param Closure(int,string,string,array): void|null $save */
    public function __construct(private readonly ?Closure $load = null, private readonly ?Closure $save = null)
    {
    }

    /** @return array<string, mixed>|null */
    public function load(int $inst, string $runReference, string $agentKey): ?array
    {
        if ($this->load !== null) {
            return ($this->load)($inst, $runReference, $agentKey);
        }
        $row = $this->row($inst, $runReference, $agentKey);
        if (! $row) {
            return null;
        }
        $cfg = json_decode((string) $row->config, true);
        $ledger = is_array($cfg) ? ($cfg['stage_ledger'] ?? null) : null;

        return is_array($ledger) ? $ledger : null;
    }

    /** @param array<string, mixed> $ledger */
    public function save(int $inst, string $runReference, string $agentKey, array $ledger): void
    {
        if ($this->save !== null) {
            ($this->save)($inst, $runReference, $agentKey, $ledger);

            return;
        }
        try {
            $row = $this->row($inst, $runReference, $agentKey);
            if (! $row) {
                return;
            }
            $cfg = json_decode((string) $row->config, true);
            $cfg = is_array($cfg) ? $cfg : [];
            $ledger['saved_at'] = now()->toIso8601String();
            $cfg['stage_ledger'] = $ledger;
            DB::table('workflow_steps')->where('id', $row->id)->update(['config' => json_encode($cfg), 'updated_at' => now()]);
        } catch (Throwable) {
        }
    }

    private function row(int $inst, string $runReference, string $agentKey): ?object
    {
        if ($runReference === '' || ! Schema::hasTable('workflow_runs') || ! Schema::hasTable('workflow_steps')) {
            return null;
        }
        try {
            $runId = DB::table('workflow_runs')->where('run_reference', $runReference)->where('sub_institute_id', $inst)->value('id');
            if (! $runId) {
                return null;
            }

            return DB::table('workflow_steps')->where('run_id', $runId)->where('input->agent_key', $agentKey)->orderBy('id')->first(['id', 'config']) ?: null;
        } catch (Throwable) {
            return null;
        }
    }
}
