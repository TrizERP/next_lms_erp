<?php

namespace App\Console\Commands;

use App\Models\lms\VideoProject;
use App\Services\VideoGeneration\VideoRenderer;
use App\Services\VideoGeneration\VideoStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class StoreExistingVideoCommand extends Command
{
    protected $signature = 'video:store-existing {project : lms_video_projects.id}';

    protected $description = 'Move an existing rendered MP4 into its content_master row and remove the local copy.';

    public function handle(VideoRenderer $renderer, VideoStore $store): int
    {
        $project = VideoProject::find((int) $this->argument('project'));
        if (!$project) {
            $this->error('Video project not found.');

            return self::FAILURE;
        }

        $disk = Storage::disk((string) config('video_generation.work_disk'));
        $relativePath = $project->video_path ?: $renderer->workDir($project) . '/video.mp4';
        if ($store->hasStoredVideo($project)) {
            if ($disk->exists($relativePath) && !$disk->delete($relativePath)) {
                $this->error('The video is already in the database, but its local copy could not be removed.');

                return self::FAILURE;
            }
            $this->info('The video is already in content_master; the local copy was removed.');

            return self::SUCCESS;
        }
        if (!$disk->exists($relativePath)) {
            $this->error('No existing video was found in the project work directory.');

            return self::FAILURE;
        }

        $store->store($project, $disk->path($relativePath));
        if (!$disk->delete($relativePath)) {
            $this->error('The video was stored in content_master, but the local copy could not be removed.');

            return self::FAILURE;
        }
        $this->info('The video was stored in content_master and the local copy was removed.');

        return self::SUCCESS;
    }
}
