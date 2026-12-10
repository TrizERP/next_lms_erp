<?php

namespace Tests\Unit;

use App\Services\VideoGeneration\EngineReadiness;
use App\Services\VideoGeneration\LocalVoice;
use App\Services\VideoGeneration\Narration;
use App\Services\VideoGeneration\VoiceException;
use Illuminate\Support\Facades\Storage;
use Tests\Support\VideoEngineTestCase;

/**
 * Universal video engine, Phase 1: the voice step's feature flags, languages and manifest pass-through.
 * No database, no network, nothing synthesised: the Node and Python runs are replaced by a scripted runner and the files live in a temporary folder.
 */
class VideoLocalVoiceMultilingualTest extends VideoEngineTestCase
{
    /** @var list<array{cmd:list<string>,env:array<string,string>,input:?string}> every run the stub saw */
    private array $calls = [];

    /** Extra sentence fields the stubbed engine puts in its manifest (the new path). @var array<string,mixed> */
    private array $manifestExtras = [];

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = [];
        $this->manifestExtras = [];
        $this->tmp = $this->sandbox . '/fixtures';
        mkdir($this->tmp . '/voice-engine/engine', 0777, true);
        mkdir($this->tmp . '/edu-core/math', 0777, true);
        mkdir($this->tmp . '/model-hi', 0777, true);
        foreach (['render.py', 'analyze.mjs', 'profiles.json', 'capabilities.json', 'engine/tiny_prosody.py'] as $f) {
            file_put_contents($this->tmp . '/voice-engine/' . $f, 'engine file ' . $f);
        }
        file_put_contents($this->tmp . '/edu-core/package.json', '{"type":"module","private":true}');
        file_put_contents($this->tmp . '/edu-core/math/index.mjs', 'export const v = 1;');
        config([
            'video_generation.work_dir' => 'video-generation-test',
            'video_generation.voice.python' => PHP_BINARY,
            'video_generation.voice.dir' => $this->tmp . '/voice-engine',
            'video_generation.edu_core_dir' => $this->tmp . '/edu-core',
            'video_generation.voice.model_dir' => '',
            'video_generation.voice.models' => ['en-IN' => '', 'hi-IN' => $this->tmp . '/model-hi', 'gu-IN' => ''],
            'video_generation.features' => ['multilingual_voice' => false, 'math_speech' => false, 'math_verify' => false],
        ]);
    }

    private function flags(bool $multilingual, bool $math): void
    {
        config(['video_generation.features.multilingual_voice' => $multilingual, 'video_generation.features.math_speech' => $math]);
    }

    private function voice(): LocalVoice
    {
        $runner = function (array $cmd, string $cwd, array $env, int $timeout) {
            if (str_ends_with($cmd[1] ?? '', 'analyze.mjs')) {
                $raw = (string) file_get_contents($cmd[2]);
                $this->calls[] = ['cmd' => $cmd, 'env' => $env, 'input' => $raw];
                $in = json_decode($raw, true);
                $sentences = [];
                foreach ($in['scenes'] as $sc) {
                    foreach (Narration::sentences($sc['narration']) as $k => $t) {
                        $sentences[] = ['id' => $sc['id'] . '.' . ($k + 1), 'sceneId' => $sc['id'], 'text' => $t, 'intent' => 'explain', 'rate' => 1.0];
                    }
                }
                file_put_contents($cmd[3], json_encode(['sentences' => $sentences]));

                return ['code' => 0, 'out' => '', 'err' => ''];
            }
            if (str_ends_with($cmd[2] ?? '', 'check.py')) {
                $this->calls[] = ['cmd' => $cmd, 'env' => $env, 'input' => null];

                return ['code' => 0, 'out' => json_encode(['ok' => true, 'problems' => []]), 'err' => ''];
            }
            $this->calls[] = ['cmd' => $cmd, 'env' => $env, 'input' => null];
            $outDir = $cmd[4];
            $ids = explode(',', $cmd[array_search('--scenes', $cmd) + 1]);
            $plan = json_decode((string) file_get_contents($cmd[3]), true)['sentences'];
            @mkdir($outDir, 0777, true);
            $scenes = [];
            foreach ($ids as $id) {
                $pcm = str_pad('pcm', 64, "\0");
                file_put_contents("$outDir/$id.wav", 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm);
                $t = 0.2;
                $sents = [];
                foreach (array_filter($plan, fn ($s) => $s['sceneId'] === $id) as $s) {
                    $sents[] = ['id' => $s['id'], 'text' => $s['text'], 'start' => $t, 'end' => $t + 2.0, 'intent' => 'explain', 'words' => [['word' => 'one', 'start' => $t, 'end' => $t + 0.5]]] + $this->manifestExtras;
                    $t += 2.5;
                }
                $scenes[] = ['id' => $id, 'file' => "$id.wav", 'seconds' => $t + 0.7, 'sentences' => $sents];
            }
            file_put_contents("$outDir/manifest.json", json_encode(['scenes' => $scenes]));

            return ['code' => 0, 'out' => '', 'err' => ''];
        };

        return new LocalVoice(new EngineReadiness(), $runner);
    }

    /** @return list<array<string,mixed>> */
    private function scenes(): array
    {
        return [['id' => 's1', 'title' => 'One', 'narration' => 'Only one sentence is here.', 'visual' => ['template' => 'recap']]];
    }

    private function analyzeCall(): array
    {
        foreach ($this->calls as $c) {
            if ($c['input'] !== null) {
                return $c;
            }
        }
        $this->fail('The analysis was not run.');
    }

    private function renderCall(): array
    {
        foreach ($this->calls as $c) {
            if (in_array('--scenes', $c['cmd'], true)) {
                return $c;
            }
        }
        $this->fail('The voice was not rendered.');
    }

    // ---- the legacy path is byte-for-byte what it was -----------------------------------------------------------------------------

    private const LEGACY_INPUT = '{"scenes":[{"id":"s1","n":1,"title":"One","template":"recap","narration":"Only one sentence is here.","concepts":[],"direction":[]}],"source":[]}';

    public function test_with_every_flag_off_the_analysis_input_is_exactly_the_legacy_json_and_the_language_is_ignored(): void
    {
        $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p', null, null, 'hi-IN');

        $this->assertSame(self::LEGACY_INPUT, $this->analyzeCall()['input']);
        $this->assertArrayNotHasKey('EDU_CORE_DIR', $this->analyzeCall()['env']);
        $this->assertArrayNotHasKey('EDU_CORE_DIR', $this->renderCall()['env']);
        $this->assertSame(['PYTHONIOENCODING' => 'utf-8'], $this->renderCall()['env'], 'no model folder is passed while the flags are off and none is set');
    }

    public function test_with_every_flag_off_the_cache_key_is_the_legacy_formula(): void
    {
        $voice = $this->voice();
        $r = $voice->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p');

        // The formula as it was before Phase 1: version | engine voice | base speed | the analysed sentences.
        $legacyVersion = substr(md5(implode('|', array_map(fn ($f) => md5_file($this->tmp . '/voice-engine/' . $f), ['render.py', 'analyze.mjs', 'profiles.json', 'capabilities.json', 'engine/tiny_prosody.py']))), 0, 12);
        $this->assertSame($legacyVersion, $voice->engineVersion());
        $sentences = [['id' => 's1.1', 'sceneId' => 's1', 'text' => 'Only one sentence is here.', 'intent' => 'explain', 'rate' => 1.0]];
        $this->assertSame(sha1($legacyVersion . '|female|0.95|' . json_encode($sentences)), $r['s1']['key']);
    }

    public function test_the_multilingual_flag_with_english_and_no_maths_speech_is_still_the_legacy_path(): void
    {
        $this->flags(false, false);
        $off = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/a', null, null, 'en-IN');

        $this->calls = [];
        Storage::disk('local')->deleteDirectory('video-generation-test/cache');
        $this->flags(true, false);
        $on =$this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/b', null, null, 'en-IN');

        $this->assertSame(self::LEGACY_INPUT, $this->analyzeCall()['input']);
        $this->assertSame($off['s1']['key'], $on['s1']['key']);
        $this->assertArrayNotHasKey('EDU_CORE_DIR', $this->renderCall()['env']);
    }

    public function test_the_legacy_timings_have_exactly_the_old_keys(): void
    {
        $r = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p');

        $this->assertSame(['text', 'start', 'end', 'words'], array_keys($r['s1']['timings'][0]));
        $stored = json_decode((string) Storage::disk('local')->get('video-generation-test/p/audio/s1.json'), true);
        $this->assertArrayNotHasKey('language', $stored);
    }

    public function test_voices_are_the_two_english_ones_until_the_multilingual_flag_is_on(): void
    {
        $this->assertSame(['en-IN-female', 'en-IN-male'], array_keys($this->voice()->voices()));
        $this->assertSame(['en-IN'], LocalVoice::supportedLanguages());

        $this->flags(true, false);
        $this->assertSame(['en-IN-female', 'en-IN-male', 'hi-IN-female', 'gu-IN-female'], array_keys($this->voice()->voices()));
        $this->assertSame(['en-IN', 'hi-IN', 'gu-IN'], LocalVoice::supportedLanguages());
    }

    public function test_a_project_language_is_read_only_while_the_multilingual_flag_is_on(): void
    {
        $this->assertSame('en-IN', LocalVoice::languageFor(['language' => 'hi-IN']));
        $this->flags(true, false);
        $this->assertSame('hi-IN', LocalVoice::languageFor(['language' => 'hi-IN']));
        $this->assertSame('hi-IN', LocalVoice::languageFor(['language' => 'Hindi']));
        $this->assertSame('gu-IN', LocalVoice::languageFor(['language' => 'gu_in']));
        $this->assertSame('en-IN', LocalVoice::languageFor([]));
        $this->assertNull(LocalVoice::canonicalLanguage('fr-FR'));
    }

    // ---- the new path -------------------------------------------------------------------------------------------------------------

    public function test_a_hindi_project_sends_language_features_and_its_own_model_folder(): void
    {
        $this->flags(true, false);
        $r = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p', null, null, 'hi-IN');

        $input = json_decode($this->analyzeCall()['input'], true);
        $this->assertSame('hi-IN', $input['language']);
        $this->assertSame(['multilingual' => true, 'mathSpeech' => false], $input['features']);
        $this->assertSame($this->tmp . '/edu-core', $this->analyzeCall()['env']['EDU_CORE_DIR']);
        $render = $this->renderCall();
        $this->assertSame($this->tmp . '/model-hi', $render['env']['VOICE_MODEL_DIR']);
        $this->assertSame('female', $render['cmd'][array_search('--voice', $render['cmd']) + 1]);
        $stored = json_decode((string) Storage::disk('local')->get('video-generation-test/p/audio/s1.json'), true);
        $this->assertSame('hi-IN', $stored['language']);
        $this->assertSame('en-IN-female', $stored['voice']);
        $this->assertStringContainsString('model-hi', json_encode($this->renderCall()['env']));
        $this->assertNotSame('', $r['s1']['key']);
    }

    public function test_language_features_and_edu_core_are_part_of_the_cache_key(): void
    {
        $legacy = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/a')['s1']['key'];

        $this->flags(false, true);
        $math = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/b')['s1']['key'];
        $this->flags(true, false);
        $hindi = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/c', null, null, 'hi-IN')['s1']['key'];
        $this->flags(true, true);
        $hindiMath = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/d', null, null, 'hi-IN')['s1']['key'];

        $this->assertCount(4, array_unique([$legacy, $math, $hindi, $hindiMath]));

        // A change anywhere in edu-core re-voices; a change to its tests does not.
        file_put_contents($this->tmp . '/edu-core/math/index.mjs', 'export const v = 2;');
        $changed = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/e', null, null, 'hi-IN')['s1']['key'];
        $this->assertNotSame($hindiMath, $changed);
        file_put_contents($this->tmp . '/edu-core/math/index.test.mjs', 'test only');
        $sameAgain = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/f', null, null, 'hi-IN')['s1']['key'];
        $this->assertSame($changed, $sameAgain);
    }

    public function test_maths_speech_in_english_uses_the_new_path_with_english_and_its_feature(): void
    {
        $this->flags(false, true);
        $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p');

        $input = json_decode($this->analyzeCall()['input'], true);
        $this->assertSame('en-IN', $input['language']);
        $this->assertSame(['multilingual' => false, 'mathSpeech' => true], $input['features']);
    }

    public function test_an_english_voice_choice_keeps_its_gender_in_another_language(): void
    {
        $this->flags(true, false);
        $this->voice()->synthesize($this->scenes(), [], 'en-IN-male', 'video-generation-test/p', null, null, 'hi-IN');

        // Hindi has only a female voice here: the project's male choice falls back to it instead of failing.
        $render = $this->renderCall();
        $this->assertSame('female', $render['cmd'][array_search('--voice', $render['cmd']) + 1]);
    }

    public function test_a_missing_model_folder_is_a_short_safe_error_naming_the_language(): void
    {
        $this->flags(true, false);
        config(['video_generation.voice.models.gu-IN' => '']);
        config(['video_generation.voice.language_voices.gu-IN-female' => ['engine' => 'female', 'base_speed' => 0.95, 'label' => 'Gujarati female teacher']]);

        foreach (['gu-IN' => ['', 'Gujarati (gu-IN)'], 'hi-IN' => [$this->tmp . '/does-not-exist-' . uniqid(), 'Hindi (hi-IN)']] as $lang => [$dir, $named]) {
            config(['video_generation.voice.models.' . $lang => $dir]);
            try {
                $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/' . $lang, null, null, $lang);
                $this->fail('Expected a voice failure for ' . $lang);
            } catch (VoiceException $e) {
                $this->assertStringContainsString($named, $e->getMessage());
                $this->assertStringContainsString('not installed', $e->getMessage());
                $this->assertStringNotContainsString($this->tmp, $e->getMessage(), 'a folder path is never shown');
                $this->assertLessThan(160, mb_strlen($e->getMessage()));
            }
        }
    }

    public function test_cached_audio_stays_usable_when_the_model_folder_later_goes_missing(): void
    {
        $this->flags(true, false);
        $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p', null, null, 'hi-IN');
        config(['video_generation.voice.models.hi-IN' => $this->tmp . '/model-hi']);

        $again = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p', null, null, 'hi-IN');
        $this->assertTrue($again['s1']['cached']);
    }

    public function test_an_unsupported_language_is_a_short_error_and_only_while_the_flag_is_on(): void
    {
        $this->flags(true, false);
        try {
            $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p', null, null, 'fr-FR');
            $this->fail('Expected a voice failure.');
        } catch (VoiceException $e) {
            $this->assertStringContainsString('"fr-FR" is not supported', $e->getMessage());
        }

        $this->flags(false, false);
        $this->assertArrayHasKey('s1', $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/q', null, null, 'fr-FR'));
    }

    public function test_the_new_path_without_edu_core_fails_with_a_short_message_and_the_legacy_path_does_not_need_it(): void
    {
        config(['video_generation.edu_core_dir' => $this->tmp . '/not-deployed']);
        $this->assertArrayHasKey('s1', $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p'));

        $this->flags(false, true);
        $this->expectException(VoiceException::class);
        $this->expectExceptionMessage('edu-core');
        $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/q');
    }

    // ---- manifest pass-through ----------------------------------------------------------------------------------------------------

    public function test_new_manifest_fields_are_passed_through_to_the_stored_json_and_the_timings(): void
    {
        $this->flags(true, true);
        $this->manifestExtras = [
            'spoken' => 'two plus three equals five', 'lang' => 'hi-IN', 'mapping' => 'exact',
            'tokens' => [['i' => 0, 'text' => '2+3=5', 'start' => 0.2, 'end' => 1.4, 'w0' => 0, 'w1' => 5]],
            'cues' => [['id' => 'reveal', 'tokenIndex' => 0, 'time' => 0.2]],
        ];
        $r = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p', null, null, 'hi-IN');

        $t = $r['s1']['timings'][0];
        $this->assertSame('two plus three equals five', $t['spoken']);
        $this->assertSame('hi-IN', $t['lang']);
        $this->assertSame('exact', $t['mapping']);
        $this->assertSame([['i' => 0, 'text' => '2+3=5', 'start' => 0.2, 'end' => 1.4, 'w0' => 0, 'w1' => 5]], $t['tokens']);
        $this->assertSame([['id' => 'reveal', 'tokenIndex' => 0, 'time' => 0.2]], $t['cues']);
        // existing keys keep their shape
        $this->assertSame('Only one sentence is here.', $t['text']);
        $this->assertSame([['word' => 'one', 'start' => 0.2, 'end' => 0.7]], $t['words']);

        $stored = json_decode((string) Storage::disk('local')->get('video-generation-test/p/audio/s1.json'), true);
        $this->assertSame('two plus three equals five', $stored['sentences'][0]['spoken']);
        $this->assertSame('exact', $stored['sentences'][0]['mapping']);
    }

    public function test_new_fields_are_absent_when_the_engine_does_not_produce_them(): void
    {
        $this->flags(true, true);
        $r = $this->voice()->synthesize($this->scenes(), [], 'en-IN-female', 'video-generation-test/p', null, null, 'hi-IN');

        foreach (['spoken', 'lang', 'mapping', 'tokens', 'cues'] as $k) {
            $this->assertArrayNotHasKey($k, $r['s1']['timings'][0]);
        }
    }

    // ---- engine version and readiness ---------------------------------------------------------------------------------------------

    public function test_the_engine_version_also_covers_models_json_and_the_lang_folder_when_they_exist(): void
    {
        $voice = $this->voice();
        $base = $voice->engineVersion();

        file_put_contents($this->tmp . '/voice-engine/models.json', '{"hi-IN":"a"}');
        $withModels = $voice->engineVersion();
        $this->assertNotSame($base, $withModels);

        mkdir($this->tmp . '/voice-engine/lang');
        file_put_contents($this->tmp . '/voice-engine/lang/hi.json', '{}');
        $withLang = $voice->engineVersion();
        $this->assertNotSame($withModels, $withLang);

        file_put_contents($this->tmp . '/voice-engine/models.json', '{"hi-IN":"b"}');
        $this->assertNotSame($withLang, $voice->engineVersion());
    }

    public function test_readiness_is_unchanged_with_the_flags_off_and_reports_edu_core_when_a_feature_is_on(): void
    {
        $off = $this->voice()->check();
        $this->assertTrue($off['ok']);
        $this->assertArrayNotHasKey('edu_core', $off);

        $this->flags(false, true);
        $on = $this->voice()->check();
        $this->assertTrue($on['ok']);
        $this->assertTrue($on['edu_core']['present']);
        $this->assertNotNull($on['edu_core']['version']);

        config(['video_generation.edu_core_dir' => $this->tmp . '/not-deployed']);
        $missing = $this->voice()->check();
        $this->assertFalse($missing['ok']);
        $this->assertFalse($missing['edu_core']['present']);
        $this->assertStringContainsString('edu-core', $missing['problems'][0]);
    }

    public function test_readiness_for_a_language_checks_that_languages_model_folder(): void
    {
        $this->flags(true, false);
        $hi = $this->voice()->check('hi-IN');
        $this->assertTrue($hi['ok']);
        $checkRun = array_values(array_filter($this->calls, fn ($c) => str_ends_with($c['cmd'][2] ?? '', 'check.py')))[0];
        $this->assertSame($this->tmp . '/model-hi', $checkRun['env']['VOICE_MODEL_DIR']);

        $gu = $this->voice()->check('gu-IN');
        $this->assertFalse($gu['ok']);
        $this->assertStringContainsString('Gujarati (gu-IN)', $gu['problems'][0]);

        $this->assertFalse($this->voice()->check('fr-FR')['ok']);
    }
}
