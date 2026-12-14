<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Domain\AI\ModuleAutomation\BlueprintPlanner;
use App\Domain\AI\ModuleAutomation\BlueprintSandboxTester;
use App\Domain\AI\ModuleAutomation\BlueprintValidator;
use App\Domain\AI\ModuleAutomation\GeneratedAutomationRunner;
use App\Domain\AI\ModuleAutomation\GeneratedAutomationStore;
use App\Domain\AI\ModuleAutomation\ModuleAnalyzer;
use App\Domain\AI\ModuleAutomation\ModuleAutomationAdvisor;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Autonomous Development for a module that has no automation yet: analyse the module's real implementation, propose the
 * agent workflow, test it in isolation, and only after an administrator approves it register and start it on the SAME
 * Central Agent Registry and Workflow Orchestrator every other automation uses. Administrators only.
 */
class AutonomousDevModuleAutomationController extends AutonomousDevController
{
    public function __construct(
        DevPilotPolicy $policy,
        AdministratorCheck $adminCheck,
        private readonly CentralAgentRegistry $registry,
        private readonly GeneratedAutomationStore $store,
        private readonly WorkflowOrchestrator $orchestrator,
    ) {
        parent::__construct($policy, $adminCheck);
    }

    /** Modules a person can choose, each with the agents it already has (so "no agents yet" is visible before choosing). */
    public function modules(Request $request)
    {
        return $this->guarded($request, function (McpRequestContext $scope) {
            $byModule = [];
            foreach ($this->registry->all($scope->selectedInstituteId) as $d) {
                if (in_array($d->product, ['autonomous_dev', 'shared'], true) || $d->key === CentralAgentRegistry::MASTER_AGENT_KEY) {
                    continue;
                }
                $byModule[$d->module][] = ['agent_key' => $d->key, 'name' => $d->name, 'generated' => (bool) ($d->metadata['generated'] ?? false)];
            }
            $names = [];
            foreach (array_keys($this->modulesWithScreens()) as $m) {
                $names[$m] = true;
            }
            foreach (array_keys($byModule) as $m) {
                $names[$m] = true;
            }
            $out = [];
            foreach (array_keys($names) as $m) {
                $out[] = ['module' => $m, 'label' => ucwords(str_replace(['_', '-'], ' ', $m)), 'agents' => $byModule[$m] ?? [], 'has_agents' => ($byModule[$m] ?? []) !== []];
            }
            usort($out, static fn ($a, $b) => [$a['has_agents'], $a['label']] <=> [$b['has_agents'], $b['label']]);

            return ['Modules loaded.', $out];
        });
    }

    /** How the module works today (its screens and tables) and what an automation could do, before anything is proposed. Writes nothing. */
    public function advise(Request $request)
    {
        $v = $request->validate(['module' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_\-]+$/i']]);

        return $this->guarded($request, function (McpRequestContext $scope) use ($v) {
            $analysis = $this->analyzer()->analyze(strtolower($v['module']));
            $advisor = new ModuleAutomationAdvisor(app(\App\Domain\AI\DevPilot\Model\DevModel::class));

            return ['Module studied. Nothing was generated or registered.', $advisor->advise($scope, $analysis)];
        });
    }

    public function analyze(Request $request)
    {
        $v = $request->validate([
            'module' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_\-]+$/i'],
            'instruction' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        return $this->guarded($request, function (McpRequestContext $scope) use ($v) {
            $module = strtolower($v['module']);
            $analysis = $this->analyzer()->analyze($module);
            $bp = (new BlueprintPlanner())->plan($analysis, $v['instruction']);
            $existingKeys = array_map(static fn ($d) => $d->key, $this->registry->all($scope->selectedInstituteId));
            $validation = (new BlueprintValidator())->validate($bp, $existingKeys);
            $proposal = $this->store->propose($scope->selectedInstituteId, $scope->userId, $bp, $validation, [
                'routes_found' => $analysis['routes_found'], 'controllers' => $analysis['controllers'], 'tables' => array_map(static fn ($t) => ['name' => $t['name'], 'access' => $t['access'], 'tenant_column' => $t['tenant_column']], $analysis['tables']),
                'unresolved_tables' => $analysis['unresolved_tables'], 'manual_workflow' => ['views' => $analysis['manual_workflow']['views'], 'mutations' => $analysis['manual_workflow']['mutations']],
                'existing_agents' => $analysis['existing_agents'], 'tenant_isolated' => $analysis['tenant_isolated'],
            ]);

            return ['Module analysed. Nothing was generated or registered; this is a proposal for review.', $proposal, 201];
        });
    }

    public function proposals(Request $request)
    {
        return $this->guarded($request, fn (McpRequestContext $scope) => ['Proposals loaded.', $this->store->proposals($scope->selectedInstituteId)]);
    }

    public function show(Request $request, string $id)
    {
        return $this->guarded($request, function (McpRequestContext $scope) use ($id) {
            return ['Proposal loaded.', $this->store->find($scope->selectedInstituteId, $id) ?? throw WorkException::notFound('That proposal for your institute')];
        });
    }

    public function test(Request $request, string $id)
    {
        return $this->guarded($request, function (McpRequestContext $scope) use ($id) {
            $p = $this->store->find($scope->selectedInstituteId, $id) ?? throw WorkException::notFound('That proposal for your institute');
            if (! ($p['validation']['valid'] ?? false)) {
                throw WorkException::invalid('This proposal did not pass validation, so it cannot be tested: ' . implode(' ', (array) ($p['validation']['errors'] ?? [])));
            }
            $result = (new BlueprintSandboxTester())->test((array) $p['blueprint'], $scope->userId);

            return [$result['passed'] ? 'All isolated tests passed.' : 'Some isolated tests failed; the proposal cannot be approved.', $this->store->recordTest($scope->selectedInstituteId, $id, $result)];
        });
    }

    public function approve(Request $request, string $id)
    {
        return $this->guarded($request, function (McpRequestContext $scope) use ($id) {
            return ['Approved. It is not active until you activate it.', $this->wrap(fn () => $this->store->approve($scope->selectedInstituteId, $id, $scope->userId))];
        });
    }

    public function activate(Request $request, string $id)
    {
        return $this->guarded($request, function (McpRequestContext $scope) use ($id) {
            return ['Agents registered with the Central Agent Registry.', $this->wrap(fn () => $this->store->activate($scope->selectedInstituteId, $id, $scope->userId))];
        });
    }

    /** Start (one run of) an ACTIVE generated automation through the central orchestrator. */
    public function start(Request $request, string $id)
    {
        return $this->guarded($request, function (McpRequestContext $scope) use ($id) {
            $p = $this->store->find($scope->selectedInstituteId, $id) ?? throw WorkException::notFound('That proposal for your institute');
            if (($p['status'] ?? '') !== 'active') {
                throw WorkException::conflict('Only an active automation can be started. Approve and activate it first.');
            }
            $key = GeneratedAutomationRunner::KEY_PREFIX . $p['module'];
            $run = $this->orchestrator->orchestrate('Run the generated ' . $p['module'] . ' automation', $scope, ['tasks' => [['task_id' => 'automation', 'agent_key' => $key]]]);

            return ['Run finished.', ['run' => $run]];
        });
    }

    /** An administrator approves exactly the draft a generated automation prepared; the waiting run then continues from its checkpoint. */
    public function approveDraft(Request $request)
    {
        $v = $request->validate(['module' => ['required', 'string', 'max:60'], 'fingerprint' => ['required', 'string', 'size:40'], 'run_reference' => ['required', 'string', 'max:80']]);

        return $this->guarded($request, function (McpRequestContext $scope) use ($v) {
            $this->wrap(fn () => $this->store->approveDraft($scope->selectedInstituteId, strtolower($v['module']), $v['fingerprint'], $scope->userId));
            $run = $this->orchestrator->resume($v['run_reference'], $scope);

            return ['Draft approved; the run continued from its checkpoint.', ['run' => $run]];
        });
    }

    private function analyzer(): ModuleAnalyzer
    {
        $registry = $this->registry;
        $inst = null;

        return new ModuleAnalyzer(null, null, null, function (string $module) use ($registry): array {
            $out = [];
            foreach ($registry->all(null) as $d) {
                if ($d->module === $module && ! in_array($d->product, ['autonomous_dev', 'shared'], true)) {
                    $out[] = ['agent_key' => $d->key, 'name' => $d->name, 'purpose' => $d->purpose, 'capabilities' => $d->capabilities, 'keywords' => $d->keywords, 'produces' => $d->produces, 'source' => $d->source];
                }
            }

            return $out;
        });
    }

    /** @return array<string, true> first URL segment of every web route that points at a controller (a module's screens) */
    private function modulesWithScreens(): array
    {
        $seen = [];
        try {
            foreach (app('router')->getRoutes() as $r) {
                $uri = $r->uri();
                if ($r->getActionName() === 'Closure' || str_starts_with($uri, 'api/') || str_starts_with($uri, 'ai/') || str_starts_with($uri, '_')) {
                    continue;
                }
                $seg = explode('/', $uri)[0];
                if (preg_match('/^[a-z][a-z0-9_\-]{2,40}$/', $seg) === 1) {
                    $seen[$seg] = true;
                }
            }
        } catch (\Throwable) {
        }
        ksort($seen);

        return $seen;
    }

    /** @template T @param \Closure(): T $fn @return T */
    private function wrap(\Closure $fn): mixed
    {
        try {
            return $fn();
        } catch (RuntimeException $e) {
            throw WorkException::invalid($e->getMessage());
        }
    }
}
