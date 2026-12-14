<?php

namespace App\Domain\Intelligence\Generate;

/**
 * task_type => AI capability, from config('intelligence.task_capabilities').
 *
 * The capability is what the AI Providers console ranks providers for (generative_ai, assessment_ai, ...), so
 * routing a task is only ever a lookup into a ranking an administrator already controls. The gateway holds no
 * provider or model preference of its own. Only text tasks are listed: image generation and embeddings are not chat
 * calls and cannot be served by /generate completion.
 */
final class TaskRouter
{
    /**
     * @param  array<string, string>  $map
     */
    public function __construct(private readonly array $map)
    {
    }

    public function capabilityFor(string $taskType): ?string
    {
        return $this->map[$taskType] ?? null;
    }

    /** @return array<int, string> */
    public function taskTypes(): array
    {
        $types = array_keys($this->map);
        sort($types);

        return $types;
    }
}
