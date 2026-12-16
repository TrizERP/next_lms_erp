<?php

namespace App\Console\Commands;

use App\Services\AI\Pipeline\BackgroundTick;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Drives ONLY the AI agent automations, once a minute, on a host with no cron entry for `schedule:run`.
 *
 * It does what the Laravel scheduler's AI entries already do (module pipeline ticks, the Fees loops, the Course Catalogue
 * agent, keeping the pipeline worker alive, and the orchestrator supervisor tick), and nothing else: no platform tasks,
 * no notification retries, no alumni, no Neo4j and no content-tagging jobs. It starts nothing that a person has not
 * already switched on in a module, and it never changes Autonomous Mode. The supervisor step runs only while
 * AI_ORCHESTRATOR_TICK_ENABLED is on, exactly like the scheduler entry. One copy runs at a time.
 */
class AiDriveCommand extends Command
{
    protected $signature = 'ai:drive {--sleep=60 : Seconds between rounds} {--max-minutes=0 : Stop after this long (0 = until stopped)} {--once : Run one round and exit}';

    protected $description = 'Tick the existing AI agent automations (module pipelines, Fees, Course Catalogue, supervisor) without the full scheduler';

    private const ALIVE_KEY = 'ai_drive:alive';

    public function handle(): int
    {
        @set_time_limit(0);
        $once = (bool) $this->option('once');
        $sleep = max(10, (int) $this->option('sleep'));
        $max = (int) $this->option('max-minutes');
        $deadline = $max > 0 ? time() + $max * 60 : null;
        $pid = (string) getmypid();

        if (! Cache::add(self::ALIVE_KEY, $pid, $sleep * 3)) {
            $this->line('Another ai:drive is already running; exiting.');

            return self::SUCCESS;
        }

        try {
            do {
                Cache::put(self::ALIVE_KEY, $pid, $sleep * 3);
                $this->line(json_encode(['at' => date('c'), 'round' => $this->round()], JSON_UNESCAPED_SLASHES));
                if ($once || ($deadline !== null && time() >= $deadline)) {
                    break;
                }
                sleep($sleep);
            } while (true);
        } finally {
            Cache::forget(self::ALIVE_KEY);
        }

        return self::SUCCESS;
    }

    /**
     * One round. A failing step is recorded and the others still run.
     *
     * @return array<string, string>
     */
    public function round(): array
    {
        $out = [];
        foreach ($this->steps() as $name => $fn) {
            try {
                $fn();
                $out[$name] = 'ok';
            } catch (Throwable $t) {
                $out[$name] = 'failed: ' . $t->getMessage();
                Log::warning('ai:drive step failed', ['step' => $name, 'error' => $t->getMessage()]);
            }
        }

        return $out;
    }

    /** @return array<string, \Closure> */
    protected function steps(): array
    {
        $steps = [
            'module_pipelines' => fn () => $this->call('ai:pipeline-tick'),
            'course_catalogue' => fn () => app(\App\Services\Lms\CourseCatalogueHierarchyValidator::class)->tickActiveAgents(),
            'fees_loops' => fn () => app(\App\Services\Fees\FeesAgentPipelineService::class)->tickSequentialLoops(),
            'exam_assessment' => fn () => app(\App\Services\lms\ExamAssessmentAgentPipelineService::class)->tickActive(),
            'worker_keepalive' => function (): void {
                $active = Cache::get(ModuleAgentPipeline::AUTO_INDEX, []);
                if (is_array($active) && $active !== []) {
                    BackgroundTick::ensureWorker();
                }
            },
        ];
        if ((bool) config('ai.orchestration.tick_enabled', false)) {
            $steps['orchestrator_supervisor'] = fn () => app(\App\Domain\AI\Orchestration\AutonomousSupervisor::class)->tick();
        }

        return $steps;
    }
}
