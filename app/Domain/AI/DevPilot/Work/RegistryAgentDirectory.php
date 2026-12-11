<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\Orchestration\AgentDescriptor;
use App\Domain\AI\Orchestration\CentralAgentRegistry;

/** AgentDirectory over the shared CentralAgentRegistry: there is one registry, and assignments read it. */
final class RegistryAgentDirectory implements AgentDirectory
{
    public function __construct(private readonly CentralAgentRegistry $registry)
    {
    }

    public function find(string $agentKey, int $subInstituteId): ?AgentDescriptor
    {
        return $this->registry->find($agentKey, $subInstituteId);
    }
}
