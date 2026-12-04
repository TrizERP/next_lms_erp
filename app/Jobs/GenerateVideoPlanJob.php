<?php

namespace App\Jobs;

use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use App\Services\VideoGeneration\PlanCheckpoint;
use App\Services\VideoGeneration\PlanCompleter;
use App\Services\VideoGeneration\PlanGenerator;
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
 * Writes the scene plan for one video project in the background and stops at `plan_ready`: nothing is rendered until the teacher
 * has read and approved the plan. Provider credentials and usage are resolved for the video_generation AI module.
 */
class GenerateVideoPlanJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 1800;
    public int $uniqueFor = 3600;

    public function __construct(public int $projectId)
    {
        if (config('queue.default') !== 'sync') {
            $this->onConnection((string) config('video_generation.queue_connection'))->onQueue((string) config('video_generation.queue'));
        }
    }

    public function uniqueId(): string
    {
        return 'video-plan:' . $this->projectId;
    }

    public function handle(SourceLoader $loader): void
    {
        $project = VideoProject::find($this->projectId);
        if (!$project || $project->status !== 'plan_queued') {
            return;
        }

        try {
            $chapter = $loader->chapter((int) $project->chapter_id, (int) $project->sub_institute_id);
            if ($chapter === null) {
                throw new RuntimeException('Chapter not found for this school.');
            }

            $generator = new PlanGenerator(PlanCompleter::make((int) $project->sub_institute_id), $loader);
            $checkpoint = PlanCheckpoint::forProject((int) $project->id);
            $plan = $generator->generate($chapter, (array) $project->config, function (int $pct, string $stage) use ($project) {
                $project->forceFill(['progress_percent' => $pct, 'progress_stage' => $stage])->save();
            }, $checkpoint);
            $checkpoint->clear();

            $project->forceFill([
                'plan' => $plan,
                'title' => mb_substr((string) $plan['title'], 0, 255),
                'scene_count' => count($plan['scenes']),
                'status' => 'plan_ready',
                'progress_percent' => 100,
                'progress_stage' => 'Plan ready for review',
                'error_message' => null,
                'failed_stage' => null,
            ])->save();
        } catch (Throwable $e) {
            // Recorded here, not rethrown: a plan that cannot be written is a result for the teacher to retry, not a queue retry.
            $this->markFailed($e);
        }
    }

    public function failed(Throwable $e): void
    {
        $this->markFailed($e);
    }

    private function markFailed(Throwable $e): void
    {
        Log::error('Video plan generation failed', ['project_id' => $this->projectId, 'error' => $e->getMessage()]);
        VideoProject::whereKey($this->projectId)->update([
            'status' => 'failed',
            'failed_stage' => 'plan',
            'progress_percent' => null,
            'error_message' => $e instanceof RuntimeException ? mb_substr($e->getMessage(), 0, 300) : 'The video plan could not be written. Please try again.',
        ]);
    }
}
