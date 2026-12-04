<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Orchestration\AgentDescriptor;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\OrchestrationGraphService;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Services\Mcp\AdministratorCheck;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Centralized AI Orchestration API for K-12, People & Competency, and Enterprise Brain.
 *
 * Strictly inherits McpAuth, McpRateLimit, and McpContextHydrator scope (`$this->scope($request)`),
 * never accepting a tenant/institute id from request input.
 */
class OrchestrationController extends AiController
{
    public function __construct(
        private readonly CentralAgentRegistry $registry,
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationGraphService $graph,
        private readonly AdministratorCheck $adminCheck,
    ) {
    }

    public function agents(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $product = $request->query('product');
            $domain = $request->query('domain');

            $agents = $this->registry->forRole(
                $scope->role,
                $scope->selectedInstituteId,
                is_string($product) ? $product : null,
                is_string($domain) ? $domain : null,
            );

            return $this->success('Central Agent Registry loaded.', [
                'product' => 'next_lms_erp',
                'sub_institute_id' => $scope->selectedInstituteId,
                'neo4j_available' => $this->graph->isAvailable(),
                'count' => count($agents),
                'agents' => array_map(static fn (AgentDescriptor $d) => $d->toArray(), $agents),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function plan(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $validated = $request->validate([
                'request' => 'required_without:tasks|string|max:2000',
                'product' => 'nullable|string|in:all,k12,people_competency,enterprise_brain,shared',
                'tasks' => 'nullable|array|min:1|max:20',
                'input' => 'nullable|array',
                'entities' => 'nullable|array',
                'capabilities' => 'nullable|array',
                'max_agents' => 'nullable|integer|min:1|max:12',
            ]);

            $plan = $this->orchestrator->plan(
                (string) ($validated['request'] ?? ''),
                $scope,
                $validated
            );

            return $this->success('Orchestration plan created.', ['plan' => $plan]);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function execute(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $validated = $request->validate([
                'request' => 'required_without:tasks|string|max:2000',
                'product' => 'nullable|string|in:all,k12,people_competency,enterprise_brain,shared',
                'tasks' => 'nullable|array|min:1|max:20',
                'input' => 'nullable|array',
                'entities' => 'nullable|array',
                'capabilities' => 'nullable|array',
                'max_agents' => 'nullable|integer|min:1|max:12',
            ]);

            $run = $this->orchestrator->orchestrate(
                (string) ($validated['request'] ?? 'Explicit DAG execution'),
                $scope,
                $validated
            );

            return $this->success((string) ($run['summary'] ?? 'Orchestration completed.'), ['run' => $run]);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function stream(Request $request)
    {
        $scope = $this->scope($request);
        $validated = $request->validate([
            'request' => 'required_without:tasks|string|max:2000',
            'product' => 'nullable|string|in:all,k12,people_competency,enterprise_brain,shared',
            'tasks' => 'nullable|array|min:1|max:20',
            'input' => 'nullable|array',
            'entities' => 'nullable|array',
            'capabilities' => 'nullable|array',
            'max_agents' => 'nullable|integer|min:1|max:12',
        ]);

        return new StreamedResponse(function () use ($validated, $scope): void {
            @ob_end_clean();
            $emit = static function (string $event, array $payload): void {
                echo "event: {$event}\n";
                echo 'data: ' . json_encode($payload) . "\n\n";
                @flush();
            };

            try {
                $run = $this->orchestrator->orchestrate(
                    (string) ($validated['request'] ?? 'Explicit DAG execution'),
                    $scope,
                    $validated,
                    $emit
                );
                $emit('done', ['run' => $run]);
            } catch (Throwable $e) {
                $emit('error', ['message' => $e->getMessage()]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function runs(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $runs = $this->store->listRuns($scope->selectedInstituteId, $this->limit($request, 30, 100));

            return $this->success('Orchestration runs loaded.', ['runs' => $runs]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function show(Request $request, string $runReference)
    {
        try {
            $scope = $this->scope($request);
            $run = $this->store->find($runReference, $scope->selectedInstituteId);

            if (! $run) {
                return $this->failure('No such orchestration run in your scope.', 404);
            }

            $graph = $this->graph->readRunGraph($runReference, $scope->selectedInstituteId);

            return $this->success('Orchestration run loaded.', [
                'run' => $run,
                'neo4j_graph' => $graph,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function syncGraph(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Synchronizing the orchestration graph requires administrator privileges.', 403);
            }

            $this->registry->ensureOrchestratorRegistered();
            $agents = $this->registry->all($scope->selectedInstituteId);
            $result = $this->graph->syncRegistry($agents);

            return $this->success(
                $result['synced'] ? 'Central Agent Registry synchronized to Neo4j.' : 'Neo4j sync could not complete.',
                $result,
                $result['synced'] ? 200 : 503
            );
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
