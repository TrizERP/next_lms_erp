<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Domain\AI\Orchestration\OrchestrationUsageContext;
use App\Domain\AI\Support\FallbackChainModelClient;
use App\Domain\AI\Support\ModelClient;
use App\Domain\AI\Support\SchemaCache;
use App\Domain\AI\Support\UsageCost;
use App\Domain\AI\Support\UsageLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Phase 1 — Usage & Cost: what the fallback chain records per attempt (tokens only as reported, cost only when priced, failed attempts
 * included, run reference when there is one) and what the usage endpoint reports from it. In-memory SQLite, fake provider legs;
 * no shared database, no network, no paid call.
 */
final class Phase1UsageCostInMemoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = new \Illuminate\Foundation\Application(dirname(__DIR__, 3));
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['env' => 'testing', 'timezone' => 'UTC'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]], 'prefix' => 't'],
        ]));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class, \Illuminate\Cache\CacheServiceProvider::class] as $provider) {
            $app->register(new $provider($app));
        }
        \Illuminate\Container\Container::setInstance($app);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'This test must never touch the shared database.');

        Schema::create('ai_usage_events', function ($t) {
            $t->id();
            $t->string('product')->nullable();
            $t->string('ai_module')->nullable();
            $t->string('provider')->nullable();
            $t->string('model')->nullable();
            $t->string('source')->nullable();
            $t->unsignedInteger('input_tokens')->nullable();
            $t->unsignedInteger('output_tokens')->nullable();
            $t->decimal('estimated_cost_usd', 10, 6)->nullable();
            $t->string('outcome')->nullable();
            $t->text('error')->nullable();
            $t->integer('latency_ms')->nullable();
            $t->string('related_type')->nullable();
            $t->unsignedBigInteger('related_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->integer('sub_institute_id')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_models', function ($t) {
            $t->id();
            $t->string('model_id');
            $t->decimal('input_cost_per_1k', 12, 6)->nullable();
            $t->decimal('output_cost_per_1k', 12, 6)->nullable();
        });
        UsageCost::forget();
        OrchestrationUsageContext::takeTokens();
    }

    protected function tearDown(): void
    {
        OrchestrationUsageContext::takeTokens();
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    /** A leg that reports provider token counts (or none) and answers or fails. */
    private function leg(string $provider, string $model, ?array $tokens, ?string $answer = 'ok', ?\Throwable $fail = null): array
    {
        $client = new class($tokens, $answer, $fail) implements ModelClient {
            public function __construct(private ?array $tokens, private ?string $answer, private ?\Throwable $fail)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function forInstitute(int|string|null $i): static
            {
                return $this;
            }

            public function withConfiguration(ResolvedAiConfiguration $c): static
            {
                return $this;
            }

            public function defaultModel(): string
            {
                return 'd';
            }

            public function chat(array $m, ?string $model = null, ?int $max = null, ?float $t = null, bool $json = false, ?int $timeout = null): ?string
            {
                if ($this->fail) {
                    throw $this->fail;
                }
                if ($this->tokens) {
                    OrchestrationUsageContext::reportTokens($this->tokens[0], $this->tokens[1]);
                }

                return $this->answer;
            }

            public function stream(array $m, callable $d, ?string $model = null, ?int $max = null, ?float $t = null): ?string
            {
                return $this->chat($m);
            }

            public function json(array $m, ?string $model = null, int $max = 900, float $t = 0.0): ?array
            {
                return null;
            }
        };
        $cfg = new ResolvedAiConfiguration($provider, $model, 'k', 'test', null, 'platform', null, null, null, 'assessment_ai');

        return ['config' => $cfg, 'client' => $client];
    }

    private function chain(array $legs): FallbackChainModelClient
    {
        return new FallbackChainModelClient($legs, 'assessment_ai', null, 259, null, null);
    }

    public function test_tokens_are_recorded_as_reported_and_cost_is_unavailable_without_a_price(): void
    {
        $this->chain([$this->leg('gemini', 'g-1', [120, 30])])->chat([['role' => 'user', 'content' => 'hi']]);

        $row = DB::table('ai_usage_events')->first();
        $this->assertSame(120, (int) $row->input_tokens);
        $this->assertSame(30, (int) $row->output_tokens);
        $this->assertNull($row->estimated_cost_usd, 'no price saved: cost must be unavailable, never invented');
        $this->assertSame('ok', $row->outcome);
    }

    public function test_cost_is_tokens_times_the_saved_price_and_only_then(): void
    {
        DB::table('ai_models')->insert(['model_id' => 'g-1', 'input_cost_per_1k' => 0.5, 'output_cost_per_1k' => 2.0]);

        $this->chain([$this->leg('gemini', 'g-1', [2000, 500])])->chat([]);

        // 2 * 0.5 + 0.5 * 2.0
        $this->assertEqualsWithDelta(2.0, (float) DB::table('ai_usage_events')->value('estimated_cost_usd'), 1e-9);
    }

    public function test_a_model_with_only_one_price_or_a_zero_price_is_not_costed(): void
    {
        DB::table('ai_models')->insert(['model_id' => 'half', 'input_cost_per_1k' => 1.0, 'output_cost_per_1k' => null]);
        DB::table('ai_models')->insert(['model_id' => 'zero', 'input_cost_per_1k' => 0, 'output_cost_per_1k' => 0]);
        $this->assertNull(UsageCost::for('half', 100, 100));
        $this->assertNull(UsageCost::for('zero', 100, 100));
        $this->assertNull(UsageCost::for('unknown', 100, 100));
        $this->assertNull(UsageCost::for('half', null, 100), 'unreported tokens are never estimated');
    }

    public function test_a_provider_that_reports_no_tokens_records_none(): void
    {
        $this->chain([$this->leg('deepseek', 'd-1', null)])->chat([]);

        $row = DB::table('ai_usage_events')->first();
        $this->assertNull($row->input_tokens);
        $this->assertNull($row->output_tokens);
    }

    public function test_stale_token_counts_from_an_earlier_call_are_not_attributed_to_the_next(): void
    {
        OrchestrationUsageContext::reportTokens(999, 999); // left behind by something else
        $this->chain([$this->leg('deepseek', 'd-1', null)])->chat([]);

        $this->assertNull(DB::table('ai_usage_events')->value('input_tokens'));
    }

    public function test_failed_attempts_are_recorded_with_their_reason_and_the_answering_leg_keeps_its_own_tokens(): void
    {
        $down = new \App\Domain\AI\Support\AiProviderException('Insufficient Balance', 402);
        $this->chain([$this->leg('deepseek', 'd-1', null, null, $down), $this->leg('gemini', 'g-1', [10, 5])])->chat([]);

        $rows = DB::table('ai_usage_events')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('error', $rows[0]->outcome);
        $this->assertStringContainsString('402', (string) $rows[0]->error);
        $this->assertNull($rows[0]->input_tokens);
        $this->assertSame('ok', $rows[1]->outcome);
        $this->assertSame(10, (int) $rows[1]->input_tokens);
    }

    public function test_the_orchestration_run_is_recorded_when_there_is_one(): void
    {
        OrchestrationUsageContext::within(77, 5, 'orchestration', fn () => $this->chain([$this->leg('gemini', 'g-1', [1, 1])])->chat([]));
        $this->chain([$this->leg('gemini', 'g-1', [1, 1])])->chat([]);

        $rows = DB::table('ai_usage_events')->orderBy('id')->get();
        $this->assertSame('workflow_runs', $rows[0]->related_type);
        $this->assertSame(77, (int) $rows[0]->related_id);
        $this->assertSame(5, (int) $rows[0]->user_id);
        $this->assertNull($rows[1]->related_id, 'a call outside any run carries no run reference');
    }

    public function test_a_direct_provider_call_is_logged_in_the_same_shape(): void
    {
        DB::table('ai_models')->insert(['model_id' => 'g-1', 'input_cost_per_1k' => 1.0, 'output_cost_per_1k' => 1.0]);

        UsageLog::direct('homework', 'gemini', 'g-1', 'ok', microtime(true), 1000, 1000, null, 259);
        UsageLog::direct('homework', 'gemini', 'g-1', 'error', microtime(true), null, null, 'HTTP 503', 259);

        $rows = DB::table('ai_usage_events')->orderBy('id')->get();
        $this->assertSame('direct', $rows[0]->source);
        $this->assertEqualsWithDelta(2.0, (float) $rows[0]->estimated_cost_usd, 1e-9);
        $this->assertSame('error', $rows[1]->outcome);
        $this->assertNull($rows[1]->estimated_cost_usd);
    }

    // ---- the usage endpoint's call block ----

    private function callUsage(string $module, int $institute, int $days = 30): array
    {
        $controller = (new \ReflectionClass(\App\Http\Controllers\AI\AiModuleController::class))->newInstanceWithoutConstructor();
        $schema = new \ReflectionProperty($controller, 'schema');
        $schema->setValue($controller, new SchemaCache());
        $m = new \ReflectionMethod($controller, 'callUsage');

        return $m->invoke($controller, $module, $institute, $days);
    }

    public function test_the_usage_block_counts_every_attempt_for_this_school_and_module_only(): void
    {
        DB::table('ai_models')->insert(['model_id' => 'g-1', 'input_cost_per_1k' => 1.0, 'output_cost_per_1k' => 1.0]);
        $now = now();
        $row = fn (array $o) => $o + ['product' => 'k12', 'ai_module' => 'fees', 'provider' => 'gemini', 'model' => 'g-1', 'outcome' => 'ok', 'sub_institute_id' => 259, 'created_at' => $now, 'updated_at' => $now];
        foreach ([
            $row(['input_tokens' => 1000, 'output_tokens' => 500, 'estimated_cost_usd' => 1.5, 'related_id' => 3]),
            $row(['outcome' => 'error', 'error' => 'HTTP 503']),
            $row(['ai_module' => 'attendance']),               // another module
            $row(['sub_institute_id' => 61]),                  // another school
            $row(['created_at' => now()->subDays(90)]),        // outside the window
        ] as $event) {
            DB::table('ai_usage_events')->insert($event);
        }

        $u = $this->callUsage('fees', 259);

        $this->assertTrue($u['available']);
        $this->assertSame(2, $u['calls']);
        $this->assertSame(1, $u['ok']);
        $this->assertSame(1, $u['failed_attempts']);
        $this->assertSame(1000, $u['input_tokens']);
        $this->assertEqualsWithDelta(1.5, $u['cost_usd'], 1e-9);
        $this->assertSame(1, $u['calls_linked_to_a_run']);
        $this->assertSame('gemini', $u['by_model'][0]['provider']);
    }

    public function test_the_usage_block_says_why_cost_is_unavailable(): void
    {
        $now = now();
        DB::table('ai_usage_events')->insert(['product' => 'k12', 'ai_module' => 'fees', 'provider' => 'deepseek', 'model' => 'd', 'outcome' => 'ok', 'sub_institute_id' => 259, 'created_at' => $now, 'updated_at' => $now]);

        $u = $this->callUsage('fees', 259);

        $this->assertNull($u['cost_usd']);
        $this->assertNull($u['input_tokens']);
        $this->assertStringContainsString('no token counts', (string) $u['cost_note']);
        $this->assertSame(0, $this->callUsage('fees', 61)['calls'], 'another school sees none of it');
    }
}
