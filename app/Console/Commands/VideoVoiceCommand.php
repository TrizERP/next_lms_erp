<?php

namespace App\Console\Commands;

use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use App\Services\VideoGeneration\ChapterBrief;
use App\Services\VideoGeneration\EngineReadiness;
use App\Services\VideoGeneration\VideoRenderer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Runs ONLY the voice stage of a project (the same code the render job runs first): speaks the plan's scenes with the project's chosen voice, stores
 * each scene's audio and exact sentence timings in the project's folder, and fills the per-scene voice cache. It renders no video and does not change
 * the project's status or plan, so it is safe to run while a plan waits for approval.
 *
 *   php artisan video:voice 1 [--scenes=s1,s2] [--voice=en-IN-male]
 */
class VideoVoiceCommand extends Command
{
    protected $signature = 'video:voice {project : lms_video_projects.id} {--scenes= : comma separated scene ids (default: all)} {--voice= : en-IN-female or en-IN-male (default: the project\'s own)}';

    protected $description = 'Speak a video project\'s scenes with the local voice (no video render).';

    public function handle(VideoRenderer $renderer, EngineReadiness $readiness, SourceLoader $loader): int
    {
        $project = VideoProject::find((int) $this->argument('project'));
        if (!$project || !$project->plan) {
            $this->error('Project or plan not found.');

            return self::FAILURE;
        }
        $ready = $readiness->check(true);
        $this->line('Voice engine: ' . (($ready['voice']['ok'] ?? false) ? 'ready (Python ' . ($ready['voice']['python'] ?? '?') . ', onnxruntime ' . ($ready['voice']['onnxruntime'] ?? '?') . ', parselmouth ' . ($ready['voice']['parselmouth'] ?? '?') . ')' : 'NOT READY - ' . implode('; ', $ready['voice']['problems'] ?? [])));
        if (!($ready['voice']['ok'] ?? false)) {
            return self::FAILURE;
        }

        $config = (array) $project->config;
        if ($this->option('voice')) {
            $config['voice'] = (string) $this->option('voice');
        }
        $all = array_values((array) $project->plan['scenes']);
        $wanted = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('scenes')))));
        // The analysis needs the whole chapter for context (which concepts are hard); only the wanted scenes are spoken.
        $only = $wanted === [] ? null : $wanted;
        $chapter = $loader->chapter((int) $project->chapter_id, (int) $project->sub_institute_id);
        $rel = trim((string) config('video_generation.work_dir'), '/') . '/' . (int) $project->sub_institute_id . '/' . (int) $project->id;

        $t = microtime(true);
        $out = $renderer->speak($all, $config, ChapterBrief::voiceSource($chapter, $loader->load($chapter)), $rel, fn (int $p, string $s) => $this->line(sprintf('  %3d%%  %s', $p, $s)), $only);

        $disk = Storage::disk((string) config('video_generation.work_disk'));
        $rows = [];
        $total = 0.0;
        foreach ($out as $id => $a) {
            $total += $a['seconds'];
            $rows[] = [$id, round($a['seconds'], 1) . 's', count($a['timings']), $a['cached'] ? 'cached' : 'spoken', implode(',', $a['intents'])];
        }
        $this->table(['scene', 'audio', 'sentences', 'voice', 'delivery intents'], $rows);
        $this->info(sprintf('Voice: %s. %d scene(s), %.1f s of audio, %.0f s. Audio folder: %s', $config['voice'] ?? 'en-IN-female', count($out), $total, microtime(true) - $t, $disk->path($rel . '/audio')));

        return self::SUCCESS;
    }
}
