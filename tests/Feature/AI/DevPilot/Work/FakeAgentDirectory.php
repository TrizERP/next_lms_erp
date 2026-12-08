<?php

namespace Tests\Feature\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotCatalog;
use App\Domain\AI\DevPilot\Work\AgentDirectory;
use App\Domain\AI\Orchestration\AgentDescriptor;

/** A fixed set of registered development agents. */
final class FakeAgentDirectory implements AgentDirectory
{
    /** @var array<string, bool> */
    private array $keys;

    public function __construct()
    {
        $this->keys = array_fill_keys(['dev_manager', 'dev_requirement_analyst', 'dev_code_development', 'dev_testing', 'dev_code_review', 'dev_github_integration'], true);
    }

    public function register(string $key): void
    {
        $this->keys[$key] = true;
    }

    public function unregister(string $key): void
    {
        unset($this->keys[$key]);
    }

    public function find(string $agentKey, int $subInstituteId): ?AgentDescriptor
    {
        if (! isset($this->keys[$agentKey])) {
            return null;
        }

        return new AgentDescriptor(
            key: $agentKey, name: $agentKey, product: 'k12', domain: DevPilotCatalog::DOMAIN, module: DevPilotCatalog::DOMAIN,
            source: 'ai_agents', agentType: 'utility', purpose: 'test', runnerClass: 'X', allowedRoles: ['admin'],
        );
    }
}
