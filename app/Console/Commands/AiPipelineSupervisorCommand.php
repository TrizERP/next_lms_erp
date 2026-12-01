<?php

namespace App\Console\Commands;

use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Keeps the automation worker alive on a host that has no cron, with every browser closed.
 *
 * The worker (`ai:pipeline-worker`) runs the due cycles and retires by itself once nothing is active, so Stop ends it.
 * Something has to START it again when an automation is active and the worker is gone (killed, host rebooted, fatal
 * error). On a host with `schedule:run` the scheduler does that every minute; on one without, this command does:
 *
 *     php artisan ai:pipeline-supervisor
 *
 * It never starts an automation. It only restarts the worker for automations that a person already started and has not
 * stopped, and it does nothing at all while every automation is stopped. Register it once with the host's own
 * start-up mechanism (Windows Task Scheduler "At log on", systemd, supervisord) so it comes back after a reboot.
 */
class AiPipelineSupervisorCommand extends Command
{
    protected $signature = 'ai:pipeline-supervisor {--every=15 : Seconds between checks}';

    protected $description = 'Restart the agent-automation worker whenever an automation is active and the worker is not running';

    public const HEARTBEAT_KEY = 'pipeline_supervisor:alive';

    public function handle(): int
    {
        @set_time_limit(0);
        $pid = (string) getmypid();
        if (! Cache::add(self::HEARTBEAT_KEY, $pid, 120)) {
            $other = (int) Cache::get(self::HEARTBEAT_KEY);
            if (BackgroundTick::pidAlive($other)) {
                $this->warn("A supervisor is already running (pid {$other}).");

                return self::SUCCESS;
            }
            Cache::put(self::HEARTBEAT_KEY, $pid, 120);
        }

        $every = max(5, (int) $this->option('every'));
        $this->info("Supervising the automation worker every {$every}s (pid {$pid}). Ctrl-C to stop.");

        while (true) {
            @set_time_limit(0);
            Cache::put(self::HEARTBEAT_KEY, $pid, 120);
            try {
                if ($this->anyActive() && BackgroundTick::ensureWorker()) {
                    $this->line(date('H:i:s') . ' worker (re)started');
                }
            } catch (Throwable $e) {
                // One failed check must not end the supervisor.
                Log::warning('ai:pipeline-supervisor check failed: ' . $e->getMessage());
            }
            sleep($every);
        }
    }

    /** Is any automation started and not stopped? (The same two places the worker reads.) */
    private function anyActive(): bool
    {
        $index = Cache::get(ModuleAgentPipeline::AUTO_INDEX, []);
        if (is_array($index) && $index !== []) {
            return true;
        }
        try {
            return Schema::hasTable('fees_agent_state') && DB::table('fees_agent_state')->where('is_active', true)->exists();
        } catch (Throwable) {
            return false;
        }
    }
}
