<?php

namespace App\Services\VideoGeneration;

use Closure;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * The voice of the video, generated on this server's CPU with the free Indic Tiny TTS (Indian English female and male) and Praat prosody edits.
 * No network, no key, no quota (the Gemini speech call this replaces is gone from the video pipeline).
 *
 * For a whole video in one go:
 *   1. ANALYSE   analyze.mjs from VOICE_ENGINE_DIR reads every scene's narration (plus the concept difficulty and the plan's own voice direction) and decides,
 *                sentence by sentence, the speed, pitch, range, loudness, stressed words and pauses. Harder concepts are spoken more slowly.
 *   2. CACHE     each scene is keyed by what will actually be spoken (its analysed sentences, the voice, the base speed and the engine's own code).
 *                A scene whose key is already stored is not synthesised again; editing one scene's narration re-voices only that scene.
 *   3. RENDER    render.py from VOICE_ENGINE_DIR synthesises the scenes that are not cached, one WAV per scene with exact sentence and word times.
 *   4. STORE     the scenes' audio and timings are copied into the project's folder (the video and the subtitles read them from there).
 *
 * Failures are VoiceException with a short, safe message; the render job records the stage as "voice" so a retry starts there.
 */
class LocalVoice
{
    /** @param null|Closure(list<string>,string,array<string,string>,int):array{code:int,out:string,err:string} $runner replaced in tests */
    public function __construct(private readonly EngineReadiness $readiness = new EngineReadiness(), private readonly ?Closure $runner = null)
    {
    }

    public function dir(): string
    {
        return (string) config('video_generation.voice.dir');
    }

    /** The voices a project may choose: key => engine voice name, base speed, label. @return array<string,array{engine:string,base_speed:float,label:string}> */
    public function voices(): array
    {
        return (array) config('video_generation.voice.voices');
    }

    /** The configured Python, else the engine's own virtualenv, else one on PATH. Null when none is found. */
    public function python(): ?string
    {
        $configured = trim((string) config('video_generation.voice.python'));
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }
        $isWin = DIRECTORY_SEPARATOR === '\\';
        foreach ([$this->dir() . ($isWin ? '/.venv/Scripts/python.exe' : '/.venv/bin/python')] as $f) {
            if (is_file($f)) {
                return $f;
            }
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $d) {
            foreach ($isWin ? ['python.exe'] : ['python3', 'python'] as $name) {
                $f = rtrim($d, '/\\') . DIRECTORY_SEPARATOR . $name;
                // The Microsoft Store "python.exe" in WindowsApps is only a launcher and does not run scripts.
                if ($d !== '' && is_file($f) && !str_contains($f, 'WindowsApps')) {
                    return $f;
                }
            }
        }

        return null;
    }

    /** Is the voice engine usable here? Python, its packages and the model weights. @return array<string,mixed> */
    public function check(): array
    {
        $dir = $this->dir();
        $base = ['ok' => false, 'problems' => [], 'python' => null];
        if (!is_file($dir . '/render.py')) {
            return ['problems' => ['The local voice engine is not deployed at VOICE_ENGINE_DIR.']] + $base;
        }
        $python = $this->python();
        if ($python === null) {
            return ['problems' => ['Python was not found for the local voice engine. Install Python 3.10+ and VOICE_ENGINE_DIR/requirements.txt, or set VOICE_ENGINE_PYTHON.']] + $base;
        }
        $res = $this->run([$python, '-I', 'check.py'], $dir, 60);
        $json = json_decode($res['out'], true);
        if (!is_array($json)) {
            return ['problems' => ['The voice engine check did not answer' . ($res['err'] !== '' ? ': ' . mb_substr(trim($res['err']), 0, 120) : '.')], 'python' => $python] + $base;
        }
        $json['python_path'] = $python;
        $json['problems'] = array_values(array_map('strval', (array) ($json['problems'] ?? [])));

        return $json + $base;
    }

    /** A RIFF/WAVE file whose data chunk is all there (a file cut short by a killed copy or a disk error is not). */
    public static function wavLooksWhole(string $file): bool
    {
        $size = @filesize($file);
        $fh = $size !== false && $size > 44 ? @fopen($file, 'rb') : false;
        if ($fh === false) {
            return false;
        }
        try {
            $head = (string) fread($fh, (int) min($size, 65536));
        } finally {
            fclose($fh);
        }
        if (substr($head, 0, 4) !== 'RIFF' || substr($head, 8, 4) !== 'WAVE') {
            return false;
        }
        for ($i = 12; $i + 8 <= strlen($head);) {
            $len = unpack('V', substr($head, $i + 4, 4))[1];
            if (substr($head, $i, 4) === 'data') {
                return $len > 0 && $i + 8 + $len <= $size;
            }
            $i += 8 + $len + ($len % 2);
        }

        return false;
    }

    /** Changes whenever the engine's own code or delivery rules change, so cached audio from an older engine is never reused. */
    public function engineVersion(): string
    {
        $parts = [];
        foreach (['render.py', 'analyze.mjs', 'profiles.json', 'capabilities.json', 'engine/tiny_prosody.py'] as $f) {
            $parts[] = is_file($this->dir() . '/' . $f) ? md5_file($this->dir() . '/' . $f) : '-';
        }

        return substr(md5(implode('|', $parts)), 0, 12);
    }

    /**
     * @param list<array<string,mixed>> $scenes  ALL the plan's scenes (id, title, narration, concept_ids, visual.template, voice_direction): the analysis needs the whole chapter
     *                                          for context (which concepts are hard, how a scene follows the last)
     * @param null|list<string> $only             speak only these scene ids (a sample, or one revised scene); null = all
     * @param array<string,mixed> $source        {concepts:[{id,name}], concept_difficulty:[{concept_id,score}]}
     * @param null|callable(int,string):void $progress percent 0-100 of the voice step, and what it is doing
     * @return array<string,array{seconds:float,timings:list<array<string,mixed>>,cached:bool,key:string,intents:list<string>}> by scene id
     */
    public function synthesize(array $scenes, array $source, string $voiceKey, string $rel, ?callable $progress = null, ?array $only = null): array
    {
        $progress ??= static fn (int $p, string $s) => null;
        $voices = $this->voices();
        $voice = $voices[$voiceKey] ?? ($voices['en-IN-female'] ?? ['engine' => 'female', 'base_speed' => 0.91]);
        $python = $this->python();
        if ($python === null) {
            throw new VoiceException('The local voice engine is not ready: Python was not found.');
        }

        $disk = Storage::disk((string) config('video_generation.work_disk'));
        $work = trim($rel, '/') . '/voice';
        $disk->makeDirectory($work);
        $disk->makeDirectory(trim($rel, '/') . '/audio');
        $disk->makeDirectory(trim((string) config('video_generation.work_dir'), '/') . '/cache/voice');
        $abs = fn (string $p) => rtrim(str_replace('\\', '/', $disk->path($p)), '/');

        // 1. ANALYSE
        $input = [
            'scenes' => array_map(fn ($s, $i) => [
                'id' => (string) $s['id'], 'n' => $i + 1, 'title' => (string) $s['title'], 'template' => (string) ($s['visual']['template'] ?? ''),
                'narration' => (string) $s['narration'], 'concepts' => array_map('intval', (array) ($s['concept_ids'] ?? [])), 'direction' => (array) ($s['voice_direction'] ?? []),
            ], $scenes, array_keys($scenes)),
            'source' => $source,
        ];
        $disk->put($work . '/input.json', json_encode($input, JSON_UNESCAPED_UNICODE));
        $progress(2, 'Analysing the narration');
        $res = $this->run([$this->readiness->node(), 'analyze.mjs', $abs($work . '/input.json'), $abs($work . '/plan.json')], $this->dir(), 120, $this->readiness->env());
        if ($res['code'] !== 0 || !$disk->exists($work . '/plan.json')) {
            throw new VoiceException('The narration could not be analysed: ' . mb_substr(trim($res['err'] ?: $res['out']), 0, 140));
        }
        $plan = json_decode((string) $disk->get($work . '/plan.json'), true);
        $byScene = [];
        foreach ((array) ($plan['sentences'] ?? []) as $s) {
            $byScene[(string) $s['sceneId']][] = $s;
        }

        // 2. CACHE
        $version = $this->engineVersion();
        $cacheDir = trim((string) config('video_generation.work_dir'), '/') . '/cache/voice';
        $keys = [];
        $missing = [];
        foreach ($scenes as $s) {
            $id = (string) $s['id'];
            if ($only !== null && !in_array($id, $only, true)) {
                continue;
            }
            $keys[$id] = sha1($version . '|' . $voice['engine'] . '|' . $voice['base_speed'] . '|' . json_encode($byScene[$id] ?? []));
            // a cached WAV that is cut short or not a WAV at all (disk error, killed copy) is spoken again instead of failing the render later
            if (!$disk->exists("{$cacheDir}/{$keys[$id]}.wav") || !$disk->exists("{$cacheDir}/{$keys[$id]}.json") || !self::wavLooksWhole($disk->path("{$cacheDir}/{$keys[$id]}.wav"))) {
                $missing[] = $id;
            }
        }

        // 3. RENDER the scenes that are not cached (one Python run: the model loads once)
        if ($missing !== []) {
            $progress(8, 'Speaking ' . count($missing) . ' scene(s)');
            $outDir = $work . '/out';
            $disk->deleteDirectory($outDir);
            $cmd = [$python, '-I', 'render.py', $abs($work . '/plan.json'), $abs($outDir), '--voice', (string) $voice['engine'], '--base-speed', (string) $voice['base_speed'],
                '--scenes', implode(',', $missing), '--lead-ms', (string) config('video_generation.voice.lead_ms', 200), '--tail-ms', (string) config('video_generation.voice.tail_ms', 700),
                '--threads', (string) config('video_generation.voice.threads', 4)];
            $done = 0;
            $res = $this->run($cmd, $this->dir(), (int) config('video_generation.voice.timeout_seconds', 1800), $this->pythonEnv(), function (string $line) use (&$done, $missing, $progress) {
                if (str_starts_with($line, 'scene ')) {
                    $done++;
                    $progress(8 + (int) round(80 * $done / max(1, count($missing))), 'Spoke scene ' . $done . ' of ' . count($missing));
                }
            });
            if ($res['code'] !== 0 || !$disk->exists($outDir . '/manifest.json')) {
                throw new VoiceException('The local voice engine failed: ' . mb_substr(trim($res['err'] ?: $res['out']), -160));
            }
            $manifest = json_decode((string) $disk->get($outDir . '/manifest.json'), true);
            foreach ((array) ($manifest['scenes'] ?? []) as $m) {
                $id = (string) $m['id'];
                if (!isset($keys[$id])) {
                    continue;
                }
                $disk->put("{$cacheDir}/{$keys[$id]}.wav", (string) $disk->get($outDir . '/' . $m['file']));
                $disk->put("{$cacheDir}/{$keys[$id]}.json", json_encode(['seconds' => $m['seconds'], 'sentences' => $m['sentences']]));
            }
            $disk->deleteDirectory($outDir);
        }

        // 4. STORE in the project folder and return the timings
        $result = [];
        foreach ($scenes as $s) {
            $id = (string) $s['id'];
            if (!isset($keys[$id])) {
                continue;
            }
            $meta = json_decode((string) $disk->get("{$cacheDir}/{$keys[$id]}.json"), true);
            if (!is_array($meta) || !$disk->exists("{$cacheDir}/{$keys[$id]}.wav")) {
                throw new VoiceException("The voice for scene {$id} was not produced.");
            }
            $disk->put(trim($rel, '/') . "/audio/{$id}.wav", (string) $disk->get("{$cacheDir}/{$keys[$id]}.wav"));
            $disk->put(trim($rel, '/') . "/audio/{$id}.json", json_encode(['key' => $keys[$id], 'voice' => $voiceKey] + $meta));
            $result[$id] = [
                'seconds' => (float) $meta['seconds'],
                'timings' => array_map(fn ($x) => ['text' => (string) $x['text'], 'start' => (float) $x['start'], 'end' => (float) $x['end'], 'words' => array_map(fn ($w) => ['word' => (string) $w['word'], 'start' => (float) $w['start'], 'end' => (float) $w['end']], (array) ($x['words'] ?? []))], (array) $meta['sentences']),
                'cached' => !in_array($id, $missing, true),
                'key' => $keys[$id],
                'intents' => array_values(array_unique(array_column((array) $meta['sentences'], 'intent'))),
            ];
        }
        $progress(100, 'Voice ready');

        return $result;
    }

    /** @return array<string,string> */
    private function pythonEnv(): array
    {
        $env = ['PYTHONIOENCODING' => 'utf-8'];
        $model = trim((string) config('video_generation.voice.model_dir'));
        if ($model !== '') {
            $env['VOICE_MODEL_DIR'] = $model;
        }

        return $env;
    }

    /**
     * @param list<string> $cmd
     * @param array<string,string> $env
     * @param null|callable(string):void $onLine
     * @return array{code:int,out:string,err:string}
     */
    private function run(array $cmd, string $cwd, int $timeout, array $env = [], ?callable $onLine = null): array
    {
        if ($this->runner) {
            return ($this->runner)($cmd, $cwd, $env, $timeout);
        }
        try {
            $p = new Process($cmd, $cwd, $env === [] ? $this->pythonEnv() : $env);
            $p->setTimeout($timeout);
            $p->run($onLine ? function (string $type, string $buffer) use ($onLine) {
                foreach (preg_split('/\r?\n/', $buffer) ?: [] as $line) {
                    if ($line !== '') {
                        $onLine($line);
                    }
                }
            } : null);

            return ['code' => (int) $p->getExitCode(), 'out' => $p->getOutput(), 'err' => $p->getErrorOutput()];
        } catch (\Throwable $e) {
            return ['code' => 1, 'out' => '', 'err' => $e->getMessage()];
        }
    }
}
