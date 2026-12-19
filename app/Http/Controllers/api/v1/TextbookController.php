<?php

namespace App\Http\Controllers\api\v1;

use App\Http\Controllers\Controller;
use App\Jobs\BuildTextbookStructureJob;
use App\Jobs\ProcessDocumentPipelineJob;
use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Policies\DocumentPolicy;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService;
use App\Services\Documents\Extraction\PdfEngine\PdfExtractionWorker;
use App\Services\Documents\Textbook\TextbookStoreException;
use App\Services\Documents\Textbook\TextbookStructureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Textbooks filed under a curriculum: list, review, approve, stored tree. Upload, download, preview, retry and cancel
 * reuse the document endpoints. Identity and school come only from the verified session, never from the request.
 */
class TextbookController extends Controller
{
    public function __construct(
        private readonly DocumentStorageService $storage,
        private readonly TextbookStructureService $service,
    ) {
    }

    /** GET /v1/documents/extraction-worker/status */
    public function workerStatus(Request $request): JsonResponse
    {
        $ctx = $this->sessionUser();
        if ($ctx instanceof JsonResponse) {
            return $ctx;
        }

        return response()->json([
            'status' => 1,
            'data' => PdfExtractionWorker::status(),
        ]);
    }

    /** POST /v1/documents/extraction-worker/start (staff only via route middleware) */
    public function startWorker(Request $request): JsonResponse
    {
        $ctx = $this->sessionUser();
        if ($ctx instanceof JsonResponse) {
            return $ctx;
        }

        $result = PdfExtractionWorker::start();
        if (!empty($result['error'])) {
            return response()->json([
                'status' => 0,
                'message' => $result['error'],
                'data' => $result,
            ], 500);
        }

        return response()->json([
            'status' => 1,
            'message' => !empty($result['started'])
                ? 'PDF extraction worker is starting.'
                : 'PDF extraction worker is already running.',
            'data' => $result,
        ]);
    }

    /** GET /v1/documents/textbooks (standalone textbooks uploaded without a curriculum document) */
    public function standaloneIndex(Request $request): JsonResponse
    {
        $ctx = $this->sessionUser();
        if ($ctx instanceof JsonResponse) {
            return $ctx;
        }
        $pdf = app(CurriculumPdfPipelineService::class);
        $hasColumns = $pdf->hasPipelineColumns();

        return response()->json([
            'status' => 1,
            'data' => $hasColumns ? $this->service->listStandalone((int) $ctx['sub_institute_id']) : [],
            'migration_pending' => !$hasColumns,
            'limits' => [
                'max_upload_bytes' => $this->uploadLimitBytes(),
                'configured_max_upload_bytes' => (int) config('idms.max_textbook_upload_size_kb', 204800) * 1024,
                'limited_by_server' => $this->uploadLimitBytes() < (int) config('idms.max_textbook_upload_size_kb', 204800) * 1024,
                'server' => ['upload_max_filesize' => (string) ini_get('upload_max_filesize'), 'post_max_size' => (string) ini_get('post_max_size')],
                'max_pages' => (int) config('pdf_engine.limits.max_pages', 2000),
                'batch_size' => (int) config('pdf_engine.batch.size', 10),
            ],
        ]);
    }

    /** GET /v1/documents/textbook/targets: standards, mapped subjects, existing chapters, default year and stored curriculums */
    public function targets(Request $request): JsonResponse
    {
        $ctx = $this->sessionUser();
        if ($ctx instanceof JsonResponse) {
            return $ctx;
        }
        $standardId = $request->filled('standard_id') ? (int) $request->input('standard_id') : null;
        $subjectId = $request->filled('subject_id') ? (int) $request->input('subject_id') : null;

        return response()->json([
            'status' => 1,
            'data' => $this->service->targetCandidates((int) $ctx['sub_institute_id'], $standardId, $subjectId),
        ]);
    }

    /** GET /v1/documents/{id}/textbooks (id = the curriculum document) */
    public function index($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, false, function (DocumentMaster $curriculum) {
            $rows = app(CurriculumPdfPipelineService::class)->hasPipelineColumns() ? $this->service->listFor($curriculum) : [];

            return response()->json([
                'status' => 1,
                'data' => $rows,
                'chapter_options' => $this->service->curriculumChapterOptions($curriculum),
                'migration_pending' => !app(CurriculumPdfPipelineService::class)->hasPipelineColumns(),
                'limits' => [
                    'max_upload_bytes' => $this->uploadLimitBytes(),
                    'configured_max_upload_bytes' => (int) config('idms.max_textbook_upload_size_kb', 204800) * 1024,
                    'limited_by_server' => $this->uploadLimitBytes() < (int) config('idms.max_textbook_upload_size_kb', 204800) * 1024,
                    'server' => ['upload_max_filesize' => (string) ini_get('upload_max_filesize'), 'post_max_size' => (string) ini_get('post_max_size')],
                    'max_pages' => (int) config('pdf_engine.limits.max_pages', 2000),
                    'batch_size' => (int) config('pdf_engine.batch.size', 10),
                ],
            ]);
        }, curriculum: true);
    }

    /**
     * The configured cap, lowered to what PHP will actually accept (upload_max_filesize and post_max_size), so the screen
     * states the real limit before a large file is sent and refused with a bare 413.
     */
    private function uploadLimitBytes(): int
    {
        $limit = (int) config('idms.max_textbook_upload_size_kb', 204800) * 1024;
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $bytes = (int) ini_parse_quantity((string) ini_get($key));
            if ($bytes > 0) {
                // A little headroom: the multipart body is slightly larger than the file.
                $limit = min($limit, $key === 'post_max_size' ? max(0, $bytes - 1048576) : $bytes);
            }
        }

        return $limit;
    }

    /** GET /v1/documents/{id}/textbook/review */
    public function review($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, false, fn (DocumentMaster $d) => response()->json(['status' => 1, 'data' => $this->service->review($d, $this->storage)]));
    }

    /** PUT /v1/documents/{id}/textbook/review */
    public function saveReview($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, true, function (DocumentMaster $d, array $ctx) use ($request) {
            if (!is_array($request->input('chapters'))) {
                return response()->json(['status' => 0, 'message' => 'The review edits are missing.'], 422);
            }

            return response()->json(['status' => 1, 'message' => 'Review saved.', 'data' => $this->service->saveEdits($d, $this->storage, $request->all(), (int) $ctx['user']->id)]);
        });
    }

    /** POST /v1/documents/{id}/textbook/approve */
    public function approve($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, true, function (DocumentMaster $d, array $ctx) use ($request) {
            $chapterKeys = is_array($request->input('chapter_keys'))
                ? array_values(array_filter($request->input('chapter_keys'), 'is_string'))
                : null;
            if ($request->boolean('preview')) {
                return response()->json([
                    'status' => 1,
                    'message' => 'Review the proposed textbook changes before applying them.',
                    'data' => $this->service->previewApproval($d, $this->storage, $request->boolean('approve_all_validated'), $chapterKeys),
                ]);
            }
            $input = $request->validate(['preview_fingerprint' => 'required|string|size:64|regex:/^[a-f0-9]{64}$/']);
            $data = $this->service->approve(
                $d,
                $this->storage,
                $request->boolean('approve_all_validated'),
                (int) $ctx['user']->id,
                $chapterKeys,
                $input['preview_fingerprint']
            );

            return response()->json(['status' => 1, 'message' => 'Textbook stored.', 'data' => $data]);
        });
    }

    /** POST /v1/documents/{id}/textbook/target: set standard, subject and year on a standalone textbook */
    public function updateTarget($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, true, function (DocumentMaster $d, array $ctx) use ($request) {
            $in = $request->validate([
                'standard_id' => 'nullable|integer|min:1',
                'subject_id' => 'nullable|integer|min:1',
                'syear' => 'nullable|integer|min:2000|max:2100',
            ]);
            $data = $this->service->updateTarget($d, $this->storage, $in, (int) $ctx['user']->id);

            return response()->json(['status' => 1, 'message' => 'Textbook target updated.', 'data' => $data]);
        });
    }

    /** POST /v1/documents/{id}/textbook/extract: queue offline textbook extraction for an already-uploaded library PDF */
    public function extractAsTextbook($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, true, function (DocumentMaster $d, array $ctx) use ($request) {
            $pdf = app(CurriculumPdfPipelineService::class);
            if (!$pdf->isPdfDocument($d)) {
                return response()->json(['status' => 0, 'message' => 'Only PDF files can be extracted as textbooks.'], 422);
            }
            if (strtolower((string) ($d->declared_type ?? '')) === 'curriculum' || strtolower((string) ($d->document_type ?? '')) === 'curriculum') {
                return response()->json(['status' => 0, 'message' => 'Curriculum documents cannot be converted to textbooks.'], 422);
            }
            $existing = DocumentPdfExtraction::where('document_id', $d->id)->where('pipeline', 'textbook')->orderByDesc('id')->first();
            if ($existing !== null) {
                return response()->json(['status' => 1, 'message' => 'This document is already on the textbook pipeline.', 'data' => $existing->toApiSummary()]);
            }

            $in = $request->validate([
                'standard_id' => 'nullable|integer|min:1',
                'subject_id' => 'nullable|integer|min:1',
                'syear' => 'nullable|integer|min:2000|max:2100',
            ]);
            DB::table('document_master')->where('id', $d->id)->update([
                ...(Schema::hasColumn('document_master', 'declared_type') ? ['declared_type' => 'textbook'] : []),
                'processing_status' => 'pending',
                'processing_error' => null,
                'updated_at' => now(),
            ]);
            $d->declared_type = 'textbook';
            $target = array_filter([
                'standard_id' => $in['standard_id'] ?? null,
                'subject_id' => $in['subject_id'] ?? null,
                'syear' => $in['syear'] ?? null,
            ], static fn ($v) => $v !== null);
            $rec = $pdf->ensureQueuedRecord($d, (int) $ctx['user']->id, 'explicit', [
                'pipeline' => 'textbook',
                'parent_document_id' => null,
                ...($target !== [] ? ['textbook_summary' => ['target' => $target]] : []),
            ]);
            ProcessDocumentPipelineJob::dispatch((int) $d->id, (int) $ctx['user']->id);

            return response()->json(['status' => 1, 'message' => 'Textbook extraction queued.', 'data' => $rec?->toApiSummary()]);
        });
    }

    /** POST /v1/documents/{id}/textbook/map-chapter: completes the curriculum mapping of a chapter stored before it was mapped */
    public function mapChapter($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, true, function (DocumentMaster $d, array $ctx) use ($request) {
            $in = $request->validate(['chapter_key' => 'required|string|max:32', 'curriculum_chapter_id' => 'required|integer|min:1']);
            $data = $this->service->mapStoredChapter($d, $this->storage, $in['chapter_key'], (int) $in['curriculum_chapter_id'], (int) $ctx['user']->id);

            return response()->json(['status' => 1, 'message' => 'Chapter mapped to the curriculum.', 'data' => $data]);
        });
    }

    /** GET /v1/documents/{id}/textbook/tree */
    public function tree($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, false, fn (DocumentMaster $d) => response()->json(['status' => 1, 'data' => $this->service->tree($d)]));
    }

    /** POST /v1/documents/{id}/textbook/rebuild: re-read topics and concepts after a failed structure build */
    public function rebuild($id, Request $request): JsonResponse
    {
        return $this->guard($request, $id, true, function (DocumentMaster $d) {
            $rec = DocumentPdfExtraction::where('document_id', $d->id)->where('pipeline', 'textbook')->orderByDesc('id')->first();
            // A worker that dies mid-build leaves 'structuring' behind; after the job timeout nothing can still be running.
            $stuck = $rec && $rec->textbook_status === 'structuring'
                && $rec->updated_at !== null && $rec->updated_at->lt(now()->subSeconds(max(300, (int) config('pdf_engine.job_timeout_seconds', 1920))));
            // A reviewed or stored textbook is read again from its saved extraction (no new upload, no OCR); its edits and stored
            // counts carry over and the database changes only when the reviewer approves again.
            $again = $rec && in_array($rec->textbook_status, ['awaiting_review', 'partially_stored', 'changes_pending', 'stored', 'store_failed'], true) && $rec->json_storage_path && $rec->structure_storage_path;
            if (!$rec || ($rec->textbook_status !== 'structure_failed' && !$stuck && !$again)) {
                return response()->json(['status' => 0, 'message' => 'Only a textbook that has been read, or one that failed to be read, can be read again.'], 409);
            }
            $summary = $again ? ['rebuild_from' => ['status' => $rec->textbook_status, 'stored_at' => $rec->textbook_stored_at?->toDateTimeString(), 'summary' => is_array($rec->textbook_summary) ? $rec->textbook_summary : []]] : null;
            $rec->forceFill(['textbook_status' => 'structuring', 'textbook_stage' => 'extracting_topics', 'textbook_summary' => $summary])->save();
            BuildTextbookStructureJob::dispatch((int) $d->id);

            return response()->json(['status' => 1, 'message' => 'Reading topics and concepts again from the saved extraction.']);
        });
    }

    /** @return array{user:object,sub_institute_id:int}|JsonResponse */
    private function sessionUser()
    {
        $userId = (int) session()->get('user_id');
        $tenant = (int) session()->get('sub_institute_id');
        if ($userId <= 0 || $tenant <= 0) {
            return response()->json(['status' => 0, 'message' => 'Unauthenticated.'], 401);
        }
        $user = DB::table('tbluser as u')->leftJoin('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
            ->select('u.id', 'u.user_profile_id', 'u.department_id', 'u.sub_institute_id', 'u.is_admin')->where('u.id', $userId)->first()
            ?: (object) ['id' => $userId, 'is_admin' => 0, 'user_profile_id' => 0, 'department_id' => null, 'sub_institute_id' => $tenant];

        return ['user' => $user, 'sub_institute_id' => $tenant];
    }

    /**
     * Resolves the document inside the caller's school, checks the right to view or change it and turns the service's
     * refusals into the standard error envelope.
     */
    private function guard(Request $request, $id, bool $needsUpdate, callable $run, bool $curriculum = false): JsonResponse
    {
        $session = $this->sessionUser();
        if ($session instanceof JsonResponse) {
            return $session;
        }
        $user = $session['user'];
        $tenant = $session['sub_institute_id'];

        $document = DocumentMaster::visibleTo($user, $tenant)->find($id);
        $policy = app(DocumentPolicy::class);
        if (!$document || !$policy->view($user, $document)) {
            return response()->json(['status' => 0, 'message' => 'Document not found or access denied.'], 404);
        }
        if ($needsUpdate && !$policy->update($user, $document)) {
            return response()->json(['status' => 0, 'message' => 'You are not allowed to change this textbook.'], 403);
        }
        if (!$curriculum && !app(CurriculumPdfPipelineService::class)->hasPipelineColumns()) {
            return response()->json(['status' => 503, 'message' => 'Textbook extraction is not available yet: the database update for it has not been applied.'], 503);
        }

        try {
            return $run($document, ['user' => $user, 'sub_institute_id' => $tenant]);
        } catch (TextbookStoreException $e) {
            return response()->json(['status' => 0, 'message' => $e->getMessage()] + ($e->errors ? ['errors' => $e->errors] : []), $e->status);
        }
    }
}
