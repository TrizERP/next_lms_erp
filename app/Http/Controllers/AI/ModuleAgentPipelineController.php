<?php

namespace App\Http\Controllers\AI;

use App\Services\AI\Attendance\AttendanceAgentPipelineService;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\AI\Pipeline\PipelineHistoryService;
use App\Services\AI\Users\UsersAgentPipelineService;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `/api/ai/{users|attendance}/agent/{state,eso,pipeline}` — the gated, one-agent-per-request
 * pipelines for the Users and Attendance AI Stack Automations tab.
 *
 * The institute and the caller come from the authenticated MCP context, never from the body.
 * There is no start/stop/execute route: these pipelines read, analyse and draft. Anything that
 * would change a record or send a message stays a human-approved action elsewhere.
 *
 *   Users       administrators only — it reports on named colleagues' accounts and access.
 *   Attendance  staff (students are refused) — the same audience the attendance tools serve.
 */
class ModuleAgentPipelineController extends AiController
{
    public function __construct(
        private readonly UsersAgentPipelineService $users,
        private readonly AttendanceAgentPipelineService $attendance,
        private readonly \App\Services\AI\Fees\FeesSequencePipeline $fees,
        private readonly \App\Services\AI\Exam\ExamSequencePipeline $exam,
        private readonly \App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline $examAssessment,
        private readonly \App\Services\AI\Timetable\TimetableSequencePipeline $timetable,
        private readonly \App\Services\AI\Admission\AdmissionSequencePipeline $admission,
        private readonly \App\Services\AI\Transport\TransportSequencePipeline $transport,
        private readonly \App\Services\AI\Inventory\InventorySequencePipeline $inventory,
    ) {
    }

    public function state(Request $request, string $module): JsonResponse
    {
        @set_time_limit(180);
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, false);

            $state = $pipeline->liveState($scope->selectedInstituteId, $scope, $request->only(['academic_year']));
            $state['automation'] = $pipeline->autoState($scope->selectedInstituteId);
            $this->ensureWorkerWhileActive($state['automation']);

            return $this->success(ucfirst($module) . ' agent state loaded.', ['state' => $state]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * While an automation is active, a detached worker must be alive to run its cycles with no
     * screen open and no scheduler on the host. Starting it is idempotent (a heartbeat says whether
     * one is already running), so every state poll can safely ask.
     *
     * @param array<string,mixed> $automation
     */
    private function ensureWorkerWhileActive(array $automation): void
    {
        if (! empty($automation['active'])) {
            \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
        }
    }

    /** Start the automation, then make sure the worker that keeps it going is running. */
    private function startAndKeepAlive(ModuleAgentPipeline $pipeline, McpRequestContext $scope, ?int $interval, array $options): array
    {
        $automation = $pipeline->startAuto($scope->selectedInstituteId, $scope, $interval, $options);
        \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
        \App\Domain\AI\Orchestration\FleetMonitor::flushSnapshot($scope->selectedInstituteId);

        return $automation;
    }

    /**
     * Start the continuous automation: from now on the whole agent sequence runs, cycle after
     * cycle, on the latest database data until stopped. An administrator's decision, like Fees.
     */
    public function start(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, true, true);
            $interval = $request->filled('interval_seconds') ? (int) $request->input('interval_seconds') : null;
            $options = $pipeline instanceof \App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline
                ? $request->only(['chapter_ids', 'easy_pct', 'hard_pct', 'auto_approve'])
                : $request->only(['days', 'threshold', 'limit']);

            return $this->success(ucfirst($module) . ' automation started.', [
                'automation' => $this->startAndKeepAlive($pipeline, $scope, $interval, $options),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** Stop the automation. Any cycle in flight is cancelled before its next agent. */
    public function stop(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, true, true);
            $automation = $pipeline->stopAuto($scope->selectedInstituteId, $scope);
            \App\Domain\AI\Orchestration\FleetMonitor::flushSnapshot($scope->selectedInstituteId);

            return $this->success(ucfirst($module) . ' automation stopped.', [
                'automation' => $automation,
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function interval(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, true, true);
            $seconds = (int) $request->validate(['interval_seconds' => 'required|integer|min:' . ModuleAgentPipeline::AUTO_MIN_INTERVAL . '|max:' . ModuleAgentPipeline::AUTO_MAX_INTERVAL])['interval_seconds'];
            $automation = $pipeline->setAutoInterval($scope->selectedInstituteId, $seconds);
            \App\Domain\AI\Orchestration\FleetMonitor::flushSnapshot($scope->selectedInstituteId);

            return $this->success('Interval updated.', ['automation' => $automation]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** Final outputs (drafts, findings, summary) with live approval status, for the Admin Dashboard. */
    public function outputs(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, false);
            $history = app(PipelineHistoryService::class);

            return $this->success(ucfirst($module) . ' agent outputs loaded.', [
                'module' => $module,
                'outputs' => $history->outputs($pipeline, $scope->selectedInstituteId, (int) $request->input('limit', 5)),
                'roster' => $history->roster($pipeline, $scope->selectedInstituteId),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * The stored detail of one run (the newest by default), the live automation state and the agent specification,
     * in one read, so a dashboard can show every agent's real records while a cycle is running and after it.
     */
    public function run(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, false);
            $inst = $scope->selectedInstituteId;
            $automation = $pipeline->autoState($inst);
            $this->ensureWorkerWhileActive($automation);
            $runId = $request->filled('run_id') ? (string) $request->input('run_id') : null;

            return $this->success(ucfirst($module) . ' agent run loaded.', [
                'module' => $module,
                'agents' => array_values($pipeline->agents()),
                'automation' => $automation,
                'run' => app(PipelineHistoryService::class)->run($pipeline, $inst, $runId),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** Every stored agent execution of the institute, newest first, plus each cycle's final report — the pipeline's run log. */
    public function history(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, false);

            return $this->success(ucfirst($module) . ' agent history loaded.', [
                'module' => $module,
                'agents' => array_values(array_map(static fn ($a) => ['order' => $a['order'], 'agent_id' => $a['agent_id'], 'name' => $a['name']], $pipeline->agents())),
            ] + app(PipelineHistoryService::class)->history($pipeline, $scope->selectedInstituteId, (int) $request->input('limit', 200)));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * The action ledger of an Admission / Transport / Inventory pipeline: everything its Action Agent completed or prepared,
     * newest first, with the status of each and who decided it. Read by the dashboard and the Run Log.
     */
    public function actions(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, false);
            $ledger = $this->ledgerFor($pipeline);
            $all = $ledger->current($pipeline->auditModule(), $scope->selectedInstituteId);
            $status = (string) $request->input('status', '');
            $rows = array_values(array_filter($all, fn ($a) => $status === '' || ($a['status'] ?? '') === $status));
            usort($rows, fn ($a, $b) => strcmp((string) ($b['_at'] ?? ''), (string) ($a['_at'] ?? '')));

            return $this->success(ucfirst($module) . ' actions loaded.', [
                'module' => $module,
                'counts' => $ledger->counts($all),
                'actions' => array_map(fn ($a) => $ledger->stripMeta($a) + ['history' => $a['history'] ?? [], 'first_seen' => $a['first_seen'] ?? null, 'updated_at' => $a['_at'] ?? null], array_slice($rows, 0, min(500, max(1, (int) $request->input('limit', 200))))),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** An administrator approves or rejects ONE pending action. The agent never does this for them. */
    public function decideAction(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, true, true);
            $request->validate(['action_id' => 'required|string|size:20', 'decision' => 'required|in:approve,reject', 'note' => 'nullable|string|max:500']);
            $result = $this->ledgerFor($pipeline)->decide($pipeline->auditModule(), $scope, $scope->selectedInstituteId, (string) $request->input('action_id'), (string) $request->input('decision'), (string) $request->input('note', ''));
            if (! $result['ok']) {
                return $this->failure($result['error'], 422);
            }

            return $this->success($request->input('decision') === 'approve' ? 'Action approved and released to the person responsible. No record was changed.' : 'Action rejected. Nothing will be done.', ['action' => $result['action']]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    private function ledgerFor(ModuleAgentPipeline $pipeline): \App\Services\AI\Operations\OperationsActionLedger
    {
        if (! $pipeline instanceof \App\Services\AI\Operations\OperationsSequencePipeline) {
            throw new \RuntimeException('This pipeline has no action ledger.');
        }

        return app(\App\Services\AI\Operations\OperationsActionLedger::class);
    }

    /** Exam & Assessment: the chapter queue that runs on the server (state, start, stop, approve). */
    private function examAssessmentQueue(Request $request, string $module): array
    {
        [$pipeline, $scope] = $this->resolve($request, $module, true);
        if (! $pipeline instanceof \App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline) {
            throw new \RuntimeException('This pipeline has no chapter queue.');
        }

        return [$pipeline, $scope];
    }

    public function queueState(Request $request, string $module): JsonResponse
    {
        @set_time_limit(180);
        try {
            [$pipeline, $scope] = $this->examAssessmentQueue($request, $module);
            $queue = $pipeline->queueState($scope->selectedInstituteId);
            if ($queue !== null && ($queue['status'] === 'running' || in_array($queue['priority']['state'] ?? null, ['queued', 'running'], true) || ($queue['backfill']['status'] ?? null) === 'running' || ($queue['backfill']['status'] ?? null) === 'queued')) {
                \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
                \App\Services\AI\Pipeline\BackgroundTick::dispatchExamQueue($scope->selectedInstituteId);
            }

            return $this->success('Chapter queue loaded.', ['queue' => $queue]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function queueStart(Request $request, string $module): JsonResponse
    {
        @set_time_limit(180);
        try {
            [$pipeline, $scope] = $this->examAssessmentQueue($request, $module);
            $queue = $pipeline->startQueue($scope->selectedInstituteId, $scope, (array) $request->input('chapter_ids', []), $request->only(['easy_pct', 'hard_pct', 'auto_approve']));
            \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
            \App\Services\AI\Pipeline\BackgroundTick::dispatchExamQueue($scope->selectedInstituteId);

            return $this->success('Chapter queue started.', ['queue' => $queue]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function queueBackfill(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->examAssessmentQueue($request, $module);
            $queue = $pipeline->backfillMissingPapersForCompletedChapters($scope->selectedInstituteId, $scope);
            \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
            \App\Services\AI\Pipeline\BackgroundTick::dispatchExamQueue($scope->selectedInstituteId);

            return $this->success('Missing paper types queued for completed chapters only.', ['queue' => $queue]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function queuePrioritize(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->examAssessmentQueue($request, $module);
            $chapterId = (int) $request->validate(['chapter_id' => 'required|integer|min:1'])['chapter_id'];
            $queue = $pipeline->prioritizeQueue($scope->selectedInstituteId, $chapterId);
            \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
            \App\Services\AI\Pipeline\BackgroundTick::dispatchExamQueue($scope->selectedInstituteId);

            return $this->success('Selected chapter queued for the next safe worker checkpoint.', ['queue' => $queue]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function queueStop(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->examAssessmentQueue($request, $module);

            return $this->success('Chapter queue stopped.', ['queue' => $pipeline->stopQueue($scope->selectedInstituteId)]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function queueApprove(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->examAssessmentQueue($request, $module);
            $queue = $pipeline->approveQueue($scope->selectedInstituteId, (string) $request->input('kind'));
            \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
            \App\Services\AI\Pipeline\BackgroundTick::dispatchExamQueue($scope->selectedInstituteId);

            return $this->success('Approved.', ['queue' => $queue]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function eso(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, false);

            return $this->success(ucfirst($module) . ' agent specification loaded.', ['eso' => [
                'module' => $pipeline->module(),
                'agents' => array_values($pipeline->agents()),
                'execution_order' => array_map(static fn ($a) => $a['name'], array_values($pipeline->agents())),
                'safety' => $pipeline instanceof \App\Services\AI\Operations\OperationsSequencePipeline
                    ? 'The agents read, analyse and draft, and the Action Agent completes the work that needs no authority and prepares the rest as PENDING APPROVAL. Only an administrator can approve or reject. No official record is written, no message is sent, and the institute always comes from the signed-in session.'
                    : 'Read, analyse and draft only. No record is written, no message is sent, and the institute always comes from the signed-in session.',
            ]]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function pipeline(Request $request, string $module): JsonResponse
    {
        try {
            [$pipeline, $scope] = $this->resolve($request, $module, true);
            $options = $request->only(['step', 'run_id', 'academic_year', 'days', 'threshold', 'limit', 'persist', 'auto', 'chapter_id', 'question_count', 'easy_pct', 'hard_pct', 'exam_type', 'paper_name', 'time_allowed', 'approve_generation', 'approve_publish', 'per_type']);
            $report = $pipeline->runPipeline($scope->selectedInstituteId, $scope, $options);

            if (! ($report['success'] ?? false)) {
                return $this->failure($report['error'] ?? 'The pipeline stopped at a quality gate.', 422, $report);
            }

            return $this->success(ucfirst($module) . ' agent pipeline executed.', ['report' => $report]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** @return array{0: ModuleAgentPipeline, 1: McpRequestContext} */
    private function resolve(Request $request, string $module, bool $runs, bool $adminOnly = false): array
    {
        $scope = $this->scope($request);

        if ($scope->role === 'student' || $scope->isStudent) {
            throw new AuthorizationException('This agent pipeline is not available to student accounts.');
        }

        $pipeline = match ($module) {
            'users' => $this->users,
            'attendance' => $this->attendance,
            'fees-flow' => $this->fees,
            'exam-flow' => $this->exam,
            'exam-assessment-flow' => $this->examAssessment,
            'timetable' => $this->timetable,
            'admission-flow' => $this->admission,
            'transport-flow' => $this->transport,
            'inventory-flow' => $this->inventory,
            default => throw new \RuntimeException('Unknown agent pipeline.'),
        };

        // Users reports on named colleagues' accounts and access, so even reading it is an
        // administrator's. AdministratorCheck, not the raw role string: `tbluser.is_admin` is
        // empty for real admins on this estate (see its own docblock).
        if ($module === 'users' && ! app(AdministratorCheck::class)->isAdministrator($scope)) {
            throw new AuthorizationException('Only an administrator can use the Users agent pipeline.');
        }

        if ($adminOnly && ! app(AdministratorCheck::class)->isAdministrator($scope)) {
            throw new AuthorizationException('Only an administrator can start or stop the agent automation.');
        }

        return [$pipeline, $scope];
    }
}
