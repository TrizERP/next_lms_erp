<?php

namespace Tests\Support;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A minimal Laravel container for the video engine's unit tests: config(), Storage (a temporary folder), Http and the facades, and nothing else.
 *
 * Tests\TestCase boots the whole application, and booting it registers routes that SELECT from the database (routes/custom_module.php), which on
 * a development machine is a shared remote database. These tests need no database at all, so they must not touch one. Nothing here connects to
 * anything: no database, no cache store, no queue, no network (Http is faked per test).
 */
abstract class VideoEngineTestCase extends TestCase
{
    protected Application $laravel;

    protected string $sandbox;

    private ?Container $previousContainer = null;

    private mixed $previousFacadeApp = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApp = Facade::getFacadeApplication();
        $this->sandbox = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'video-engine-test-' . uniqid();
        mkdir($this->sandbox . '/disk', 0777, true);

        $root = dirname(__DIR__, 2);
        $app = new Application($root);
        $app->instance('env', 'testing');
        $app->instance('config', new Repository([
            'app' => ['env' => 'testing'],
            'filesystems' => ['default' => 'local', 'disks' => ['local' => ['driver' => 'local', 'root' => $this->sandbox . '/disk', 'throw' => false]]],
            // The central AI configuration values the video code reads (the real file does much more).
            'ai' => ['provider' => ['gemini' => ['base_url' => 'https://gemini.test/v1beta', 'model' => 'gemini-test-model', 'api_type' => 'gemini', 'max_output_tokens' => 1466, 'timeout' => 5]]],
        ]));
        $app->singleton('filesystem', fn ($a) => new FilesystemManager($a));
        $app->instance('log', new NullLogger());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $this->laravel = $app;

        // The real video configuration and visual catalogue, so the tests run against what ships.
        $app['config']->set('video_generation', require $root . '/config/video_generation.php');
        $app['config']->set('video_visuals', require $root . '/config/video_visuals.php');
        $app['config']->set('video_generation.features', ['multilingual_voice' => false, 'math_speech' => false, 'math_verify' => false]);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->sandbox);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApp);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    /** The application environment as app()->environment() and config('app.env') both see it. */
    protected function environment(string $env): void
    {
        $this->laravel->instance('env', $env);
        config(['app.env' => $env]);
    }

    protected function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
