<?php

namespace App\Http\Controllers\AI;

use App\Services\Lms\ExamAssessmentAgentPipelineService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Web Management API for the Exam & Assessment 3-Agent System.
 *
 * Provides control over:
 *   1. Online Exam Summary Reader
 *   2. Assignment Status Reader
 *   3. Assessment Review Drafter
 *
 * Supports continuous monitoring, on-demand execution, full 3-agent pipeline synchronization,
 * and live Executive Skill Object (ESO).
 */
class ExamAssessmentAgentController extends AiController
{
    public function __construct(
        private readonly ExamAssessmentAgentPipelineService $pipelineService,
    ) {
    }

    /**
     * Resolve the active tenant institute ID.
     */
    private function resolveInstituteId(Request $request): int
    {
        $context = $request->attributes->get('mcp_context');
        if ($context && !empty($context->selectedInstituteId)) {
            return (int) $context->selectedInstituteId;
        }

        $headerId = $request->header('X-MCP-Institute-Id');
        if ($headerId && is_numeric($headerId)) {
            return (int) $headerId;
        }

        return (int) ($request->input('sub_institute_id') ?: 195);
    }

    /**
     * GET /api/ai/exam-assessment/agent/state
     * Returns agent continuous loop state and live metrics.
     */
    public function state(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $state = $this->pipelineService->getAgentState($instituteId);
            $paperQueue = app(\App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline::class)->queueState($instituteId);

            return $this->success('Exam & Assessment agent state loaded successfully.', [
                'state' => $state,
                'paper_queue' => $paperQueue,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/exam-assessment/agent/start
     * Activates continuous background monitoring loop.
     */
    public function start(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $intervalSeconds = (int) ($request->input('interval_seconds') ?: 60);
            $intervalSeconds = max(10, min(86400, $intervalSeconds));

            $result = $this->pipelineService->activateContinuousMonitoring($instituteId, $intervalSeconds);
            $state = $this->pipelineService->getAgentState($instituteId);

            return $this->success('Exam & Assessment monitoring loop started successfully.', [
                'activation' => $result,
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/exam-assessment/agent/stop
     * Deactivates continuous background monitoring loop.
     */
    public function stop(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $result = $this->pipelineService->deactivateContinuousMonitoring($instituteId);
            $state = $this->pipelineService->getAgentState($instituteId);

            return $this->success('Exam & Assessment monitoring loop paused successfully.', [
                'deactivation' => $result,
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/exam-assessment/agent/run-now
     * Triggers an immediate on-demand assessment sweep.
     */
    public function runNow(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $options = $request->all();

            $report = $this->pipelineService->runPipeline($instituteId, $options);
            $state = $this->pipelineService->getAgentState($instituteId);

            return $this->success('Exam & Assessment sweep completed successfully.', [
                'report' => $report,
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/exam-assessment/agent/interval
     * Updates the continuous loop validation interval.
     */
    public function setInterval(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $intervalSeconds = (int) $request->validate([
                'interval_seconds' => 'required|integer|min:10|max:86400',
            ])['interval_seconds'];

            $this->pipelineService->activateContinuousMonitoring($instituteId, $intervalSeconds);
            $state = $this->pipelineService->getAgentState($instituteId);

            return $this->success("Assessment sweep interval updated to {$intervalSeconds} seconds.", [
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/exam-assessment/agent/pipeline
     * Executes the synchronized 3-agent pipeline:
     *   Step 1: Online Exam Performance Sweep -> Gate 1
     *   Step 2: Assignment & Work Status -> Gate 2
     *   Step 3: Assessment Review Drafter -> Gate 3 -> Unified Report.
     */
    public function pipeline(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $options = $request->all();

            $report = $this->pipelineService->runPipeline($instituteId, $options);

            if (!($report['success'] ?? false)) {
                return $this->failure(
                    $report['error'] ?? 'Exam & Assessment pipeline failed at validation gate.',
                    422,
                    $report
                );
            }

            return $this->success('Exam & Assessment 3-agent synchronized pipeline completed successfully.', [
                'report' => $report,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * The verified request context of the signed-in user. The route group sits behind McpAuth and McpContextHydrator, which reject a
     * request with no valid token or school, so this only ever reads what they set. There is NO fallback school here (unlike
     * resolveInstituteId above): a Question Paper is written for the school of the signed-in user or not at all.
     */
    private function verifiedContext(Request $request): \App\Services\Mcp\McpRequestContext
    {
        $context = $request->attributes->get('mcp_context');
        if (!$context instanceof \App\Services\Mcp\McpRequestContext || $context->selectedInstituteId <= 0) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Sign in again: this request carries no verified school.');
        }
        if ($context->isStudent) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Question papers are made by staff, and your login is a student login.');
        }

        return $context;
    }

    /**
     * GET /api/ai/exam-assessment/agent/question-paper/pool?chapter_id=
     * Agent 1 of the Question Paper stage: the chapter's valid Question Master questions, and whether the chapter is ready for a paper.
     */
    public function questionPaperPool(Request $request): JsonResponse
    {
        try {
            $context = $this->verifiedContext($request);
            $chapterId = (int) $request->query('chapter_id', 0);
            if ($chapterId <= 0) {
                return $this->failure('chapter_id is required.', 422);
            }
            $result = $this->pipelineService->readQuestionPool($context->selectedInstituteId, $chapterId, $context);
            if (empty($result['success'])) {
                return $this->failure((string) ($result['message'] ?? $result['error'] ?? 'The question pool could not be read.'), 422, $result);
            }

            return $this->success((string) $result['message'], ['pool' => $result['data'], 'duration_ms' => $result['duration_ms'] ?? null, 'server_time' => Carbon::now()->toIso8601String()]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * GET /api/ai/exam-assessment/agent/question-paper/runs?limit=&run_id=
     * The Question Paper requests of the signed-in user's school, one entry per request: each agent's state (completed, working, waiting,
     * failed), what each did, the selected questions (when run_id is given) and the paper made. Read-only.
     */
    public function questionPaperRuns(Request $request): JsonResponse
    {
        try {
            $context = $this->verifiedContext($request);
            $runId = $request->query('run_id');
            if ($runId !== null && !preg_match('/^(qp_[A-Za-z0-9]{10,40}|legacy-\d{1,12})$/', (string) $runId)) {
                return $this->failure('That run id is not valid.', 422);
            }

            return $this->success('Question paper runs read.', $this->pipelineService->questionPaperRuns(
                $context->selectedInstituteId,
                (int) $request->query('limit', 15),
                $runId !== null ? (string) $runId : null
            ));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/exam-assessment/agent/question-paper
     * The Question Paper stage. mode "preview" checks the selection (agents 1 and 2) and returns a single-use confirmation; mode "create"
     * with that confirmation makes the paper in the Exam module (agent 3).
     */
    public function questionPaper(Request $request): JsonResponse
    {
        try {
            $context = $this->verifiedContext($request);

            $validator = Validator::make($request->all(), [
                'mode' => 'nullable|in:preview,create',
                'chapter_id' => 'required|integer|min:1',
                'question_ids' => 'required|array|min:1|max:500',
                'question_ids.*' => 'integer|min:1',
                'confirmation_token' => 'nullable|string|max:100|required_if:mode,create',
                // Ties the preview and the create of one request together for the progress screen; anything else gets a fresh id.
                'run_id' => ['nullable', 'string', 'regex:/^qp_[A-Za-z0-9]{10,40}$/'],
                'paper_name' => 'nullable|string|max:250',
                'paper_desc' => 'nullable|string|max:250',
                'exam_type' => 'nullable|string|max:50',
                'time_allowed' => 'nullable|integer|min:1|max:1440',
            ]);
            if ($validator->fails()) {
                return $this->failure('The question paper request is not valid: ' . $validator->errors()->first(), 422, ['errors' => $validator->errors()->toArray()]);
            }

            // The school and the user come from the verified context only; nothing about either is read from the body.
            $report = $this->pipelineService->runQuestionPaperPipeline($context->selectedInstituteId, $validator->validated(), $context);
            if (!($report['success'] ?? false)) {
                return $this->failure($report['error'] ?? 'The question paper pipeline failed at a validation gate.', 422, $report);
            }

            return $this->success($report['pipeline_status'] === 'awaiting_confirmation'
                ? 'The selection was checked by the Exam & Assessment agents and is ready for your confirmation.'
                : 'The Exam & Assessment agents finished the question paper.', ['report' => $report, 'server_time' => Carbon::now()->toIso8601String()]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * GET /api/ai/exam-assessment/agent/eso
     * Returns the complete Executive Skill Object (ESO) for all three agents.
     */
    public function eso(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $eso = $this->pipelineService->getExpertSystemOverview($instituteId);

            return $this->success('Exam & Assessment Executive Skill Object (ESO) loaded successfully.', [
                'eso' => $eso,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * GET /api/ai/exam-assessment/agent/history
     * Returns recent execution runs and traceability logs.
     */
    public function history(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $limit = min(50, max(1, (int) ($request->input('limit') ?: 20)));
            $history = $this->pipelineService->getExecutionHistory($instituteId, $limit);

            return $this->success('Exam & Assessment execution history loaded successfully.', [
                'history' => $history,
                'total_runs' => count($history),
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}

