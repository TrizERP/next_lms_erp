<?php

namespace App\Console\Commands;

use App\Services\Queue\AiJobRecovery;
use Illuminate\Console\Command;

/**
 * Recover AI generation jobs (study documents on ai-docs, presentation drafts on ai-decks) whose worker died.
 *
 * Runs every minute from the scheduler (app/Console/Kernel.php). It never touches a job whose worker is alive, however slow:
 * see App\Services\Queue\AiJobRecovery for exactly what "abandoned" means and what is done with each kind of job.
 *
 *   php artisan ai:queue-recover --dry-run     show what it would do, change nothing
 */
class AiQueueRecoverCommand extends Command
{
    protected $signature = 'ai:queue-recover {--dry-run : list what would be recovered without changing anything} {--json : print the report as JSON}';

    protected $description = 'Recover AI generation jobs whose worker died (heartbeat expired and the worker process is gone)';

    public function handle(AiJobRecovery $recovery): int
    {
        $report = $recovery->sweep((bool) $this->option('dry-run'));

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        if ($report === []) {
            $this->info('No reserved AI jobs.');

            return self::SUCCESS;
        }

        $this->table(
            ['job', 'pool', 'attempts', 'signal age (s)', 'owner alive', 'result', 'reason'],
            array_map(fn (array $r) => [$r['job_id'], $r['pool'], $r['attempts'], $r['signal_age'] ?? '-', $r['owner_alive'] === null ? '?' : ($r['owner_alive'] ? 'yes' : 'no'), $r['result'], $r['reason']], $report)
        );

        return self::SUCCESS;
    }
}
