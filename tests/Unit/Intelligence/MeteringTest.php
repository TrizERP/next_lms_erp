<?php

namespace Tests\Unit\Intelligence;

use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Domain\AI\Support\ModelClient;
use App\Domain\AI\Support\UsageTrackingModelClient;
use App\Domain\Intelligence\Gateway\CallContext;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Metering\GatewayUsageRecorder;
use App\Domain\Intelligence\Metering\QuotaGuard;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

class MeteringTest extends TestCase
{
    use GatewayHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness();
    }

    protected function tearDown(): void
    {
        CallContext::end();
        parent::tearDown();
    }

    private function rows(): array
    {
        return $this->capsule->getConnection()->table('ai_usage_events')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    // ---- migration ---------------------------------------------------------

    public function test_the_migration_adds_the_five_columns_and_leaves_existing_ones_alone(): void
    {
        (require dirname(__DIR__, 3) . '/database/migrations/2026_10_09_160000_create_ai_usage_events_table.php')->up();
        $before = Schema::getColumnListing('ai_usage_events');

        (require dirname(__DIR__, 3) . '/database/migrations/2026_12_08_100000_add_gateway_columns_to_ai_usage_events.php')->up();
        $after = Schema::getColumnListing('ai_usage_events');

        $this->assertSame([], array_values(array_diff($before, $after)), 'no existing column may be removed');
        $this->assertEqualsCanonicalizing(['endpoint', 'trace_id', 'job_id', 'task_type', 'product_module'], array_values(array_diff($after, $before)));
        // The tenant is not a new column: sub_institute_id already is the tenant.
        $this->assertContains('sub_institute_id', $before);
    }

    public function test_the_migration_is_safe_to_run_again_and_reversible(): void
    {
        (require dirname(__DIR__, 3) . '/database/migrations/2026_10_09_160000_create_ai_usage_events_table.php')->up();
        $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_08_100000_add_gateway_columns_to_ai_usage_events.php';

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('ai_usage_events', 'trace_id'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('ai_usage_events', 'trace_id'));
        $this->assertFalse(Schema::hasColumn('ai_usage_events', 'endpoint'));
        $this->assertFalse(Schema::hasColumn('ai_usage_events', 'product_module'));
        $this->assertTrue(Schema::hasColumn('ai_usage_events', 'sub_institute_id'));
    }

    public function test_the_migration_does_nothing_where_the_table_does_not_exist(): void
    {
        (require dirname(__DIR__, 3) . '/database/migrations/2026_12_08_100000_add_gateway_columns_to_ai_usage_events.php')->up();

        $this->assertFalse(Schema::hasTable('ai_usage_events'));
    }

    // ---- recorder ----------------------------------------------------------

    public function test_the_recorder_writes_one_row_with_no_tokens_or_cost(): void
    {
        $this->usageTable();

        (new GatewayUsageRecorder($this->capsule->getConnection()))->record([
            'product' => 'eb', 'module' => 'hiring', 'endpoint' => 'models', 'trace_id' => 'trace-record-01', 'task_type' => 'read',
            'tenant_id' => 7, 'user_id' => 5, 'latency_ms' => 12, 'outcome' => 'error', 'error' => str_repeat('x', 900),
        ]);

        $row = $this->rows()[0];
        $this->assertSame('intelligence_gateway', $row['source']);
        $this->assertSame('eb', $row['product']);
        $this->assertSame(7, (int) $row['sub_institute_id']);
        $this->assertNull($row['input_tokens']);
        $this->assertNull($row['estimated_cost_usd']);
        $this->assertSame(500, strlen($row['error']), 'a long error is cut, not rejected');
    }

    public function test_a_failed_usage_write_never_breaks_the_call(): void
    {
        // No table at all: the insert throws, and the recorder must swallow it.
        (new GatewayUsageRecorder($this->capsule->getConnection()))->record([
            'product' => 'k12', 'module' => 'fees', 'endpoint' => 'generate', 'trace_id' => 'trace-record-02', 'task_type' => 'x1',
            'tenant_id' => 1, 'user_id' => 1, 'latency_ms' => 1, 'outcome' => 'ok',
        ]);

        $this->addToAssertionCount(1);
    }

    // ---- the existing model-client usage writer ---------------------------

    private function fakeModel(): ModelClient
    {
        return new class implements ModelClient {
            public function isConfigured(): bool { return true; }
            public function forInstitute(int|string|null $subInstituteId): static { return $this; }
            public function withConfiguration(ResolvedAiConfiguration $configuration): static { return $this; }
            public function defaultModel(): string { return 'model-x'; }
            public function chat(array $messages, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null, bool $expectJson = false, ?int $timeout = null): ?string { return 'hi'; }
            public function stream(array $messages, callable $onDelta, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null): ?string { return 'hi'; }
            public function json(array $messages, ?string $model = null, int $maxTokens = 900, float $temperature = 0.0): ?array { return []; }
        };
    }

    public function test_a_model_call_inside_the_gateway_is_stamped_with_the_trace_and_product(): void
    {
        $this->usageTable();
        CallContext::begin(['endpoint' => 'generate', 'trace_id' => 'trace-model-0001', 'product' => 'g2g', 'module' => 'competency', 'task_type' => 'generate_text', 'job_id' => null]);

        (new UsageTrackingModelClient($this->fakeModel()))->forInstitute(41)->chat([['role' => 'user', 'content' => 'x']]);

        $row = $this->rows()[0];
        $this->assertSame('trace-model-0001', $row['trace_id']);
        $this->assertSame('generate', $row['endpoint']);
        $this->assertSame('g2g', $row['product']);
        $this->assertSame('competency', $row['product_module']);
        // ai_module keeps its meaning (the AI capability); the gateway never writes the product module there.
        $this->assertNull($row['ai_module']);
        $this->assertSame(41, (int) $row['sub_institute_id']);
        $this->assertSame('ok', $row['outcome']);
    }

    public function test_a_model_call_outside_the_gateway_is_recorded_exactly_as_before(): void
    {
        $this->usageTable();
        $this->assertNull(CallContext::current());

        (new UsageTrackingModelClient($this->fakeModel()))->forInstitute(41)->chat([['role' => 'user', 'content' => 'x']]);

        $row = $this->rows()[0];
        $this->assertSame('k12', $row['product']);
        $this->assertNull($row['trace_id']);
        $this->assertNull($row['endpoint']);
    }

    // ---- quota guard -------------------------------------------------------

    private function guard(array $quota): QuotaGuard
    {
        return new QuotaGuard($this->rateLimiter(), $quota + ['default_per_minute' => 100, 'per_minute' => [], 'per_day' => [], 'per_user_hour' => []]);
    }

    private function refusal(callable $attempt): GatewayException
    {
        try {
            $attempt();
        } catch (GatewayException $e) {
            return $e;
        }
        $this->fail('The call should have been refused.');
    }

    public function test_the_minute_limit_is_per_tenant_product_and_endpoint(): void
    {
        $guard = $this->guard(['per_minute' => ['generate' => 2]]);

        $guard->admit(41, 'g2g', 'generate', 'u', 'staff');
        $guard->admit(41, 'g2g', 'generate', 'u', 'staff');
        $refused = $this->refusal(fn () => $guard->admit(41, 'g2g', 'generate', 'u', 'staff'));

        $this->assertSame('rate_limited', $refused->errorCode);
        $this->assertArrayHasKey('Retry-After', $refused->headers);

        // Another tenant, another product and another endpoint each have their own budget.
        $guard->admit(42, 'g2g', 'generate', 'u', 'staff');
        $guard->admit(41, 'eb', 'generate', 'u', 'staff');
        $guard->admit(41, 'g2g', 'models', 'u', 'staff');
        $this->addToAssertionCount(1);
    }

    public function test_the_daily_limit_is_per_tenant_across_products_and_is_a_quota_not_a_rate(): void
    {
        $guard = $this->guard(['per_day' => ['generate' => 2]]);

        $guard->admit(41, 'g2g', 'generate', 'u', 'staff');
        $guard->admit(41, 'eb', 'generate', 'u', 'staff');
        $refused = $this->refusal(fn () => $guard->admit(41, 'k12', 'generate', 'u', 'staff'));

        $this->assertSame('quota_exceeded', $refused->errorCode);
        $this->assertSame(429, $refused->status);
    }

    public function test_a_refused_call_spends_nothing(): void
    {
        // Per-minute limit of 1 and a daily limit of 1: the second call is refused on the minute limit, and
        // must not have moved the daily counter, so a different product still gets the one daily call.
        $guard = $this->guard(['per_minute' => ['generate' => 1], 'per_day' => ['generate' => 2]]);

        $guard->admit(41, 'g2g', 'generate', 'u', 'staff');
        $this->refusal(fn () => $guard->admit(41, 'g2g', 'generate', 'u', 'staff'));
        $guard->admit(41, 'eb', 'generate', 'u', 'staff');

        $this->assertSame('quota_exceeded', $this->refusal(fn () => $guard->admit(41, 'k12', 'generate', 'u', 'staff'))->errorCode);
    }

    public function test_an_endpoint_with_no_entry_uses_the_default_and_has_no_daily_cap(): void
    {
        $guard = $this->guard(['default_per_minute' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $guard->admit(41, 'g2g', 'signals', 'u', 'staff');
        }

        $this->assertSame('rate_limited', $this->refusal(fn () => $guard->admit(41, 'g2g', 'signals', 'u', 'staff'))->errorCode);
    }

    // ---- when the counter store fails ---------------------------------------

    private function brokenLimiter(): \Illuminate\Cache\RateLimiter
    {
        return new class(new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore())) extends \Illuminate\Cache\RateLimiter {
            public function tooManyAttempts($key, $maxAttempts)
            {
                throw new \RuntimeException('cache store is down');
            }
        };
    }

    private function quotaWith(?string $onFailure): QuotaGuard
    {
        $quota = ['default_per_minute' => 100, 'per_minute' => [], 'per_day' => [], 'per_user_hour' => []];
        if ($onFailure !== null) {
            $quota['on_store_failure'] = $onFailure;
        }

        return new QuotaGuard($this->brokenLimiter(), $quota);
    }

    public function test_when_the_counter_store_is_down_the_call_is_refused_by_default_and_the_fault_is_reported(): void
    {
        foreach ([null, 'closed', 'open ', 'nonsense', ''] as $setting) {
            $this->reported = [];
            $refused = $this->refusal(fn () => $this->quotaWith($setting)->admit(41, 'g2g', 'generate', 'u', 'staff'));

            $this->assertSame('engine_unavailable', $refused->errorCode, var_export($setting, true));
            $this->assertSame(503, $refused->status);
            $this->assertSame('5', $refused->headers['Retry-After']);
            $this->assertStringNotContainsString('cache store', $refused->getMessage(), 'nothing internal reaches the caller');
            $this->assertCount(1, $this->reported, 'operators are told');
            $this->assertSame('cache store is down', $this->reported[0]->getMessage());
        }
    }

    public function test_a_deployment_may_choose_to_serve_unmetered_while_the_store_is_down(): void
    {
        $this->quotaWith('open')->admit(41, 'g2g', 'models', 'u', 'staff');

        $this->assertCount(1, $this->reported, 'still reported');
    }

    public function test_failing_open_never_hides_a_real_refusal_from_a_working_store(): void
    {
        $guard = new QuotaGuard($this->rateLimiter(), ['default_per_minute' => 100, 'per_minute' => ['generate' => 1], 'per_day' => [], 'per_user_hour' => [], 'on_store_failure' => 'open']);

        $guard->admit(41, 'g2g', 'generate', 'u', 'staff');
        $refused = $this->refusal(fn () => $guard->admit(41, 'g2g', 'generate', 'u', 'staff'));

        $this->assertSame('rate_limited', $refused->errorCode);
        $this->assertSame([], $this->reported);
    }

    public function test_a_burst_is_admitted_exactly_up_to_the_limit_and_tenants_do_not_borrow_from_each_other(): void
    {
        $guard = $this->guard(['per_minute' => ['signals' => 60]]);
        $admitted = ['a' => 0, 'b' => 0];

        for ($i = 0; $i < 200; $i++) {
            foreach ([41 => 'a', 42 => 'b'] as $tenant => $label) {
                try {
                    $guard->admit($tenant, 'g2g', 'signals', 'u', 'staff');
                    $admitted[$label]++;
                } catch (GatewayException $e) {
                    $this->assertSame('rate_limited', $e->errorCode);
                    $this->assertGreaterThanOrEqual(1, (int) $e->headers['Retry-After']);
                }
            }
        }

        $this->assertSame(['a' => 60, 'b' => 60], $admitted, '200 attempts each: exactly 60 per tenant get through');
    }
}
