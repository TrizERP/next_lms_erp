<?php

namespace App\Jobs;

use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use App\Services\VideoGeneration\ChapterBrief;
use App\Services\VideoGeneration\DurableVideo;
use App\Services\VideoGeneration\StorageReadiness;
use App\Services\VideoGeneration\StoreException;
use App\Services\VideoGeneration\VideoRenderer;
use App\Services\VideoGeneration\VoiceException;
use App\Services\VideoGeneration\VideoStore;
use Illuminate\Support\Facades\Storage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Renders an approved plan into the MP4 (speech, frames, ffmpeg). Resumable: a retry reuses every scene clip already built.
 * Ends at `ready` (the teacher previews it) or `failed` with a safe reason; it never publishes.
 */
class RenderVideoJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    // Set from config in the constructor: it must stay above the engine's own timeout (see config/queue.php, ai_video).
    public int $timeout = 8100;
    public int $uniqueFor = 9300;

    public function __construct(public int $projectId)
    {
        $this->timeout = (int) config('video_generation.engine.timeout_seconds', 7200) + 900;
        $this->uniqueFor = $this->timeout + 1200;
        if (config('queue.default') !== 'sync') {
            $this->onConnection((string) config('video_generation.queue_connection'))->onQueue((string) config('video_generation.queue'));
        }
    }

    public function uniqueId(): string
    {
        return 'video-render:' . $this->projectId;
    }

    public function handle(SourceLoader $loader, VideoRenderer $renderer, VideoStore $store, DurableVideo $durable, StorageReadiness $storage): void
    {
        $project = VideoProject::find($this->projectId);
        if (!$project || $project->status !== 'render_queued') {
            return;
        }

        $temporaryVideo = null;
        $legacyVideoPath = $project->video_path;
        $workDisk = Storage::disk((string) config('video_generation.work_disk'));
        try {
            $project->forceFill(['status' => 'rendering', 'progress_percent' => 2, 'progress_stage' => 'Starting', 'error_message' => null, 'failed_stage' => null])->save();
            if (!$store->hasStoredVideo($project)) {
                $chapter = $loader->chapter((int) $project->chapter_id, (int) $project->sub_institute_id);
                // A finished MP4 kept by an earlier attempt that failed while saving: verify it and run the save step alone (no voice, frames or encode).
                $videoFile = $durable->verified($project);
                if ($videoFile === null && $legacyVideoPath && $workDisk->exists($legacyVideoPath)) {
                    $videoFile = $workDisk->path($legacyVideoPath);
                }
                if ($videoFile === null) {
                    // A new render takes about an hour: refuse it now if the database cannot hold the video. Renders already running never reach this line.
                    $ready = $storage->check(true);
                    if (!$ready['ok']) {
                        throw new RuntimeException($ready['problems'][0]);
                    }
                    $source = $chapter ? $loader->load($chapter) : [];
                    // Cinematic 3D only: the chapter brief (concepts from Concept Intelligence) for the 3D compiler and its director.
                    $cinematic = $chapter && VideoRenderer::isCinematic3d((array) $project->config)
                        ? ['brief' => app(ChapterBrief::class)->build($chapter, $source), 'sub_institute_id' => (int) $project->sub_institute_id]
                        : [];
                    $temporaryVideo = $renderer->render($project, [
                        'chapter' => (string) ($chapter['chapter_name'] ?? $project->title),
                        'subject' => (string) ($chapter['subject_name'] ?? ''),
                        'standard' => (string) ($chapter['standard_name'] ?? ''),
                        // The voice slows down for hard concepts: it needs each concept's difficulty (from Concept Intelligence).
                        'source' => $chapter ? ChapterBrief::voiceSource($chapter, $source) : [],
                    ] + $cinematic, function (int $pct, string $stage) use ($project) {
                        $project->forceFill(['progress_percent' => $pct, 'progress_stage' => mb_substr($stage, 0, 120)])->save();
                    });
                    // Keep the finished MP4 (checksummed) in the project folder BEFORE touching the database; the temp file is removed below.
                    $project->forceFill(['progress_percent' => 97, 'progress_stage' => 'Verifying video'])->save();
                    try {
                        $project->forceFill(['video_path' => $durable->preserve($project, $temporaryVideo)])->save();
                    } catch (Throwable $keepFailed) {
                        // The finished MP4 could not be copied (full disk, permissions): never delete it. Its path is logged so an administrator
                        // can store it; Retry also works, since every frame is still kept and only the encode would run again.
                        Log::error('Could not keep the rendered video; the temporary MP4 was left in place', ['project_id' => $project->id, 'file' => $temporaryVideo, 'error' => $keepFailed->getMessage()]);
                        $temporaryVideo = null;

                        // A render-stage failure (not StoreException): no kept MP4 exists, so Retry must go through the engine, which only re-encodes
                        // the saved frames. The "store" stage would promise "no re-rendering" and skip the engine readiness check.
                        throw new RuntimeException('The video was rendered but could not be kept on the server (for example, the disk is full). Nothing was lost: press Try again, which reuses the rendered frames.', 0, $keepFailed);
                    }
                    $videoFile = $durable->absolutePath($project);
                }

                $project->forceFill(['progress_percent' => 98, 'progress_stage' => 'Saving to the content library'])->save();
                $store->store($project, $videoFile);
                // Read back what the database holds before the kept copy is dropped.
                if (!$store->hasStoredVideo($project->fresh())) {
                    throw new StoreException('The video was saved but could not be read back from the content library. The kept copy was not removed; Retry saves it again.');
                }
                $durable->discard($project);
            }
            if ($legacyVideoPath && $workDisk->exists($legacyVideoPath) && $store->hasStoredVideo($project)) {
                if (!$workDisk->delete($legacyVideoPath)) {
                    Log::warning('Could not remove legacy local video after database storage', ['project_id' => $project->id]);
                }
            }

            // The MP4 is in the database now, so the kept frames have done their job. A failed delete is only logged: the 7-day sweep retries it.
            $renderer->purgeFrames($project);

            $project->forceFill(['status' => 'ready', 'progress_percent' => 100, 'progress_stage' => 'Video ready for preview'])->save();
        } catch (Throwable $e) {
            $this->markFailed($e);
        } finally {
            if ($temporaryVideo !== null && is_file($temporaryVideo) && !unlink($temporaryVideo)) {
                Log::warning('Could not remove temporary video after storage', ['project_id' => $project->id]);
            }
        }
    }

    public function failed(Throwable $e): void
    {
        $this->markFailed($e);
    }

    private function markFailed(Throwable $e): void
    {
        Log::error('Video render failed', ['project_id' => $this->projectId, 'error' => $e->getMessage()]);
        VideoProject::whereKey($this->projectId)->update([
            'status' => 'failed',
            // The stage that failed decides where Retry starts: a voice failure retries the voice (the scenes already spoken are cached), a
            // render failure reuses all the audio.
            'failed_stage' => $e instanceof VoiceException ? 'voice' : ($e instanceof StoreException ? 'store' : 'render'),
            'progress_percent' => null,
            'error_message' => $e instanceof RuntimeException ? mb_substr($e->getMessage(), 0, 300) : 'The video could not be rendered. Please try again.',
        ]);
    }
}
