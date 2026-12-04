<?php

namespace App\Console\Commands;

use App\Domain\AI\Orchestration\AutonomousSupervisor;
use Illuminate\Console\Command;

class AiOrchestratorTickCommand extends Command
{
    protected $signature = 'ai:orchestrator-tick';

    protected $description = 'Run queued AI orchestration requests, recover stuck ones and watch the agent fleet';

    public function handle(AutonomousSupervisor $supervisor): int
    {
        $result = $supervisor->tick();
        $this->line(json_encode($result, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
