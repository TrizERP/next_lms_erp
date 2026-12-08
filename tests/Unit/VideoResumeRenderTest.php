<?php

namespace Tests\Unit;

use App\Services\VideoGeneration\EngineBridge;
use App\Services\VideoGeneration\RenderLocks;
use RuntimeException;
use Tests\TestCase;

/**
 * Resumable rendering, Laravel side. No database and no real engine: a throw-away "engine" (a Node script that behaves like render.mjs) is run
 * through the real EngineBridge, so argument passing, timeout handling, locks and the disk guard are the production code.
 */
class VideoResumeRenderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'resume-test-' . uniqid();
        mkdir($this->dir . '/engine/scripts', 0775, true);
        mkdir($this->dir . '/work', 0775, true);
        config(['video_generation.engine.dir' => $this->dir . '/engine', 'video_generation.engine.concurrency' => 1]);
    }

    protected function tearDown(): void
    {
        $this->rm($this->dir);
        parent::tearDown();
    }

    private function rm(string $d): void
    {
        if (!is_dir($d)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($d);
    }

    private function fakeEngine(string $js): void
    {
        file_put_contents($this->dir . '/engine/scripts/render.mjs', $js);
    }

    /** @return array<string,mixed> */
    private function manifest(int $frames = 3000): array
    {
        return ['scenes' => [['id' => 's1', 'durationInFrames' => $frames]]];
    }

    private function resume(): array
    {
        return ['dir' => $this->dir . '/work/frames', 'scope' => ['sub_institute_id' => 1, 'chapter_id' => 2, 'project_id' => 3, 'version' => 1]];
    }

    public function test_the_engine_receives_the_frame_folder_and_the_tenant_chapter_version_scope(): void
    {
        $this->fakeEngine(<<<'JS'
import fs from 'node:fs';
const a = process.argv.slice(2); const f = (n) => a[a.indexOf(n) + 1];
fs.writeFileSync(f('--out'), Buffer.alloc(20000, 1));
fs.writeFileSync(f('--manifest') + '.args.json', JSON.stringify({dir: f('--frames-dir'), scope: f('--scope'), chunk: f('--chunk')}));
console.log('PROGRESS 100');
JS);
        $out = $this->dir . '/out.mp4';
        (new EngineBridge())->render($this->manifest(), $this->dir . '/work', $this->dir . '/work', $out, null, $this->resume());

        $seen = json_decode((string) file_get_contents($this->dir . '/work/manifest.json.args.json'), true);
        $this->assertSame(str_replace('\\', '/', $this->dir . '/work/frames'), str_replace('\\', '/', $seen['dir']));
        $this->assertSame(['sub_institute_id' => 1, 'chapter_id' => 2, 'project_id' => 3, 'version' => 1], json_decode($seen['scope'], true));
        $this->assertSame('600', $seen['chunk']);
    }

    public function test_a_timeout_keeps_the_frames_and_says_how_many_are_saved(): void
    {
        config(['video_generation.engine.timeout_seconds' => 6]);
        $this->fakeEngine(<<<'JS'
import fs from 'node:fs'; import path from 'node:path';
const a = process.argv.slice(2); const f = (n) => a[a.indexOf(n) + 1];
const d = path.join(f('--frames-dir'), 'abcdef0123456789'); fs.mkdirSync(d, {recursive: true});
for (let i = 0; i < 200; i++) fs.writeFileSync(path.join(d, `f-${String(i).padStart(8, '0')}.jpg`), 'x');
setInterval(() => {}, 1000);
JS);
        try {
            (new EngineBridge())->render($this->manifest(2000), $this->dir . '/work', $this->dir . '/work', $this->dir . '/out.mp4', null, $this->resume());
            $this->fail('A timed-out render must throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('200 of 2,000 frames are saved', $e->getMessage());
            $this->assertStringContainsString('Retry continues from there', $e->getMessage());
            $this->assertStringNotContainsString('scripts/render.mjs', $e->getMessage(), 'no command line in a teacher-facing message');
        }
        $this->assertCount(200, glob($this->dir . '/work/frames/abcdef0123456789/f-*.jpg'), 'a timeout must not delete saved frames');
    }

    public function test_a_second_render_of_the_same_video_is_refused_while_the_first_holds_the_lock(): void
    {
        mkdir($this->dir . '/work/frames', 0775, true);
        $locks = new RenderLocks();
        $first = $locks->project($this->dir . '/work/frames');
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('already being rendered');
            $locks->project($this->dir . '/work/frames');
        } finally {
            $first->release();
        }
    }

    public function test_the_project_lock_is_free_again_after_release(): void
    {
        mkdir($this->dir . '/work/frames', 0775, true);
        $locks = new RenderLocks();
        $locks->project($this->dir . '/work/frames')->release();
        $again = $locks->project($this->dir . '/work/frames');
        $this->assertInstanceOf(\App\Services\VideoGeneration\RenderLock::class, $again);
        $again->release();
    }

    public function test_render_slots_are_limited_and_the_wait_ends_with_a_clear_message(): void
    {
        $locks = new RenderLocks();
        $one = $locks->slot(1, 0);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Other videos are rendering');
            $locks->slot(1, 0);
        } finally {
            $one->release();
        }
    }

    public function test_two_slots_allow_two_renders_but_not_a_third(): void
    {
        $locks = new RenderLocks();
        $a = $locks->slot(2, 0);
        $b = $locks->slot(2, 0);
        try {
            $this->expectException(RuntimeException::class);
            $locks->slot(2, 0);
        } finally {
            $a->release();
            $b->release();
        }
    }

    public function test_not_enough_disk_stops_the_render_before_it_starts_and_keeps_frames(): void
    {
        config(['video_generation.frames.min_free_gb' => 1000000]);
        $this->fakeEngine("throw new Error('engine must not start');");
        mkdir($this->dir . '/work/frames/abcdef0123456789', 0775, true);
        file_put_contents($this->dir . '/work/frames/abcdef0123456789/f-00000000.jpg', 'x');
        try {
            (new EngineBridge())->render($this->manifest(), $this->dir . '/work', $this->dir . '/work', $this->dir . '/out.mp4', null, $this->resume());
            $this->fail('No disk room must stop the render.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not enough free disk space', $e->getMessage());
        }
        $this->assertFileExists($this->dir . '/work/frames/abcdef0123456789/f-00000000.jpg');
    }

    public function test_the_job_and_queue_time_limits_nest_around_the_engine_timeout(): void
    {
        $engine = (int) config('video_generation.engine.timeout_seconds');
        $job = new \App\Jobs\RenderVideoJob(1);
        $this->assertGreaterThan($engine, $job->timeout, 'job timeout must exceed the engine timeout');
        $this->assertGreaterThan($job->timeout, (int) config('queue.connections.ai_video.retry_after'), 'retry_after must exceed the job timeout');
        $this->assertSame('ai_video', config('video_generation.queue_connection'));
    }
}
