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
    ) {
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

        return $this->voice->synthesize($scenes, $source, (string) ($config['voice'] ?? 'en-IN-female'), $rel, $progress, $only);
    }

    /**
     * The whole pipeline for a list of scenes. Project renders pass a temporary MP4 path; samples default to the work disk.
     *
     * @param list<array<string,mixed>> $scenes
     * @param array<string,mixed> $config   the project's video configuration (voice, subtitles)
     * @param array<string,mixed> $meta     title, chapter, subject, standard, source
     * @param null|callable(int,string):void $progress
     * @return array{video:string,vtt:string,srt:string,poster:?string,seconds:float,scenes:list<array<string,mixed>>}
     */
    public function renderScenes(array $scenes, array $config, array $meta, string $rel, ?callable $progress, bool $burnCaptions, ?string $videoOutputPath = null): array
    {
        $progress ??= static fn (int $p, string $s) => null;
        if ($scenes === []) {
            throw new RuntimeException('There is no approved plan to render.');
        }

        // 1. GATE: before any work is done.
        $gate = $this->validator->visuals($scenes);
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
            fn (int $p, string $s) => $progress((int) round(2 + 46 * $p / 100), $s), array_map(fn ($s) => (string) $s['id'], $scenes));

        $manifestScenes = [];
        $report = [];
        $cursor = 0.0;
        $subCues = [];
        foreach ($scenes as $scene) {
            $a = $audio[(string) $scene['id']];
            $frames = (int) ceil($a['seconds'] * $fps);
            $sentenceFrames = [];
            foreach ($a['timings'] as $t) {
                $sentenceFrames[] = ['text' => $t['text'], 'startFrame' => (int) round($t['start'] * $fps), 'endFrame' => (int) round($t['end'] * $fps)];
                $subCues[] = [
                    'text' => $t['text'], 'start' => $cursor + $t['start'], 'end' => $cursor + $t['end'],
                    'words' => array_map(fn ($w) => ['word' => $w['word'], 'start' => $cursor + $w['start'], 'end' => $cursor + $w['end']], $t['words'] ?? []),
                ];
            }
            $beats = [];
            foreach ((array) ($scene['visual']['animation_sequence'] ?? []) as $b) {
                $k = max(1, min(count($sentenceFrames), (int) $b['at_sentence']));
                $beats[] = ['frame' => $sentenceFrames[$k - 1]['startFrame'], 'action' => (string) $b['action']];
            }
            $manifestScenes[] = [
                'id' => (string) $scene['id'], 'title' => (string) $scene['title'], 'template' => (string) $scene['visual']['template'],
                'params' => (object) ($scene['visual']['params'] ?? []), 'onScreenText' => array_values((array) ($scene['on_screen_text'] ?? [])),
                'beats' => $beats, 'sentences' => $sentenceFrames, 'durationInFrames' => $frames, 'audio' => "audio/{$scene['id']}.wav",
                'concepts' => array_map('strval', (array) ($scene['concept_ids'] ?? [])),
            ];
            $report[] = ['id' => $scene['id'], 'template' => $scene['visual']['template'], 'seconds' => round($a['seconds'], 2), 'sentences' => count($sentenceFrames), 'voice' => $a['cached'] ? 'cached' : 'spoken'];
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
        $progress(50, 'Rendering animations');
        $mp4 = $videoOutputPath ?? "{$abs}/video.mp4";
        $this->engine->render($manifest, $abs, $abs, $mp4, fn (int $p) => $progress((int) round(50 + $p * 0.44), 'Rendering animations (' . $p . '%)'));

        // 4. SUBTITLES and poster
        $progress(96, 'Writing subtitles');
        $disk->put($rel . '/subtitles.vtt', $this->subtitles->vtt($cues));
        $disk->put($rel . '/subtitles.srt', $this->subtitles->srt($cues));
        $poster = $this->engine->poster($mp4, "{$abs}/poster.png") ? $rel . '/poster.png' : null;

        return ['video' => $videoOutputPath ?? $rel . '/video.mp4', 'vtt' => $rel . '/subtitles.vtt', 'srt' => $rel . '/subtitles.srt', 'poster' => $poster, 'seconds' => $cursor, 'scenes' => $report];
    }
}
