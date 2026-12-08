<?php

namespace App\Services\VideoGeneration;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The only place the Remotion engine is run. Laravel writes a manifest (the approved plan's scenes with the REAL audio timings) and this
 * runs `node scripts/render.mjs` from VIDEO_ENGINE_DIR, reading "PROGRESS <n>" lines. The engine refuses a manifest that names a visual it has no
 * renderer for (exit 3), so an unsupported scene stops the render instead of being drawn as something else.
 */
class EngineBridge
{
    public function __construct(private readonly EngineReadiness $readiness = new EngineReadiness())
    {
    }

    /**
     * @param array<string,mixed> $manifest
     * @param string $publicDir directory whose audio/ folder holds the scene WAVs the manifest names
     * @param null|callable(int,?string):void $progress percent 0-100 of the engine's own work, and the engine's current step in words ("Encoding video")
     * @param null|array{dir:string,scope:array<string,int>} $resume where frames are kept between attempts (null = a one-off render that keeps nothing)
     */
    public function render(array $manifest, string $workDir, string $publicDir, string $outMp4, ?callable $progress = null, ?array $resume = null): void
    {
        $engine = (string) config('video_generation.engine.dir');
        $manifestPath = rtrim($workDir, '/\\') . '/manifest.json';
        file_put_contents($manifestPath, json_encode($manifest, JSON_UNESCAPED_UNICODE));

        $argv = [
            $this->readiness->node(), 'scripts/render.mjs',
            '--manifest', $manifestPath, '--public', $publicDir, '--out', $outMp4,
            '--concurrency', (string) max(1, (int) config('video_generation.engine.concurrency', 2)),
            '--chunk', (string) max(30, (int) config('video_generation.frames.chunk', 600)),
        ];
        $locks = new RenderLocks();
        $held = [];
        try {
            if ($resume !== null) {
                $framesDir = rtrim($resume['dir'], '/\\');
                if (!is_dir($framesDir) && !mkdir($framesDir, 0775, true) && !is_dir($framesDir)) {
                    throw new RuntimeException('Could not prepare the frame folder for this video.');
                }
                // One render per project at a time: two writers on the same frame folder would fight over the checkpoint.
                $held[] = $locks->project($framesDir);
                $this->assertDiskRoom($framesDir, $manifest);
                $argv = array_merge($argv, ['--frames-dir', $framesDir, '--scope', json_encode($resume['scope'])]);
            }
            // A host renders at most N videos at once; a slot is released by the OS if this process dies, so a killed worker never blocks the others.
            $held[] = $locks->slot((int) config('video_generation.frames.max_concurrent_renders', 1), (int) config('video_generation.frames.slot_wait_seconds', 1800));

            $p = new Process($argv, $engine, $this->readiness->env());
            $p->setTimeout((int) config('video_generation.engine.timeout_seconds', 7200));

            $last = '';
            $pct = 0;
            $stage = null;
            $p->run(function (string $type, string $buffer) use ($progress, &$last, &$pct, &$stage) {
                foreach (preg_split('/\r?\n/', $buffer) ?: [] as $line) {
                    if (preg_match('/^PROGRESS (\d+)/', $line, $m) && $progress) {
                        $pct = (int) $m[1];
                        $progress($pct, $stage);
                    } elseif (str_starts_with($line, 'STAGE ') && $progress) {
                        // the engine's own step ("Resuming from saved frames (1200 of 29489)", "Retrying a temporary error"), shown to the teacher as is
                        $stage = mb_substr(trim(substr($line, 6)), 0, 100);
                        $progress($pct, $stage);
                    } elseif (str_starts_with($line, 'RETRY ') || str_starts_with($line, 'HIJACK ')) {
                        Log::warning('Video engine retried a temporary error', ['detail' => mb_substr($line, 0, 300)]);
                    } elseif (str_starts_with($line, 'ERROR ')) {
                        $last = substr($line, 6);
                    } elseif (str_starts_with($line, 'FALLBACK ')) {
                        // Cinematic 3D: a scene drawn another way (Three.js instead of Blender, or its template). The video still renders.
                        Log::warning('Video engine fallback', ['detail' => mb_substr(substr($line, 9), 0, 300)]);
                    }
                }
            });
        } catch (ProcessTimedOutException) {
            Log::error('Video engine timed out', ['frames_kept' => $this->framesKept($resume), 'total' => $this->totalFrames($manifest)]);

            throw new RuntimeException($this->resumeMessage('The render took longer than the allowed ' . (int) config('video_generation.engine.timeout_seconds', 7200) . ' seconds.', $resume, $manifest));
        } finally {
            foreach ($held as $h) {
                $h?->release();
            }
        }

        if ($p->getExitCode() === 3) {
            throw new RuntimeException('Rendering is blocked: the video engine has no renderer for ' . trim(str_replace('UNSUPPORTED_VISUALS', '', $last)) . '.');
        }
        // Exits a plain Retry may not fix get words a teacher can act on (or pass to the administrator). Saved frames are kept in every case.
        if ($p->getExitCode() === 4) {
            Log::error('Video engine found missing assets', ['last' => $last]);

            throw new RuntimeException('Some narration audio or pictures for this video are missing or damaged (' . mb_substr(trim(str_replace('ASSETS_MISSING', '', $last)), 0, 160) . '). Press Retry: missing voice-over is made again.');
        }
        if ($p->getExitCode() === 5) {
            Log::error('Video engine found no free port', ['last' => $last, 'from' => (int) config('video_generation.engine.port', 3410)]);

            throw new RuntimeException($this->resumeMessage('The video engine could not start because its network ports on the server are busy. Ask the administrator to free them or change VIDEO_ENGINE_PORT, then press Retry.', $resume, $manifest));
        }
        if ($p->getExitCode() === 6) {
            throw new RuntimeException($this->resumeMessage('There is not enough free disk space on the server to render this video. Free some space and press Retry.', $resume, $manifest));
        }
        if (!$p->isSuccessful() || !is_file($outMp4) || filesize($outMp4) < 10000) {
            Log::error('Video engine failed', ['exit' => $p->getExitCode(), 'last' => $last, 'stderr' => mb_substr($p->getErrorOutput(), -1500)]);

            throw new RuntimeException($this->resumeMessage('The video engine could not render the video' . ($last !== '' ? ': ' . mb_substr($last, 0, 120) : '.'), $resume, $manifest));
        }
    }

    /** Tells the teacher that work is saved: the failure message is what the Retry button sits under. */
    private function resumeMessage(string $reason, ?array $resume, array $manifest): string
    {
        $kept = $this->framesKept($resume);

        return $kept > 0
            ? $reason . ' ' . number_format($kept) . ' of ' . number_format($this->totalFrames($manifest)) . ' frames are saved; Retry continues from there.'
            : $reason;
    }

    private function totalFrames(array $manifest): int
    {
        return (int) array_sum(array_map(fn ($s) => (int) ($s['durationInFrames'] ?? 0), (array) ($manifest['scenes'] ?? [])));
    }

    /** Frames on disk for this job (a partly written chunk is not counted: the engine only keeps whole files). */
    private function framesKept(?array $resume): int
    {
        if ($resume === null) {
            return 0;
        }
        $n = 0;
        foreach (glob(rtrim($resume['dir'], '/\\') . '/*/f-*.jpg') ?: [] as $_) {
            $n++;
        }

        return $n;
    }

    /** Refuses to start a render that cannot finish for lack of disk, and says so in words the teacher can pass on. Kept frames stay. */
    private function assertDiskRoom(string $framesDir, array $manifest): void
    {
        $need = $this->totalFrames($manifest) * (int) config('video_generation.frames.estimated_bytes_per_frame', 400000);
        $reserve = (int) round((float) config('video_generation.frames.min_free_gb', 10) * 1073741824);
        $free = @disk_free_space($framesDir);
        if ($free === false) {
            return;
        }
        $have = 0;
        foreach (glob($framesDir . '/*/f-*.jpg') ?: [] as $f) {
            $have += (int) @filesize($f);
        }
        if ($free < max(0, $need - $have) + $reserve) {
            Log::error('Not enough disk for a video render', ['free_gb' => round($free / 1073741824, 1), 'need_gb' => round(max(0, $need - $have) / 1073741824, 1)]);

            throw new RuntimeException('There is not enough free disk space on the server to render this video. Free some space and press Retry; saved frames are kept.');
        }
    }
    /** One still frame of a finished MP4 (the poster); a failure is not fatal. */
    public function poster(string $mp4, string $png, float $atSeconds = 1.5): bool
    {
        $ffmpeg = $this->readiness->ffmpeg();
        if (!$ffmpeg) {
            return false;
        }
        $p = new Process([$ffmpeg, '-y', '-loglevel', 'error', '-ss', (string) $atSeconds, '-i', $mp4, '-frames:v', '1', $png]);
        $p->setTimeout(120);
        $p->run();

        return $p->isSuccessful() && is_file($png);
    }
}
