<?php

namespace App\Domain\AI\DevPilot\Work;

/**
 * The kind of work a task is, and which agent role does it. The role-to-agent map is the one place that ties the work
 * model to registered agent keys; the agents themselves are still looked up in the shared registry before use.
 */
enum TaskType: string
{
    case Analysis = 'analysis';
    case Coding = 'coding';
    case Testing = 'testing';
    case Review = 'review';
    case Integration = 'integration';

    public const AGENT_BY_ROLE = [
        'manager' => 'dev_manager',
        'analyst' => 'dev_requirement_analyst',
        'coding' => 'dev_code_development',
        'testing' => 'dev_testing',
        'review' => 'dev_code_review',
        'integration' => 'dev_github_integration',
    ];

    public function role(): string
    {
        return match ($this) {
            self::Analysis => 'analyst',
            self::Coding => 'coding',
            self::Testing => 'testing',
            self::Review => 'review',
            self::Integration => 'integration',
        };
    }

    public function defaultAgentKey(): string
    {
        return self::AGENT_BY_ROLE[$this->role()];
    }

    /** The role an agent key plays, or null when it is not one of the development agents. */
    public static function roleOfAgent(string $agentKey): ?string
    {
        $role = array_search($agentKey, self::AGENT_BY_ROLE, true);

        return $role === false ? null : $role;
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(static fn (self $t) => $t->value, self::cases());
    }
}
