<?php

namespace App\Services\VideoGeneration;

use App\Models\lms\VideoProject;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Renders an APPROVED plan into an MP4 with synchronized subtitles and a poster, in four steps:
 *   1. GATE    every scene's visual must be one the engine can draw and have valid params; the voice and video engines must be ready.
 *   2. VOICE   LocalVoice speaks each scene on this server (cached per scene, free, no key); the real audio length and the exact sentence timings come back.
 *   3. ENGINE  the manifest (scene params + animation beats placed on the real sentence frames + the audio) is rendered by Remotion.
 *   4. SUBTITLES  WebVTT/SRT are written from the same sentence timings, so they cannot drift from the voice or the animation.
 *
 * Failures in step 2 are VoiceException, so the job can record the stage ("voice") and a retry starts there. Step 2 is cached per scene: a retry
 * after a failed render, or a render after one scene's narration was edited, speaks only the scenes whose words changed.
 */
class VideoRenderer
{
    public function __construct(
        private readonly LocalVoice $voice,
        private readonly EngineBridge $engine,
        private readonly SubtitleWriter $subtitles,
        private readonly PlanValidator $validator = new PlanValidator(),
        private readonly EngineReadiness $readiness = new EngineReadiness(),
        private readonly CinematicDirector $director = new CinematicDirector(),
        private readonly VisualEngineV2 $v2 = new VisualEngineV2(),
    ) {
    }

    /**
     * Spoken-token and cue times (seconds from the start of the scene audio) for scene_v2 scenes. Empty unless features.visual_engine_v2 is on and the
     * voice produced a token map, so legacy manifests stay byte-identical.
     *
     * @param  array<string, mixed>  $timing
     * @return array<string, mixed>
     */
    public static function visualEngineV2Extras(array $timing): array
    {
        if (! config('video_generation.features.visual_engine_v2')) {
            return [];
        }
        $out = [];
        foreach (['tokens', 'cues'] as $k) {
            if (isset($timing[$k]) && is_array($timing[$k]) && $timing[$k] !== []) {
                $out[$k] = $timing[$k];
            }
        }

        return $out;
    }

    /** The experimental Cinematic 3D style, and only while its flag is on (the API refuses the style otherwise; this is a second guard). */
    public static function isCinematic3d(array $config): bool
    {
        return ($config['visualStyle'] ?? '') === 'cinematic_3d_experimental' && (bool) config('video_generation.cinematic_3d.enabled', false);
    }

    public function workDir(VideoProject $p): string
    {
        return trim((string) config('video_generation.work_dir'), '/') . '/' . (int) $p->sub_institute_id . '/' . (int) $p->id;
    }

    /**
     * @param array<string,mixed> $meta chapter, subject, standard names and `source` (concepts + concept_difficulty for the voice analysis)
     * @param null|callable(int,string):void $progress
     */
    public function render(VideoProject $project, array $meta, ?callable $progress = null): string
    {
        $plan = (array) $project->plan;
        $config = (array) $project->config;
        $subs = (bool) ($config['subtitlesEnabled'] ?? true);
        $temporaryFile = tempnam(sys_get_temp_dir(), 'lms-video-');
        if ($temporaryFile === false) {
            throw new RuntimeException('Could not create a temporary video output.');
        }
        $temporaryVideo = $temporaryFile . '.mp4';
        if (!rename($temporaryFile, $temporaryVideo)) {
            unlink($temporaryFile);
            throw new RuntimeException('Could not prepare a temporary video output.');
        }

        try {
            $result = $this->renderScenes(
                array_values((array) ($plan['scenes'] ?? [])), $config,
                ['title' => (string) ($plan['title'] ?? $project->title)] + $meta,
                $this->workDir($project), $progress, $subs, $temporaryVideo,
                // Frames are kept per tenant + chapter + video version, so a retry resumes and nothing is shared between videos.
                ['sub_institute_id' => (int) $project->sub_institute_id, 'chapter_id' => (int) $project->chapter_id, 'project_id' => (int) $project->id, 'version' => (int) $project->version_number],
            );

            $project->forceFill([
                'video_path' => null,
                'vtt_path' => $subs ? $result['vtt'] : null,
                'srt_path' => $subs ? $result['srt'] : null,
                'poster_path' => $result['poster'],
                'duration_seconds' => (int) round($result['seconds']),
            ])->save();

            return $temporaryVideo;
        } catch (Throwable $e) {
            if (is_file($temporaryVideo) && !unlink($temporaryVideo)) {
                Log::warning('Could not remove temporary video after a failed render', ['project_id' => $project->id]);
            }

            throw $e;
        }
    }

    /** The teacher-facing words for the engine's progress: its own step when it gave one, with the engine percent for the long frame step. */
    public static function engineStage(int $percent, ?string $step): string
    {
        $step = trim((string) $step);
        if ($step === '' || $step === 'Rendering frames') {
            return 'Rendering frames (' . $percent . '%)';
        }

        return $step;
    }

    /** Absolute folder that holds this project's kept frames (one subfolder per plan/engine key). */
    public function framesDir(VideoProject $p): string
    {
        $disk = Storage::disk((string) config('video_generation.work_disk'));

        return rtrim(str_replace('\\', '/',$disk->path($this->workDir($p))), '/') . '/frames';
    }

    /** Deletes the kept frames; called only after the MP4 is safely stored (or by the retention sweep). */
    public function purgeFrames(VideoProject $p): bool
    {
        $dir = $this->framesDir($p);
        if (!is_dir($dir)) {
            return true;
        }
        $ok = true;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $ok = ($f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname())) && $ok;
        }
        $ok = @rmdir($dir) && $ok;
        if (!$ok) {
            Log::warning('Could not remove all kept video frames', ['project_id' => $p->id]);
        }

        return $ok;
    }

    /**
     * The voice stage on its own (used by the render and by `video:voice`): speaks the scenes and returns the audio and timings per scene.
     *
     * @param list<array<string,mixed>> $scenes ALL the plan's scenes (context for the analysis)
     * @param array<string,mixed> $config the project's video configuration (the chosen voice is in `voice`)
     * @param array<string,mixed> $source concepts + concept_difficulty for the analysis
     * @return array<string,array<string,mixed>>
     */
    public function speak(array $scenes, array $config, array $source, string $rel, ?callable $progress = null, ?array $only = null): array
    {
        $ready = $this->readiness->check(true);
        if (!($ready['voice']['ok'] ?? false)) {
            throw new VoiceException('The local voice engine is not ready: ' . ($ready['voice']['problems'][0] ?? 'unknown problem'));
        }

        return $this->voice->synthesize($scenes, $source, (string) ($config['voice'] ?? 'en-IN-female'), $rel, $progress, $only, LocalVoice::languageFor($config));
    }

    /**
     * The whole pipeline for a list of scenes. Project renders pass a temporary MP4 path; samples default to the work disk.
     *
     * @param list<array<string,mixed>> $scenes
     * @param array<string,mixed> $config   the project's video configuration (voice, subtitles)
     * @param array<string,mixed> $meta     title, chapter, subject, standard, source
     * @param null|callable(int,string):void $progress
     * @param null|array<string,int> $frameScope tenant/chapter/project/version of a PROJECT render: frames are then kept for resuming (samples pass null and keep nothing)
     * @return array{video:string,vtt:string,srt:string,poster:?string,seconds:float,scenes:list<array<string,mixed>>}
     */
    public function renderScenes(array $scenes, array $config, array $meta, string $rel, ?callable $progress, bool $burnCaptions, ?string $videoOutputPath = null, ?array $frameScope = null): array
    {
        $progress ??= static fn (int $p, string $s) => null;
        if ($scenes === []) {
            throw new RuntimeException('There is no approved plan to render.');
        }

        // 1. GATE: before any work is done.
        // Visual engine v2: only a project whose style is a v2 style (with the flag on) may carry scene_v2 scenes; the engine's own validator checks them.
        $gate = $this->validator->visuals($scenes, VisualEngineV2::active($config) ? VisualEngineV2::modes($config) : null);
        $blocking = array_values(array_filter($gate['issues'], fn ($i) => $i['severity'] === 'error'));
        if ($blocking !== []) {
            throw new RuntimeException('Rendering is blocked: ' . $blocking[0]['message'] . (count($blocking) > 1 ? ' (and ' . (count($blocking) - 1) . ' more)' : ''));
        }
        $ready = $this->readiness->check(true);
        if (!($ready['voice']['ok'] ?? false)) {
            throw new VoiceException('The local voice engine is not ready: ' . ($ready['voice']['problems'][0] ?? 'unknown problem'));
        }
        if (!$ready['ok']) {
            throw new RuntimeException('The video engine is not ready on this server: ' . ($ready['problems'][0] ?? 'unknown problem'));
        }

        $disk = Storage::disk((string) config('video_generation.work_disk'));
        $disk->makeDirectory($rel);
        $abs = rtrim(str_replace('\\', '/', $disk->path($rel)), '/');
        $fps = (int) config('video_generation.frame.fps', 30);

        // 2. VOICE
        // The analysis reads the whole chapter for context even when only some scenes are rendered (a sample): meta.context_scenes.
        $audio = $this->voice->synthesize((array) ($meta['context_scenes'] ?? $scenes), (array) ($meta['source'] ?? []), (string) ($config['voice'] ?? 'en-IN-female'), $rel,
            fn (int $p, string $s) => $progress((int) round(2 + 46 * $p / 100), $s), array_map(fn ($s) => (string) $s['id'], $scenes), LocalVoice::languageFor($config));

        $cinematic3d = self::isCinematic3d($config);
        $manifestScenes = [];
        $report = [];
        $cursor = 0.0;
        $subCues = [];
        foreach ($scenes as $scene) {
            $a = $audio[(string) $scene['id']];
            $frames = (int) ceil($a['seconds'] * $fps);
            $params = (array) ($scene['visual']['params'] ?? []);
            $unbound = 0;
            if (VisualEngineV2::isScene($scene)) {
                // Planner wrote "on the words 'common denominator'"; the voice now knows when those words are spoken, so pin every cue to its token.
                $bound = $this->v2->bind((string) $scene['id'], $params, $a['timings']);
                $params = $bound['scene'];
                $unbound = count(array_filter($bound['report'], fn ($r) => ($r['resolved'] ?? true) === false));
            }
            $sentenceFrames = [];
            foreach ($a['timings'] as $t) {
                $sentenceFrames[] = ['text' => $t['text'], 'startFrame' => (int) round($t['start'] * $fps), 'endFrame' => (int) round($t['end'] * $fps)]
                    // Cinematic 3D places every visual on the spoken word that names it, so it needs the word timings (scene seconds).
                    + ($cinematic3d ? ['words' => array_map(fn ($w) => ['word' => (string) $w['word'], 'start' => (float) $w['start'], 'end' => (float) $w['end']], $t['words'] ?? [])] : [])
                    + self::visualEngineV2Extras($t);
                $subCues[] = [
                    'text' => $t['text'], 'start' => $cursor + $t['start'], 'end' => $cursor + $t['end'],
                    'words' => array_map(fn ($w) => ['word' => $w['word'], 'start' => $cursor + $w['start'], 'end' => $cursor + $w['end']], $t['words'] ?? []),
                ];
            }
            $beats = [];
            foreach ((array) ($scene['visual']['animation_sequence'] ?? []) as $b) {
                $k = max(1, min(count($sentenceFrames), (int) $b['at_sentence']));
                // items / reveal are optional plan fields; a beat without them is exactly what it was before.
                $beats[] = ['frame' => $sentenceFrames[$k - 1]['startFrame'], 'action' => (string) $b['action']]
                    + (!empty($b['items']) ? ['items' => array_values(array_map('intval', (array) $b['items']))] : [])
                    + (($b['reveal'] ?? false) === true ? ['reveal' => true] : []);
            }
            $manifestScenes[] = [
                'id' => (string) $scene['id'], 'title' => (string) $scene['title'], 'template' => (string) $scene['visual']['template'],
                'params' => (object) $params, 'onScreenText' => array_values((array) ($scene['on_screen_text'] ?? [])),
                'beats' => $beats, 'sentences' => $sentenceFrames, 'durationInFrames' => $frames, 'audio' => "audio/{$scene['id']}.wav",
                'concepts' => array_map('strval', (array) ($scene['concept_ids'] ?? [])),
            ]
                // A scene written with its own on-screen labels (a plan that carries narration_budget) and none to show has no callout ribbon;
                // an older plan keeps the ribbon it always had.
                + (isset($scene['narration_budget']) && array_filter((array) ($scene['on_screen_text'] ?? [])) === [] ? ['ribbon' => false] : [])
                + ($cinematic3d ? ['plan3d' => $scene] : []);
            $report[] = ['id' => $scene['id'], 'template' => $scene['visual']['template'], 'seconds' => round($a['seconds'], 2), 'sentences' => count($sentenceFrames), 'voice' => $a['cached'] ? 'cached' : 'spoken'] + ($unbound > 0 ? ['unbound_phrases' => $unbound] : []);
            $cursor += $frames / $fps;
        }

        // 3. ENGINE
        $cues = $this->subtitles->cuesFromTimings($subCues);
        $manifest = [
            'fps' => $fps, 'width' => (int) config('video_generation.frame.width', 1920), 'height' => (int) config('video_generation.frame.height', 1080),
            'visualStyle' => (string) ($config['visualStyle'] ?? 'animated_visual_explanation'),
            'meta' => ['title' => (string) ($meta['title'] ?? ''), 'chapter' => (string) ($meta['chapter'] ?? ''), 'subject' => (string) ($meta['subject'] ?? ''), 'standard' => (string) ($meta['standard'] ?? '')],
            'captions' => $burnCaptions,
            'cues' => array_map(fn ($c) => ['startFrame' => (int) round($c['start'] * $fps), 'endFrame' => (int) round($c['end'] * $fps), 'text' => $c['text']], $cues),
            'scenes' => $manifestScenes,
        ];
        if ($cinematic3d) {
            $progress(49, 'Directing 3D scenes');
            $manifest += $this->direct3d($scenes, $meta, $abs);
        }
        $progress(50, 'Rendering animations');
        $mp4 = $videoOutputPath ?? "{$abs}/video.mp4";
        $resume = $frameScope === null ? null : ['dir' => "{$abs}/frames", 'scope' => $frameScope];
        // The engine names its step ("Resuming from saved frames (1200 of 29489)", "Retrying a temporary error", "Encoding video"); its percent
        // already counts reused frames, so a resumed render starts where the last one stopped instead of at 0.
        $this->engine->render($manifest, $abs, $abs, $mp4, fn (int $p, ?string $step = null) => $progress((int) round(50 + $p * 0.44), self::engineStage($p, $step)), $resume);

        // 4. SUBTITLES and poster
        $progress(96, 'Writing subtitles');
        $disk->put($rel . '/subtitles.vtt', $this->subtitles->vtt($cues));
        $disk->put($rel . '/subtitles.srt', $this->subtitles->srt($cues));
        $poster = $this->engine->poster($mp4, "{$abs}/poster.png") ? $rel . '/poster.png' : null;

        return ['video' => $videoOutputPath ?? $rel . '/video.mp4', 'vtt' => $rel . '/subtitles.vtt', 'srt' => $rel . '/subtitles.srt', 'poster' => $poster, 'seconds' => $cursor, 'scenes' => $report];
    }

    /**
     * Cinematic 3D: the chapter's concepts for the engine's compiler, plus the director's picture choices (one batched model call, cached in the
     * work folder). The director never blocks a render: without a model, or on any failure, the compiler's own choices are used.
     *
     * @param array<string,mixed> $meta `brief` (ChapterBrief::build) and `sub_institute_id`, given by RenderVideoJob for this style
     * @return array{concepts3d:list<mixed>,hints3d:object}
     */
    private function direct3d(array $scenes, array $meta, string $abs): array
    {
        $brief = (array) ($meta['brief'] ?? []);
        $hints = [];
        try {
            if ($brief !== [] && PlanCompleter::configured($meta['sub_institute_id'] ?? null)) {
                $out = $this->director->direct($scenes, $brief + ['standard' => (string) ($meta['standard'] ?? '')], $abs, PlanCompleter::make($meta['sub_institute_id'] ?? null));
                $hints = (array) ($out['hints'] ?? []);
            }
        } catch (Throwable $e) {
            Log::warning('Cinematic 3D director skipped', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return ['concepts3d' => array_values((array) ($brief['concepts'] ?? [])), 'hints3d' => (object) $hints];
    }
}
