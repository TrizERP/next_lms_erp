<?php

namespace App\Jobs;

use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use App\Services\VideoGeneration\ChapterBrief;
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
    public int $timeout = 3600;
    public int $uniqueFor = 7200;

    public function __construct(public int $projectId)
    {
        if (config('queue.default') !== 'sync') {
            $this->onConnection((string) config('video_generation.queue_connection'))->onQueue((string) config('video_generation.queue'));
        }
    }

    public function uniqueId(): string
    {
        return 'video-render:' . $this->projectId;
    }

    public function handle(SourceLoader $loader, VideoRenderer $renderer, VideoStore $store): void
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
                $videoFile = $legacyVideoPath && $workDisk->exists($legacyVideoPath)
                    ? $workDisk->path($legacyVideoPath)
                    : null;
                if ($videoFile === null) {
                    $temporaryVideo = $renderer->render($project, [
                        'chapter' => (string) ($chapter['chapter_name'] ?? $project->title),
                        'subject' => (string) ($chapter['subject_name'] ?? ''),
                        'standard' => (string) ($chapter['standard_name'] ?? ''),
                        // The voice slows down for hard concepts: it needs each concept's difficulty (from Concept Intelligence).
                        'source' => $chapter ? ChapterBrief::voiceSource($chapter, $loader->load($chapter)) : [],
                    ], function (int $pct, string $stage) use ($project) {
                        $project->forceFill(['progress_percent' => $pct, 'progress_stage' => mb_substr($stage, 0, 120)])->save();
                    });
                    $videoFile = $temporaryVideo;
                }

                $project->forceFill(['progress_percent' => 98, 'progress_stage' => 'Saving to the content library'])->save();
                $store->store($project, $videoFile);
            }
            if ($legacyVideoPath && $workDisk->exists($legacyVideoPath) && $store->hasStoredVideo($project)) {
                if (!$workDisk->delete($legacyVideoPath)) {
                    Log::warning('Could not remove legacy local video after database storage', ['project_id' => $project->id]);
                }
            }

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
            'failed_stage' => $e instanceof VoiceException ? 'voice' : 'render',
            'progress_percent' => null,
            'error_message' => $e instanceof RuntimeException ? mb_substr($e->getMessage(), 0, 300) : 'The video could not be rendered. Please try again.',
        ]);
    }
}
