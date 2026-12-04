<?php

namespace App\Services\VideoGeneration;

use Illuminate\Support\Facades\Log;
use RuntimeException;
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
     * @param null|callable(int):void $progress percent 0-100 of the engine's own work
     */
    public function render(array $manifest, string $workDir, string $publicDir, string $outMp4, ?callable $progress = null): void
    {
        $engine = (string) config('video_generation.engine.dir');
        $manifestPath = rtrim($workDir, '/\\') . '/manifest.json';
        file_put_contents($manifestPath, json_encode($manifest, JSON_UNESCAPED_UNICODE));

        $p = new Process([
            $this->readiness->node(), 'scripts/render.mjs',
            '--manifest', $manifestPath, '--public', $publicDir, '--out', $outMp4,
            '--concurrency', (string) max(1, (int) config('video_generation.engine.concurrency', 2)),
        ], $engine, $this->readiness->env());
        $p->setTimeout((int) config('video_generation.engine.timeout_seconds', 7200));

        $last = '';
        $p->run(function (string $type, string $buffer) use ($progress, &$last) {
            foreach (preg_split('/\r?\n/', $buffer) ?: [] as $line) {
                if (preg_match('/^PROGRESS (\d+)/', $line, $m) && $progress) {
                    $progress((int) $m[1]);
                } elseif (str_starts_with($line, 'ERROR ')) {
                    $last = substr($line, 6);
                }
            }
        });

        if ($p->getExitCode() === 3) {
            throw new RuntimeException('Rendering is blocked: the video engine has no renderer for ' . trim(str_replace('UNSUPPORTED_VISUALS', '', $last)) . '.');
        }
        if (!$p->isSuccessful() || !is_file($outMp4) || filesize($outMp4) < 10000) {
            Log::error('Video engine failed', ['exit' => $p->getExitCode(), 'last' => $last, 'stderr' => mb_substr($p->getErrorOutput(), -1500)]);

            throw new RuntimeException('The video engine could not render the video' . ($last !== '' ? ': ' . mb_substr($last, 0, 160) : '.'));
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
