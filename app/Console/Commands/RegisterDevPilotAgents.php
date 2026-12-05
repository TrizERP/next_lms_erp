<?php

namespace App\Console\Commands;

use App\Domain\AI\DevPilot\DevPilotRegistrar;
use Illuminate\Console\Command;

class RegisterDevPilotAgents extends Command
{
    protected $signature = 'ai:dev-pilot:register {--institute= : Register for this institute only} {--global : Register as a platform-wide baseline row} {--apply : Actually write the rows (default: dry run)}';

    protected $description = 'Register the seven Autonomous Development pilot agents in ai_agents (dry run unless --apply).';

    public function handle(DevPilotRegistrar $registrar): int
    {
        $institute = $this->option('institute') !== null ? (int) $this->option('institute') : null;
        if ($institute === null && ! $this->option('global')) {
            $this->error('Choose where to register: --institute=<id> or --global.');

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $plan = $apply ? $registrar->apply($institute) : $registrar->plan($institute);
        $this->table(['agent_key', $apply ? 'done' : 'would'], array_map(fn ($r) => [$r['agent_key'], $r['action']], $plan));
        $this->info($apply ? 'Registered. The pilot stays off until ai.dev_pilot.enabled is set.' : 'Dry run: nothing was written. Re-run with --apply to write these rows.');

        return self::SUCCESS;
    }
}
