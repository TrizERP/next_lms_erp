<?php

namespace App\Http\Controllers\AI;

use App\Services\Lms\ContentAgentService;
use App\Services\Lms\CourseCatalogueHierarchyValidator;
use App\Services\Lms\TeachLearnAgentPipelineService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Web Management API for the Course Catalogue Reader Agent and Content Agent.
 *
 * Enables complete starting, stopping, interval configuration, on-demand execution,
 * automated content generation, and live continuous monitoring directly from the
 * LMS web interface without requiring any terminal or PowerShell commands.
 */
class TeachLearnCatalogueAgentController extends AiController
{
    public function __construct(
        private readonly CourseCatalogueHierarchyValidator $validator,
        private readonly ContentAgentService $contentAgentService,
        private readonly TeachLearnAgentPipelineService $pipelineService,
    ) {
    }

    /**
     * Resolve and strictly authorize the active tenant institute ID.
     *
     * Extracts tenant identity dynamically from authenticated MCP context, JWT payload,
     * or active Laravel session. Never trusts unverified request inputs, and never
     * defaults to static institute IDs (e.g. 1, 3, 6).
     */
    private function resolveInstituteId(Request $request): int
    {
        $allowedInstituteIds = [];
        $auth = $request->attributes->get('mcp_auth') ?? [];

        // 1. Check validated McpRequestContext from McpContextHydrator middleware
        $mcpContext = $request->attributes->get('mcp_context');
        if ($mcpContext instanceof \App\Services\Mcp\McpRequestContext) {
            $allowedInstituteIds = $mcpContext->allowedInstituteIds;
            if ($mcpContext->selectedInstituteId > 0) {
                // If a specific institute was requested, verify it is allowed
                $headerId = (int) ($request->header('X-MCP-Institute-Id') ?: $request->input('sub_institute_id'));
                if ($headerId > 0) {
                    if (in_array($headerId, $allowedInstituteIds, true) || $mcpContext->isAdmin) {
                        return $headerId;
                    }
                    abort(403, "Unauthorized tenant access: Institute ID {$headerId} is outside your authorized scope.");
                }
                return (int) $mcpContext->selectedInstituteId;
            }
        }

        // 2. Check verified JWT authentication payload from McpAuth middleware
        if (is_array($auth) && !empty($auth['sub_institute_id'])) {
            $parsed = array_values(array_filter(array_map('intval', explode(',', (string) $auth['sub_institute_id']))));
            if (!empty($parsed)) {
                $allowedInstituteIds = array_unique(array_merge($allowedInstituteIds, $parsed));
            }
        }

        // 3. Check Laravel authenticated session
        $sessionInstitute = session()->get('sub_institute_id');
        if ($sessionInstitute && is_numeric($sessionInstitute) && (int) $sessionInstitute > 0) {
            $allowedInstituteIds[] = (int) $sessionInstitute;
        }

        // 4. Check authenticated user object
        if (auth()->check() && !empty(auth()->user()->sub_institute_id)) {
            $allowedInstituteIds[] = (int) auth()->user()->sub_institute_id;
        }

        $allowedInstituteIds = array_values(array_unique(array_filter($allowedInstituteIds)));

        // 5. If the request explicitly requested an institute, verify server-side authorization
        $requestedInstitute = 0;
        $headerId = $request->header('X-MCP-Institute-Id');
        if ($headerId && is_numeric($headerId)) {
            $requestedInstitute = (int) $headerId;
        } elseif ($request->has('sub_institute_id') && is_numeric($request->input('sub_institute_id'))) {
            $requestedInstitute = (int) $request->input('sub_institute_id');
        }

        if ($requestedInstitute > 0) {
            $isAdmin = (int) ($auth['is_admin'] ?? (auth()->user()?->is_admin ?? 0));
            if (in_array($requestedInstitute, $allowedInstituteIds, true) || $isAdmin === 2) {
                return $requestedInstitute;
            }

            abort(403, "Unauthorized tenant access: Institute ID {$requestedInstitute} is outside your authorized scope.");
        }

        // 6. Default to the primary authorized institute for this tenant
        if (!empty($allowedInstituteIds)) {
            return (int) $allowedInstituteIds[0];
        }

        // 7. If no authorized tenant exists, refuse access with 401 Unauthorized (never hardcoded fallback)
        abort(401, 'Unauthenticated: Valid tenant institute context could not be resolved from authenticated session or JWT.');
    }

    /**
     * GET /api/ai/teach-learn/catalogue-agent/state
     * Returns continuous agent loop state, latest 5-tier validation findings, and metrics.
     */
    public function state(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $state = $this->validator->getAgentState($instituteId);
            if (!empty($state['is_active'])) {
                \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
            }
            $latestRun = $this->validator->getLatestRun($instituteId);
            $contentStats = $this->contentAgentService->getContentStats($instituteId);

            return $this->success('Course Catalogue Reader Agent state loaded.', [
                'state' => $state,
                'latest_run' => $latestRun,
                'content_stats' => $contentStats,
                'pipeline_options' => $this->validator->getPipelineOptions($instituteId),
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/teach-learn/catalogue-agent/start
     * Activates continuous background monitoring loop.
     */
    public function start(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $intervalSeconds = (int) ($request->input('interval_seconds') ?: 60);
            $intervalSeconds = max(10, min(86400, $intervalSeconds));
            $runImmediately = $request->has('run_immediately') ? $request->boolean('run_immediately') : true;
            $options = $request->only([
                'standard_name', 'standard_id', 'standard_ids', 'subject_id', 'subject_ids',
                'chapter_id', 'chapter_ids', 'teaching_approach', 'student_experiences',
                'selected_resources', 'selected_template', 'template', 'generate_assessment', 'check_only',
            ]);

            $result = $this->validator->activateContinuousMonitoring($instituteId, $intervalSeconds, $options, $runImmediately);
            $state = $this->validator->getAgentState($instituteId);

            return $this->success('Continuous monitoring loop started successfully.', [
                'activation' => $result,
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/teach-learn/catalogue-agent/stop
     * Deactivates continuous background monitoring loop.
     */
    public function stop(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $result = $this->validator->deactivateContinuousMonitoring($instituteId);
            $state = $this->validator->getAgentState($instituteId);

            return $this->success('Continuous monitoring loop paused successfully.', [
                'deactivation' => $result,
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/teach-learn/catalogue-agent/run-now
     * Triggers an immediate on-demand full hierarchy validation sweep.
     */
    public function runNow(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $report = $this->validator->validate($instituteId, true);
            $state = $this->validator->getAgentState($instituteId);

            return $this->success('Validation sweep completed.', [
                'report' => $report,
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/teach-learn/catalogue-agent/interval
     * Updates the continuous loop validation interval.
     */
    public function setInterval(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $intervalSeconds = (int) $request->validate([
                'interval_seconds' => 'required|integer|min:10|max:86400',
            ])['interval_seconds'];

            if (Schema::hasTable('lms_catalogue_agent_state')) {
                $now = Carbon::now();
                DB::table('lms_catalogue_agent_state')
                    ->where('sub_institute_id', $instituteId)
                    ->update([
                        'interval_seconds' => $intervalSeconds,
                        'next_run_at' => $now->copy()->addSeconds($intervalSeconds),
                        'updated_at' => $now,
                    ]);
                \App\Domain\AI\Orchestration\FleetMonitor::flushSnapshot($instituteId);
            }

            $state = $this->validator->getAgentState($instituteId);

            return $this->success("Validation interval updated to {$intervalSeconds} seconds.", [
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * GET /api/ai/teach-learn/catalogue-agent/content-tasks
     * Returns recent task ledger entries with stored content IDs, titles, and statuses.
     */
    public function contentTasks(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $limit = max(5, min(100, (int) ($request->input('limit') ?: 50)));
            $status = $request->input('status');

            $ledger = $this->contentAgentService->getContentTasksLedger($instituteId, $limit, $status);
            $contentStats = $this->contentAgentService->getContentStats($instituteId);

            return $this->success('Content agent task ledger loaded.', [
                'tasks' => $ledger,
                'stats' => $contentStats,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/teach-learn/catalogue-agent/auto-generate/toggle
     * Enables or disables automatic content generation by the Content Agent.
     */
    public function toggleAutoGenerate(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $enabled = (bool) $request->input('enabled', true);

            if (Schema::hasTable('lms_catalogue_agent_state')) {
                $now = Carbon::now();
                DB::table('lms_catalogue_agent_state')->updateOrInsert(
                    ['sub_institute_id' => $instituteId],
                    [
                        'agent_key' => 'k12_course_catalogue',
                        'auto_generate_content' => $enabled,
                        'content_agent_status' => $enabled ? 'active' : 'paused',
                        'updated_at' => $now,
                    ]
                );
                \App\Domain\AI\Orchestration\FleetMonitor::flushSnapshot($instituteId);
            }

            $state = $this->validator->getAgentState($instituteId);

            return $this->success(
                $enabled ? 'Content Agent automatic generation enabled.' : 'Content Agent automatic generation paused.',
                [
                    'state' => $state,
                    'server_time' => Carbon::now()->toIso8601String(),
                ]
            );
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/teach-learn/catalogue-agent/auto-generate/batch
     * Triggers the Content Agent to process a batch of pending topics on demand.
     */
    public function runContentBatch(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $limit = max(1, min(50, (int) ($request->input('limit') ?: 10)));

            $batchResult = $this->contentAgentService->batchProcessPendingTopics($instituteId, $limit);

            // Run validation sweep to immediately refresh state and hierarchy counts
            $report = $this->validator->validate($instituteId, true, null, false);
            $state = $this->validator->getAgentState($instituteId);
            $contentStats = $this->contentAgentService->getContentStats($instituteId);

            return $this->success('Content Agent batch processing completed.', [
                'batch_result' => $batchResult,
                'report' => $report,
                'state' => $state,
                'content_stats' => $contentStats,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/teach-learn/catalogue-agent/pipeline
     * Executes the synchronized 3-agent pipeline:
     *   Step 1: Course Catalogue Agent -> Gate 1
     *   Step 2: Activity Timeline Agent -> Gate 2
     *   Step 3: Content Model Coverage Agent -> Gate 3 -> Unified Report.
     */
    public function pipeline(Request $request): JsonResponse
    {
        @set_time_limit(300);

        try {
            $instituteId = $this->resolveInstituteId($request);
            $options = $request->all();
            $options['sub_institute_id'] = $instituteId; // Enforce dynamic authenticated tenant

            $this->validator->savePipelineOptions($instituteId, $options);
            $report = $this->pipelineService->runPipeline($instituteId, $options);
            $this->validator->syncExternalPipelineRun($instituteId, $report, $options);
            $state = $this->validator->getAgentState($instituteId);

            if (!($report['success'] ?? false)) {
                return $this->failure(
                    $report['error'] ?? 'Pipeline execution failed at validation gate.',
                    422,
                    $report
                );
            }

            return $this->success('Teach/Learn 3-agent synchronized pipeline completed successfully.', [
                'report' => $report,
                'state' => $state,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * GET /api/ai/teach-learn/catalogue-agent/eso
     * Returns the complete Executive Skill Object (ESO) for all three agents.
     */
    public function eso(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $eso = $this->pipelineService->getExpertSystemOverview($instituteId);

            return $this->success('Teach/Learn Executive Skill Object (ESO) loaded successfully.', [
                'eso' => $eso,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * GET /api/ai/teach-learn/catalogue-agent/standards
     * Returns real database standards for the active institute.
     */
    public function standards(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $standards = DB::table('standard')
                ->where('sub_institute_id', $instituteId)
                ->select(['id', 'name', 'grade_id'])
                ->orderBy('id')
                ->get();

            return $this->success('Standards retrieved successfully.', [
                'standards' => $standards,
                'count' => count($standards),
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * GET /api/ai/teach-learn/catalogue-agent/subjects
     * Returns real subjects mapped to the selected standard(s) where allow_content = 'Yes'.
     */
    public function subjects(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $standardIds = $request->input('standard_ids') ?: $request->input('standard_id');
            if (is_string($standardIds)) {
                $standardIds = array_filter(array_map('intval', explode(',', $standardIds)));
            } elseif (is_numeric($standardIds)) {
                $standardIds = [(int) $standardIds];
            } elseif (!is_array($standardIds)) {
                $standardIds = [];
            }

            $query = DB::table('sub_std_map as m')
                ->join('subject as s', 's.id', '=', 'm.subject_id')
                ->where('m.sub_institute_id', $instituteId)
                ->where('m.allow_content', 'Yes');

            if (!empty($standardIds)) {
                $query->whereIn('m.standard_id', $standardIds);
            }

            $subjects = $query->select([
                's.id as subject_id',
                DB::raw('COALESCE(m.display_name, s.subject_name) as subject_name'),
                'm.standard_id',
            ])->distinct()->orderBy('subject_name')->get();

            return $this->success('Subjects retrieved successfully.', [
                'subjects' => $subjects,
                'count' => count($subjects),
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * GET /api/ai/teach-learn/catalogue-agent/chapters
     * Returns real chapters for the selected subject(s) and standard(s).
     */
    public function chapters(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $standardIds = $request->input('standard_ids') ?: $request->input('standard_id');
            if (is_string($standardIds)) {
                $standardIds = array_filter(array_map('intval', explode(',', $standardIds)));
            } elseif (is_numeric($standardIds)) {
                $standardIds = [(int) $standardIds];
            } elseif (!is_array($standardIds)) {
                $standardIds = [];
            }

            $subjectIds = $request->input('subject_ids') ?: $request->input('subject_id');
            if (is_string($subjectIds)) {
                $subjectIds = array_filter(array_map('intval', explode(',', $subjectIds)));
            } elseif (is_numeric($subjectIds)) {
                $subjectIds = [(int) $subjectIds];
            } elseif (!is_array($subjectIds)) {
                $subjectIds = [];
            }

            $query = DB::table('chapter_master')
                ->where('sub_institute_id', $instituteId)
                ->where('show_hide', 1);

            if (!empty($standardIds)) {
                $query->whereIn('standard_id', $standardIds);
            }
            if (!empty($subjectIds)) {
                $query->whereIn('subject_id', $subjectIds);
            }

            $chapters = $query->select([
                'id',
                'chapter_name',
                'sort_order',
                'standard_id',
                'subject_id',
            ])->orderBy('sort_order')->orderBy('chapter_name')->get();

            return $this->success('Chapters retrieved successfully.', [
                'chapters' => $chapters,
                'count' => count($chapters),
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST /api/ai/teach-learn/catalogue-agent/check-content
     * Checks whether content already exists for the selected Standard, Subject, and Chapter.
     */
    /**
     * POST resource-status: where each resource AI Stack started in the background has got to. Presentations (a Course Presentation
     * run) and study documents (revision notes, remedial class, classroom activities) take minutes, so Start Agents returns before
     * they are stored and the screen asks again here until each one is `stored` (with its content id) or `failed` (with the reason).
     * A document is `stored` only when its row exists; a presentation only when its run says so. Read-only, school from the session.
     */
    public function resourceStatus(Request $request): JsonResponse
    {
        try {
            $tenant = $this->resolveInstituteId($request);
            $runs = app(\App\Services\CoursePresentation\GenerationRun::class);
            $watch = app(\App\Services\Queue\QueuedJobWatch::class);
            $progress = app(\App\Services\Queue\GenerationProgress::class);
            $out = [];

            foreach (array_slice((array) $request->input('items', []), 0, 30) as $item) {
                $item = (array) $item;
                $chapterId = (int) ($item['chapter_id'] ?? 0);
                $row = ['kind' => (string) ($item['kind'] ?? ''), 'chapter_id' => $chapterId, 'state' => 'running'];

                if (!DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $tenant)->exists()) {
                    $out[] = ['state' => 'failed', 'error' => 'The chapter was not found for this school.'] + $row;
                    continue;
                }

                if ($row['kind'] === 'presentation') {
                    $runId = (string) ($item['run'] ?? '');
                    $row['run'] = $runId;
                    $status = \App\Services\CoursePresentation\GenerationRun::validId($runId) ? $runs->read($chapterId, $tenant, $runId) : null;
                    if ($status === null) {
                        $row = ['state' => 'failed', 'error' => 'That run was not found.'] + $row;
                    } elseif (($status['state'] ?? '') === 'stored') {
                        $row['state'] = 'stored';
                        $row['content_id'] = (int) ($status['stored']['content_id'] ?? 0);
                        $row['url'] = $status['stored']['deep_link'] ?? null;
                    } elseif (($status['state'] ?? '') === 'failed') {
                        $error = (string) ($status['error'] ?? 'The presentation could not be generated.');
                        // Retry starts a NEW draft (the failed one is kept as it is), so it is offered for every failure, not only a missing worker.
                        $row = ['state' => 'failed', 'error' => $error, 'retryable' => true] + $row;
                    } elseif (!empty($status['auto_store_error'])) {
                        // Generated and validated, but the store step refused it (for example a duplicate appeared meanwhile).
                        $row = ['state' => 'failed', 'error' => (string) $status['auto_store_error']] + $row;
                    } elseif (($status['state'] ?? '') === 'queued') {
                        // Waiting for a worker is not generating: the screen shows it as Queued.
                        $row['state'] = 'queued';
                    }
                    $out[] = $row;
                    continue;
                }

                // A chapter Assessment tops the Question Master up in the background and is stored when its paper row exists; where it stands
                // (waiting for a worker, running, stored, failed) is judged by the runner from the run record, the queue and the heartbeat.
                if (($item['document_kind'] ?? '') === 'assessment') {
                    $row['document_kind'] = 'assessment';
                    $row = app(\App\Services\Lms\ChapterAssessmentRunner::class)->status($tenant, $chapterId) + $row;
                    $row['progress'] = $progress->forItem($tenant, $chapterId, 'assessment', $row);
                    $out[] = $row;
                    continue;
                }
                $kind = \App\Services\StudyDeck\Documents\DocumentKind::fromValue((string) ($item['document_kind'] ?? ''));
                if ($kind === null) {
                    $out[] = ['state' => 'failed', 'error' => 'Unknown document kind.'] + $row;
                    continue;
                }
                $row['document_kind'] = $kind->value;
                // stored / failed / queued / running, from the stored row, the failure note and the queue row (never from timing alone).
                $doc = $watch->studyDocument($tenant, $chapterId, $kind) + $row;
                // What it is doing, since when, and how long it should take: read from the run record, the heartbeat and the queue.
                $doc['progress'] = $progress->forItem($tenant, $chapterId, $kind->value, $doc);
                $out[] = $doc;
            }

            // The whole line: which task is running, the order the others will run in, and the expected finish of each and of all of them.
            $line = [];
            try {
                $line = $progress->overview($tenant, $out);
                foreach ($out as $i => $row) {
                    $key = ($row['kind'] ?? '') === 'presentation'
                        ? 'p:' . ($row['chapter_id'] ?? 0) . ':' . ($row['run'] ?? '')
                        : 'd:' . ($row['chapter_id'] ?? 0) . ':' . ($row['document_kind'] ?? '');
                    if (isset($line['positions'][$key]) && isset($out[$i]['progress'])) {
                        $out[$i]['progress']['queue_position'] = $line['positions'][$key];
                    } elseif (isset($line['positions'][$key])) {
                        $out[$i]['queue_position'] = $line['positions'][$key];
                    }
                }
            } catch (Throwable) {
                // The summary is a view onto the run records: a problem reading them must not take the item statuses away.
            }

            return $this->success('Resource status read.', ['items' => $out, 'queue' => $line['queue'] ?? null, 'server_time' => Carbon::now()->toIso8601String()]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * POST resource-retry: try again a failed item. A study document keeps its queued job (no second copy) or is
     * queued afresh if the job is gone; a presentation starts a new draft, as its failure message says. Nothing is deleted.
     */
    public function retryResource(Request $request): JsonResponse
    {
        try {
            $tenant = $this->resolveInstituteId($request);
            $item = (array) $request->input('item', []);
            $chapterId = (int) ($item['chapter_id'] ?? 0);
            $chapter = DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $tenant)->first();
            if ($chapter === null) {
                return $this->failure('The chapter was not found for this school.', 404);
            }
            $userId = session()->get('user_id') ?? (auth()->check() ? auth()->id() : null);
            $userId = $userId ? (int) $userId : null;

            if (($item['kind'] ?? '') === 'document' && ($item['document_kind'] ?? '') === 'assessment') {
                // An Assessment retry never makes a second copy of anything: a stored paper is reported as stored, a job still waiting in the
                // queue is kept (only its wait clock restarts), a live run is left alone, and a dead one is closed and started again, which
                // counts the Question Master again and generates only what is still missing (see ChapterAssessmentRunner::retry).
                $approach = (string) ($item['teaching_approach'] ?? '') ?: 'Explicit instruction / direct teaching';
                $state = app(\App\Services\Lms\ChapterAssessmentRunner::class)->retry($this->contentAgentService, $tenant, $chapterId, $userId, $approach);

                return $this->success('Retry requested.', ['item' => $state + ['kind' => 'document', 'chapter_id' => $chapterId, 'document_kind' => 'assessment']]);
            }

            if (($item['kind'] ?? '') === 'document') {
                $kind = \App\Services\StudyDeck\Documents\DocumentKind::fromValue((string) ($item['document_kind'] ?? ''));
                if ($kind === null) {
                    return $this->failure('Unknown document kind.', 422);
                }
                $state = app(\App\Services\Queue\QueuedJobWatch::class)->retryStudyDocument(
                    $tenant,
                    $chapterId,
                    $kind,
                    $userId,
                    (string) $this->contentAgentService->currentSyear($tenant),
                    session('user_profile_name')
                );

                return $this->success('Retry requested.', ['item' => $state + ['kind' => 'document', 'chapter_id' => $chapterId, 'document_kind' => $kind->value]]);
            }

            if (($item['kind'] ?? '') === 'presentation') {
                // Only a draft that has failed may be restarted this way; a queued, running or stored one is left alone.
                $runs = app(\App\Services\CoursePresentation\GenerationRun::class);
                $runId = (string) ($item['run'] ?? '');
                $status = \App\Services\CoursePresentation\GenerationRun::validId($runId) ? $runs->read($chapterId, $tenant, $runId) : null;
                if ($status === null || ($status['state'] ?? '') !== 'failed') {
                    return $this->failure('Only a draft that has failed can be retried here.', 409);
                }
                $gen = app(\App\Services\CoursePresentation\AutomationDraftStarter::class)->start(
                    $chapterId,
                    $tenant,
                    $userId,
                    (string) ($item['teaching_approach'] ?? ''),
                    (string) ($item['format'] ?? 'branching_scenario'),
                    session('user_profile_name')
                );
                if (empty($gen['success'])) {
                    return $this->failure((string) ($gen['error'] ?? $gen['message'] ?? 'The draft could not be started.'), 422);
                }

                return $this->success('Retry requested.', ['item' => ['kind' => 'presentation', 'chapter_id' => $chapterId, 'run' => $gen['run'] ?? null, 'state' => 'queued']]);
            }

            return $this->failure('Unknown resource kind.', 422);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function checkContent(Request $request): JsonResponse
    {
        try {
            $instituteId = $this->resolveInstituteId($request);
            $standardId = (int) ($request->input('standard_id') ?: 0);
            $subjectId = $request->input('subject_id') ? (int) $request->input('subject_id') : null;
            $chapterId = $request->input('chapter_id') ? (int) $request->input('chapter_id') : null;

            $coverage = $this->contentAgentService->checkChapterContentCoverage(
                $instituteId,
                $standardId,
                $subjectId,
                $chapterId
            );

            return $this->success('Content coverage checked successfully.', [
                'coverage' => $coverage,
                'server_time' => Carbon::now()->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
