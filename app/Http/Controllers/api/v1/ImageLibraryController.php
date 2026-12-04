<?php

namespace App\Http\Controllers\api\v1;

use App\Http\Controllers\Controller;
use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImageTopicBrief;
use App\Services\ImageLibrary\ImageIngestService;
use App\Services\ImageLibrary\ImagePresenter;
use App\Services\ImageLibrary\ImageReviewService;
use App\Services\ImageLibrary\ImageSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * The Image Library API: search, upload, describe, review.
 *
 * Deliberately NOT part of DocumentController. The Document Library hosts an `Images` tab in the UI, but the pictures have
 * their own tables, storage, search and rules; this controller is the only door to them.
 *
 * AUTH. Mounted under `api.session` + `staff.only` (routes/api.php). Identity and school come only from the verified token
 * (session user_id / sub_institute_id), never from the request, as in DocumentController. Students and parents are refused
 * by `staff.only`: the library is a working tool for teachers, not a student feature.
 *
 * WHO MAY DO WHAT
 *   read      any staff member: the platform's listed pictures plus their own school's.
 *   upload    any staff member, private to their school. Only the platform school (config image_library.platform_tenant)
 *             may add to the shared library.
 *   edit / review / archive   only the school that owns the picture. So the platform school curates the shared library and
 *             a school curates its own uploads; nobody edits another school's pictures.
 */
class ImageLibraryController extends Controller
{
    public function __construct(
        private readonly ImageSearchService $search,
        private readonly ImageIngestService $ingest,
        private readonly ImageReviewService $review,
        private readonly ImagePresenter $presenter,
    ) {
    }

    /** @return array{user_id:int,sub_institute_id:int} */
    private function ctx(): array
    {
        $userId = (int) session()->get('user_id');
        $tenant = (int) session()->get('sub_institute_id');
        if ($userId <= 0 || $tenant <= 0) {
            abort(401, 'Unauthenticated.');
        }

        return ['user_id' => $userId, 'sub_institute_id' => $tenant];
    }

    private function isPlatform(array $ctx): bool
    {
        return $ctx['sub_institute_id'] === (int) config('image_library.platform_tenant', 1);
    }

    private function find(int $id, array $ctx): ?ImageAsset
    {
        return ImageAsset::query()->visibleTo($ctx['sub_institute_id'])->with(['files', 'alignments', 'provenance'])->find($id);
    }

    private function fail(string $message, int $code = 422): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], $code);
    }

    /** GET /api/v1/image-library/assets */
    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx();
        $page = $this->search->search($request->all(), $ctx['sub_institute_id']);

        return response()->json([
            'status' => 1,
            'data' => $this->presenter->cards($page->items(), $ctx['sub_institute_id']),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /** GET /api/v1/image-library/assets/{id} */
    public function show(int $id): JsonResponse
    {
        $ctx = $this->ctx();
        $asset = $this->find($id, $ctx);

        return $asset
            ? response()->json(['status' => 1, 'data' => $this->presenter->detail($asset, $ctx['sub_institute_id'])])
            : $this->fail('Picture not found.', 404);
    }

    /** POST /api/v1/image-library/assets (multipart) */
    public function store(Request $request): JsonResponse
    {
        $ctx = $this->ctx();
        $input = $this->normalised($request);

        $validator = Validator::make($input + $request->allFiles(), [
            'file' => 'required|file|max:' . (int) config('image_library.upload.max_kb', 20480) . '|mimetypes:' . implode(',', (array) config('image_library.upload.mime_types')),
            'title' => 'required|string|max:255',
            'license_code' => 'required|string|max:191',
            'visibility' => 'nullable|in:platform,tenant_private',
            'image_type' => 'nullable|string|max:32',
            'style' => 'nullable|string|max:32',
            'alt_text' => 'nullable|string|max:250',
            'caption' => 'nullable|string|max:255',
            'creator' => 'nullable|string|max:255',
            'source_url' => 'nullable|string|max:2048',
            'alignments' => 'nullable|array|max:20',
            'keywords_en' => 'nullable|array|max:50',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $bytes = (string) file_get_contents($request->file('file')->getRealPath());
        $result = $this->ingest->ingest($bytes, $input + ['source_system' => 'upload'], $ctx);

        if ($result['outcome'] === ImageIngestService::REJECTED) {
            return $this->fail($result['reason'] ?? 'The picture was not accepted.');
        }

        $asset = $result['asset']->load(['files', 'alignments', 'provenance']);
        $created = $result['outcome'] === ImageIngestService::CREATED;

        return response()->json([
            'status' => 1,
            'message' => $created
                ? ($asset->status === ImageAsset::STATUS_QUARANTINE ? 'Uploaded, but held for review: ' . $result['reason'] : 'Picture added.')
                : $result['reason'],
            'duplicate' => !$created,
            'near_duplicates' => $result['near_duplicates'],
            'data' => $this->presenter->detail($asset, $ctx['sub_institute_id']),
        ], $created ? 201 : 200);
    }

    /** PATCH /api/v1/image-library/assets/{id} */
    public function update(int $id, Request $request): JsonResponse
    {
        $ctx = $this->ctx();
        $asset = $this->find($id, $ctx);
        if (!$asset) {
            return $this->fail('Picture not found.', 404);
        }
        if ((int) $asset->sub_institute_id !== $ctx['sub_institute_id']) {
            return $this->fail('Only the school that owns this picture can change it.', 403);
        }

        $input = $this->normalised($request);
        $validator = Validator::make($input, [
            'title' => 'sometimes|required|string|max:255',
            'alt_text' => 'nullable|string|max:250',
            'caption' => 'nullable|string|max:255',
            'image_type' => 'nullable|string|max:32',
            'style' => 'nullable|string|max:32',
            'license_code' => 'sometimes|required|string|max:191',
            'alignments' => 'nullable|array|max:20',
            'keywords_en' => 'nullable|array|max:50',
            'synonyms' => 'nullable|array|max:50',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $this->review->update($asset, $input, $ctx['user_id']);

        return response()->json(['status' => 1, 'data' => $this->presenter->detail($asset->refresh(), $ctx['sub_institute_id'])]);
    }

    /** POST /api/v1/image-library/assets/{id}/review   {action: approve|reject|needs_fix|archive|takedown, note?, map_boundary_verified?} */
    public function reviewAction(int $id, Request $request): JsonResponse
    {
        $ctx = $this->ctx();
        $asset = $this->find($id, $ctx);
        if (!$asset) {
            return $this->fail('Picture not found.', 404);
        }
        if ((int) $asset->sub_institute_id !== $ctx['sub_institute_id']) {
            return $this->fail('Only the school that owns this picture can review it.', 403);
        }

        $validator = Validator::make($request->all(), [
            'action' => 'required|in:approve,reject,needs_fix,archive,takedown',
            'note' => 'nullable|string|max:1000',
            'map_boundary_verified' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $note = $request->input('note');
        try {
            match ($request->input('action')) {
                'approve' => $this->review->approve($asset, $ctx['user_id'], $request->boolean('map_boundary_verified'), $note),
                'reject' => $this->review->reject($asset, $ctx['user_id'], $note),
                'needs_fix' => $this->review->needsFix($asset, $ctx['user_id'], $note),
                'archive' => $this->review->archive($asset, $ctx['user_id'], $note),
                'takedown' => $this->review->takedown($asset, $ctx['user_id'], $note),
            };
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return response()->json(['status' => 1, 'data' => $this->presenter->detail($asset->refresh(), $ctx['sub_institute_id'])]);
    }

    /** DELETE /api/v1/image-library/assets/{id}: archives (the file and its history are kept; a takedown is a review action). */
    public function destroy(int $id): JsonResponse
    {
        $ctx = $this->ctx();
        $asset = $this->find($id, $ctx);
        if (!$asset) {
            return $this->fail('Picture not found.', 404);
        }
        if ((int) $asset->sub_institute_id !== $ctx['sub_institute_id']) {
            return $this->fail('Only the school that owns this picture can remove it.', 403);
        }

        $this->review->archive($asset, $ctx['user_id'], 'Removed from the library.');

        return response()->json(['status' => 1, 'message' => 'Picture removed.']);
    }

    /**
     * GET /api/v1/image-library/facets
     * The vocabulary a filter panel offers, with how many listed pictures each value has, and the caller's own review queue.
     */
    public function facets(): JsonResponse
    {
        $ctx = $this->ctx();
        $tenant = $ctx['sub_institute_id'];
        $listed = fn () => ImageAsset::query()->visibleTo($tenant)->where('status', ImageAsset::STATUS_ACTIVE)->whereNull('canonical_asset_id');

        $byType = $listed()->selectRaw('image_type as k, COUNT(*) as n')->whereNotNull('image_type')->groupBy('image_type')->pluck('n', 'k');
        $byStyle = $listed()->selectRaw('style as k, COUNT(*) as n')->whereNotNull('style')->groupBy('style')->pluck('n', 'k');
        $byTier = $listed()->selectRaw('license_tier as k, COUNT(*) as n')->groupBy('license_tier')->pluck('n', 'k');
        $queue = ImageAsset::query()->where('sub_institute_id', $tenant)->whereIn('status', ['candidate', 'quarantine'])->selectRaw('status as k, COUNT(*) as n')->groupBy('status')->pluck('n', 'k');

        $label = fn (array $defs, $counts) => collect($defs)->map(fn ($d, $key) => [
            'key' => $key, 'label' => is_array($d) ? $d['label'] : $d, 'count' => (int) ($counts[$key] ?? 0),
            'review_required' => is_array($d) ? ($d['review_required'] ?? null) : null, 'definition' => is_array($d) ? ($d['definition'] ?? null) : null,
        ])->values()->all();

        return response()->json(['status' => 1, 'data' => [
            'image_types' => $label((array) config('image_library.image_types'), $byType),
            'styles' => $label((array) config('image_library.styles'), $byStyle),
            'backgrounds' => collect((array) config('image_library.backgrounds'))->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values()->all(),
            'sensitivity_tags' => array_values((array) config('image_library.sensitivity_tags')),
            'license_tiers' => collect($byTier)->map(fn ($n, $k) => ['key' => $k, 'count' => (int) $n])->values()->all(),
            'total_listed' => $listed()->count(),
            'queue' => ['candidate' => (int) ($queue['candidate'] ?? 0), 'quarantine' => (int) ($queue['quarantine'] ?? 0)],
            'can_publish_to_platform' => $this->isPlatform($ctx),
            'include_publisher_textbook' => (bool) config('image_library.include_publisher_textbook', true),
        ]]);
    }

    /**
     * GET /api/v1/image-library/curriculum?scope=platform|mine&standard_id=&subject_id=&chapter_id=
     * Cascading pickers for filters and for aligning an upload: standards, then subjects, chapters and topics under what is chosen.
     */
    public function curriculum(Request $request): JsonResponse
    {
        $ctx = $this->ctx();
        $school = $request->input('scope') === 'mine' ? $ctx['sub_institute_id'] : (int) config('image_library.platform_tenant', 1);
        $standardId = (int) $request->input('standard_id');
        $subjectId = (int) $request->input('subject_id');
        $chapterId = (int) $request->input('chapter_id');

        $standards = DB::table('standard')->where('sub_institute_id', $school)->orderBy('sort_order')->orderBy('id')->get(['id', 'name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => trim((string) $r->name)])->all();

        $subjects = [];
        if ($standardId > 0) {
            $subjects = DB::table('chapter_master as c')->join('subject as s', 's.id', '=', 'c.subject_id')
                ->where('c.sub_institute_id', $school)->where('c.standard_id', $standardId)
                ->select('s.id', 's.subject_name')->distinct()->orderBy('s.subject_name')->get()
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => trim((string) $r->subject_name)])->all();
        }

        $chapters = [];
        if ($standardId > 0 && $subjectId > 0) {
            $chapters = DB::table('chapter_master')->where('sub_institute_id', $school)->where('standard_id', $standardId)->where('subject_id', $subjectId)
                ->orderBy('sort_order')->orderBy('id')->get(['id', 'chapter_name'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => trim((string) $r->chapter_name)])->all();
        }

        $topics = [];
        if ($chapterId > 0) {
            $topics = DB::table('topic_master')->where('chapter_id', $chapterId)->orderBy('topic_sort_order')->orderBy('id')->get(['id', 'name'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => trim((string) $r->name)])->all();
        }

        return response()->json(['status' => 1, 'data' => compact('standards', 'subjects', 'chapters', 'topics')]);
    }

    /** GET /api/v1/image-library/topics: the reviewed keyword list per topic. */
    public function topics(Request $request): JsonResponse
    {
        $this->ctx();
        $query = ImageTopicBrief::query()->where('sub_institute_id', (int) config('image_library.platform_tenant', 1));

        foreach (['standard_id', 'subject_id', 'chapter_id', 'topic_id'] as $column) {
            if ($request->filled($column)) {
                $query->where($column, (int) $request->input($column));
            }
        }
        if ($request->filled('review_status')) {
            $query->where('review_status', $request->input('review_status'));
        }
        if ($request->filled('priority')) {
            $query->where('priority', (int) $request->input('priority'));
        }
        if ($request->filled('q')) {
            $like = '%' . addcslashes(trim((string) $request->input('q')), '%_\\') . '%';
            $query->where(fn ($w) => $w->where('topic_name', 'like', $like)->orWhere('concept_names', 'like', $like)->orWhere('visual_terms', 'like', $like));
        }

        $page = $query->orderBy('subject_id')->orderBy('chapter_id')->orderBy('topic_id')
            ->paginate(max(1, min((int) $request->input('per_page', 50), 200)));

        return response()->json([
            'status' => 1,
            'data' => $page->items(),
            'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** PATCH /api/v1/image-library/topics/{topicId}: edit or approve a keyword brief. Platform school only. */
    public function updateTopic(int $topicId, Request $request): JsonResponse
    {
        $ctx = $this->ctx();
        if (!$this->isPlatform($ctx)) {
            return $this->fail('Only the platform school curates the topic keyword list.', 403);
        }

        $brief = ImageTopicBrief::query()->where('sub_institute_id', $ctx['sub_institute_id'])->where('topic_id', $topicId)->first();
        if (!$brief) {
            return $this->fail('Topic brief not found.', 404);
        }

        $input = $this->normalised($request);
        $validator = Validator::make($input, [
            'visual_terms' => 'sometimes|array|max:12',
            'image_types' => 'sometimes|array|max:8',
            'styles' => 'sometimes|array|max:8',
            'avoid' => 'sometimes|array|max:20',
            'hi_terms' => 'sometimes|array|max:12',
            'gu_terms' => 'sometimes|array|max:12',
            'priority' => 'sometimes|integer|in:1,2,3',
            'review_status' => 'sometimes|in:draft,approved,needs_change',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $types = array_keys((array) config('image_library.image_types'));
        $styles = array_keys((array) config('image_library.styles'));
        $changes = array_intersect_key($input, array_flip(['visual_terms', 'image_types', 'styles', 'avoid', 'hi_terms', 'gu_terms', 'priority', 'review_status']));
        if (isset($changes['image_types'])) {
            $changes['image_types'] = array_values(array_intersect($changes['image_types'], $types));
        }
        if (isset($changes['styles'])) {
            $changes['styles'] = array_values(array_intersect($changes['styles'], $styles));
        }
        if (($changes['review_status'] ?? null) === ImageTopicBrief::REVIEW_APPROVED) {
            $changes['reviewed_by'] = $ctx['user_id'];
            $changes['reviewed_at'] = now();
        }

        $brief->update($changes);

        return response()->json(['status' => 1, 'data' => $brief->refresh()]);
    }

    /**
     * Multipart forms cannot carry arrays or objects, so the UI sends them as JSON strings (or comma lists); decode them once here.
     *
     * @return array<string,mixed>
     */
    private function normalised(Request $request): array
    {
        $input = $request->except(['file']);

        foreach (['alignments', 'depicts', 'keywords_i18n', 'third_party_flags', 'visual_terms', 'image_types', 'styles', 'avoid', 'hi_terms', 'gu_terms', 'keywords_en', 'synonyms', 'sensitivity_tags', 'label_langs'] as $field) {
            if (!array_key_exists($field, $input) || !is_string($input[$field])) {
                continue;
            }
            $raw = trim($input[$field]);
            $decoded = json_decode($raw, true);
            $input[$field] = is_array($decoded)
                ? $decoded
                : array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
        }
        foreach (['has_text', 'map_boundary_verified', 'ai_generated'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $input[$flag] = filter_var($input[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $input;
    }
}
