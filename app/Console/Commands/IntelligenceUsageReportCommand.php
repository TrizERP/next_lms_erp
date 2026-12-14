<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\Metering\UsagePeriod;
use App\Domain\Intelligence\Metering\UsageReport;
use DateTimeImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Operations view of gateway usage and cost, per tenant and product.
 *
 *   php artisan intelligence:usage-report                              this month so far
 *   php artisan intelligence:usage-report --month=2027-01 --by-endpoint
 *   php artisan intelligence:usage-report --from=2027-01-01 --to=2027-02-01 --tenant=41 --format=json
 *
 * Read-only. The finance file is `intelligence:billing-export`.
 */
class IntelligenceUsageReportCommand extends Command
{
    protected $signature = 'intelligence:usage-report
        {--month= : A calendar month, e.g. 2027-01}
        {--from= : First day included (with --to)}
        {--to= : First day NOT included (with --from)}
        {--tenant= : Only this tenant (institute) id}
        {--product= : Only this product (k12, g2g, eb)}
        {--by-endpoint : One row per endpoint instead of per tenant and product}
        {--format=table : table, json or csv}';

    protected $description = 'Gateway usage and provider cost per tenant and product (read-only)';

    public function handle(UsageReport $report): int
    {
        $format = (string) $this->option('format');
        if (! in_array($format, ['table', 'json', 'csv'], true)) {
            $this->error('--format must be table, json or csv.');

            return self::INVALID;
        }

        $tenant = $this->option('tenant');
        if ($tenant !== null && preg_match('/^[1-9][0-9]*$/D', (string) $tenant) !== 1) {
            $this->error('--tenant must be a positive integer.');

            return self::INVALID;
        }

        try {
            [$from, $to] = UsagePeriod::resolve(
                $this->option('month') !== null ? (string) $this->option('month') : null,
                $this->option('from') !== null ? (string) $this->option('from') : null,
                $this->option('to') !== null ? (string) $this->option('to') : null,
                (string) config('app.timezone', 'UTC'),
                new DateTimeImmutable('now', new \DateTimeZone((string) config('app.timezone', 'UTC'))),
            );
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $rows = $report->summarise($from, $to, $tenant === null ? null : (int) $tenant, $this->option('product') !== null ? (string) $this->option('product') : null, (bool) $this->option('by-endpoint'));

        if ($format === 'json') {
            $this->line((string) json_encode(['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $headers = array_keys($rows[0] ?? ['tenant_id' => 0, 'product' => '', 'endpoint' => '', 'calls' => 0, 'billable_calls' => 0, 'refused_calls' => 0, 'failed_calls' => 0, 'avg_latency_ms' => 0, 'model_calls' => 0, 'unpriced_model_calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'provider_cost_usd' => 0]);
        $table = array_map(static fn (array $row) => array_map(static fn ($v) => $v ?? '', $row), $rows);

        if ($format === 'csv') {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers, ',', '"', '', "\n");
            foreach ($table as $row) {
                fputcsv($out, array_values($row), ',', '"', '', "\n");
            }
            fclose($out);

            return self::SUCCESS;
        }

        $this->info(sprintf('Gateway usage %s to %s (end not included)', $from->format('Y-m-d'), $to->format('Y-m-d')));
        $this->table($headers, $table);
        if ($rows === []) {
            $this->line('No gateway calls in this period.');
        }

        return self::SUCCESS;
    }
}
