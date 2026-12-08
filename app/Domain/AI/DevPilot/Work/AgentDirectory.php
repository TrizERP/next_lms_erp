<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\Orchestration\AgentDescriptor;

/** The slice of the shared agent registry the work services need: "is this agent registered here, and what is it?" */
interface AgentDirectory
{
    public function find(string $agentKey, int $subInstituteId): ?AgentDescriptor;
}
