<?php

namespace App\Console\Commands;

use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use App\Services\VideoGeneration\ChapterBrief;
use App\Services\VideoGeneration\EngineReadiness;
use App\Services\VideoGeneration\PlanValidator;
use App\Services\VideoGeneration\VideoRenderer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Renders a SHORT SAMPLE of a project's approved plan (a few chosen scenes) with the local voice, animations and subtitles, into its own folder.
 * It never touches the project's status, its plan or content_master, and never renders the whole chapter. Run with --dry-run first: it checks the
 * engines and the visuals without speaking or rendering anything.
 *
 *   php artisan video:sample 1 --scenes=s3,s7,s9 [--dry-run] [--no-captions]
 */
class VideoSampleCommand extends Command
{
    protected $signature = 'video:sample {project : lms_video_projects.id} {--scenes= : comma separated scene ids, for example s3,s7,s9} {--dry-run : check only, call nothing} {--no-captions : do not burn subtitles into the picture}';

    protected $description = 'Render a short sample (chosen scenes) of a video project plan; never renders the full chapter.';

    public function handle(VideoRenderer $renderer, EngineReadiness $readiness, SourceLoader $loader, PlanValidator $validator): int
    {
        $project = VideoProject::find((int) $this->argument('project'));
        if (!$project || !$project->plan) {
            $this->error('Project or plan not found.');

            return self::FAILURE;
        }
        $wanted = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('scenes')))));
        if ($wanted === [] || count($wanted) > 5) {
            $this->error('Name 1 to 5 scenes with --scenes=s3,s7,s9 (a sample is never the whole chapter).');

            return self::FAILURE;
        }
        $byId = collect((array) $project->plan['scenes'])->keyBy('id');
        $scenes = [];
        foreach ($wanted as $id) {
            if (!$byId->has($id)) {
                $this->error("Scene {$id} is not in this plan.");

                return self::FAILURE;
            }
            $scenes[] = $byId->get($id);
        }

        $gate = $validator->visuals($scenes);
        $errors = array_filter($gate['issues'], fn ($i) => $i['severity'] === 'error');
        $ready = $readiness->check(true);
        $this->line('Engines: ' . ($ready['ok'] ? 'ready (Remotion ' . $ready['remotion'] . ', Node ' . $ready['node'] . ', voice engine Python ' . ($ready['voice']['python'] ?? '?') . ')' : 'NOT READY - ' . implode('; ', $ready['problems'])));
        $this->line('Visuals: ' . ($errors ? 'BLOCKED - ' . reset($errors)['message'] : 'all supported'));
        $this->line('Voice: ' . ($project->config['voice'] ?? 'en-IN-female'));
        $this->table(['scene', 'visual', 'sentences', 'planned seconds'], array_map(fn ($s) => [$s['id'], $s['visual']['template'], count($s['sentences'] ?? []), $s['seconds'] ?? '?'], $scenes));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing was spoken or rendered.');

            return $errors || !$ready['ok'] ? self::FAILURE : self::SUCCESS;
        }
        if ($errors || !$ready['ok']) {
            return self::FAILURE;
        }

        $chapter = $loader->chapter((int) $project->chapter_id, (int) $project->sub_institute_id);
        $disk = Storage::disk((string) config('video_generation.work_disk'));
        $rel = trim((string) config('video_generation.work_dir'), '/') . '/' . (int) $project->sub_institute_id . '/' . (int) $project->id . '/sample-' . implode('-', $wanted);
        $t = microtime(true);
        $result = $renderer->renderScenes(
            $scenes, (array) $project->config,
            [
                'title' => (string) $project->plan['title'], 'chapter' => (string) ($chapter['chapter_name'] ?? ''), 'subject' => (string) ($chapter['subject_name'] ?? ''),
                'standard' => (string) ($chapter['standard_name'] ?? ''), 'source' => ChapterBrief::voiceSource($chapter, $loader->load($chapter)),
                'context_scenes' => array_values((array) $project->plan['scenes']),
            ],
            $rel, fn (int $p, string $s) => $this->line(sprintf('  %3d%%  %s', $p, $s)), !$this->option('no-captions'),
        );

        $this->info('Sample ready: ' . $disk->path($result['video']));
        $this->line('Subtitles: ' . $disk->path($result['vtt']) . ' and ' . $disk->path($result['srt']));
        $this->line(sprintf('Length %.1fs, took %.0fs.', $result['seconds'], microtime(true) - $t));
        foreach ($result['scenes'] as $s) {
            $this->line("  {$s['id']} [{$s['template']}] {$s['seconds']}s, {$s['sentences']} sentences, voice: {$s['voice']}");
        }

        return self::SUCCESS;
    }
}
