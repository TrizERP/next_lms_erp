<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Orchestration\AgentDescriptor;
use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\AI\Orchestration\AgentDetailService;
use App\Domain\AI\Orchestration\AutonomousMode;
use App\Domain\AI\Orchestration\FleetMonitor;
use App\Domain\AI\Orchestration\OrchestrationQueue;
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
        private readonly OrchestrationQueue $queue,
        private readonly FleetMonitor $fleet,
        private readonly AutonomousMode $autonomous,
        private readonly AgentDetailService $details,
        private readonly \App\Domain\AI\Orchestration\ModuleWorkflowService $workflows,
        private readonly \App\Domain\AI\Orchestration\AutonomousSupervisor $supervisor,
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
                'usage' => \App\Domain\AI\Orchestration\OrchestrationMetrics::usageForRun((int) ($run['workflow_run_id'] ?? 0), $scope->selectedInstituteId),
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

    /** Live state of every existing agent, read from the stores they already write to. */
    public function fleet(Request $request)
    {
        try {
            $scope = $this->scope($request);

            return $this->success('Agent fleet loaded.', [
                'fleet' => $this->fleet->snapshotCached($scope->selectedInstituteId),
                'queue' => $this->queue->counts($scope->selectedInstituteId),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** Queue a request for the autonomous supervisor instead of running it inside this HTTP call. */
    public function submit(Request $request)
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

            // Reject an impossible plan now, while the caller can still fix it, rather than failing it later in the queue.
            $this->orchestrator->plan((string) ($validated['request'] ?? ''), $scope, $validated);

            $entry = $this->queue->submit((string) ($validated['request'] ?? 'Explicit DAG execution'), $scope, $validated);

            return $this->success('Orchestration request queued.', ['queued' => $entry], 202);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function queue(Request $request)
    {
        try {
            $scope = $this->scope($request);

            return $this->success('Orchestration queue loaded.', [
                'counts' => $this->queue->counts($scope->selectedInstituteId),
                'items' => $this->queue->list($scope->selectedInstituteId, $this->limit($request, 30, 100)),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function cancel(Request $request, string $ticket)
    {
        try {
            $scope = $this->scope($request);
            $entry = $this->queue->cancel($ticket, $scope->selectedInstituteId);

            return $entry === null
                ? $this->failure('No such queued request in your scope.', 404)
                : $this->success($entry['status'] === 'cancelled' ? 'Request cancelled.' : 'Request already started; it will finish.', ['queued' => $entry]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
    /**
     * Start the supervisor tick now, in the background, instead of waiting for the scheduler. Administrators only: the
     * tick runs every institute's queued requests, and an agent run can open real cases. Returns at once.
     */
    public function runNow(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Running the queue now requires administrator privileges.', 403);
            }

            // Two clicks together must not start two ticks (the tick also guards itself with a lock).
            if (! \Illuminate\Support\Facades\Cache::add('orch_tick:launch', 1, 20)) {
                return $this->success('A run was just started; give it a moment.', ['started' => false], 202);
            }

            $php = preg_match('/php(\.exe)?$/i', PHP_BINARY) ? PHP_BINARY : 'php';
            $artisan = base_path('artisan');
            if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
                pclose(popen('start /B "" "' . $php . '" "' . $artisan . '" ai:orchestrator-tick > NUL 2>&1', 'r'));
            } else {
                exec('"' . $php . '" "' . $artisan . '" ai:orchestrator-tick > /dev/null 2>&1 &');
            }

            return $this->success('Queue run started. Queued requests start within seconds.', ['started' => true], 202);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** State and recent cycle summaries of the autonomous mode for the caller's institute. */
    public function autonomous(Request $request)
    {
        try {
            $scope = $this->scope($request);

            return $this->success('Autonomous mode loaded.', [
                'autonomous' => $this->autonomous->state($scope->selectedInstituteId),
                'preview' => $this->supervisor->preview($scope->selectedInstituteId),
                'scheduler_enabled' => (bool) config('ai.orchestration.tick_enabled', false),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function startAutonomous(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Starting autonomous mode requires administrator privileges.', 403);
            }
            $v = $request->validate(['interval_seconds' => 'nullable|integer|min:60|max:86400']);

            return $this->success('Autonomous mode started.', ['autonomous' => $this->autonomous->start($scope, $v['interval_seconds'] ?? null)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function stopAutonomous(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Stopping autonomous mode requires administrator privileges.', 403);
            }

            return $this->success('Autonomous mode stopped.', ['autonomous' => $this->autonomous->stop($scope->selectedInstituteId)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
    /** One agent in full: purpose, state, dependencies both ways, run history, orchestration tasks, recovery notes. */
    public function moduleWorkflow(Request $request, string $module)
    {
        try {
            $scope = $this->scope($request);
            $product = (string) $request->query('product', 'k12');
            if (! in_array($product, ['k12', 'people_competency', 'enterprise_brain', 'shared'], true)) {
                return $this->failure('Unknown product.', 422);
            }
            $workflow = $this->workflows->workflow($module, $scope->selectedInstituteId, $product);
            if ($workflow === null) {
                return $this->failure('No agents are registered for this module.', 404);
            }

            return $this->success('Module workflow loaded.', ['workflow' => $workflow]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function agentDetail(Request $request, string $agentKey)
    {
        try {
            $scope = $this->scope($request);
            $descriptor = $this->registry->find($agentKey, $scope->selectedInstituteId);
            if ($descriptor === null || ! $descriptor->permitsRole($scope->role)) {
                return $this->failure('No such agent in your scope.', 404);
            }

            return $this->success('Agent loaded.', ['detail' => $this->details->detail($agentKey, $scope->selectedInstituteId)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Two-way control: start a module's own automation from AI Overview without duplicating records.
     */
    public function startAutomation(Request $request, string $target)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Starting module automation requires administrator privileges.', 403);
            }

            $interval = $request->filled('interval_seconds') ? (int) $request->input('interval_seconds') : null;
            $runImmediately = $request->has('run_immediately') ? $request->boolean('run_immediately') : true;
            $options = $request->only([
                'standard_name', 'standard_id', 'standard_ids', 'subject_id', 'subject_ids',
                'chapter_id', 'chapter_ids', 'teaching_approach', 'student_experiences',
                'selected_resources', 'selected_template', 'template', 'generate_assessment',
                'check_only', 'days', 'threshold', 'limit', 'chapter_ids', 'easy_pct', 'hard_pct', 'auto_approve',
            ]);

            $result = app(\App\Domain\AI\Orchestration\ModuleAutomationSyncService::class)
                ->start($target, $scope, $interval, $options, $runImmediately);

            return $this->success('Module automation started and synchronized.', $result);
        } catch (\InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 404);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Two-way control: pause / stop a module's own automation from AI Overview.
     */
    public function pauseAutomation(Request $request, string $target)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Pausing module automation requires administrator privileges.', 403);
            }

            $result = app(\App\Domain\AI\Orchestration\ModuleAutomationSyncService::class)->stop($target, $scope);

            return $this->success('Module automation paused and synchronized.', $result);
        } catch (\InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 404);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Two-way control: resume a module's own automation from AI Overview.
     */
    public function resumeAutomation(Request $request, string $target)
    {
        try {
            $scope = $this->scope($request);
            if (! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Resuming module automation requires administrator privileges.', 403);
            }

            $interval = $request->filled('interval_seconds') ? (int) $request->input('interval_seconds') : null;
            $runImmediately = $request->boolean('run_immediately', false);
            $result = app(\App\Domain\AI\Orchestration\ModuleAutomationSyncService::class)
                ->resume($target, $scope, $interval, [], $runImmediately);

            return $this->success('Module automation resumed and synchronized.', $result);
        } catch (\InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 404);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Two-way state check reading the exact same DB/cache state used by the module UI.
     */
    public function automationState(Request $request, string $target)
    {
        try {
            $scope = $this->scope($request);
            $result = app(\App\Domain\AI\Orchestration\ModuleAutomationSyncService::class)->state($target, $scope);

            return $this->success('Synchronized automation state loaded.', $result);
        } catch (\InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 404);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}