<?php

namespace App\Console\Commands;

use App\Domain\AI\Governor\ProviderGovernor;
use Illuminate\Console\Command;

/**
 * What the AI provider governor currently knows: per provider its concurrency limit and requests in flight, and per credential's
 * circuit its state, recent failures, cooldown, last success and last failure. Read-only; shows no key, no credential, no request body
 * (a circuit is named by provider and key ID only).
 *
 *   php artisan ai:provider-health
 *   php artisan ai:provider-health --json
 */
class AiProviderHealthCommand extends Command
{
    protected $signature = 'ai:provider-health {--json : print the report as JSON}';

    protected $description = 'Show AI provider circuit state, in-flight requests, concurrency limits, cooldowns and last failures';

    public function handle(ProviderGovernor $governor): int
    {
        $report = ['governor' => $governor->enabled() ? 'on' : 'OFF (the cache store is per-process or has no atomic locks)', 'providers' => $governor->snapshot()];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('Governor: ' . $report['governor']);

        foreach ($report['providers'] as $p) {
            $this->newLine();
            $this->info(sprintf('%s   in flight %d of %d', strtoupper($p['provider']), $p['in_flight'], $p['concurrency_limit']));

            if ($p['circuits'] === []) {
                $this->line('  no circuit recorded yet (nothing has failed or succeeded through it)');

                continue;
            }

            $this->table(
                ['circuit', 'state', 'failures (5 min)', 'cooldown ends', 'last success', 'last failure'],
                array_map(fn (array $c) => [
                    $c['circuit'],
                    $c['state'],
                    $c['recent_failures'],
                    $c['cooldown_expires_at'] ? $c['cooldown_expires_at'] . ' (' . $c['retry_in_seconds'] . 's)' : '-',
                    $c['last_success_at'] ?? '-',
                    $c['last_failure_at'] ? sprintf('%s [%s%s] %s', $c['last_failure_at'], $c['last_failure_kind'], $c['last_failure_http'] ? ' ' . $c['last_failure_http'] : '', $c['last_failure_reason']) : '-',
                ], $p['circuits'])
            );
        }

        return self::SUCCESS;
    }
}
