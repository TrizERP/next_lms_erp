<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Orchestration\PipelineStageRunner;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Runs an ACTIVE generated automation for one institute through the central orchestrator's own PipelineStageRunner.
 * Called by StatePipelineCatalog::run() for a `generated:{module}` agent key, exactly as it calls every other stack.
 */
final class GeneratedAutomationRunner
{
    public const KEY_PREFIX = 'generated:';

    public function __construct(private readonly Container $container, private readonly GeneratedAutomationStore $store)
    {
    }

    public static function moduleOf(string $agentKey): ?string
    {
        return str_starts_with($agentKey, self::KEY_PREFIX) ? substr($agentKey, strlen(self::KEY_PREFIX)) : null;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function run(string $agentKey, McpRequestContext $scope, array $input, ?string $runReference): array
    {
        $module = (string) self::moduleOf($agentKey);
        $inst = $scope->selectedInstituteId;
        $bp = $this->store->activeBlueprint($inst, $module);
        if ($bp === null) {
            return ['status' => 'failed', 'summary' => 'No active generated automation for this module in this institute.', 'result' => [], 'agent_run_id' => null, 'counters' => [], 'error' => 'No active generated automation for this module in this institute.'];
        }
        $store = $this->store;
        $engine = new BlueprintStageEngine($bp, DB::connection(), static fn (string $fp): bool => $store->isDraftApproved($inst, $module, $fp), null, (string) ($bp['proposal'] ?? $module));
        $defs = [];
        foreach (array_values((array) $bp['agents']) as $i => $a) {
            $defs[$i + 1] = ['name' => $a['name'], 'agent_id' => $a['key']] + (! empty($a['approval']) ? ['approval' => ['what' => 'Storing the draft report in ' . ($bp['output_target']['table'] ?? 'the module'), 'after' => 'The approved draft is stored once, for this institute only.', 'approve_via' => 'module_automation']] : []);
        }
        $out = $this->container->make(PipelineStageRunner::class)->run($agentKey, ucwords(str_replace('_', ' ', $module)) . ' automation', $engine, $scope, array_intersect_key($input, ['limit' => 1]), (string) ($runReference ?: 'GEN-' . uniqid()), count($defs), $defs);
        $orch = (array) ($out['result']['_orchestration'] ?? []);
        $draft = $out['result']['final']['step_result']['output']['draft']
            ?? $out['step_result']['output']['draft']
            ?? null;
        Cache::put('modauto:last:' . $inst . ':' . $module, [
            'status' => $out['status'], 'summary' => $out['summary'], 'at' => now()->toIso8601String(), 'run_reference' => $runReference,
            'stages' => $orch['stages'] ?? [], 'input_request' => $orch['input_request'] ?? null, 'approval' => $orch['approval'] ?? null,
            'draft' => is_array($draft) ? $draft : null,
        ], 86400 * 30);

        return $out;
    }
}
