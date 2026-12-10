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
 *
 * Universal video engine (Phase 1), behind config('video_generation.features'), all off by default:
 *   multilingual_voice  the project's narration language (en-IN, hi-IN, gu-IN) is read, with its own voice model folder (voice.models)
 *   math_speech         maths in the narration is spoken as words by edu-core while the subtitles keep the symbols
 * The "new path" is: multilingual_voice on and a language other than en-IN, or math_speech on. Only then does the analysis input carry `language` and
 * `features`, the cache key include them and the edu-core version, and the manifest's extra sentence fields (spoken, lang, mapping, tokens, cues) come
 * back in the timings. With both flags off (or en-IN with only multilingual_voice on) the input, the key and the timings are exactly what they were.
 */
class LocalVoice
{
    /** Canonical narration languages and their names for messages. */
    private const LANGUAGES = ['en-IN' => 'English', 'hi-IN' => 'Hindi', 'gu-IN' => 'Gujarati'];

    private const LANGUAGE_ALIASES = ['en' => 'en-IN', 'english' => 'en-IN', 'hi' => 'hi-IN', 'hindi' => 'hi-IN', 'gu' => 'gu-IN', 'gujarati' => 'gu-IN'];

    private ?string $eduCoreVersion = null;

    /** @param null|Closure(list<string>,string,array<string,string>,int):array{code:int,out:string,err:string} $runner replaced in tests */
    public function __construct(private readonly EngineReadiness $readiness = new EngineReadiness(), private readonly ?Closure $runner = null)
    {
    }

    public function dir(): string
    {
        return (string) config('video_generation.voice.dir');
    }

    public function eduCoreDir(): string
    {
        return (string) config('video_generation.edu_core_dir');
    }

    /** @return array{multilingual:bool,mathSpeech:bool} the engine's two input features, from the backend flags */
    public static function features(): array
    {
        return [
            'multilingual' => (bool) config('video_generation.features.multilingual_voice', false),
            'mathSpeech' => (bool) config('video_generation.features.math_speech', false),
        ];
    }

    /** Canonical code (en-IN, hi-IN, gu-IN) for a code or name such as "hi", "Hindi" or "gu_IN"; null when not supported. */
    public static function canonicalLanguage(?string $language): ?string
    {
        $raw = str_replace('_', '-', mb_strtolower(trim((string) $language)));
        if ($raw === '') {
            return 'en-IN';
        }
        foreach (array_keys(self::LANGUAGES) as $code) {
            if (mb_strtolower($code) === $raw) {
                return $code;
            }
        }

        return self::LANGUAGE_ALIASES[$raw] ?? null;
    }

    /** The narration language of a project's configuration: always en-IN (the option is ignored, as before) while the multilingual flag is off. */
    public static function languageFor(array $config): string
    {
        if (!self::features()['multilingual']) {
            return 'en-IN';
        }
        $given = trim((string) ($config['language'] ?? ''));

        return self::canonicalLanguage($given) ?? $given;
    }

    /** Languages a project may choose: just en-IN while the multilingual flag is off. @return list<string> */
    public static function supportedLanguages(): array
    {
        return self::features()['multilingual'] ? array_keys(self::LANGUAGES) : ['en-IN'];
    }

    /**
     * The voices a project may choose: key => engine voice name, base speed, label. Voices of other languages are listed only while the
     * multilingual flag is on, so the voice list a teacher sees does not change until then.
     *
     * @return array<string,array{engine:string,base_speed:float,label:string}>
     */
    public function voices(): array
    {
        $voices = (array) config('video_generation.voice.voices');

        return self::features()['multilingual'] ? $voices + (array) config('video_generation.voice.language_voices') : $voices;
    }

    /** @param array<string,array{engine:string,base_speed:float,label:string}> $voices */
    private function voiceFor(array $voices, string $voiceKey, string $language): array
    {
        if ($language === 'en-IN') {
            return $voices[$voiceKey] ?? ($voices['en-IN-female'] ?? ['engine' => 'female', 'base_speed' => 0.91]);
        }
        // A project keeps its en-IN voice choice when its language changes; the same gender in the new language is used.
        $wanted = str_starts_with($voiceKey, $language . '-') ? $voiceKey : $language . '-' . (str_ends_with($voiceKey, '-male') ? 'male' : 'female');
        $voice = $voices[$wanted] ?? $voices[$language . '-female'] ?? null;
        if ($voice === null) {
            throw new VoiceException('No voice is set up for ' . self::LANGUAGES[$language] . ' (' . $language . ').');
        }

        return $voice;
    }

    /** The voice model folder for a language: the legacy setting for en-IN; the per-language folder otherwise (empty when none is set). */
    private function configuredModelDir(string $language): string
    {
        $legacy = trim((string) config('video_generation.voice.model_dir'));
        if (!self::features()['multilingual']) {
            return $legacy;
        }
        $dir = trim((string) config('video_generation.voice.models.' . $language));

        return $language === 'en-IN' && $dir === '' ? $legacy : $dir;
    }

    /** True when the shared maths and language package is deployed (its entry points exist). */
    public function eduCorePresent(): bool
    {
        return is_dir($this->eduCoreDir()) && is_file($this->eduCoreDir() . '/package.json');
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

    /**
     * Is the voice engine usable here? Python, its packages and the model weights. With a feature on, also whether edu-core is deployed.
     * $language only matters while the multilingual flag is on: it picks which language's model folder is checked.
     *
     * @return array<string,mixed>
     */
    public function check(string $language = 'en-IN'): array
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
        $features = self::features();
        $lang = $features['multilingual'] ? self::canonicalLanguage($language) : 'en-IN';
        if ($lang === null) {
            return ['problems' => ['The narration language is not supported.'], 'python' => $python] + $base;
        }
        $modelDir = $this->configuredModelDir($lang);
        if ($features['multilingual'] && $lang !== 'en-IN' && ($modelDir === '' || !is_dir($modelDir))) {
            return ['problems' => [$this->missingModelMessage($lang)], 'python' => $python] + $base;
        }
        $res = $this->run([$python, '-I', 'check.py'], $dir, 60, $features['multilingual'] ? $this->pythonEnv($modelDir) : []);
        $json = json_decode($res['out'], true);
        if (!is_array($json)) {
            return ['problems' => ['The voice engine check did not answer' . ($res['err'] !== '' ? ': ' . mb_substr(trim($res['err']), 0, 120) : '.')], 'python' => $python] + $base;
        }
        $json['python_path'] = $python;
        $json['problems'] = array_values(array_map('strval', (array) ($json['problems'] ?? [])));
        if ($features['multilingual'] || $features['mathSpeech']) {
            $present = $this->eduCorePresent();
            $json['edu_core'] = ['present' => $present, 'version' => $present ? $this->eduCoreVersion() : null];
            if (!$present) {
                $json['problems'][] = 'The shared maths and language package (edu-core) is not deployed at EDU_CORE_DIR.';
                $json['ok'] = false;
            }
        }

        return $json + $base;
    }

    private function missingModelMessage(string $language): string
    {
        return 'The voice model for ' . self::LANGUAGES[$language] . ' (' . $language . ') is not installed on this server. Set VOICE_MODEL_DIR_' . strtoupper(substr($language, 0, 2)) . ' to its folder.';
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

    /**
     * Changes whenever the engine's own code or delivery rules change, so cached audio from an older engine is never reused.
     * models.json and the engine's lang/ folder are part of it when they exist; with neither present the value is the one this method always gave.
     * (render.py changing in Phase 1 changes it once for every scene anyway, so legacy en-IN scenes are spoken again once after the deploy.)
     */
    public function engineVersion(): string
    {
        $parts = [];
        foreach (['render.py', 'analyze.mjs', 'profiles.json', 'capabilities.json', 'engine/tiny_prosody.py'] as $f) {
            $parts[] = is_file($this->dir() . '/' . $f) ? md5_file($this->dir() . '/' . $f) : '-';
        }
        // analyze-lang.mjs only exists from Phase 1; add it to the key only when present so a legacy engine folder keeps its key
        if (is_file($this->dir() . '/analyze-lang.mjs')) {
            $parts[] = 'lang-analyze:' . md5_file($this->dir() . '/analyze-lang.mjs');
        }
        if (is_file($this->dir() . '/models.json')) {
            $parts[] = 'models:' . md5_file($this->dir() . '/models.json');
        }
        if (is_dir($this->dir() . '/lang')) {
            $parts[] = 'lang:' . $this->treeHash($this->dir() . '/lang');
        }

        return substr(md5(implode('|', $parts)), 0, 12);
    }

    /** Hash of edu-core's code and data (not its tests, test vectors or node_modules); '-' when it is not deployed. Only part of the key on the new path. */
    public function eduCoreVersion(): string
    {
        return $this->eduCoreVersion ??= is_dir($this->eduCoreDir()) ? $this->treeHash($this->eduCoreDir(), ['node_modules', 'vectors', 'tests']) : '-';
    }

    /** @param list<string> $skipDirs folder names left out */
    private function treeHash(string $root, array $skipDirs = []): string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $files = [];
        try {
            $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $f) => !($f->isDir() && in_array($f->getFilename(), $skipDirs, true))
            ));
            foreach ($it as $f) {
                $name = $f->getFilename();
                if ($f->isFile() && preg_match('/\.(mjs|js|json|py)$/', $name) === 1 && !str_ends_with($name, '.test.mjs')) {
                    $files[ltrim(substr(str_replace('\\', '/', $f->getPathname()), strlen($root)), '/')] = md5_file($f->getPathname());
                }
            }
        } catch (\Throwable) {
            return '-';
        }
        ksort($files);
        $parts = [];
        foreach ($files as $rel => $md5) {
            $parts[] = $rel . ':' . $md5;
        }

        return substr(md5(implode('|', $parts)), 0, 12);
    }

    /**
     * @param list<array<string,mixed>> $scenes  ALL the plan's scenes (id, title, narration, concept_ids, visual.template, voice_direction): the analysis needs the whole chapter
     *                                          for context (which concepts are hard, how a scene follows the last)
     * @param null|list<string> $only             speak only these scene ids (a sample, or one revised scene); null = all
     * @param array<string,mixed> $source        {concepts:[{id,name}], concept_difficulty:[{concept_id,score}]}
     * @param null|callable(int,string):void $progress percent 0-100 of the voice step, and what it is doing
     * @param string $language narration language (en-IN, hi-IN, gu-IN); read only while features.multilingual_voice is on, ignored otherwise
     * @return array<string,array{seconds:float,timings:list<array<string,mixed>>,cached:bool,key:string,intents:list<string>}> by scene id
     */
    public function synthesize(array $scenes, array $source, string $voiceKey, string $rel, ?callable $progress = null, ?array $only = null, string $language = 'en-IN'): array
    {
        $progress ??= static fn (int $p, string $s) => null;
        $features = self::features();
        // v2 scenes pin animation to spoken words, which only the token-producing path emits; it also speaks maths as words, which a maths video needs anyway.
        if (VisualEngineV2::enabled() && VisualEngineV2::hasScenes($scenes)) {
            $features['mathSpeech'] = true;
        }
        $lang = $features['multilingual'] ? self::canonicalLanguage($language) : 'en-IN';
        if ($lang === null) {
            throw new VoiceException('The narration language "' . mb_substr((string) preg_replace('/[^\p{L}\p{N}_-]/u', '', $language), 0, 12) . '" is not supported.');
        }
        // The new path (language, features, edu-core) applies only for another language or maths speech; everything else is exactly the legacy path.
        $newPath = ($features['multilingual'] && $lang !== 'en-IN') || $features['mathSpeech'];
        $voices = $this->voices();
        $voice = $this->voiceFor($voices, $voiceKey, $lang);
        $python = $this->python();
        if ($python === null) {
            throw new VoiceException('The local voice engine is not ready: Python was not found.');
        }
        if ($newPath && !$this->eduCorePresent()) {
            throw new VoiceException('The shared maths and language package (edu-core) is not deployed on this server.');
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
                'id' => (string) $s['id'], 'n' => $i + 1, 'title' => (string) $s['title'], 'template' => VisualEngineV2::voiceTemplate((array) $s),
                'narration' => (string) $s['narration'], 'concepts' => array_map('intval', (array) ($s['concept_ids'] ?? [])), 'direction' => (array) ($s['voice_direction'] ?? []),
            ] + VisualEngineV2::voiceLimits((array) $s), $scenes, array_keys($scenes)),
            'source' => $source,
        ];
        $nodeEnv = $this->readiness->env();
        if ($newPath) {
            $input += ['language' => $lang, 'features' => $features];
            $nodeEnv['EDU_CORE_DIR'] = $this->eduCoreDir();
        }
        $disk->put($work . '/input.json', json_encode($input, JSON_UNESCAPED_UNICODE));
        $progress(2, 'Analysing the narration');
        $res = $this->run([$this->readiness->node(), 'analyze.mjs', $abs($work . '/input.json'), $abs($work . '/plan.json')], $this->dir(), 120, $nodeEnv);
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
        // Appended only on the new path, so the legacy key string is untouched. basename() of the model folder: new weights in a new folder re-voice.
        $newKey = $newPath ? '|' . $lang . '|' . json_encode($features) . '|' . $this->eduCoreVersion() . '|' . basename(str_replace('\\', '/', $this->configuredModelDir($lang))) : '';
        $cacheDir = trim((string) config('video_generation.work_dir'), '/') . '/cache/voice';
        $keys = [];
        $missing = [];
        foreach ($scenes as $s) {
            $id = (string) $s['id'];
            if ($only !== null && !in_array($id, $only, true)) {
                continue;
            }
            $keys[$id] = sha1($version . '|' . $voice['engine'] . '|' . $voice['base_speed'] . '|' . json_encode($byScene[$id] ?? []) . $newKey);
            // a cached WAV that is cut short or not a WAV at all (disk error, killed copy) is spoken again instead of failing the render later
            if (!$disk->exists("{$cacheDir}/{$keys[$id]}.wav") || !$disk->exists("{$cacheDir}/{$keys[$id]}.json") || !self::wavLooksWhole($disk->path("{$cacheDir}/{$keys[$id]}.wav"))) {
                $missing[] = $id;
            }
        }

        // 3. RENDER the scenes that are not cached (one Python run: the model loads once)
        if ($missing !== []) {
            // Checked only when something must be spoken: audio already cached for this language stays usable.
            $modelDir = $this->configuredModelDir($lang);
            if ($features['multilingual'] && $lang !== 'en-IN' && ($modelDir === '' || !is_dir($modelDir))) {
                throw new VoiceException($this->missingModelMessage($lang));
            }
            $progress(8, 'Speaking ' . count($missing) . ' scene(s)');
            $outDir = $work . '/out';
            $disk->deleteDirectory($outDir);
            $cmd = [$python, '-I', 'render.py', $abs($work . '/plan.json'), $abs($outDir), '--voice', (string) $voice['engine'], '--base-speed', (string) $voice['base_speed'],
                '--scenes', implode(',', $missing), '--lead-ms', (string) config('video_generation.voice.lead_ms', 200), '--tail-ms', (string) config('video_generation.voice.tail_ms', 700),
                '--threads', (string) config('video_generation.voice.threads', 4)];
            $done = 0;
            $pyEnv = $this->pythonEnv($features['multilingual'] ? $modelDir : null);
            if ($newPath) {
                $pyEnv['EDU_CORE_DIR'] = $this->eduCoreDir();
            }
            $res = $this->run($cmd, $this->dir(), (int) config('video_generation.voice.timeout_seconds', 1800), $pyEnv, function (string $line) use (&$done, $missing, $progress) {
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
            $disk->put(trim($rel, '/') . "/audio/{$id}.json", json_encode(['key' => $keys[$id], 'voice' => $voiceKey] + ($newPath ? ['language' => $lang] : []) + $meta));
            $result[$id] = [
                'seconds' => (float) $meta['seconds'],
                'timings' => array_map(fn ($x) => self::timing((array) $x), (array) $meta['sentences']),
                'cached' => !in_array($id, $missing, true),
                'key' => $keys[$id],
                'intents' => array_values(array_unique(array_column((array) $meta['sentences'], 'intent'))),
            ];
        }
        $progress(100, 'Voice ready');

        return $result;
    }

    /**
     * One sentence of a scene's timings. The existing keys keep their shape; the new manifest fields (new path only) are passed through when
     * the engine produced them and are absent otherwise.
     *
     * @param array<string,mixed> $x
     * @return array<string,mixed>
     */
    private static function timing(array $x): array
    {
        $t = ['text' => (string) $x['text'], 'start' => (float) $x['start'], 'end' => (float) $x['end'], 'words' => array_map(fn ($w) => ['word' => (string) $w['word'], 'start' => (float) $w['start'], 'end' => (float) $w['end']], (array) ($x['words'] ?? []))];
        foreach (['spoken', 'lang', 'mapping'] as $k) {
            if (isset($x[$k]) && is_string($x[$k])) {
                $t[$k] = $x[$k];
            }
        }
        if (isset($x['tokens']) && is_array($x['tokens'])) {
            $t['tokens'] = array_values(array_map(fn ($k) => [
                'i' => (int) ($k['i'] ?? 0), 'text' => (string) ($k['text'] ?? ''), 'start' => (float) ($k['start'] ?? 0), 'end' => (float) ($k['end'] ?? 0),
                'w0' => (int) ($k['w0'] ?? 0), 'w1' => (int) ($k['w1'] ?? 0),
            ], array_filter($x['tokens'], 'is_array')));
        }
        if (isset($x['cues']) && is_array($x['cues'])) {
            $t['cues'] = array_values(array_map(fn ($c) => ['id' => (string) ($c['id'] ?? ''), 'tokenIndex' => (int) ($c['tokenIndex'] ?? 0), 'time' => (float) ($c['time'] ?? 0)], array_filter($x['cues'], 'is_array')));
        }

        return $t;
    }

    /** @return array<string,string> */
    private function pythonEnv(?string $modelDir = null): array
    {
        $env = ['PYTHONIOENCODING' => 'utf-8'];
        $model = trim($modelDir ?? (string) config('video_generation.voice.model_dir'));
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
