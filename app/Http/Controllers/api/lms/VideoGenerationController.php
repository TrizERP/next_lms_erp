<?php

namespace App\Http\Controllers\api\lms;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateVideoPlanJob;
use App\Jobs\RenderVideoJob;
use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use App\Services\VideoGeneration\EngineReadiness;
use App\Services\VideoGeneration\PlanCompleter;
use App\Services\VideoGeneration\PlanValidator;
use App\Services\VideoGeneration\ByteRange;
use App\Services\VideoGeneration\VideoStore;
use App\Services\VideoGeneration\VisualEngineV2;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use RuntimeException;
use Throwable;

/**
 * Teacher Workspace > Video Generation. A project walks plan -> teacher approves -> render -> teacher previews -> publish.
 *
 * The school and the user come from the verified session, never from the request. Every project is looked up WITH the school, so a
 * project of another school reads as "not found". Nothing reaches Classroom Resources until the teacher presses Publish.
 */
class VideoGenerationController extends Controller
{
    public function __construct(private SourceLoader $loader)
    {
    }

    /** GET lms/video-generation/history?chapter_id= */
    public function history(Request $request): JsonResponse
    {
        $data = $request->validate(['chapter_id' => 'required|integer|min:1']);
        if ($off = $this->disabled()) {
            return $off;
        }
        $tenant = $this->tenant($request);
        if ($tenant <= 0) {
            return $this->fail('No school in this session.', 403);
        }
        $projects = VideoProject::where('sub_institute_id', $tenant)->where('chapter_id', (int) $data['chapter_id'])
            ->orderByDesc('version_number')->limit(30)->get()->map->toSummary()->all();

        return response()->json(['status_code' => 1, 'data' => $projects, 'render_available' => app(EngineReadiness::class)->ok() && app(\App\Services\VideoGeneration\StorageReadiness::class)->ok(), 'storage_problems' => app(\App\Services\VideoGeneration\StorageReadiness::class)->check()['problems'], 'cinematic_3d_enabled' => (bool) config('video_generation.cinematic_3d.enabled'), 'visual_engine_v2' => VisualEngineV2::enabled() ? array_keys((array) config('video_generation.visual_engine_v2.styles', [])) : [], 'render_problems' => array_values(array_merge(app(\App\Services\VideoGeneration\StorageReadiness::class)->check()['problems'], app(EngineReadiness::class)->check()['problems'])), 'key_configured' => PlanCompleter::configured($tenant), 'plan_key_name' => PlanCompleter::keyName(), 'voices' => array_map(fn ($v) => $v['label'], (new \App\Services\VideoGeneration\LocalVoice())->voices()), 'voice_engine_ready' => (bool) (app(EngineReadiness::class)->check()['voice']['ok'] ?? false)]);
    }

    /** GET lms/video-generation/projects/{id} - the project with its plan (and, when a video exists, signed links to play it). */
    public function show(Request $request, int $id): JsonResponse
    {
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }

        return response()->json(['status_code' => 1, 'data' => $project->toSummary() + ['plan' => $project->plan, 'media' => $this->mediaLinks($project)]]);
    }

    /** POST lms/video-generation/generate-plan {chapter_id, config} */
    public function generatePlan(Request $request): JsonResponse
    {
        $data = $request->validate(['chapter_id' => 'required|integer|min:1'] + $this->configRules());
        if ($off = $this->disabled()) {
            return $off;
        }
        $tenant = $this->tenant($request);
        if ($tenant <= 0) {
            return $this->fail('No school in this session.', 403);
        }
        if (!PlanCompleter::configured($tenant)) {
            return $this->fail('No Gemini credential is configured for ' . PlanCompleter::keyName() . '.', 503);
        }
        $chapter = $tenant > 0 ? $this->loader->chapter((int) $data['chapter_id'], $tenant) : null;
        if ($chapter === null) {
            return $this->fail('Chapter not found.', 404);
        }
        // One generation at a time per chapter: a second press while one runs is the same work, not a second bill.
        $active = VideoProject::where('sub_institute_id', $tenant)->where('chapter_id', $chapter['id'])->whereIn('status', VideoProject::ACTIVE)->exists();
        if ($active) {
            return $this->fail('A video for this chapter is already being generated.', 409);
        }

        $version = (int) VideoProject::withTrashed()->where('sub_institute_id', $tenant)->where('chapter_id', $chapter['id'])->max('version_number') + 1;
        $project = VideoProject::create([
            'sub_institute_id' => $tenant,
            'chapter_id' => (int) $chapter['id'],
            'created_by' => (int) $request->session()->get('user_id') ?: null,
            'version_number' => $version,
            'title' => mb_substr((string) $chapter['chapter_name'], 0, 255),
            'status' => 'plan_queued',
            'config' => $this->config($data['config']),
            'progress_percent' => 3,
            'progress_stage' => 'Queued',
        ]);
        GenerateVideoPlanJob::dispatch($project->id);

        return response()->json(['status_code' => 1, 'data' => $project->fresh()->toSummary()], 202);
    }

    /** POST lms/video-generation/projects/{id}/plan {plan: {title, scenes:[{id,title,narration,key_points}]}} - the teacher's edits, before approving. */
    public function updatePlan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'plan.title' => 'required|string|max:200',
            'plan.scenes' => 'required|array|min:1|max:' . (int) config('video_generation.max_scenes', 40),
            'plan.scenes.*.id' => 'required|string|max:16',
            'plan.scenes.*.title' => 'required|string|max:120',
            'plan.scenes.*.narration' => 'required|string|min:20|max:2500',
            'plan.scenes.*.key_points' => 'nullable|array|max:5',
            'plan.scenes.*.key_points.*' => 'string|max:80',
        ]);
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }
        if ($project->status !== 'plan_ready') {
            return $this->fail('The plan can only be edited while it is waiting for review.', 409);
        }

        // Only the edited text is taken from the caller; layout, steps and ids stay as the server wrote them.
        $existing = collect((array) ($project->plan['scenes'] ?? []))->keyBy('id');
        $scenes = [];
        foreach ($data['plan']['scenes'] as $s) {
            $base = $existing->get($s['id']);
            if ($base === null) {
                return $this->fail('Unknown scene ' . $s['id'] . '.', 422);
            }
            $narration = \App\Services\VideoGeneration\Narration::clean($s['narration']);
            $scenes[] = array_merge($base, [
                'title' => trim($s['title']),
                'narration' => $narration,
                'key_points' => array_values(array_filter(array_map('trim', (array) ($s['key_points'] ?? [])))),
                'on_screen_text' => array_values(array_filter(array_map('trim', (array) ($s['key_points'] ?? [])))),
            ]);
        }
        // A scene whose narration now differs from the approved one is flagged: the teacher approves the REVISED narration before anything is voiced.
        $revised = \App\Services\VideoGeneration\NarrationRevision::track((array) ($project->plan['scenes'] ?? []), $scenes, (array) ($project->plan['revision']['scenes'] ?? []));
        foreach ($scenes as $i => $sc) {
            $scenes[$i]['narration_revised'] = isset($revised[$sc['id']]);
        }
        // Everything else in the plan (curriculum, level, validation report) stays as generated; only the title and scenes change.
        $plan = \App\Services\VideoGeneration\PlanGenerator::withTimings(array_merge((array) $project->plan, ['title' => trim($data['plan']['title']), 'scenes' => $scenes]));
        if ($revised === []) {
            unset($plan['revision']);
        } else {
            $plan['revision'] = ['scenes' => $revised, 'at' => now()->toIso8601String()];
        }
        // A wrong calculation the teacher has now corrected stops blocking approval; every other blocking error stays until the plan is regenerated.
        if (!empty($plan['validation']['blocking'])) {
            $kept = array_values(array_filter($plan['validation']['blocking'], fn ($i) => ($i['code'] ?? '') !== 'math_error'));
            $plan['validation']['blocking'] = array_merge($kept, app(PlanValidator::class)->mathIssues($scenes));
            $plan['validation']['can_approve'] = $plan['validation']['blocking'] === [];
        }
        $project->forceFill(['plan' => $plan, 'title' => mb_substr($plan['title'], 0, 255), 'scene_count' => count($scenes)])->save();

        return response()->json(['status_code' => 1, 'data' => $project->toSummary() + ['plan' => $project->plan]]);
    }

    /** POST lms/video-generation/projects/{id}/approve-plan */
    public function approvePlan(Request $request, int $id): JsonResponse
    {
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }
        if ($project->status !== 'plan_ready') {
            return $this->fail('Only a plan that is waiting for review can be approved.', 409);
        }
        if ($blocked = $this->visualBlock($project)) {
            return $blocked;
        }
        if ($blocked = $this->criticalBlock($project)) {
            return $blocked;
        }
        $plan = (array) $project->plan;
        if (!empty($plan['revision']['scenes'])) {
            $plan['revision_approved'] = ['scenes' => array_keys($plan['revision']['scenes']), 'at' => now()->toIso8601String()];
            unset($plan['revision']);
            foreach ($plan['scenes'] as $i => $sc) {
                $plan['scenes'][$i]['narration_revised'] = false;
            }
        }
        $project->forceFill(['status' => 'plan_approved', 'plan' => $plan])->save();

        return response()->json(['status_code' => 1, 'data' => $project->toSummary()]);
    }

    /** POST lms/video-generation/projects/{id}/render - starts the render of an approved plan (also the retry after a failed render). */
    public function render(Request $request, int $id): JsonResponse
    {
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }
        $retry = $project->status === 'failed' && in_array($project->failed_stage, ['voice', 'render', 'store'], true);
        if ($project->status !== 'plan_approved' && !$retry) {
            return $this->fail('Approve the plan before generating the video.', 409);
        }
        if ($blocked = $this->visualBlock($project)) {
            return $blocked;
        }
        // Same gate as approval: a plan that still carries unresolved critical errors is never rendered, whatever its status says.
        if ($blocked = $this->criticalBlock($project)) {
            return $blocked;
        }
        // A failed save step keeps the finished MP4 on the server: its retry only saves it, so it needs the database, not the render engine.
        $storeOnly = $project->status === 'failed' && $project->failed_stage === 'store'
            && app(\App\Services\VideoGeneration\DurableVideo::class)->verified($project) !== null;
        if (!$storeOnly) {
            $ready = app(EngineReadiness::class)->check();
            if (!$ready['ok']) {
                return $this->fail('Video rendering is not set up on this server yet: ' . ($ready['problems'][0] ?? 'the video engine is not ready.'), 503);
            }
        }
        $storage = app(\App\Services\VideoGeneration\StorageReadiness::class)->check(true);
        if (!$storage['ok']) {
            return $this->fail($storage['problems'][0], 503);
        }
        $project->forceFill(['status' => 'render_queued', 'progress_percent' => 1, 'progress_stage' => 'Queued', 'error_message' => null, 'failed_stage' => null])->save();
        RenderVideoJob::dispatch($project->id);

        return response()->json(['status_code' => 1, 'data' => $project->fresh()->toSummary()], 202);
    }

    /**
     * POST lms/video-generation/projects/{id}/reopen-plan - takes an approved (or failed-at-voice/render, or finished) project back to review so its narration can be
     * edited. The plan, its scenes and visuals are kept as they are; only the rendered video, its subtitles and a hidden library row are dropped. The voice cache keeps
     * every scene whose words do not change, so the next render speaks only the revised scenes.
     */
    public function reopenPlan(Request $request, int $id): JsonResponse
    {
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }
        $failedLater = $project->status === 'failed' && in_array($project->failed_stage, ['voice', 'render', 'store'], true);
        if (!in_array($project->status, ['plan_approved', 'ready', 'unpublished'], true) && !$failedLater) {
            return $this->fail($project->status === 'published' ? 'Unpublish the video before editing its narration.' : 'This project cannot be reopened now.', 409);
        }
        if ($project->content_master_id) {
            app(\App\Services\VideoGeneration\VideoStore::class)->setVisible($project, false);
        }
        // Reopening drops the video, so a kept copy of it goes too.
        app(\App\Services\VideoGeneration\DurableVideo::class)->discard($project);
        $project->forceFill([
            'status' => 'plan_ready', 'video_path' => null, 'vtt_path' => null, 'srt_path' => null, 'poster_path' => null, 'duration_seconds' => null,
            'content_master_id' => null, 'error_message' => null, 'failed_stage' => null, 'progress_percent' => 100, 'progress_stage' => 'Plan ready for review',
        ])->save();

        return response()->json(['status_code' => 1, 'data' => $project->toSummary() + ['plan' => $project->plan]]);
    }

    /** POST lms/video-generation/projects/{id}/retry-plan - after a failed plan. */
    public function retryPlan(Request $request, int $id): JsonResponse
    {
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }
        if ($project->status !== 'failed' || $project->failed_stage !== 'plan') {
            return $this->fail('Only a failed plan can be tried again.', 409);
        }
        $project->forceFill(['status' => 'plan_queued', 'progress_percent' => 3, 'progress_stage' => 'Queued', 'error_message' => null, 'failed_stage' => null])->save();
        GenerateVideoPlanJob::dispatch($project->id);

        return response()->json(['status_code' => 1, 'data' => $project->fresh()->toSummary()], 202);
    }

    /** POST lms/video-generation/projects/{id}/publish - shows the video already stored in content_master (Classroom Resources). */
    public function publish(Request $request, int $id): JsonResponse
    {
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }
        if (!in_array($project->status, ['ready', 'unpublished'], true) || !$project->content_master_id) {
            return $this->fail('Only a finished, saved video can be published.', 409);
        }
        try {
            app(VideoStore::class)->setVisible($project, true);
        } catch (Throwable $e) {
            \Log::error('Video publish failed', ['project_id' => $project->id, 'error' => $e->getMessage()]);

            return $this->fail('The video could not be published. Please try again.', 500);
        }
        $project->forceFill(['status' => 'published', 'published_at' => now()])->save();

        return response()->json(['status_code' => 1, 'data' => $project->toSummary()]);
    }

    /** POST lms/video-generation/projects/{id}/unpublish - hides the content_master row again (the row, file and project stay). */
    public function unpublish(Request $request, int $id): JsonResponse
    {
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }
        if ($project->status !== 'published' || !$project->content_master_id) {
            return $this->fail('This video is not published.', 409);
        }
        app(VideoStore::class)->setVisible($project, false);
        $project->forceFill(['status' => 'unpublished', 'published_at' => null])->save();

        return response()->json(['status_code' => 1, 'data' => $project->toSummary()]);
    }

    /** POST lms/video-generation/projects/{id}/discard - drops a project that was never published (soft delete; files are removed). */
    public function discard(Request $request, int $id): JsonResponse
    {
        $project = $this->project($request, $id);
        if (!$project) {
            return $this->fail('Video project not found.', 404);
        }
        if ($project->status === 'published' || $project->isActive()) {
            return $this->fail('A published or running video cannot be discarded.', 409);
        }
        try {
            app(VideoStore::class)->removeUnpublished($project);
        } catch (Throwable $e) {
            \Log::error('Video discard failed while removing its content row', ['project_id' => $project->id, 'error' => $e->getMessage()]);

            return $this->fail('The video could not be discarded. Please try again.', 500);
        }
        try {
            Storage::disk((string) config('video_generation.work_disk'))->deleteDirectory(app(\App\Services\VideoGeneration\VideoRenderer::class)->workDir($project));
        } catch (Throwable $e) {
            \Log::warning('Video work files could not be removed during discard', ['project_id' => $project->id, 'error' => $e->getMessage()]);
        }
        $project->delete();

        return response()->json(['status_code' => 1, 'data' => null]);
    }

    /**
     * GET lms/video-generation/media/{id}/{kind}: the file, by a signed, expiring address (a <video> tag cannot send a token).
     * Supports byte ranges, so the player can seek.
     */
    public function contentMasterMedia(Request $request, int $id): Response
    {
        $published = DB::table('content_master')->where('id', $id)->where('source', 'AI Video')
            ->where('file_type', 'mp4')->where('show_hide', 1)->exists();
        if (!$published) {
            return $this->fail('File not found.', 404);
        }

        return $this->videoResponse($request, $id, 'private, no-store');
    }

    public function media(Request $request, int $id, string $kind): Response
    {
        $project = VideoProject::where('id', $id)->where('sub_institute_id', (int) $request->query('t'))->first();
        if ($kind === 'video') {
            $contentExists = $project && $project->content_master_id && DB::table('content_master')
                ->where('id', $project->content_master_id)->where('sub_institute_id', $project->sub_institute_id)
                ->where('source', 'AI Video')->where('file_type', 'mp4')->exists();
            if (!$contentExists) {
                return $this->fail('File not found.', 404);
            }

            return $this->videoResponse($request, (int) $project->content_master_id, 'private, max-age=300', $request->query('d') === '1');
        }

        $column = ['vtt' => 'vtt_path', 'srt' => 'srt_path', 'poster' => 'poster_path'][$kind] ?? null;
        $path = $project && $column ? $project->{$column} : null;
        $disk = Storage::disk((string) config('video_generation.work_disk'));
        if (!$path || !$disk->exists($path)) {
            return $this->fail('File not found.', 404);
        }
        $type = ['vtt' => 'text/vtt; charset=utf-8', 'srt' => 'application/x-subrip; charset=utf-8', 'poster' => 'image/png'][$kind];
        $headers = ['Content-Type' => $type, 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff'];
        if ($kind === 'srt') {
            $headers['Content-Disposition'] = 'attachment; filename="chapter-video-subtitles.srt"';
        }

        return response()->file($disk->path($path), $headers);
    }

    /** @return array<string,string|null> */
    private function mediaLinks(VideoProject $p): array
    {
        $links = ['video' => null, 'download' => null, 'subtitles' => null, 'srt' => null, 'poster' => null];
        if (!$p->content_master_id) {
            return $links;
        }
        $expires = now()->addHours(3);
        $sign = fn (string $kind) => URL::temporarySignedRoute('video-generation.media', $expires, ['id' => $p->id, 'kind' => $kind, 't' => $p->sub_institute_id], absolute: false);
        $links['video'] = $sign('video');
        // Same file as an attachment. "d" is part of the signed address, so a play link cannot be turned into a download link by editing it.
        $links['download'] = URL::temporarySignedRoute('video-generation.media', $expires, ['id' => $p->id, 'kind' => 'video', 't' => $p->sub_institute_id, 'd' => 1], absolute: false);
        $links['subtitles'] = $p->vtt_path ? $sign('vtt') : null;
        $links['srt'] = $p->srt_path ? $sign('srt') : null;
        $links['poster'] = $p->poster_path ? $sign('poster') : null;

        return $links;
    }

    private function videoResponse(Request $request, int $contentId, string $cacheControl, bool $download = false): Response
    {
        $size = (int) (DB::table('content_master')->where('id', $contentId)->value(DB::raw('LENGTH(video_data)')) ?? 0);
        if ($size <= 0) {
            return $this->fail('File not found.', 404);
        }

        $range = ByteRange::parse($request->header('Range'), $size);
        if ($range === false) {
            return response('', 416, [
                'Accept-Ranges' => 'bytes',
                'Content-Range' => 'bytes */' . $size,
                'Cache-Control' => $cacheControl,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        $start = $range['start'] ?? 0;
        $end = $range['end'] ?? ($size - 1);
        $length = $end - $start + 1;
        $status = $range === null ? 200 : 206;
        $headers = [
            'Content-Type' => 'video/mp4',
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => $cacheControl,
            'Content-Disposition' => ($download ? 'attachment' : 'inline') . '; filename="chapter-video.mp4"',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = sprintf('bytes %d-%d/%d', $start, $end, $size);
        }
        $driver = DB::connection()->getDriverName();
        $substring = $driver === 'sqlite' ? 'SUBSTR' : 'SUBSTRING';

        return response()->stream(function () use ($contentId, $start, $end, $substring): void {
            $chunkSize = 1024 * 1024;
            for ($offset = $start; $offset <= $end; $offset += $chunkSize) {
                $length = min($chunkSize, $end - $offset + 1);
                $row = DB::selectOne(
                    "SELECT {$substring}(video_data, ?, ?) AS video_chunk FROM content_master WHERE id = ?",
                    [$offset + 1, $length, $contentId],
                );
                $chunk = $row->video_chunk ?? null;
                if (is_resource($chunk)) {
                    $chunk = stream_get_contents($chunk);
                }
                if (!is_string($chunk)) {
                    throw new RuntimeException('The video could not be read from the content library.');
                }
                echo $chunk;
                flush();
            }
        }, $status, $headers);
    }

    private function project(Request $request, int $id): ?VideoProject
    {
        $tenant = $this->tenant($request);

        return $tenant > 0 && config('video_generation.enabled') ? VideoProject::where('id', $id)->where('sub_institute_id', $tenant)->first() : null;
    }

    /**
     * A plan the generator finished with critical errors still unresolved (a concept taught nowhere, a claim the textbook does not support,
     * a wrong calculation, ...) is shown for review but never approved: the teacher regenerates it. Plans written before this check
     * existed carry no "blocking" list and are not affected.
     */
    private function criticalBlock(VideoProject $project): ?JsonResponse
    {
        $blocking = array_values((array) ($project->plan['validation']['blocking'] ?? []));
        if ($blocking === []) {
            return null;
        }

        return response()->json(['status_code' => 0, 'message' => 'This plan still has ' . count($blocking) . ' problem(s) that must be fixed before approval: ' . ($blocking[0]['message'] ?? 'see the validation report') . ' Edit the narration to fix it, or discard this plan and generate it again.', 'issues' => $blocking], 422);
    }

    /** A plan with a visual the engine cannot draw (or with invalid params) is never approved or rendered; the teacher gets the list. */
    private function visualBlock(VideoProject $project): ?JsonResponse
    {
        $config = (array) $project->config;
        $gate = app(PlanValidator::class)->visuals(array_values((array) ($project->plan['scenes'] ?? [])), VisualEngineV2::active($config) ? VisualEngineV2::modes($config) : null);
        $errors = array_values(array_filter($gate['issues'], fn ($i) => $i['severity'] === 'error'));
        if ($errors === []) {
            return null;
        }

        return response()->json(['status_code' => 0, 'message' => $errors[0]['message'] . (count($errors) > 1 ? ' (and ' . (count($errors) - 1) . ' more)' : ''), 'issues' => $errors], 422);
    }

    private function tenant(Request $request): int
    {
        return (int) $request->session()->get('sub_institute_id');
    }

    private function disabled(): ?JsonResponse
    {
        return config('video_generation.enabled') ? null : $this->fail('Video generation is not enabled.', 403);
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['status_code' => 0, 'message' => $message], $status);
    }

    /** @return list<string> the experimental 3D style is accepted only while its feature flag is on */
    private function visualStyles(): array
    {
        $styles = ['animated_visual_explanation', 'diagram_whiteboard', 'hybrid_2d_3d', 'cinematic_video_explanation'];
        if (config('video_generation.cinematic_3d.enabled')) {
            $styles[] = 'cinematic_3d_experimental';
        }

        return $styles;
    }

    /** @return array<string,mixed> */
    private function configRules(): array
    {
        return [
            'config' => 'required|array',
            'config.videoType' => ['required', Rule::in(['full_chapter', 'concept_deep_dive', 'quick_revision'])],
            'config.language' => ['required', Rule::in(\App\Services\VideoGeneration\LocalVoice::supportedLanguages())],
            'config.durationMode' => ['required', Rule::in(['auto', 'concise', 'standard', 'detailed'])],
            'config.visualStyle' => ['required', Rule::in($this->visualStyles())],
            'config.voice' => ['required', Rule::in(array_keys((new \App\Services\VideoGeneration\LocalVoice())->voices()))],
            'config.narrationTone' => ['required', Rule::in(['dynamic', 'calm_clear', 'storytelling'])],
            'config.subtitlesEnabled' => 'required|boolean',
            'config.realLifeExamplesEnabled' => 'required|boolean',
            // Optional so an older client keeps working; only the v2 planner reads them, and absent means on.
            'config.solvedExamplesEnabled' => 'sometimes|boolean',
            'config.practiceQuestionsEnabled' => 'sometimes|boolean',
            'config.teacherNotes' => 'nullable|string|max:1000',
        ];
    }

    /** @return array<string,mixed> only the known keys, so nothing else is stored */
    private function config(array $c): array
    {
        return [
            'videoType' => $c['videoType'], 'language' => $c['language'], 'durationMode' => $c['durationMode'], 'visualStyle' => $c['visualStyle'],
            'voice' => $c['voice'], 'narrationTone' => $c['narrationTone'], 'subtitlesEnabled' => (bool) $c['subtitlesEnabled'],
            'realLifeExamplesEnabled' => (bool) $c['realLifeExamplesEnabled'], 'teacherNotes' => trim((string) ($c['teacherNotes'] ?? '')),
        ] + (array_key_exists('solvedExamplesEnabled', $c) ? ['solvedExamplesEnabled' => (bool) $c['solvedExamplesEnabled']] : [])
          + (array_key_exists('practiceQuestionsEnabled', $c) ? ['practiceQuestionsEnabled' => (bool) $c['practiceQuestionsEnabled']] : []);
    }
}
