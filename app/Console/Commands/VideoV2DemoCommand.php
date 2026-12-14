<?php

namespace App\Console\Commands;

use App\Services\VideoGeneration\BundleSource;
use App\Services\VideoGeneration\ChapterBrief;
use App\Services\VideoGeneration\EngineReadiness;
use App\Services\VideoGeneration\PlanCheckpoint;
use App\Services\VideoGeneration\PlanCompleter;
use App\Services\VideoGeneration\PlanGenerator;
use App\Services\VideoGeneration\PlanValidator;
use App\Services\VideoGeneration\VideoRenderer;
use App\Services\VideoGeneration\VisualEngineV2;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A short review sample made with the visual engine v2, from an exported content bundle and NO database: plans a few explicit scenes with the
 * model, voices them, renders them and writes the MP4 and subtitles. It refuses to run on any database connection but sqlite, so it can never
 * touch the shared database, and it never renders a whole chapter (at most 5 scenes).
 *
 *   DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan video:v2-demo [--plan-only] [--from-plan=plan.json] [--dry-run]
 */
class VideoV2DemoCommand extends Command
{
    protected $signature = 'video:v2-demo {--bundle= : content bundle folder (default: Std 8 Mathematics, Rational Numbers)} {--style=hybrid_2d_3d : diagram_whiteboard or hybrid_2d_3d}'
        . ' {--from-plan= : reuse a saved plan.json instead of asking the model} {--plan-only : write the plan and stop (no voice, no render)} {--dry-run : check the engines and the plan only}'
        . ' {--out=v2-demo : folder name under the video work folder} {--no-captions : do not burn subtitles into the picture} {--full : plan and render the WHOLE chapter (long; only on explicit request)}';

    protected $description = 'Plan, voice and render a 3-scene sample with the visual engine v2 from a content bundle (no database).';

    /** The three review scenes: a whiteboard explanation, a number line with a fraction calculation, and whiteboard + 2D + 3D together. */
    private const SAMPLE = [
        ['title' => 'What a rational number is', 'role' => 'teach', 'concepts' => ['What a rational number is'], 'direction' => 'WHITEBOARD ONLY: explain with handwritten and typeset writing on the board (board.write, maths.typeset, board.keypoints, board.mark). No diagrams, no 3D.'],
        ['title' => 'Adding rational numbers on a number line', 'role' => 'teach', 'concepts' => ['Rational numbers are closed under addition'], 'direction' => '2D: an animated maths.number_line with jump arrows for the addition and a maths.fraction_operation for the same sum (unlike denominators, real numbers from the textbook example), plus at most one small board panel for the result.'],
        ['title' => 'Order does not matter in addition', 'role' => 'teach', 'concepts' => ['Addition is commutative'], 'direction' => 'COMBINED: one scene that uses all three modes on the narration, in a triptych or split layout: whiteboard writing of a + b = b + a with the textbook numbers, a 2D maths.fraction_model of the two fractions, and one 3D three.fraction_solids panel showing their positive proper sum shaded (for example 1/2 + 1/4 = 3/4).'],
    ];

    public function handle(EngineReadiness $readiness, PlanValidator $validator, VideoRenderer $renderer): int
    {
        if (DB::getDefaultConnection() !== 'sqlite') {
            $this->error('Refusing to run: this command must never use the shared database. Start it with DB_CONNECTION=sqlite DB_DATABASE=:memory:');

            return self::FAILURE;
        }
        if (!VisualEngineV2::enabled()) {
            $this->error('The visual engine v2 flag is off (VIDEO_VISUAL_ENGINE_V2_ENABLED).');

            return self::FAILURE;
        }
        $style = (string) $this->option('style');
        $config = [
            'videoType' => 'full_chapter', 'language' => 'en-IN', 'durationMode' => 'standard', 'visualStyle' => $style, 'voice' => 'en-IN-female', 'narrationTone' => 'calm_clear',
            'subtitlesEnabled' => true, 'realLifeExamplesEnabled' => true, 'solvedExamplesEnabled' => true, 'practiceQuestionsEnabled' => true, 'teacherNotes' => '',
        ];
        $modes = VisualEngineV2::active($config) ? VisualEngineV2::modes($config) : null;
        if ($modes === null) {
            $this->error("The style \"{$style}\" does not use the visual engine v2.");

            return self::FAILURE;
        }

        $source = new BundleSource($this->option('bundle') ?: BundleSource::defaultDir());
        $chapter = $source->chapter();
        $loaded = $source->load($chapter);
        $this->line('Chapter: ' . $chapter['chapter_name'] . ' (standard ' . $chapter['standard_name'] . ', ' . $chapter['subject_name'] . '), ' . count($loaded['concepts']) . ' concepts, bundle read from disk.');

        $ready = $readiness->check(true);
        $this->line('Engines: ' . ($ready['ok'] ? 'ready (Remotion ' . $ready['remotion'] . ', Node ' . $ready['node'] . ', voice Python ' . ($ready['voice']['python'] ?? '?') . ')' : 'NOT READY - ' . implode('; ', $ready['problems'])));

        $disk = Storage::disk((string) config('video_generation.work_disk'));
        $rel = trim((string) config('video_generation.work_dir'), '/') . '/' . trim((string) $this->option('out'), '/');
        $disk->makeDirectory($rel);

        // 1. PLAN
        $t0 = microtime(true);
        if ($from = $this->option('from-plan')) {
            $scenes = (array) (json_decode((string) file_get_contents((string) $from), true)['scenes'] ?? []);
            $issues = [];
            $this->line('Plan: reusing ' . $from . ' (' . count($scenes) . ' scenes), no model call.');
        } else {
            $byName = array_column($loaded['concepts'], 'id', 'name');
            $outline = [];
            foreach (self::SAMPLE as $s) {
                $outline[] = ['title' => $s['title'], 'role' => $s['role'], 'direction' => $s['direction'], 'concept_ids' => array_values(array_filter(array_map(fn ($n) => $byName[$n] ?? null, $s['concepts'])))];
            }
            if ($this->option('dry-run')) {
                $this->info('Dry run: no model call, nothing spoken or rendered.');

                return $ready['ok'] ? self::SUCCESS : self::FAILURE;
            }
            $generator = new PlanGenerator(PlanCompleter::make((int) $chapter['sub_institute_id']), $source);
            if ($this->option('full')) {
                // The real planner: outline, authoring, repair rounds and the fact check, resumable from a checkpoint file next to the output.
                $plan = $generator->generate($chapter, $config, fn (int $p, string $s) => $this->line(sprintf('  plan %3d%%  %s', $p, $s)), new PlanCheckpoint($disk->path($rel) . '/checkpoint.json'));
                $scenes = (array) $plan['scenes'];
                $issues = (array) ($plan['validation']['issues'] ?? []);
                file_put_contents($disk->path($rel) . '/plan.json', json_encode($plan + ['config' => $config], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $out = $generator->sample($chapter, $config, $outline, 'Rational numbers: sample');
                $scenes = $out['scenes'];
                $issues = $out['issues'];
                file_put_contents($disk->path($rel) . '/plan.json', json_encode(['title' => 'Rational numbers: sample', 'config' => $config, 'scenes' => $scenes, 'issues' => $issues], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            $this->line(sprintf('Plan: %d scenes written in %.0fs -> %s', count($scenes), microtime(true) - $t0, $disk->path($rel) . '/plan.json'));
        }
        foreach ($issues as $i) {
            if ($i['severity'] !== 'info' && !in_array($i['code'], ['missing_concept', 'missing_outcome', 'timing'], true)) {
                $this->line("  [{$i['severity']}] {$i['code']}: " . mb_substr((string) $i['message'], 0, 200));
            }
        }
        $gate = $validator->visuals($scenes, $modes);
        $blocking = array_values(array_filter($gate['issues'], fn ($i) => $i['severity'] === 'error'));
        $this->table(['scene', 'role', 'panels', 'components', 'sentences'], array_map(fn ($s) => [
            $s['id'], $s['role'] ?? '-', count((array) ($s['visual']['params']['panels'] ?? [])),
            implode(', ', array_map(fn ($p) => $p['component'] ?? '?', (array) ($s['visual']['params']['panels'] ?? []))), count($s['sentences'] ?? []),
        ], $scenes));
        if ($blocking !== []) {
            foreach ($blocking as $b) {
                $this->error($b['message']);
            }

            return self::FAILURE;
        }
        if ($this->option('plan-only') || $this->option('dry-run')) {
            $this->info('Plan checked; nothing spoken or rendered.');

            return self::SUCCESS;
        }
        if (!$ready['ok']) {
            return self::FAILURE;
        }

        // 2. VOICE + RENDER
        $t1 = microtime(true);
        $result = $renderer->renderScenes(
            $scenes, $config,
            [
                'title' => 'Rational numbers: sample', 'chapter' => (string) $chapter['chapter_name'], 'subject' => (string) $chapter['subject_name'], 'standard' => (string) $chapter['standard_name'],
                'source' => ChapterBrief::voiceSource($chapter, $loaded), 'context_scenes' => $scenes,
            ],
            $rel, function (int $p, string $s) use ($t1): void {
                $this->line(sprintf('  %3d%%  %-44s +%.0fs', $p, mb_substr($s, 0, 44), microtime(true) - $t1));
            }, !$this->option('no-captions'), null,
            // Frames are kept, so a crash or a stop resumes where it was instead of starting the render again.
            $this->option('full') ? ['tenant' => (int) $chapter['sub_institute_id'], 'chapter' => (int) $chapter['id'], 'project' => 0, 'version' => 1] : null,
        );
        $this->info('Sample ready: ' . $disk->path($result['video']));
        $this->line('Subtitles: ' . $disk->path($result['vtt']) . ' and ' . $disk->path($result['srt']));
        $this->line(sprintf('Video %.1fs; planning %.0fs; voice and render %.0fs.', $result['seconds'], $t1 - $t0, microtime(true) - $t1));
        foreach ($result['scenes'] as $s) {
            $this->line("  {$s['id']} [{$s['template']}] {$s['seconds']}s, {$s['sentences']} sentences, voice: {$s['voice']}" . (isset($s['unbound_phrases']) ? ", {$s['unbound_phrases']} phrase(s) not found" : ''));
        }

        return self::SUCCESS;
    }
}
