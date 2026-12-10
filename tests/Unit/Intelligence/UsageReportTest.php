<?php

namespace Tests\Unit\Intelligence;

use App\Console\Commands\IntelligenceBillingExportCommand;
use App\Console\Commands\IntelligenceUsageReportCommand;
use App\Domain\Intelligence\Metering\BillingExport;
use App\Domain\Intelligence\Metering\UsagePeriod;
use App\Domain\Intelligence\Metering\UsageReport;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Usage and cost per tenant and product, and the finance export, over an in-memory SQLite `ai_usage_events`.
 * Period: January 2027 (UTC). Rows are written the way the two real writers write them (GatewayUsageRecorder and UsageTrackingModelClient).
 */
class UsageReportTest extends TestCase
{
    use GatewayHarness;

    private DateTimeImmutable $from;

    private DateTimeImmutable $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness();
        $this->usageTable();
        $utc = new DateTimeZone('UTC');
        $this->from = new DateTimeImmutable('2027-01-01 00:00:00', $utc);
        $this->to = new DateTimeImmutable('2027-02-01 00:00:00', $utc);
    }

    private function db()
    {
        return $this->capsule->getConnection();
    }

    private function call(int $tenant, string $product, string $endpoint, string $outcome = 'ok', ?string $error = null, string $trace = null, string $at = '2027-01-10 10:00:00', int $latency = 100): string
    {
        $trace ??= 'trace-' . bin2hex(random_bytes(6));
        $this->db()->table('ai_usage_events')->insert([
            'product' => $product, 'product_module' => 'm', 'source' => 'intelligence_gateway', 'endpoint' => $endpoint, 'trace_id' => $trace,
            'task_type' => 't', 'outcome' => $outcome, 'error' => $error, 'latency_ms' => $latency, 'user_id' => 9001, 'sub_institute_id' => $tenant,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        return $trace;
    }

    private function model(?string $trace, ?int $tenant, string $product, string $endpoint, ?float $cost, int $in = 100, int $out = 50, string $at = '2027-01-10 10:00:01'): void
    {
        $this->db()->table('ai_usage_events')->insert([
            'product' => $product, 'endpoint' => $endpoint, 'trace_id' => $trace, 'source' => null, 'provider' => 'P', 'model' => 'm1',
            'input_tokens' => $in, 'output_tokens' => $out, 'estimated_cost_usd' => $cost, 'outcome' => 'ok', 'sub_institute_id' => $tenant,
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function find(array $rows, int $tenant, string $product, ?string $endpoint = null): array
    {
        foreach ($rows as $row) {
            if ($row['tenant_id'] === $tenant && $row['product'] === $product && $row['endpoint'] === $endpoint) {
                return $row;
            }
        }
        $this->fail("No row for tenant {$tenant} / {$product} / " . var_export($endpoint, true));
    }

    private function report(): UsageReport
    {
        return new UsageReport($this->db());
    }

    private function seed(): void
    {
        // Tenant 41, g2g: three good generate calls, one refused by the rate limit, one failure; one good signals call.
        $t1 = $this->call(41, 'g2g', 'generate', latency: 100);
        $this->call(41, 'g2g', 'generate', latency: 200);
        $this->call(41, 'g2g', 'generate', latency: 300);
        $this->call(41, 'g2g', 'generate', 'error', 'rate_limited', latency: 1);
        $this->call(41, 'g2g', 'generate', 'error', 'internal_error', latency: 2);
        $this->call(41, 'g2g', 'generate', 'error', 'quota_exceeded', latency: 1);
        $this->call(41, 'g2g', 'signals');
        // Tenant 42, k12: two signals calls; the second has a model row that does not name its tenant.
        $this->call(42, 'k12', 'signals');
        $t2 = $this->call(42, 'k12', 'signals');

        $this->model($t1, 41, 'g2g', 'generate', 0.010000);          // priced
        $this->model($t1, 41, 'g2g', 'generate', null, 40, 10);      // model without a rate
        $this->model($t2, null, 'k12', 'signals', 0.002500, 10, 5); // tenant taken from its gateway call

        // Never counted: the application's own AI use (no trace id), outside the period, an unknown owner.
        $this->model(null, 41, 'k12', 'generate', 9.0);
        $this->model($t1, 41, 'g2g', 'generate', 5.0, at: '2026-12-31 23:59:59');
        $this->model($t1, 41, 'g2g', 'generate', 5.0, at: '2027-02-01 00:00:00');
        $this->model('trace-nobody-owns', null, 'g2g', 'generate', 7.0);
        $this->call(41, 'g2g', 'generate', at: '2027-02-01 00:00:00');
        $this->call(41, 'g2g', 'generate', at: '2026-12-31 23:59:59');
    }

    public function test_calls_are_counted_per_tenant_and_product_and_only_good_calls_are_billable(): void
    {
        $this->seed();

        $rows = $this->report()->summarise($this->from, $this->to);

        $this->assertCount(2, $rows);
        $g2g = $this->find($rows, 41, 'g2g');
        $this->assertSame(7, $g2g['calls']);
        $this->assertSame(4, $g2g['billable_calls'], 'three generate and one signals succeeded');
        $this->assertSame(2, $g2g['refused_calls'], 'a rate limit and a quota are both refusals, not failures');
        $this->assertSame(1, $g2g['failed_calls']);
        $this->assertSame(['tenant_id' => 42, 'product' => 'k12', 'endpoint' => null], array_intersect_key($this->find($rows, 42, 'k12'), array_flip(['tenant_id', 'product', 'endpoint'])));
        $this->assertSame(2, $this->find($rows, 42, 'k12')['billable_calls']);
    }

    public function test_model_tokens_and_cost_are_added_and_a_model_without_a_rate_is_flagged_not_priced_at_zero_silently(): void
    {
        $this->seed();

        $rows = $this->report()->summarise($this->from, $this->to);

        $g2g = $this->find($rows, 41, 'g2g');
        $this->assertSame(2, $g2g['model_calls']);
        $this->assertSame(1, $g2g['unpriced_model_calls']);
        $this->assertSame(140, $g2g['input_tokens']);
        $this->assertSame(60, $g2g['output_tokens']);
        $this->assertEqualsWithDelta(0.01, $g2g['provider_cost_usd'], 0.0000001);

        $k12 = $this->find($rows, 42, 'k12');
        $this->assertSame(1, $k12['model_calls'], 'the model row with no tenant is charged to the tenant of its gateway call');
        $this->assertEqualsWithDelta(0.0025, $k12['provider_cost_usd'], 0.0000001);
    }

    public function test_the_period_includes_its_first_instant_and_excludes_its_end_and_ignores_the_applications_own_ai_use(): void
    {
        $this->call(41, 'g2g', 'generate', at: '2027-01-01 00:00:00');
        $this->call(41, 'g2g', 'generate', at: '2027-01-31 23:59:59');
        $this->call(41, 'g2g', 'generate', at: '2027-02-01 00:00:00');
        $this->call(41, 'g2g', 'generate', at: '2026-12-31 23:59:59');
        $this->model(null, 41, 'k12', 'generate', 9.0);   // no trace id: the application's own use

        $rows = $this->report()->summarise($this->from, $this->to);

        $this->assertSame(2, $this->find($rows, 41, 'g2g')['calls']);
        $this->assertCount(1, $rows, 'the model row without a trace id made no row of its own');
    }

    public function test_a_trace_id_reused_by_two_tenants_never_multiplies_a_model_row(): void
    {
        $this->call(41, 'g2g', 'generate', trace: 'reused-trace');
        $this->call(42, 'g2g', 'generate', trace: 'reused-trace');
        $this->model('reused-trace', null, 'g2g', 'generate', 1.0);

        $rows = $this->report()->summarise($this->from, $this->to);

        $this->assertSame(1.0, array_sum(array_column($rows, 'provider_cost_usd')), 'counted once, to the lowest tenant, not once per call');
        $this->assertSame(1, array_sum(array_column($rows, 'model_calls')));
        $this->assertSame(1, $this->find($rows, 41, 'g2g')['model_calls'], 'the lowest tenant, so the same answer every time');
    }

    public function test_a_model_row_that_names_its_own_tenant_keeps_it_whatever_the_trace_says(): void
    {
        $this->call(42, 'g2g', 'generate', trace: 'spoofed');
        $this->model('spoofed', 41, 'g2g', 'generate', 3.0);

        $rows = $this->report()->summarise($this->from, $this->to);

        $this->assertEqualsWithDelta(3.0, $this->find($rows, 41, 'g2g')['provider_cost_usd'], 0.0000001);
        $this->assertEqualsWithDelta(0.0, $this->find($rows, 42, 'g2g')['provider_cost_usd'], 0.0000001);
    }

    public function test_filters_and_the_endpoint_breakdown(): void
    {
        $this->seed();
        $report = $this->report();

        $this->assertCount(1, $report->summarise($this->from, $this->to, 42));
        $this->assertCount(1, $report->summarise($this->from, $this->to, null, 'g2g'));
        $this->assertSame([], $report->summarise($this->from, $this->to, 99));

        $byEndpoint = $report->summarise($this->from, $this->to, 41, null, true);
        $this->assertSame(6, $this->find($byEndpoint, 41, 'g2g', 'generate')['calls']);
        $this->assertSame(1, $this->find($byEndpoint, 41, 'g2g', 'signals')['calls']);
        $this->assertSame(2, $this->find($byEndpoint, 41, 'g2g', 'generate')['model_calls'], 'model rows follow the endpoint they ran under');
    }

    public function test_average_latency_is_of_the_gateway_calls(): void
    {
        $this->call(41, 'g2g', 'generate', latency: 100);
        $this->call(41, 'g2g', 'generate', latency: 300);

        $this->assertSame(200, $this->find($this->report()->summarise($this->from, $this->to), 41, 'g2g')['avg_latency_ms']);
    }

    // ---- billing export ----------------------------------------------------

    private function export(array $prices = [], string $currency = 'USD'): BillingExport
    {
        return new BillingExport($this->report(), $prices, $currency);
    }

    public function test_the_export_states_quantities_and_leaves_the_price_empty_unless_one_is_configured(): void
    {
        $this->seed();

        $rows = $this->export()->rows($this->from, $this->to, 41);
        $generate = $rows[0];

        $this->assertSame('generate', $generate['endpoint']);
        $this->assertSame(3, $generate['billable_calls']);
        $this->assertSame('', $generate['unit_price']);
        $this->assertSame('', $generate['amount']);
        $this->assertSame('', $generate['currency']);
        $this->assertSame('0.010000', $generate['provider_cost_usd']);
        $this->assertSame('2027-01-01', $generate['period_start']);
        $this->assertSame('2027-02-01', $generate['period_end']);
    }

    public function test_a_configured_price_multiplies_billable_calls_only(): void
    {
        $this->seed();

        $rows = $this->export(['generate' => '0.004'], 'EUR')->rows($this->from, $this->to, 41);

        $this->assertSame('generate', $rows[0]['endpoint']);
        $this->assertSame('0.004000', $rows[0]['unit_price']);
        $this->assertSame('0.012000', $rows[0]['amount'], '3 billable calls, not the 5 made');
        $this->assertSame('EUR', $rows[0]['currency']);
        $this->assertSame('', $rows[1]['amount'], 'signals has no price');
    }

    public function test_a_price_that_is_not_a_number_or_is_negative_is_not_used(): void
    {
        $this->call(41, 'g2g', 'generate');

        foreach (['free', '-1', ''] as $price) {
            $this->assertSame('', $this->export(['generate' => $price])->rows($this->from, $this->to)[0]['amount'], var_export($price, true));
        }
    }

    public function test_the_csv_has_a_header_and_neutralises_cells_a_spreadsheet_would_run(): void
    {
        $this->call(41, '=cmd|calc', 'generate');

        $csv = $this->export()->csv($this->from, $this->to);
        $lines = explode("\n", trim($csv));

        $this->assertSame(implode(',', BillingExport::COLUMNS), $lines[0]);
        $this->assertStringContainsString("'=cmd|calc", $lines[1]);
        $this->assertStringNotContainsString(',=cmd', $csv);
    }

    public function test_a_cell_with_a_comma_or_a_quote_is_quoted_so_the_row_keeps_its_columns(): void
    {
        $this->call(41, 'a,"b', 'generate');

        $csv = $this->export()->csv($this->from, $this->to);

        $this->assertStringContainsString('41,"a,""b",generate', $csv);
        $row = str_getcsv(explode("\n", trim($csv))[1], ',', '"', '');
        $this->assertCount(count(BillingExport::COLUMNS), $row);
        $this->assertSame('a,"b', $row[3]);
    }

    public function test_an_empty_period_still_gives_a_header(): void
    {
        $this->assertSame(implode(',', BillingExport::COLUMNS) . "\n", $this->export()->csv($this->from, $this->to));
    }

    // ---- period ------------------------------------------------------------

    private function resolve(?string $month, ?string $from = null, ?string $to = null, string $zone = 'UTC'): array
    {
        return UsagePeriod::resolve($month, $from, $to, $zone, new DateTimeImmutable('2027-03-15 13:00:00', new DateTimeZone($zone)));
    }

    public function test_a_month_runs_from_midnight_to_midnight_in_the_application_timezone(): void
    {
        [$from, $to] = $this->resolve('2027-01', zone: 'Asia/Kolkata');

        $this->assertSame('2027-01-01 00:00:00 +05:30', $from->format('Y-m-d H:i:s P'));
        $this->assertSame('2027-02-01 00:00:00 +05:30', $to->format('Y-m-d H:i:s P'));
        $this->assertSame('2028-01-01', $this->resolve('2027-12')[1]->format('Y-m-d'), 'December rolls into the next year');
    }

    public function test_an_explicit_range_and_the_default_period(): void
    {
        [$from, $to] = $this->resolve(null, '2027-01-05', '2027-01-20');
        $this->assertSame(['2027-01-05', '2027-01-20'], [$from->format('Y-m-d'), $to->format('Y-m-d')]);

        [$from, $to] = $this->resolve(null);
        $this->assertSame(['2027-03-01', '2027-03-16'], [$from->format('Y-m-d'), $to->format('Y-m-d')], 'this month so far, today included');
    }

    public function test_a_bad_period_is_refused_with_a_message_and_never_guessed(): void
    {
        $bad = [
            'month and range' => ['2027-01', '2027-01-01', '2027-02-01'],
            'bad month' => ['2027-13'],
            'text month' => ['january'],
            'from only' => [null, '2027-01-01', null],
            'to only' => [null, null, '2027-01-01'],
            'impossible day' => [null, '2027-02-30', '2027-03-05'],
            'end before start' => [null, '2027-02-05', '2027-02-01'],
            'empty range' => [null, '2027-02-05', '2027-02-05'],
        ];

        foreach ($bad as $label => $args) {
            try {
                $this->resolve(...$args);
                $this->fail("{$label} should be refused");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $label);
            }
        }
    }

    // ---- the commands ------------------------------------------------------

    private function tester(object $command): CommandTester
    {
        // Command::run asks the application whether it is running unit tests (for its prompts); a bare container cannot answer.
        $container = new class extends Container {
            public function runningUnitTests(): bool
            {
                return true;
            }
        };
        $container->instance('config', new ConfigRepository(['app' => ['timezone' => 'UTC']]));
        Container::setInstance($container);
        $container->instance(UsageReport::class, $this->report());
        $container->instance(BillingExport::class, $this->export(['generate' => '0.004']));
        $command->setLaravel($container);

        return new CommandTester($command);
    }

    public function test_the_usage_report_command_prints_json_for_a_month(): void
    {
        $this->seed();
        $tester = $this->tester(new IntelligenceUsageReportCommand());

        $this->assertSame(0, $tester->execute(['--month' => '2027-01', '--format' => 'json']));

        $data = json_decode($tester->getDisplay(), true);
        $this->assertSame(['2027-01-01', '2027-02-01'], [$data['from'], $data['to']]);
        $this->assertCount(2, $data['rows']);
    }

    public function test_the_usage_report_command_refuses_bad_input_without_running_a_query(): void
    {
        $tester = $this->tester(new IntelligenceUsageReportCommand());

        foreach ([['--format' => 'xml'], ['--tenant' => 'abc'], ['--month' => 'soon'], ['--tenant' => '0']] as $args) {
            $this->assertSame(2, $tester->execute($args), json_encode($args));
        }
    }

    public function test_the_billing_export_command_writes_a_file_once_and_never_overwrites_it(): void
    {
        $this->seed();
        $path = tempnam(sys_get_temp_dir(), 'bill');
        unlink($path);

        try {
            $first = $this->tester(new IntelligenceBillingExportCommand());
            $this->assertSame(0, $first->execute(['month' => '2027-01', '--output' => $path]));
            $written = (string) file_get_contents($path);
            $this->assertStringStartsWith(implode(',', BillingExport::COLUMNS) . "\n", $written);

            $second = $this->tester(new IntelligenceBillingExportCommand());
            $this->assertSame(1, $second->execute(['month' => '2027-01', '--tenant' => '42', '--output' => $path]));
            $this->assertSame($written, file_get_contents($path), 'the existing file is untouched');
        } finally {
            @unlink($path);
        }
    }

    public function test_the_billing_export_command_prints_csv_and_refuses_a_bad_month(): void
    {
        $this->seed();
        $tester = $this->tester(new IntelligenceBillingExportCommand());

        $this->assertSame(0, $tester->execute(['month' => '2027-01']));
        $this->assertStringContainsString('0.012000', $tester->getDisplay());
        $this->assertSame(2, $tester->execute(['month' => '2027-1']));
        $this->assertSame(2, $tester->execute(['month' => '2027-01', '--tenant' => '-4']));
    }
}
