<?php

namespace App\Domain\Intelligence\Metering;

use DateTimeInterface;

/**
 * The finance file: one row per tenant, product and endpoint for a period, as CSV.
 *
 * It states QUANTITIES (billable calls, model calls, tokens) and the provider's estimated cost. A price is applied only where one is
 * configured (`intelligence.billing.unit_prices`, per billable call of an endpoint); with none, `unit_price` and `amount` are left
 * empty rather than invented. Pricing is a commercial decision, not something this file makes.
 *
 * The cost column is an ESTIMATE (the platform's own per-model rates) and `unpriced_model_calls` says how many model calls had no
 * rate, so a total is never read as complete when it is not.
 */
final class BillingExport
{
    public const COLUMNS = [
        'period_start', 'period_end', 'tenant_id', 'product', 'endpoint',
        'billable_calls', 'refused_calls', 'failed_calls', 'model_calls', 'unpriced_model_calls',
        'input_tokens', 'output_tokens', 'provider_cost_usd', 'unit_price', 'amount', 'currency',
    ];

    /**
     * @param  array<string, string|int|float>  $unitPrices  endpoint => price per billable call
     */
    public function __construct(
        private readonly UsageReport $report,
        private readonly array $unitPrices = [],
        private readonly string $currency = 'USD',
    ) {
    }

    /**
     * @param  DateTimeInterface  $from  inclusive
     * @param  DateTimeInterface  $to  exclusive
     * @return list<array<string, string|int|float>>
     */
    public function rows(DateTimeInterface $from, DateTimeInterface $to, ?int $tenant = null, ?string $product = null): array
    {
        $rows = [];

        foreach ($this->report->summarise($from, $to, $tenant, $product, true) as $line) {
            $price = $this->unitPrices[$line['endpoint']] ?? null;
            $priced = is_numeric($price) && (float) $price >= 0;

            $rows[] = [
                'period_start' => $from->format('Y-m-d'),
                'period_end' => $to->format('Y-m-d'),
                'tenant_id' => $line['tenant_id'],
                'product' => $line['product'],
                'endpoint' => (string) $line['endpoint'],
                'billable_calls' => $line['billable_calls'],
                'refused_calls' => $line['refused_calls'],
                'failed_calls' => $line['failed_calls'],
                'model_calls' => $line['model_calls'],
                'unpriced_model_calls' => $line['unpriced_model_calls'],
                'input_tokens' => $line['input_tokens'],
                'output_tokens' => $line['output_tokens'],
                'provider_cost_usd' => number_format($line['provider_cost_usd'], 6, '.', ''),
                'unit_price' => $priced ? number_format((float) $price, 6, '.', '') : '',
                'amount' => $priced ? number_format($line['billable_calls'] * (float) $price, 6, '.', '') : '',
                'currency' => $priced ? $this->currency : '',
            ];
        }

        return $rows;
    }

    /** RFC 4180 CSV with a header row; any cell that a spreadsheet would read as a formula is neutralised. */
    public function csv(DateTimeInterface $from, DateTimeInterface $to, ?int $tenant = null, ?string $product = null): string
    {
        $lines = [self::line(self::COLUMNS)];

        foreach ($this->rows($from, $to, $tenant, $product) as $row) {
            $lines[] = self::line(array_map([$this, 'cell'], array_values($row)));
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param  array<int, string|int|float>  $cells */
    private static function line(array $cells): string
    {
        return implode(',', array_map(static function (string|int|float $cell): string {
            $text = (string) $cell;

            return preg_match('/[",\r\n]/', $text) === 1 ?'"' . str_replace('"', '""', $text) . '"' : $text;
        }, $cells));
    }

    private function cell(string|int|float $value): string|int|float
    {
        return is_string($value) && $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }
}
