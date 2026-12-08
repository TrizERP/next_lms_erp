<?php

namespace App\Console\Commands;

use App\Models\lms\VideoProject;
use App\Services\VideoGeneration\VideoRenderer;
use App\Services\VideoGeneration\VideoStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Retention for the frames kept to resume renders. Removes a project's frames when (1) its MP4 is already stored, (2) the project no longer exists,
 * or (3) nobody has touched them for the retention period (default 7 days). A project that is queued or rendering is never touched. If the kept
 * frames still exceed the disk cap, the oldest idle folders go first, never the active ones.
 */
class VideoSweepFramesCommand extends Command
{
    protected $signature = 'video:sweep-frames {--dry-run : List what would be removed without removing it}';

    protected $description = 'Remove kept video frames that are no longer needed (stored, orphaned, expired or over the disk cap).';

    public function handle(VideoRenderer $renderer, VideoStore $store): int
    {
        $disk = Storage::disk((string) config('video_generation.work_disk'));
        $root = rtrim(str_replace('\\', '/',$disk->path(trim((string) config('video_generation.work_dir'), '/'))), '/');
        $cutoff = time() - max(1, (int) config('video_generation.frames.retention_days', 7)) * 86400;
        $cap = (int) round((float) config('video_generation.frames.max_total_gb', 60) * 1073741824);
        $dry = (bool) $this->option('dry-run');

        $idle = [];
        $total = 0;
        foreach (glob($root . '/*/*/frames', GLOB_ONLYDIR) ?: [] as $dir) {
            [$institute, $projectId] = [(int) basename(dirname($dir, 2)), (int) basename(dirname($dir))];
            $project = VideoProject::where('id', $projectId)->where('sub_institute_id', $institute)->first();
            if ($project && in_array($project->status, VideoProject::ACTIVE, true)) {
                continue;
            }
            $size = $this->size($dir);
            $touched = $this->touched($dir);
            $reason = match (true) {
                !$project => 'project no longer exists',
                $store->hasStoredVideo($project) => 'video already stored',
                $touched < $cutoff => 'unused for ' . (int) config('video_generation.frames.retention_days', 7) . ' days',
                default => null,
            };
            if ($reason !== null) {
                $this->line(($dry ? '[dry run] ' : '') . "remove {$dir} ({$reason}, " . round($size / 1048576) . ' MB)');
                if (!$dry) {
                    $this->remove($project, $dir, $renderer);
                }

                continue;
            }
            $total += $size;
            $idle[] = ['dir' => $dir, 'project' => $project, 'size' => $size, 'touched' => $touched];
        }

        usort($idle, fn ($a, $b) => $a['touched'] <=> $b['touched']);
        foreach ($idle as $f) {
            if ($total <= $cap) {
                break;
            }
            $this->line(($dry ? '[dry run] ' : '') . "remove {$f['dir']} (over the disk cap, " . round($f['size'] / 1048576) . ' MB)');
            if (!$dry) {
                $this->remove($f['project'], $f['dir'], $renderer);
            }
            $total -= $f['size'];
        }

        return self::SUCCESS;
    }

    private function remove(?VideoProject $project, string $dir, VideoRenderer $renderer): void
    {
        if ($project) {
            $renderer->purgeFrames($project);

            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    private function size(string $dir): int
    {
        $n = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $n += $f->isFile() ? $f->getSize() : 0;
        }

        return $n;
    }

    /** Last time anything in the folder changed: the checkpoint is rewritten after every chunk, so a live or just-failed render is recent. */
    private function touched(string $dir): int
    {
        $t = (int) @filemtime($dir);
        foreach (glob($dir . '/*/checkpoint.json') ?: [] as $c) {
            $t = max($t, (int) @filemtime($c));
        }

        return $t;
    }
}
