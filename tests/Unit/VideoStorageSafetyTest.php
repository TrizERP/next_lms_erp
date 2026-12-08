<?php

namespace Tests\Unit;

use App\Http\Controllers\api\lms\VideoGenerationController;
use App\Jobs\RenderVideoJob;
use App\Services\VideoGeneration\EngineReadiness;
use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use App\Services\VideoGeneration\DurableVideo;
use App\Services\VideoGeneration\StorageReadiness;
use App\Services\VideoGeneration\StoreException;
use App\Services\VideoGeneration\VideoRenderer;
use App\Services\VideoGeneration\VideoStore;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * The finished MP4 survives a failed database save, the retry saves it without rendering, the error names the real database problem, and a render
 * is refused up front when the database cannot hold the video. Everything runs on an in-memory sqlite database and a temp work folder: the shared
 * live database is never opened.
 */
class VideoStorageSafetyTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge('sqlite');
        $this->work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vstore-test-' . uniqid();
        mkdir($this->work, 0775, true);
        config([
            'filesystems.disks.vtest' => ['driver' => 'local', 'root' => $this->work],
            'video_generation.work_disk' => 'vtest',
            'video_generation.work_dir' => 'video-generation',
            'video_generation.queue_connection' => 'sync',
        ]);
        Cache::flush();
        Schema::create('lms_video_projects', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->default(1);
            $t->unsignedBigInteger('chapter_id')->default(8599);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedInteger('version_number')->default(1);
            $t->string('title')->default('t');
            $t->string('status')->default('render_queued');
            $t->text('config')->nullable();
            $t->text('plan')->nullable();
            $t->integer('progress_percent')->nullable();
            $t->string('progress_stage')->nullable();
            $t->text('error_message')->nullable();
            $t->string('failed_stage', 16)->nullable();
            $t->integer('duration_seconds')->nullable();
            $t->integer('scene_count')->nullable();
            $t->string('video_path', 500)->nullable();
            $t->string('vtt_path', 500)->nullable();
            $t->string('srt_path', 500)->nullable();
            $t->string('poster_path', 500)->nullable();
            $t->unsignedBigInteger('content_master_id')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->rm($this->work);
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

    private function contentMaster(bool $withVideoData): void
    {
        Schema::create('content_master', function ($t) use ($withVideoData) {
            $t->id();
            $t->string('title')->nullable();
            if ($withVideoData) {
                $t->binary('video_data')->nullable();
            }
        });
    }

    private function project(): VideoProject
    {
        return VideoProject::create(['sub_institute_id' => 1, 'chapter_id' => 8599, 'title' => 'T', 'status' => 'render_queued', 'config' => [], 'plan' => ['scenes' => []]]);
    }

    private function tempMp4(string $bytes = 'FAKE-MP4-BYTES'): string
    {
        $f = tempnam(sys_get_temp_dir(), 'lms-video-') . '.mp4';
        file_put_contents($f, str_repeat($bytes, 1000));

        return $f;
    }

    private function renderer(?string $returns): VideoRenderer
    {
        $r = Mockery::mock(VideoRenderer::class);
        $r->shouldReceive('workDir')->andReturnUsing(fn ($p) => 'video-generation/' . $p->sub_institute_id . '/' . $p->id);
        if ($returns === null) {
            $r->shouldNotReceive('render');
        } else {
            $r->shouldReceive('render')->once()->andReturn($returns);
        }

        return $r;
    }

    private function runJob(VideoProject $p, VideoRenderer $renderer, VideoStore $store): void
    {
        $loader = Mockery::mock(SourceLoader::class);
        $loader->shouldReceive('chapter')->andReturn(null);
        (new RenderVideoJob($p->id))->handle($loader, $renderer, $store, new DurableVideo($renderer), new StorageReadiness());
    }

    private function queryError(string $state, int $driverCode, string $message): QueryException
    {
        $pdo = new \PDOException($message);
        $pdo->errorInfo = [$state, $driverCode, $message];

        return new QueryException('mysql', 'insert into content_master ...', [], $pdo);
    }

    public function test_the_error_message_names_the_real_database_problem(): void
    {
        $missing = StoreException::messageFor($this->queryError('42S22', 1054, "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'video_data' in 'field list'"));
        $this->assertStringContainsString('video_data column is missing', $missing);
        $this->assertStringNotContainsString('size limit', $missing);
        $this->assertStringContainsString('packet limit', StoreException::messageFor($this->queryError('HY000', 1153, 'Got a packet bigger than max_allowed_packet bytes')));
        $this->assertStringContainsString('dropped', StoreException::messageFor($this->queryError('HY000', 2006, 'MySQL server has gone away')));
        $this->assertStringContainsString('no room', StoreException::messageFor($this->queryError('HY000', 1114, 'The table is full')));
        $this->assertStringContainsString('busy', StoreException::messageFor($this->queryError('HY000', 1205, 'Lock wait timeout exceeded')));
        $other = StoreException::messageFor($this->queryError('23000', 1062, "Duplicate entry 'x' for key 'secret_index' on host db.internal"));
        $this->assertStringContainsString('database error', $other);
        $this->assertStringNotContainsString('secret_index', $other, 'the raw error (tables, hosts) stays in the log');
    }

    public function test_the_kept_copy_is_verified_and_a_tampered_or_missing_copy_is_not_trusted(): void
    {
        $p = $this->project();
        $durable = new DurableVideo($this->renderer(null));
        $tmp = $this->tempMp4();
        $rel = $durable->preserve($p, $tmp);
        $this->assertSame("video-generation/1/{$p->id}/video.mp4", $rel);
        $file = $durable->verified($p);
        $this->assertNotNull($file);
        $this->assertSame(hash_file('sha256', $tmp), hash_file('sha256', $file));
        file_put_contents($file, 'X', FILE_APPEND);
        $this->assertNull($durable->verified($p), 'a changed file must fail verification');
        $durable->discard($p);
        $this->assertNull($durable->verified($p));
        $this->assertFileDoesNotExist($file . '.sha256.json');
        @unlink($tmp);
    }

    public function test_a_failed_save_keeps_the_mp4_and_the_retry_saves_it_without_rendering(): void
    {
        $this->contentMaster(false);               // the column is missing, as on the live database today
        $p = $this->project();
        $tmp = $this->tempMp4();
        $hash = hash_file('sha256', $tmp);

        $store = Mockery::mock(VideoStore::class);
        $store->shouldReceive('hasStoredVideo')->andReturn(false);
        $store->shouldReceive('store')->once()->andThrow(new StoreException('The database is not set up to hold videos yet'));
        // A new render must pass the storage check, so it is skipped here by making the column exist for the first attempt.
        Schema::table('content_master', fn ($t) => $t->binary('video_data')->nullable());
        Cache::flush();
        $this->runJob($p, $this->renderer($tmp), $store);

        $p->refresh();
        $this->assertSame('failed', $p->status);
        $this->assertSame('store', $p->failed_stage);
        $this->assertStringContainsString('not set up to hold videos', (string) $p->error_message);
        $this->assertFileDoesNotExist($tmp, 'the temp file is cleaned up');
        $kept = (new DurableVideo($this->renderer(null)))->verified($p);
        $this->assertNotNull($kept, 'the finished MP4 is kept and verified');
        $this->assertSame($hash, hash_file('sha256', $kept));

        // Retry: no render may run, even with the database check failing (column dropped again), because the file is already made.
        Schema::table('content_master', fn ($t) => $t->dropColumn('video_data'));
        Cache::flush();
        $p->forceFill(['status' => 'render_queued', 'failed_stage' => null, 'error_message' => null])->save();
        $stored = false;
        $store2 = Mockery::mock(VideoStore::class);
        $store2->shouldReceive('hasStoredVideo')->andReturnUsing(function () use (&$stored) { return $stored; });
        $store2->shouldReceive('store')->once()->andReturnUsing(function ($proj, $file) use (&$stored, $hash) {
            $this->assertSame($hash, hash_file('sha256', $file), 'the saved bytes are the rendered bytes');
            $stored = true;

            return 1;
        });
        $renderer2 = $this->renderer(null);
        $renderer2->shouldReceive('purgeFrames')->once()->andReturn(true);
        $this->runJob($p, $renderer2, $store2);

        $p->refresh();
        $this->assertSame('ready', $p->status);
        $this->assertNull((new DurableVideo($this->renderer(null)))->verified($p), 'the kept copy is dropped only after the row reads back');
    }

    public function test_a_new_render_is_refused_when_the_column_is_missing_and_nothing_is_rendered(): void
    {
        $this->contentMaster(false);
        $p = $this->project();
        $store = Mockery::mock(VideoStore::class);
        $store->shouldReceive('hasStoredVideo')->andReturn(false);
        $store->shouldNotReceive('store');
        $this->runJob($p, $this->renderer(null), $store);   // renderer->render must not be called

        $p->refresh();
        $this->assertSame('failed', $p->status);
        $this->assertSame('render', $p->failed_stage);
        $this->assertStringContainsString('video_data is missing', (string) $p->error_message);
    }

    public function test_the_storage_check_follows_the_database_and_forgets_a_not_ready_answer_quickly(): void
    {
        $this->contentMaster(false);
        $ready = new StorageReadiness();
        $this->assertFalse($ready->check(true)['ok']);
        Schema::table('content_master', fn ($t) => $t->binary('video_data')->nullable());
        $this->assertTrue($ready->check(true)['ok']);
    }

    public function test_a_kept_copy_that_no_longer_matches_falls_back_to_a_normal_render(): void
    {
        $this->contentMaster(true);
        $p = $this->project();
        $tmp = $this->tempMp4();
        $durableBefore = new DurableVideo($this->renderer(null));
        $durableBefore->preserve($p, $tmp);
        file_put_contents($durableBefore->absolutePath($p), 'corrupt');   // tampered
        $fresh = $this->tempMp4('NEW-RENDER');
        $store = Mockery::mock(VideoStore::class);
        $stored = false;
        $store->shouldReceive('hasStoredVideo')->andReturnUsing(function () use (&$stored) { return $stored; });
        $store->shouldReceive('store')->once()->andReturnUsing(function ($proj, $file) use (&$stored, $fresh) {
            $this->assertStringContainsString('NEW-RENDER', (string) file_get_contents($file));
            $stored = true;

            return 1;
        });
        $renderer = $this->renderer($fresh);
        $renderer->shouldReceive('purgeFrames')->andReturn(true);
        $this->runJob($p, $renderer, $store);
        $this->assertSame('ready', $p->refresh()->status);
        @unlink($tmp);
    }
    /** Calls the real controller action with a tenant session; the render engine check is a stub so the test depends only on the storage logic. */
    private function callRender(VideoProject $p, ?bool $engineReady): \Illuminate\Http\JsonResponse
    {
        config(['video_generation.enabled' => true]);
        $engine = Mockery::mock(EngineReadiness::class);
        if ($engineReady === null) {
            $engine->shouldNotReceive('check');
            $engine->shouldNotReceive('ok');
        } else {
            $engine->shouldReceive('check')->andReturn(['ok' => $engineReady, 'problems' => $engineReady ? [] : ['engine down']]);
        }
        $this->app->instance(EngineReadiness::class, $engine);
        $this->app->instance(VideoRenderer::class, $this->renderer(null));
        $request = Request::create('/lms/video-generation/projects/' . $p->id . '/render', 'POST');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('sub_institute_id', 1);

        return app(VideoGenerationController::class)->render($request, $p->id);
    }

    public function test_the_render_endpoint_refuses_a_new_render_when_the_column_is_missing(): void
    {
        Queue::fake();
        $this->contentMaster(false);
        $p = $this->project();
        $p->forceFill(['status' => 'plan_approved'])->save();

        $res = $this->callRender($p, true);

        $this->assertSame(503, $res->getStatusCode());
        $this->assertStringContainsString('video_data is missing', (string) $res->getData(true)['message']);
        $this->assertSame('plan_approved', $p->refresh()->status, 'a refused request changes nothing');
        Queue::assertNothingPushed();
    }

    public function test_the_render_endpoint_accepts_a_new_render_once_the_column_exists(): void
    {
        Queue::fake();
        $this->contentMaster(true);
        $p = $this->project();
        $p->forceFill(['status' => 'plan_approved'])->save();

        $res = $this->callRender($p, true);

        $this->assertSame(202, $res->getStatusCode());
        $this->assertSame('render_queued', $p->refresh()->status);
        Queue::assertPushed(RenderVideoJob::class);
    }

    public function test_a_storage_only_retry_ignores_the_render_engine_but_still_needs_the_database(): void
    {
        Queue::fake();
        $this->contentMaster(false);
        $p = $this->project();
        $tmp = $this->tempMp4();
        $p->forceFill(['status' => 'failed', 'failed_stage' => 'store'])->save();
        (new DurableVideo($this->renderer(null)))->preserve($p, $tmp);

        // Column still missing: the retry is refused with the real reason (and the engine is never asked).
        $blocked = $this->callRender($p, null);
        $this->assertSame(503, $blocked->getStatusCode());
        $this->assertStringContainsString('video_data is missing', (string) $blocked->getData(true)['message']);
        $this->assertSame('failed', $p->refresh()->status);
        Queue::assertNothingPushed();

        // Database fixed: the retry is queued even though the render engine reports "not ready".
        Schema::table('content_master', fn ($t) => $t->binary('video_data')->nullable());
        Cache::flush();
        $ok = $this->callRender($p, null);
        $this->assertSame(202, $ok->getStatusCode());
        $this->assertSame('render_queued', $p->refresh()->status);
        Queue::assertPushed(RenderVideoJob::class);
        @unlink($tmp);
    }

    public function test_a_store_failure_whose_kept_file_is_gone_needs_the_render_engine_again(): void
    {
        Queue::fake();
        $this->contentMaster(true);
        $p = $this->project();
        $p->forceFill(['status' => 'failed', 'failed_stage' => 'store'])->save();   // nothing kept on disk

        $res = $this->callRender($p, false);

        $this->assertSame(503, $res->getStatusCode());
        $this->assertStringContainsString('engine down', (string) $res->getData(true)['message']);
        Queue::assertNothingPushed();
    }
}
