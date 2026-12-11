<?php

namespace App\Services\VideoGeneration;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;

/**
 * Can THIS host render a video? Runs scripts/check.mjs from VIDEO_ENGINE_DIR (Node, Remotion, its ffmpeg/ffprobe, a headless browser) and keeps the
 * answer for a minute. The engine is run by the queue worker, so the check must be made on the same host as the worker.
 */
class EngineReadiness
{
    /** @return array{ok:bool,problems:list<string>,node:?string,remotion:?string,ffmpeg:?string,ffprobe:?string,browser:?string,license:?string,voice:array<string,mixed>} */
    public function check(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('video-engine-readiness');
        }

        return Cache::remember('video-engine-readiness', 60, fn () => $this->run());
    }

    public function ok(): bool
    {
        return $this->check()['ok'];
    }

    public function ffmpeg(): ?string
    {
        return $this->check()['ffmpeg'] ?? null;
    }

    /**
     * Both halves of the render pipeline: the Remotion engine (Node, Remotion, its ffmpeg/ffprobe, a headless browser) and the local voice engine
     * (Python, its packages, the model weights). Every problem from either is listed, so a teacher or an administrator sees all of them at once.
     *
     * @return array<string,mixed>
     */
    private function run(): array
    {
        $video = $this->runVideo();
        $voice = (new LocalVoice($this))->check();

        // The flag is on but the planner side of the visual engine v2 was not deployed with the engine: say so now, not when a plan fails to check.
        $v2Missing = VisualEngineV2::enabled() && !(new VisualEngineV2($this))->available();

        return array_merge($video, [
            'ok' => (bool) $video['ok'] && (bool) ($voice['ok'] ?? false) && !$v2Missing,
            'problems' => array_values(array_merge($video['problems'], array_map(fn ($p) => 'Voice: ' . $p, $voice['problems'] ?? []), $v2Missing ? ['Visual engine v2 is enabled but its planner files (scripts/v2-plan.mjs, src/v2) are missing from VIDEO_ENGINE_DIR.'] : [])),
            'voice' => $voice,
        ]);
    }

    /** @return array<string,mixed> */
    private function runVideo(): array
    {
        $dir = (string) config('video_generation.engine.dir');
        $base = ['ok' => false, 'problems' => [], 'node' => null, 'remotion' => null, 'ffmpeg' => null, 'ffprobe' => null, 'browser' => null, 'license' => null];
        if (!is_file($dir . '/scripts/check.mjs')) {
            return ['problems' => ['The video engine is not deployed at VIDEO_ENGINE_DIR.']] + $base;
        }
        if (!is_dir($dir . '/node_modules')) {
            return ['problems' => ['The video engine dependencies are missing: run "npm ci" in VIDEO_ENGINE_DIR.']] + $base;
        }
        try {
            $p = new Process([$this->node(), 'scripts/check.mjs'], $dir, $this->env());
            $p->setTimeout(60);
            $p->run();
            $json = json_decode($p->getOutput(), true);
        } catch (\Throwable) {
            return ['problems' => ['Node.js was not found on this server.']] + $base;
        }
        if (!is_array($json)) {
            return ['problems' => ['The video engine check did not answer.']] + $base;
        }

        return [
            'ok' => (bool) ($json['ok'] ?? false),
            'problems' => array_values(array_map('strval', (array) ($json['problems'] ?? []))),
            'node' => $json['node'] ?? null, 'remotion' => $json['remotion'] ?? null, 'ffmpeg' => $json['ffmpeg'] ?? null,
            'ffprobe' => $json['ffprobe'] ?? null, 'browser' => $json['browser'] ?? null, 'license' => $json['license'] ?? null,
        ];
    }

    /**
     * The Node.js executable. A web server or a queue worker is often started from a shell whose PATH has no Node (XAMPP, a service), so
     * "node" alone is not enough: the configured path, then PATH, then the usual install folders.
     */
    public function node(): string
    {
        $configured = trim((string) config('video_generation.engine.node', 'node'));
        if ($configured !== '' && $configured !== 'node' && is_file($configured)) {
            return $configured;
        }
        $isWin = DIRECTORY_SEPARATOR === '\\';
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $f = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . ($isWin ? 'node.exe' : 'node');
            if ($dir !== '' && is_file($f)) {
                return $f;
            }
        }
        $candidates = $isWin
            ? [(string) getenv('ProgramFiles') . '\\nodejs\\node.exe', (string) getenv('ProgramFiles(x86)') . '\\nodejs\\node.exe', (string) getenv('LOCALAPPDATA') . '\\Programs\\nodejs\\node.exe', (string) getenv('APPDATA') . '\\npm\\node.exe']
            : ['/usr/local/bin/node', '/usr/bin/node', '/opt/homebrew/bin/node', '/snap/bin/node'];
        foreach ($candidates as $f) {
            if ($f !== '' && is_file($f)) {
                return $f;
            }
        }

        return $configured !== '' ? $configured : 'node';
    }

    /** @return array<string,string> */
    public function env(): array
    {
        $env = [];
        // Windows: PHP's built-in server hands child processes a stripped environment, and Node aborts at start-up ("Assertion failed:
        // CSPRNG") without SystemRoot. The CLI has it, the web request did not, so the engine looked "not ready" only in the browser.
        foreach (['SystemRoot', 'windir', 'TEMP', 'TMP', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'ProgramData', 'ComSpec'] as $name) {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                $env[$name] = $value;
            }
        }
        if (DIRECTORY_SEPARATOR === '\\' && !isset($env['SystemRoot'])) {
            $env['SystemRoot'] = 'C:\\Windows';
        }
        $browser = trim((string) config('video_generation.engine.browser'));
        if ($browser !== '') {
            $env['VIDEO_ENGINE_BROWSER'] = $browser;
        }
        // The engine's own port range and retry count (render-guard.mjs reads them).
        $env['VIDEO_ENGINE_PORT'] = (string) max(1024, (int) config('video_generation.engine.port', 3410));
        $env['VIDEO_ENGINE_PORT_SPAN'] = (string) max(1, (int) config('video_generation.engine.port_span', 40));
        $env['VIDEO_ENGINE_ATTEMPTS'] = (string) max(1, (int) config('video_generation.engine.attempts', 3));
        // Optional Blender for Cinematic 3D scene backgrounds (render.mjs ignores it for every other style).
        $blender = trim((string) config('video_generation.cinematic_3d.blender_path', ''));
        if ($blender !== '' && (bool) config('video_generation.cinematic_3d.enabled', false)) {
            $env['VIDEO_BLENDER_PATH'] = $blender;
            $env['VIDEO_BLENDER_MAX_SECONDS'] = (string) max(0, (int) config('video_generation.cinematic_3d.blender_max_seconds', 90));
        }
        // The engine may start helper processes by name: keep Node's own folder on PATH.
        $node = $this->node();
        if (is_file($node)) {
            $env['PATH'] = dirname($node) . PATH_SEPARATOR . (string) getenv('PATH');
        }

        return $env;
    }
}
