<?php

namespace Tests\Unit;

use App\Services\VideoGeneration\EngineBridge;
use App\Services\VideoGeneration\LocalVoice;
use App\Services\VideoGeneration\StoreException;
use App\Services\VideoGeneration\VideoRenderer;
use App\Services\VideoGeneration\VideoStore;
use RuntimeException;
use Tests\TestCase;

/**
 * Render recovery, Laravel side (2026-12 hardening). No database and no real engine: a throw-away Node "engine" behaves like render.mjs and is
 * run through the real EngineBridge, so the port settings, progress words and failure messages are the production code paths.
 */
class VideoRenderRecoveryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'recovery-test-' . uniqid();
        mkdir($this->dir . '/engine/scripts', 0775, true);
        mkdir($this->dir . '/work', 0775, true);
        config(['video_generation.engine.dir' => $this->dir . '/engine', 'video_generation.engine.concurrency' => 1]);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function engine(string $js): void
    {
        file_put_contents($this->dir . '/engine/scripts/render.mjs', $js);
    }

    private function renderOnce(?callable $progress = null): void
    {
        (new EngineBridge())->render(['scenes' => [['id' => 's1', 'durationInFrames' => 900]]], $this->dir . '/work', $this->dir . '/work', $this->dir . '/out.mp4', $progress, null);
    }

    public function test_the_engine_gets_its_own_port_range_and_retry_count_from_config(): void
    {
        config(['video_generation.engine.port' => 3520, 'video_generation.engine.port_span' => 7, 'video_generation.engine.attempts' => 4]);
        $this->engine(<<<'JS'
import fs from 'node:fs';
const a = process.argv.slice(2); const f = (n) => a[a.indexOf(n) + 1];
fs.writeFileSync(f('--out'), Buffer.alloc(20000, 1));
fs.writeFileSync(f('--manifest') + '.env.json', JSON.stringify({port: process.env.VIDEO_ENGINE_PORT, span: process.env.VIDEO_ENGINE_PORT_SPAN, attempts: process.env.VIDEO_ENGINE_ATTEMPTS}));
console.log('PROGRESS 100');
JS);
        $this->renderOnce();
        $env = json_decode((string) file_get_contents($this->dir . '/work/manifest.json.env.json'), true);
        $this->assertSame(['port' => '3520', 'span' => '7', 'attempts' => '4'], $env);
    }

    public function test_engine_steps_reach_the_progress_callback_in_order(): void
    {
        $this->engine(<<<'JS'
import fs from 'node:fs';
const a = process.argv.slice(2); const f = (n) => a[a.indexOf(n) + 1];
for (const l of ['PROGRESS 1', 'STAGE Validating assets', 'STAGE Resuming from saved frames (600 of 900)', 'PROGRESS 62', 'STAGE Retrying a temporary error (attempt 2 of 3)', 'RETRY chunk 1 wait=5000 Target closed', 'STAGE Rendering frames', 'PROGRESS 80', 'STAGE Encoding video', 'PROGRESS 95', 'STAGE Verifying video', 'PROGRESS 99']) console.log(l);
fs.writeFileSync(f('--out'), Buffer.alloc(20000, 1));
console.log('PROGRESS 100');
JS);
        $seen = [];
        $this->renderOnce(function (int $p, ?string $s) use (&$seen) { $seen[] = [$p, $s]; });
        $steps = array_values(array_unique(array_filter(array_map(fn ($x) => $x[1], $seen))));
        $this->assertSame(['Validating assets', 'Resuming from saved frames (600 of 900)', 'Retrying a temporary error (attempt 2 of 3)', 'Rendering frames', 'Encoding video', 'Verifying video'], $steps);
        // a resumed render reports its real share (62 %), not 0
        $this->assertContains([62, 'Resuming from saved frames (600 of 900)'], $seen);
    }

    public function test_teacher_words_for_engine_steps(): void
    {
        $this->assertSame('Rendering frames (40%)', VideoRenderer::engineStage(40, null));
        $this->assertSame('Rendering frames (40%)', VideoRenderer::engineStage(40, 'Rendering frames'));
        $this->assertSame('Encoding video', VideoRenderer::engineStage(92, 'Encoding video'));
        $this->assertSame('Resuming from saved frames (600 of 900)', VideoRenderer::engineStage(62, 'Resuming from saved frames (600 of 900)'));
    }

    /** @return array<string,array{int,string,string}> */
    public static function failures(): array
    {
        return [
            'missing audio' => [4, 'ASSETS_MISSING s3: narration audio missing (audio/s3.wav)', 'narration audio or pictures for this video are missing'],
            'ports busy' => [5, 'PORT_BUSY no free renderer port in 3410-3449', 'network ports on the server are busy'],
            'disk full' => [6, 'DISK_FULL 1.2 GB free', 'not enough free disk space'],
            'temporary errors used up' => [2, 'PORT_HIJACKED another program answered on the render port', 'could not render the video'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function test_each_engine_failure_has_a_clear_message_without_internals(int $exit, string $error, string $expect): void
    {
        $this->engine("console.error(" . json_encode('ERROR ' . $error) . "); process.exit({$exit});");
        try {
            $this->renderOnce();
            $this->fail('the render must fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($expect, $e->getMessage());
            $this->assertStringNotContainsString('render.mjs', $e->getMessage());
            $this->assertStringNotContainsString('Error:', $e->getMessage());
        }
    }

    public function test_a_whole_wav_passes_and_a_cut_or_fake_one_is_spoken_again(): void
    {
        $pcm = str_repeat("\0\0", 16000);
        $wav = 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm;
        file_put_contents($this->dir . '/ok.wav', $wav);
        file_put_contents($this->dir . '/cut.wav', substr($wav, 0, 10000));
        file_put_contents($this->dir . '/fake.wav', str_repeat('x', 5000));
        $this->assertTrue(LocalVoice::wavLooksWhole($this->dir . '/ok.wav'));
        $this->assertFalse(LocalVoice::wavLooksWhole($this->dir . '/cut.wav'));
        $this->assertFalse(LocalVoice::wavLooksWhole($this->dir . '/fake.wav'));
        $this->assertFalse(LocalVoice::wavLooksWhole($this->dir . '/none.wav'));
    }

    public function test_saving_a_large_video_raises_the_memory_limit_first(): void
    {
        $this->assertSame(536870912, VideoStore::iniBytes('512M'));
        $this->assertSame(2147483648, VideoStore::iniBytes('2G'));
        $this->assertSame(PHP_INT_MAX, VideoStore::iniBytes('-1'));
        $before = ini_get('memory_limit');
        try {
            ini_set('memory_limit', '512M');
            VideoStore::ensureMemoryFor(272148136); // the chapter 5 video that failed at 512M
            $this->assertGreaterThanOrEqual(VideoStore::memoryNeededFor(272148136), VideoStore::iniBytes((string) ini_get('memory_limit')));
        } finally {
            ini_set('memory_limit', (string) $before);
        }
    }

    public function test_store_refuses_a_missing_file_before_any_upload_or_row(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing');
        app(VideoStore::class)->store(new \App\Models\lms\VideoProject(), $this->dir . '/nope.mp4');
    }

    public function test_the_video_is_uploaded_to_the_public_library_folder_and_gets_a_cdn_address(): void
    {
        \Illuminate\Support\Facades\Storage::fake('digitalocean');
        config(['video_generation.publish_disk' => 'digitalocean', 'video_generation.publish_url' => 'https://s3-triz.fra1.cdn.digitaloceanspaces.com/']);
        file_put_contents($this->dir . '/v.mp4', str_repeat('m', 4096));
        $store = app(VideoStore::class);
        $path = $store->publishVideo($this->dir . '/v.mp4', 'chapter_video_8604_v1_123.mp4', 4096);
        $this->assertSame('public/lms_content_file/chapter_video_8604_v1_123.mp4', $path);
        \Illuminate\Support\Facades\Storage::disk('digitalocean')->assertExists($path);
        $this->assertSame(4096, \Illuminate\Support\Facades\Storage::disk('digitalocean')->size($path));
        // the same host and folder as the rest of the library, never this server's own /media route
        $this->assertSame('https://s3-triz.fra1.cdn.digitaloceanspaces.com/public/lms_content_file/chapter_video_8604_v1_123.mp4', $store->publicUrl($path));
        $this->assertSame('https://s3-triz.fra1.cdn.digitaloceanspaces.com/public/lms_content_file/a%20b.mp4', $store->publicUrl('public/lms_content_file/a b.mp4'));
    }

    public function test_an_incomplete_upload_is_removed_and_reported(): void
    {
        \Illuminate\Support\Facades\Storage::fake('digitalocean');
        config(['video_generation.publish_disk' => 'digitalocean']);
        file_put_contents($this->dir . '/v.mp4', str_repeat('m', 100));
        try {
            app(VideoStore::class)->publishVideo($this->dir . '/v.mp4', 'chapter_video_1_v1_1.mp4', 999);
            $this->fail('a size mismatch must fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('incomplete', $e->getMessage());
        }
        \Illuminate\Support\Facades\Storage::disk('digitalocean')->assertMissing('public/lms_content_file/chapter_video_1_v1_1.mp4');
    }

    public function test_store_exception_is_the_retryable_store_stage(): void
    {
        $e = new StoreException('x');
        $this->assertInstanceOf(RuntimeException::class, $e);
    }
}
