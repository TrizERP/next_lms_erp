<?php

namespace App\Domain\AI\Orchestration;

/**
 * Canonical descriptor for any real agent registered across the three product domains
 * (k12, people_competency, enterprise_brain).
 *
 * Wraps existing domain agents, sequential module pipelines, and Brain intelligence
 * services into one uniform contract without replacing or duplicating them.
 */
final class AgentDescriptor
{
    /**
     * @param  array<int, string>  $capabilities
     * @param  array<int, string>  $keywords
     * @param  array<int, string>  $entities
     * @param  array<int, string>  $signals
     * @param  array<int, string>  $tools
     * @param  array<int, string>  $dependencies
     * @param  array<int, string>  $produces
     * @param  array<int, string>  $allowedRoles
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $product,
        public readonly string $domain,
        public readonly string $module,
        public readonly string $source,
        public readonly string $agentType,
        public readonly string $purpose,
        public readonly string $runnerClass,
        public readonly array $capabilities = [],
        public readonly array $keywords = [],
        public readonly array $entities = [],
        public readonly array $signals = [],
        public readonly array $tools = [],
        public readonly array $dependencies = [],
        public readonly array $produces = [],
        public readonly string $maxVerb = 'recommend',
        public readonly bool $mayExecuteActions = false,
        public readonly array $allowedRoles = ['admin', 'staff'],
        public readonly bool $available = true,
        public readonly ?string $unavailableReason = null,
        public readonly array $metadata = [],
    ) {
    }

    public function permitsRole(string $role): bool
    {
        if ($this->allowedRoles === []) {
            return $role !== 'student';
        }

        return in_array($role, $this->allowedRoles, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'agent_key' => $this->key,
            'name' => $this->name,
            'product' => $this->product,
            'domain' => $this->domain,
            'module' => $this->module,
            'source' => $this->source,
            'agent_type' => $this->agentType,
            'purpose' => $this->purpose,
            'runner_class' => $this->runnerClass,
            'capabilities' => $this->capabilities,
            'keywords' => $this->keywords,
            'entities' => $this->entities,
            'signals' => $this->signals,
            'tools' => $this->tools,
            'dependencies' => $this->dependencies,
            'produces' => $this->produces,
            'max_verb' => $this->maxVerb,
            'may_execute_actions' => $this->mayExecuteActions,
            'allowed_roles' => $this->allowedRoles,
            'available' => $this->available,
            'unavailable_reason' => $this->unavailableReason,
            'metadata' => $this->metadata,
        ];
    }
}
