<?php

namespace Tests\Unit\Intelligence;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;

/**
 * A throwaway SQLite :memory: database plus the few container services the gateway touches, so the gateway
 * can be tested end to end without the shared database. Mirrors how the dev-stack tests boot, only smaller.
 * It refuses to run against anything that is not an in-memory SQLite connection.
 */
trait GatewayHarness
{
    protected Capsule $capsule;

    /** @var array<int, \Throwable> Exceptions the application's handler was asked to report. */
    protected array $reported = [];

    protected function bootHarness(): void
    {
        $this->capsule = new Capsule();
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]);
        $this->capsule->setAsGlobal();

        $connection = $this->capsule->getConnection();
        $this->assertSame('sqlite', $connection->getDriverName(), 'This test must never touch the shared database.');
        $this->assertSame(':memory:', $connection->getDatabaseName());

        $this->reported = [];
        $reported = &$this->reported;

        $container = new Container();
        Container::setInstance($container);
        $container->instance('db', $this->capsule->getDatabaseManager());
        $container->instance('db.schema', $connection->getSchemaBuilder());
        $container->instance('config', new \Illuminate\Config\Repository(['logging' => ['default' => 'null']]));
        $container->instance('validator', new \Illuminate\Validation\Factory(new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'en')));
        // Log::channel(...)->warning(...) is how a swallowed usage-write failure is reported.
        $container->instance('log', new class {
            public function channel(?string $name = null): \Psr\Log\LoggerInterface
            {
                return new \Psr\Log\NullLogger();
            }
        });
        $container->instance(ExceptionHandler::class, new class($reported) implements ExceptionHandler {
            public function __construct(private array &$reported)
            {
            }

            public function report(\Throwable $e)
            {
                $this->reported[] = $e;
            }

            public function shouldReport(\Throwable $e)
            {
                return true;
            }

            public function render($request, \Throwable $e)
            {
                throw $e;
            }

            public function renderForConsole($output, \Throwable $e)
            {
                throw $e;
            }
        });

        // now() and Cache:: are used by the engines the gateway calls.
        $container->instance('date', new \Illuminate\Support\DateFactory());
        $container->instance('cache', new Repository(new ArrayStore()));

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    protected function usageTable(): void
    {
        foreach (['2026_10_09_160000_create_ai_usage_events_table', '2026_12_08_100000_add_gateway_columns_to_ai_usage_events'] as $migration) {
            (require dirname(__DIR__, 3) . "/database/migrations/{$migration}.php")->up();
        }
    }

    protected function rateLimiter(): RateLimiter
    {
        return new RateLimiter(new Repository(new ArrayStore()));
    }
}
