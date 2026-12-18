<?php

namespace App\Http\Controllers\api\v1;

use App\Http\Controllers\Controller;
use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentHistory;
use App\Models\Documents\DocumentPdfExtraction;
use App\Http\Resources\Documents\DocumentResource;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\DocumentAuditService;
use App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService;
use App\Services\Documents\Curriculum\CurriculumStoreException;
use App\Services\Documents\Curriculum\CurriculumStructureService;
use App\Services\Documents\Extraction\PdfEngine\PdfEngineException;
use App\Services\Documents\Search\DocumentSearchService;
use App\Services\Documents\Search\NaturalLanguageSearchParser;
use App\Services\Documents\Browse\DocumentBrowseService;
use App\Jobs\ProcessDocumentPipelineJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DocumentController extends Controller
{
    protected DocumentStorageService $storage;
    protected DocumentSearchService $searchService;
    protected NaturalLanguageSearchParser $searchParser;
    protected DocumentBrowseService $browseService;

    public function __construct(
        DocumentStorageService $storage,
        DocumentSearchService $searchService,
        NaturalLanguageSearchParser $searchParser,
        DocumentBrowseService $browseService
    ) {
        $this->storage = $storage;
        $this->searchService = $searchService;
        $this->searchParser = $searchParser;
        $this->browseService = $browseService;
    }

    /**
     * Resolve authenticated user & tenant context from session/token
     */
    protected function getContext(Request $request): array
    {
        // Identity comes only from the verified token (api.session); never from client headers or input.
        $userId = (int) session()->get('user_id');
        $subInstituteId = (int) session()->get('sub_institute_id');
        if ($userId <= 0 || $subInstituteId <= 0) {
            abort(401, 'Unauthenticated.');
        }

        $user = DB::table('tbluser as u')
            ->leftJoin('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
            ->select('u.id', 'u.first_name', 'u.last_name', 'u.user_profile_id', 'u.department_id', 'u.sub_institute_id', 'u.is_admin', 'p.name as profile_name')
            ->where('u.id', $userId)
            ->first();

        return [
            'user' => $user ?: (object)['id' => (int)$userId, 'is_admin' => 0, 'user_profile_id' => 0, 'department_id' => null, 'sub_institute_id' => (int)$subInstituteId],
            'sub_institute_id' => (int)$subInstituteId,
        ];
    }

    /**
     * GET /api/v1/documents - List & search documents
     */
    public function index(Request $request)
    {
        $ctx = $this->getContext($request);
        $paginator = $this->searchService->search($request->all(), $ctx['user'], $ctx['sub_institute_id']);

        return response()->json([
            'status' => 1,
            'data' => DocumentResource::collection($paginator->items()),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * POST /api/v1/documents - Upload document (returns immediately with document_id and pending status)
     */
    public function store(Request $request)
    {
        // Two simultaneous uploads of the same curriculum PDF must not both pass the duplicate check, so the
        // check-and-insert runs behind a per-school, per-file lock (MySQL named lock; released when done).
        $file = $request->file('file');
        $key = null;
        if (in_array($request->input('declared_type'), ['curriculum', 'textbook'], true) && $file && $file->isValid() && DB::connection()->getDriverName() === 'mysql') {
            $key = substr(sha1('curriculum-upload:' . (int) session()->get('sub_institute_id') . ':' . hash_file('sha256', $file->getRealPath())), 0, 32);
            $got = DB::selectOne('select get_lock(?, 30) as l', [$key]);
            if (!$got || (int) $got->l !== 1) {
                return response()->json(['status' => 0, 'message' => 'The same file is being uploaded right now; try again in a moment.'], 409);
            }
        }
        try {
            return $this->storeUploadedDocument($request);
        } finally {
            if ($key !== null) {
                DB::select('select release_lock(?)', [$key]);
            }
        }
    }

    private function storeUploadedDocument(Request $request)
    {
        // Textbooks (curriculum-linked or standalone) can be full books or chapter PDFs, so they use the larger limit.
        $isTextbook = $request->input('declared_type') === 'textbook';
        $isCurriculumTextbook = $isTextbook && $request->filled('parent_document_id');
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|max:' . ($isTextbook
                ? config('idms.max_textbook_upload_size_kb', 204800)
                : config('idms.max_upload_size_kb', 51200)),
            'visibility' => 'nullable|in:private,department,organization',
            'declared_type' => 'nullable|in:question_paper,curriculum,general,textbook',
            'parent_document_id' => 'nullable|integer|min:1',
            'single_chapter_id' => 'nullable|integer|min:1',
            'standard_id' => 'nullable|integer|min:1',
            'subject_id' => 'nullable|integer|min:1',
            'syear' => 'nullable|integer|min:2000|max:2100',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        // Question papers have their own endpoint (token-authenticated, background extraction).
        if ($request->input('declared_type') === 'question_paper') {
            return response()->json(['status' => 0, 'message' => 'Question papers must be uploaded through the question paper endpoint.'], 422);
        }

        $ctx = $this->getContext($request);
        $file = $request->file('file');

        // A curriculum PDF already uploaded to this school is not stored a second time: the existing
        // document (and its extraction) is returned, so uploads cannot pile up duplicate extractions.
        if ($request->input('declared_type') === 'curriculum') {
            $sha = hash_file('sha256', $file->getRealPath());
            $existing = DB::table('document_master')->where('sub_institute_id', $ctx['sub_institute_id'])
                ->where('checksum_sha256', $sha)->where('declared_type', 'curriculum')->whereNull('deleted_at')
                ->orderBy('id')->first(['id', 'title', 'processing_status']);
            if ($existing) {
                return response()->json([
                    'status' => 0,
                    'duplicate' => true,
                    'message' => 'This curriculum PDF is already in the library as "' . $existing->title . '". Open it in the Curriculum tab instead of uploading it again.',
                    'data' => ['duplicate_of' => (int) $existing->id, 'processing_status' => $existing->processing_status],
                ], 409);
            }
        }

        // A textbook can be uploaded under a stored curriculum (inheriting its target) OR standalone with optional
        // standard/subject/year metadata (resolved before storage in the textbook review screen).
        $parentCurriculum = null;
        $standaloneTarget = null;
        if ($isCurriculumTextbook) {
            $checked = $this->checkTextbookUpload($request, $ctx, $file);
            if ($checked instanceof \Illuminate\Http\JsonResponse) {
                return $checked;
            }
            $parentCurriculum = $checked;
        } elseif ($isTextbook) {
            $checked = $this->checkStandaloneTextbookUpload($request, $ctx, $file);
            if ($checked instanceof \Illuminate\Http\JsonResponse) {
                return $checked;
            }
            $standaloneTarget = $checked;
        }

        // Store file in DigitalOcean Spaces
        $stored = $this->storage->storeUpload($file);

        $title = pathinfo($stored['original_file_name'], PATHINFO_FILENAME);

        DB::beginTransaction();
        try {
            $document = DocumentMaster::create([
                'sub_institute_id' => $ctx['sub_institute_id'],
                'title' => $title,
                'original_file_name' => $stored['original_file_name'],
                'mime_type' => $stored['mime_type'],
                'size' => $stored['size'],
                'checksum_sha256' => $stored['checksum_sha256'],
                'storage_path' => $stored['storage_path'],
                'current_version' => 1,
                'owner_id' => $ctx['user']->id,
                'visibility' => $request->input('visibility', 'organization'),
                'processing_status' => 'pending',
                'created_by' => $ctx['user']->id,
            ]);

            $document->recomputeViewPrincipals();
            $document->save();

            // What the uploader said it is. Recorded only; auto-detection may refine general PDFs later.
            $declaredType = $request->input('declared_type');
            if ($request->filled('declared_type') && \Illuminate\Support\Facades\Schema::hasColumn('document_master', 'declared_type')) {
                DB::table('document_master')->where('id', $document->id)->update(['declared_type' => $declaredType]);
                $document->declared_type = $declaredType;
            }

            $pdfService = app(CurriculumPdfPipelineService::class);
            if ($isTextbook) {
                $extra = [
                    'pipeline' => 'textbook',
                    'parent_document_id' => $parentCurriculum !== null ? (int) $parentCurriculum->id : null,
                    'single_chapter_id' => $request->filled('single_chapter_id')
                        ? (int) $request->input('single_chapter_id')
                        : null,
                ];
                if ($standaloneTarget !== null) {
                    $extra['textbook_summary'] = ['target' => $standaloneTarget];
                }
                $extraction = $pdfService->ensureQueuedRecord($document, (int) $ctx['user']->id, 'explicit', $extra);
            } else {
                $extraction = $pdfService->shouldUsePdfEngine($document)
                    ? $pdfService->ensureQueuedRecord($document, (int) $ctx['user']->id, 'explicit')
                    : null;
            }

            // Record version and audit in document_history
            DocumentAuditService::logVersion(
                $document,
                1,
                $stored['storage_path'],
                $stored['checksum_sha256'],
                $stored['size'],
                'Initial upload',
                $ctx['user']->id
            );

            DocumentAuditService::log($document, 'upload', $ctx['user']->id, [
                'original_file_name' => $stored['original_file_name'],
                'size' => $stored['size'],
                'declared_type' => $declaredType,
            ]);

            DB::commit();

            // Dispatch pipeline job (runs synchronously if queue is sync, or queued in database/redis)
            ProcessDocumentPipelineJob::dispatch($document->id, $ctx['user']->id);

            return response()->json([
                'status' => 1,
                'message' => 'Document uploaded and processing pipeline started.',
                'data' => [
                    'id' => $document->id,
                    'title' => $document->title,
                    'declared_type' => $document->declared_type ?? null,
                    'processing_status' => $document->processing_status,
                    'pdf_extraction' => $extraction?->toApiSummary(),
                ],
            ], 201);

        } catch (Throwable $e) {
            DB::rollBack();
            return response()->json(['status' => 0, 'message' => 'Failed to store document: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Checks a textbook upload against the curriculum it is filed under.
     *
     * @return DocumentMaster|\Illuminate\Http\JsonResponse the parent curriculum, or the refusal
     */
    private function checkTextbookUpload(Request $request, array $ctx, $file)
    {
        $refuse = fn (string $message, int $status = 422, array $data = []) => response()->json(
            ['status' => 0, 'message' => $message] + ($data ? ['data' => $data, 'duplicate' => $status === 409] : []),
            $status
        );
        $pdfService = app(CurriculumPdfPipelineService::class);
        if (!$pdfService->hasPipelineColumns()) {
            return $refuse('Textbook extraction is not available yet: the database update for it has not been applied.', 503);
        }

        $parent = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->curriculumOnly()
            ->where('document_master.id', (int) $request->input('parent_document_id'))->first();
        if (!$parent || !app(\App\Policies\DocumentPolicy::class)->update($ctx['user'], $parent)) {
            return $refuse('The curriculum for this textbook was not found, or you cannot change it.', 404);
        }
        $parentRec = \App\Models\Documents\DocumentPdfExtraction::where('document_id', $parent->id)->where('pipeline', 'curriculum')->orderByDesc('id')->first();
        if (!$parentRec || $parentRec->curriculum_status !== 'stored') {
            return $refuse('Store the curriculum chapters first. A textbook is matched to the stored chapters.');
        }

        if ($request->filled('single_chapter_id')) {
            $chapterId = (int) $request->input('single_chapter_id');
            $chapterIds = array_values(array_filter(array_map(static fn ($item) => (int) ($item['chapter_id'] ?? 0), (array) ($parentRec->curriculum_summary['chapter_ids'] ?? []))));
            $valid = in_array($chapterId, $chapterIds, true)
                && DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $ctx['sub_institute_id'])
                    ->where('standard_id', (int) ($parentRec->curriculum_summary['target']['standard_id'] ?? 0))
                    ->where('subject_id', (int) ($parentRec->curriculum_summary['target']['subject_id'] ?? 0))->exists();
            if (!$valid) {
                return $refuse('Choose a chapter stored under this curriculum before uploading its chapter PDF.');
            }
        }

        $name = (string) $file->getClientOriginalName();
        $isPdf = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'pdf' && in_array((string) $file->getMimeType(), ['application/pdf', 'application/x-pdf'], true);
        if (!$isPdf) {
            return $refuse('A textbook must be a PDF file.');
        }

        $sha = hash_file('sha256', $file->getRealPath());
        // The curriculum PDF itself is never read as a textbook.
        $isCurriculumFile = DocumentMaster::where('sub_institute_id', $ctx['sub_institute_id'])->curriculumOnly()
            ->where('checksum_sha256', $sha)->exists();
        if ($isCurriculumFile) {
            return $refuse('This file is a curriculum PDF, not a textbook. Choose the textbook PDF.');
        }
        $same = DB::table('document_pdf_extractions as e')
            ->join('document_master as d', 'd.id', '=', 'e.document_id')
            ->where('e.pipeline', 'textbook')->where('e.parent_document_id', $parent->id)
            ->where('d.checksum_sha256', $sha)->whereNull('d.deleted_at')->orderBy('d.id')->first(['d.id', 'd.title']);
        if ($same) {
            return $refuse('This textbook is already attached to this curriculum as "' . $same->title . '".', 409, ['duplicate_of' => (int) $same->id]);
        }

        return $parent;
    }

    /**
     * Checks a standalone textbook upload (no curriculum document required yet) and normalizes any supplied target.
     *
     * @return array<string,mixed>|\Illuminate\Http\JsonResponse|null
     */
    private function checkStandaloneTextbookUpload(Request $request, array $ctx, $file)
    {
        $refuse = fn (string $message, int $status = 422, array $data = []) => response()->json(
            ['status' => 0, 'message' => $message] + ($data ? ['data' => $data, 'duplicate' => $status === 409] : []),
            $status
        );
        $pdfService = app(CurriculumPdfPipelineService::class);
        if (!$pdfService->hasPipelineColumns()) {
            return $refuse('Textbook extraction is not available yet: the database update for it has not been applied.', 503);
        }

        $name = (string) $file->getClientOriginalName();
        $isPdf = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'pdf'
            && in_array((string) $file->getMimeType(), ['application/pdf', 'application/x-pdf'], true);
        if (!$isPdf) {
            return $refuse('A textbook must be a PDF file.');
        }

        $sha = hash_file('sha256', $file->getRealPath());
        $isCurriculumFile = DocumentMaster::where('sub_institute_id', $ctx['sub_institute_id'])->curriculumOnly()
            ->where('checksum_sha256', $sha)->exists();
        if ($isCurriculumFile) {
            return $refuse('This file is a curriculum PDF, not a textbook. Choose the textbook PDF.');
        }

        $same = DB::table('document_pdf_extractions as e')
            ->join('document_master as d', 'd.id', '=', 'e.document_id')
            ->where('e.pipeline', 'textbook')->whereNull('e.parent_document_id')
            ->where('d.sub_institute_id', $ctx['sub_institute_id'])
            ->where('d.checksum_sha256', $sha)->whereNull('d.deleted_at')->orderBy('d.id')->first(['d.id', 'd.title']);
        if ($same) {
            return $refuse('This textbook is already in your library as "' . $same->title . '".', 409, ['duplicate_of' => (int) $same->id]);
        }

        $tenant = (int) $ctx['sub_institute_id'];
        $target = [];
        if ($request->filled('standard_id')) {
            $std = DB::table('standard')->where('sub_institute_id', $tenant)->where('id', (int) $request->input('standard_id'))->first(['id', 'name']);
            if (!$std) {
                return $refuse('The chosen standard does not belong to this school.');
            }
            $target['standard_id'] = (int) $std->id;
            $target['standard_name'] = trim((string) $std->name);
        }
        if ($request->filled('subject_id')) {
            if (empty($target['standard_id'])) {
                return $refuse('Choose a standard before selecting a subject.');
            }
            $sub = DB::table('sub_std_map as m')
                ->join('subject as s', 's.id', '=', 'm.subject_id')
                ->where('m.standard_id', (int) $target['standard_id'])
                ->where('m.status', 1)->whereNull('m.deleted_at')
                ->where('s.sub_institute_id', $tenant)->where('s.id', (int) $request->input('subject_id'))
                ->first(['s.id', 's.subject_name', 'm.display_name']);
            if (!$sub) {
                return $refuse('The chosen subject is not mapped to this standard.');
            }
            $target['subject_id'] = (int) $sub->id;
            $target['subject_name'] = trim((string) ($sub->display_name ?: $sub->subject_name));
        }
        if ($request->filled('single_chapter_id')) {
            if (empty($target['standard_id']) || empty($target['subject_id'])) {
                return $refuse('Choose a standard and subject before selecting an existing chapter.');
            }
            $chapterExists = DB::table('chapter_master')
                ->where('id', (int) $request->input('single_chapter_id'))
                ->where('sub_institute_id', $tenant)
                ->where('standard_id', (int) $target['standard_id'])
                ->where('subject_id', (int) $target['subject_id'])
                ->exists();
            if (!$chapterExists) {
                return $refuse('The chosen chapter does not belong to this standard and subject.');
            }
        }
        if ($request->filled('syear')) {
            $target['syear'] = (int) $request->input('syear');
        }

        return $target !== [] ? $target : null;
    }

    /**
     * GET /api/v1/documents/{id} - View document details
     */
    public function show($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found or access denied.'], 404);
        }

        DocumentAuditService::log($document, 'view', $ctx['user']->id);

        return response()->json([
            'status' => 1,
            'data' => new DocumentResource($document),
        ]);
    }

    /**
     * PATCH /api/v1/documents/{id} - Edit metadata and permissions
     */
    public function update($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found or access denied.'], 404);
        }

        // Policy check
        if (!app(\App\Policies\DocumentPolicy::class)->update($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to edit this document.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'declared_type' => 'nullable|in:curriculum,general,textbook',
            'visibility' => 'nullable|in:private,department,organization',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $fields = $request->only([
            'title', 'document_type', 'category', 'department_id',
            'subject', 'document_date', 'academic_year', 'organization',
            'project', 'lifecycle_status', 'summary', 'visibility', 'permissions'
        ]);
        if ($request->has('declared_type') && \Illuminate\Support\Facades\Schema::hasColumn('document_master', 'declared_type')) {
            $fields['declared_type'] = $request->input('declared_type');
        }

        $before = $document->only(array_keys($fields));
        $shouldQueueCurriculumExtraction = false;
        $pdfService = app(CurriculumPdfPipelineService::class);

        DB::beginTransaction();
        try {
            $document->fill($fields);

            if ($request->has('visibility') || $request->has('permissions') || $request->has('department_id')) {
                $document->recomputeViewPrincipals();
            }

            if (in_array($request->input('declared_type'), ['curriculum', 'textbook'], true) && $pdfService->shouldUsePdfEngine($document)) {
                $alreadyDoneTextbook = $request->input('declared_type') === 'textbook'
                    && DocumentPdfExtraction::where('document_id', $document->id)->where('pipeline', 'textbook')->exists();
                if (!$alreadyDoneTextbook && ($request->input('declared_type') === 'textbook' || !$pdfService->isAlreadyCompleted($document))) {
                    $hasActive = $pdfService->hasExtractionsTable() && DocumentPdfExtraction::where('document_id', $document->id)
                        ->where('version_number', max(1, (int) ($document->current_version ?: 1)))
                        ->where('active_lock', 1)
                        ->exists();
                    if (!$hasActive) {
                        $document->processing_status = 'pending';
                        $document->processing_error = null;
                        $extra = $request->input('declared_type') === 'textbook'
                            ? ['pipeline' => 'textbook', 'parent_document_id' => null]
                            : [];
                        $pdfService->ensureQueuedRecord($document, (int) $ctx['user']->id, 'manual_override', $extra);
                        $shouldQueueCurriculumExtraction = true;
                    }
                }
            }

            $document->save();

            DocumentAuditService::log($document, 'edit_metadata', $ctx['user']->id, [
                'before' => $before,
                'after' => $fields,
            ]);

            DB::commit();

            if ($shouldQueueCurriculumExtraction) {
                ProcessDocumentPipelineJob::dispatch($document->id, $ctx['user']->id);
            }

            return response()->json([
                'status' => 1,
                'message' => 'Document updated successfully.',
                'data' => new DocumentResource($document->fresh()),
            ]);
        } catch (Throwable $e) {
            DB::rollBack();
            return response()->json(['status' => 0, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /api/v1/documents/{id}/confirm - Confirm review and approve publication
     */
    public function confirm($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        // Apply any reviewed edits sent along
        if ($request->has('title')) $document->title = $request->input('title');
        if ($request->has('document_type')) $document->document_type = $request->input('document_type');
        if ($request->has('department_id')) $document->department_id = $request->input('department_id');
        if ($request->has('academic_year')) $document->academic_year = $request->input('academic_year');
        if ($request->has('summary')) $document->summary = $request->input('summary');
        if ($request->has('tags') && is_array($request->input('tags'))) {
            $document->syncTags($request->input('tags'));
        }

        $document->processing_status = 'done';
        $document->recomputeViewPrincipals();
        $document->save();

        DocumentAuditService::log($document, 'review_confirmed', $ctx['user']->id);

        return response()->json([
            'status' => 1,
            'message' => 'Document confirmed and published to search.',
            'data' => new DocumentResource($document),
        ]);
    }

    /**
     * POST /api/v1/documents/{id}/tags - Add or edit tags
     */
    public function updateTags($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        $tags = $request->input('tags', []);
        DB::beginTransaction();
        try {
            $document->syncTags($tags);
            $document->save();

            DocumentAuditService::log($document, 'tags_updated', $ctx['user']->id, ['tags' => $tags]);
            DB::commit();

            return response()->json([
                'status' => 1,
                'message' => 'Tags updated successfully.',
                'tags' => $document->tags,
            ]);
        } catch (Throwable $e) {
            DB::rollBack();
            return response()->json(['status' => 0, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /api/v1/documents/{id}/preview - Generate signed temporary URL for preview
     */
    public function preview($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        // Preview target: preview_path if generated, otherwise storage_path
        $targetPath = $document->preview_path ?: $document->storage_path;
        $url = $this->storage->getTemporaryUrl($targetPath, 20);

        DocumentAuditService::log($document, 'preview', $ctx['user']->id);

        return response()->json([
            'status' => 1,
            'preview_url' => $url,
            'mime_type' => $document->mime_type,
        ]);
    }

    /**
     * GET /api/v1/documents/{id}/download - Download file securely
     */
    public function download($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        if (!app(\App\Policies\DocumentPolicy::class)->download($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to download this document.'], 403);
        }

        DocumentAuditService::log($document, 'download', $ctx['user']->id);

        $url = $this->storage->getTemporaryUrl($document->storage_path, 15);
        return response()->json([
            'status' => 1,
            'download_url' => $url,
            'file_name' => $document->original_file_name,
        ]);
    }

    /**
     * POST /api/v1/documents/{id}/versions - Upload a new version
     */
    public function addVersion($id, Request $request)
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|max:' . config('idms.max_upload_size_kb', 51200),
            'change_note' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        $stored = $this->storage->storeUpload($request->file('file'));
        $newVersionNumber = $document->current_version + 1;

        DB::beginTransaction();
        try {
            $document->current_version = $newVersionNumber;
            $document->storage_path = $stored['storage_path'];
            $document->checksum_sha256 = $stored['checksum_sha256'];
            $document->size = $stored['size'];
            $document->mime_type = $stored['mime_type'];
            $document->original_file_name = $stored['original_file_name'];
            $document->processing_status = 'pending';
            $document->processing_error = null;
            $document->save();

            $pdfService = app(CurriculumPdfPipelineService::class);
            $prevExtraction = \App\Models\Documents\DocumentPdfExtraction::where('document_id', $document->id)->orderByDesc('id')->first();
            $versionExtra = [];
            if ($pdfService->isTextbookDocument($document)) {
                $versionExtra['pipeline'] = 'textbook';
                $versionExtra['parent_document_id'] = $prevExtraction?->parent_document_id;
                $versionExtra['single_chapter_id'] = $prevExtraction?->single_chapter_id;
                if (is_array($prevExtraction?->textbook_summary['target'] ?? null)) {
                    $versionExtra['textbook_summary'] = ['target' => $prevExtraction->textbook_summary['target']];
                }
            }
            $extraction = $pdfService->shouldUsePdfEngine($document)
                ? $pdfService->ensureQueuedRecord($document, (int) $ctx['user']->id, 'explicit', $versionExtra)
                : null;

            DocumentAuditService::logVersion(
                $document,
                $newVersionNumber,
                $stored['storage_path'],
                $stored['checksum_sha256'],
                $stored['size'],
                $request->input('change_note', 'Version ' . $newVersionNumber),
                $ctx['user']->id
            );

            DB::commit();

            ProcessDocumentPipelineJob::dispatch($document->id, $ctx['user']->id);

            return response()->json([
                'status' => 1,
                'message' => 'Version uploaded successfully.',
                'current_version' => $newVersionNumber,
                'data' => new DocumentResource($document),
                'pdf_extraction' => $extraction?->toApiSummary(),
            ]);
        } catch (Throwable $e) {
            DB::rollBack();
            return response()->json(['status' => 0, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /api/v1/documents/{id}/versions - List all versions
     */
    public function getVersions($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        $versions = DocumentHistory::where('document_id', $document->id)
            ->where('entry_type', 'version')
            ->orderBy('version_number', 'desc')
            ->get();

        return response()->json([
            'status' => 1,
            'versions' => $versions,
        ]);
    }

    /**
     * POST /api/v1/documents/{id}/versions/{versionNumber}/restore - Restore a version
     */
    public function restoreVersion($id, $versionNumber, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        $targetVersion = DocumentHistory::where('document_id', $document->id)
            ->where('entry_type', 'version')
            ->where('version_number', $versionNumber)
            ->first();

        if (!$targetVersion) {
            return response()->json(['status' => 0, 'message' => 'Version not found.'], 404);
        }

        $restoredVersionNumber = $document->current_version + 1;

        DB::beginTransaction();
        try {
            $document->current_version = $restoredVersionNumber;
            $document->storage_path = $targetVersion->storage_path;
            $document->checksum_sha256 = $targetVersion->checksum_sha256;
            $document->size = $targetVersion->size;
            $document->save();

            DocumentAuditService::logVersion(
                $document,
                $restoredVersionNumber,
                $targetVersion->storage_path,
                $targetVersion->checksum_sha256,
                $targetVersion->size,
                "Restored from version {$versionNumber}",
                $ctx['user']->id
            );

            DocumentAuditService::log($document, 'version_restored', $ctx['user']->id, [
                'restored_from' => $versionNumber,
                'new_version' => $restoredVersionNumber,
            ]);

            DB::commit();

            return response()->json([
                'status' => 1,
                'message' => "Version {$versionNumber} restored as Version {$restoredVersionNumber}.",
                'current_version' => $restoredVersionNumber,
            ]);
        } catch (Throwable $e) {
            DB::rollBack();
            return response()->json(['status' => 0, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /api/v1/documents/{id}/related - Find related documents by shared tags & subject
     */
    public function related($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        $query = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])
            ->where('id', '!=', $document->id)
            ->where('processing_status', 'done');

        if (!empty($document->tag_names)) {
            $jsonTags = json_encode($document->tag_names);
            $query->whereRaw('JSON_OVERLAPS(tag_names, ?)', [$jsonTags]);
        } elseif ($document->department_id) {
            $query->where('department_id', $document->department_id);
        }

        $related = $query->limit(6)->get();

        return response()->json([
            'status' => 1,
            'related' => DocumentResource::collection($related),
        ]);
    }

    /**
     * DELETE /api/v1/documents/{id} - Soft delete document
     */
    public function destroy($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found.'], 404);
        }

        if (!app(\App\Policies\DocumentPolicy::class)->delete($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to delete this document.'], 403);
        }

        DocumentAuditService::log($document, 'delete', $ctx['user']->id);
        $document->delete();

        return response()->json([
            'status' => 1,
            'message' => 'Document moved to trash.',
        ]);
    }

    /**
     * GET /api/v1/trash/documents - Documents deleted within the retention window
     */
    public function trash(Request $request)
    {
        $ctx = $this->getContext($request);
        $days = (int) config('idms.trash_retention_days', 30);

        $docs = DocumentMaster::onlyTrashed()
            ->visibleTo($ctx['user'], $ctx['sub_institute_id'])
            ->where('document_master.deleted_at', '>=', now()->subDays($days))
            ->orderByDesc('document_master.deleted_at')
            ->limit(200)
            ->get()
            ->filter(fn ($d) => app(\App\Policies\DocumentPolicy::class)->delete($ctx['user'], $d))
            ->values();

        return response()->json([
            'status' => 1,
            'retention_days' => $days,
            'data' => DocumentResource::collection($docs),
        ]);
    }

    /**
     * POST /api/v1/trash/documents/{id}/restore
     */
    public function restore($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::onlyTrashed()->visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found in trash.'], 404);
        }
        if (!app(\App\Policies\DocumentPolicy::class)->delete($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to restore this document.'], 403);
        }

        $days = (int) config('idms.trash_retention_days', 30);
        if ($document->deleted_at && $document->deleted_at->lt(now()->subDays($days))) {
            return response()->json(['status' => 0, 'message' => "This document was deleted more than {$days} days ago and can no longer be restored."], 410);
        }

        $document->restore();
        DocumentAuditService::log($document, 'restore', $ctx['user']->id);

        return response()->json(['status' => 1, 'message' => 'Document restored.', 'data' => new DocumentResource($document)]);
    }

    /**
     * DELETE /api/v1/trash/documents/{id} - Delete forever (only from trash)
     */
    public function purge($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::onlyTrashed()->visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found in trash.'], 404);
        }
        if (!app(\App\Policies\DocumentPolicy::class)->delete($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to delete this document.'], 403);
        }

        $this->storage->deleteAllFiles($document);
        $document->forceDelete();

        return response()->json(['status' => 1, 'message' => 'Document deleted forever.']);
    }

    /**
     * POST /api/v1/search/parse - Natural Language Query parser
     */
    public function parseSearch(Request $request)
    {
        $ctx = $this->getContext($request);
        $q = (string) $request->input('query', '');

        $result = $this->searchParser->parse($q, $ctx['sub_institute_id']);

        return response()->json([
            'status' => 1,
            'data' => $result,
        ]);
    }

    /**
     * GET /api/v1/browse/tree - Virtual directory tree
     */
    public function tree(Request $request)
    {
        $ctx = $this->getContext($request);
        $tree = $this->browseService->getTree($ctx['user'], $ctx['sub_institute_id']);

        return response()->json([
            'status' => 1,
            'data' => $tree,
        ]);
    }

    /**
     * GET /api/v1/tags - Tag cloud
     */
    public function tags(Request $request)
    {
        $ctx = $this->getContext($request);
        $tags = $this->browseService->getTagCloud($ctx['user'], $ctx['sub_institute_id']);

        return response()->json([
            'status' => 1,
            'data' => $tags,
        ]);
    }

    /**
     * GET /api/v1/audit - Global or document audit trail
     */
    public function audit(Request $request)
    {
        $ctx = $this->getContext($request);

        $query = DocumentHistory::with(['document', 'user'])
            ->orderBy('created_at', 'desc');

        $query->whereHas('document', function ($q) use ($ctx) {
            $q->where('sub_institute_id', $ctx['sub_institute_id']);
        });

        if ($request->has('document_id')) {
            $query->where('document_id', $request->input('document_id'));
        }
        if ($request->has('action')) {
            $query->where('action', $request->input('action'));
        }

        $logs = $query->paginate(30);

        return response()->json([
            'status' => 1,
            'data' => $logs->items(),
            'pagination' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    /**
     * GET /api/v1/documents/extractions/status?ids=1,2,3 - Batch extraction progress polling
     */
    public function extractionStatusBatch(Request $request)
    {
        $ctx = $this->getContext($request);
        $rawIds = $request->input('ids', '');
        $ids = is_array($rawIds) ? $rawIds : explode(',', (string) $rawIds);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($v) => $v > 0)));
        $ids = array_slice($ids, 0, 100);

        if ($ids === []) {
            return response()->json(['status' => 1, 'data' => (object) []]);
        }

        $docs = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])
            ->whereIn('document_master.id', $ids)
            ->get();

        $pdfService = app(CurriculumPdfPipelineService::class);
        $batch = $pdfService->latestBatchForDocuments($docs);

        $out = [];
        foreach ($docs as $doc) {
            $ext = $batch[(int) $doc->id] ?? null;
            $out[(string) $doc->id] = [
                'id' => (int) $doc->id,
                'current_version' => (int) $doc->current_version,
                'document_type' => $doc->document_type,
                'declared_type' => $doc->declared_type ?? null,
                'processing_status' => $doc->processing_status,
                'processing_error' => $doc->processing_error,
                'warnings' => $doc->warnings ?: [],
                'pdf_extraction' => $ext?->toApiSummary(),
            ];
        }

        return response()->json(['status' => 1, 'data' => $out]);
    }

    /**
     * GET /api/v1/documents/{id}/extraction - Raw extraction preview (tenant & policy scoped)
     */
    public function showExtraction($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found or access denied.'], 404);
        }
        if (!app(\App\Policies\DocumentPolicy::class)->view($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to view this extraction.'], 403);
        }

        $version = $request->filled('version') ? max(1, (int) $request->input('version')) : null;
        try {
            $preview = app(CurriculumPdfPipelineService::class)->buildRawPreview($document, $this->storage, $version);
        } catch (PdfEngineException $e) {
            $status = $e->errorCode === 'artifact_not_found' ? 404 : 422;

            return response()->json(['status' => 0, 'message' => $e->safeMessage, 'error_code' => $e->errorCode], $status);
        }

        DocumentAuditService::log($document, 'view_extraction', (int) $ctx['user']->id, [
            'version' => $preview['version_number'],
        ]);

        return response()->json(['status' => 1, 'data' => $preview]);
    }

    /**
     * POST /api/v1/documents/{id}/extraction/cancel - Request durable cancellation
     */
    public function cancelExtraction($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found or access denied.'], 404);
        }
        if (!app(\App\Policies\DocumentPolicy::class)->update($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to cancel extraction for this document.'], 403);
        }

        $version = max(1, (int) ($document->current_version ?: 1));
        $row = app(CurriculumPdfPipelineService::class)->requestCancel($document->id, $version, (int) $ctx['user']->id);

        DocumentAuditService::log($document, 'extraction_cancel_requested', (int) $ctx['user']->id, [
            'version' => $version,
            'job_uuid' => $row?->job_uuid,
            'status' => $row?->status,
        ]);

        return response()->json([
            'status' => 1,
            'message' => $row?->status === 'cancelled'
                ? 'Queued extraction was cancelled.'
                : 'Cancellation requested; active extraction will stop shortly.',
            'data' => $row?->toApiSummary(),
        ]);
    }

    /**
     * POST /api/v1/documents/{id}/extraction/retry - Trigger a bounded isolated retry
     */
    public function retryExtraction($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found or access denied.'], 404);
        }
        if (!app(\App\Policies\DocumentPolicy::class)->update($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to retry extraction for this document.'], 403);
        }

        $pdfService = app(CurriculumPdfPipelineService::class);
        if (!$pdfService->shouldUsePdfEngine($document)) {
            return response()->json([
                'status' => 0,
                'message' => 'Only curriculum or textbook PDF documents support PDF engine extraction retry.',
            ], 422);
        }

        try {
            $row = $pdfService->prepareRetry($document, (int) $ctx['user']->id);
        } catch (PdfEngineException $e) {
            return response()->json([
                'status' => 0,
                'message' => $e->safeMessage,
                'error_code' => $e->errorCode,
            ], $e->errorCode === 'job_already_running' ? 409 : 422);
        }

        ProcessDocumentPipelineJob::dispatch($document->id, $ctx['user']->id);

        DocumentAuditService::log($document, 'extraction_retried', (int) $ctx['user']->id, [
            'version' => $row->version_number,
            'job_uuid' => $row->job_uuid,
        ]);

        return response()->json([
            'status' => 1,
            'message' => 'Extraction retry queued.',
            'data' => $row->toApiSummary(),
        ]);
    }

    /**
     * GET /api/v1/documents/curriculum - the Curriculum tab: curriculum documents with extraction and storage counts.
     */
    public function curriculumIndex(Request $request)
    {
        $ctx = $this->getContext($request);
        $service = app(CurriculumStructureService::class);
        $pdf = app(CurriculumPdfPipelineService::class);

        $docs = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])
            ->curriculumOnly()
            ->orderByDesc('document_master.id')
            ->limit(200)
            ->get();
        $batch = $pdf->latestBatchForDocuments($docs);

        $rows = [];
        foreach ($docs as $doc) {
            $rec = $batch[(int) $doc->id] ?? null;
            $sum = is_array($rec?->curriculum_summary) ? $rec->curriculum_summary : [];
            $rows[] = [
                'id' => (int) $doc->id,
                'title' => $doc->title,
                'file_name' => $doc->original_file_name,
                'size' => (int) $doc->size,
                'uploaded_at' => $doc->created_at?->toIso8601String(),
                'academic_year' => $doc->academic_year ?: ($sum['academic_year'] ?? null),
                'standard' => $sum['target']['standard_name'] ?? ($sum['standard_number'] ?? null),
                'subject' => $sum['target']['subject_name'] ?? ($sum['subject_hint'] ?? null),
                'processing_status' => $doc->processing_status,
                'processing_error' => $doc->processing_error,
                'stage' => CurriculumStructureService::uiStage($rec, (string) $doc->processing_status),
                'curriculum_status' => $rec?->curriculum_status,
                'extraction' => $rec?->toApiSummary(),
                'chapters' => [
                    'detected' => $sum['detected'] ?? null,
                    'matched' => $sum['matched'] ?? null,
                    'stored' => $sum['stored'] ?? null,
                    'pending' => $sum['pending'] ?? null,
                    'failed' => $sum['failed'] ?? null,
                ],
                'textbook' => $sum['textbook']['status'] ?? null,
                'error' => $sum['error'] ?? $rec?->failure_reason ?? $doc->processing_error,
                'duplicate_of' => $this->duplicateOf($doc),
            ];
        }

        return response()->json(['status' => 1, 'data' => $rows, 'migration_pending' => !$pdf->hasExtractionsTable()]);
    }

    /** Oldest other live document with the same file contents in the same school and type. */
    private function duplicateOf(DocumentMaster $doc): ?int
    {
        $id = DB::table('document_master')->where('sub_institute_id', $doc->sub_institute_id)
            ->where('checksum_sha256', $doc->checksum_sha256)->where('declared_type', $doc->declared_type)
            ->whereNull('deleted_at')->orderBy('id')->value('id');

        return $id && (int) $id !== (int) $doc->id ? (int) $id : null;
    }

    private function curriculumOverrides(Request $request): array
    {
        return array_filter([
            'standard_id' => $request->integer('standard_id') ?: null,
            'subject_id' => $request->integer('subject_id') ?: null,
            'syear' => $request->integer('syear') ?: null,
            'curriculum_id' => $request->integer('curriculum_id') ?: null,
            'align_subject' => $request->boolean('align_subject') ?: null,
            'merge_topics' => $request->boolean('merge_topics') ?: null,
            'fill_existing_chapter_outcomes' => $request->boolean('fill_existing_chapter_outcomes') ?: null,
            'accept_gaps' => $request->boolean('accept_gaps') ?: null,
        ], fn ($v) => $v !== null);
    }

    /**
     * GET /api/v1/documents/{id}/curriculum - chapters read from the PDF and what approval would do (nothing is written).
     */
    public function showCurriculum($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);
        if (!$document || !app(\App\Policies\DocumentPolicy::class)->view($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Document not found or access denied.'], 404);
        }
        try {
            $data = app(CurriculumStructureService::class)->preview($document, $this->storage, $this->curriculumOverrides($request), (int) $ctx['user']->id);
        } catch (CurriculumStoreException $e) {
            return response()->json(['status' => 0, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => 1, 'data' => $data]);
    }

    /**
     * POST /api/v1/documents/{id}/curriculum/approve - store the reviewed chapters; all or nothing, safe to repeat.
     */
    public function approveCurriculum($id, Request $request)
    {
        $ctx = $this->getContext($request);
        $document = DocumentMaster::visibleTo($ctx['user'], $ctx['sub_institute_id'])->find($id);
        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found or access denied.'], 404);
        }
        if (!app(\App\Policies\DocumentPolicy::class)->update($ctx['user'], $document)) {
            return response()->json(['status' => 0, 'message' => 'Unauthorized to approve this curriculum.'], 403);
        }
        try {
            $summary = app(CurriculumStructureService::class)->approve($document, $this->storage, $this->curriculumOverrides($request), (int) $ctx['user']->id);
        } catch (CurriculumStoreException $e) {
            return response()->json(['status' => 0, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => 1, 'message' => 'Curriculum stored.', 'data' => $summary]);
    }
}
