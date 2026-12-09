<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\Metering\BillingExport;
use App\Domain\Intelligence\Metering\UsagePeriod;
use DateTimeImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * The finance file for one calendar month: quantities, estimated provider cost and, where a price is configured, the amount.
 *
 *   php artisan intelligence:billing-export 2027-01 --output=storage/app/intelligence-billing-2027-01.csv
 *   php artisan intelligence:billing-export 2027-01 --tenant=41          (CSV to the terminal)
 *
 * Read-only. The file contains tenant ids and usage, so it is written where only operations can read it; nothing here sends it anywhere.
 */
class IntelligenceBillingExportCommand extends Command
{
    protected $signature = 'intelligence:billing-export
        {month : The calendar month to export, e.g. 2027-01}
        {--tenant= : Only this tenant (institute) id}
        {--product= : Only this product (k12, g2g, eb)}
        {--output= : Write the CSV to this file instead of the terminal (an existing file is not overwritten)}';

    protected $description = 'Monthly billing export of gateway usage per tenant, product and endpoint (CSV, read-only)';

    public function handle(BillingExport $export): int
    {
        $tenant = $this->option('tenant');
        if ($tenant !== null && preg_match('/^[1-9][0-9]*$/D', (string) $tenant) !== 1) {
            $this->error('--tenant must be a positive integer.');

            return self::INVALID;
        }

        $zone = (string) config('app.timezone', 'UTC');

        try {
            [$from, $to] = UsagePeriod::resolve((string) $this->argument('month'), null, null, $zone, new DateTimeImmutable('now', new \DateTimeZone($zone)));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $csv = $export->csv($from, $to, $tenant === null ? null : (int) $tenant, $this->option('product') !== null ? (string) $this->option('product') : null);

        $output = $this->option('output');
        if ($output === null) {
            $this->getOutput()->write($csv);

            return self::SUCCESS;
        }

        $path = (string) $output;
        if (file_exists($path)) {
            $this->error("{$path} already exists; choose another file (a billing file is never overwritten).");

            return self::FAILURE;
        }
        if (@file_put_contents($path, $csv, LOCK_EX) === false) {
            $this->error("Could not write {$path}.");

            return self::FAILURE;
        }

        $this->info("Wrote {$path} for {$from->format('Y-m')}.");

        return self::SUCCESS;
    }
}
