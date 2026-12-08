<?php

namespace Tests\Feature\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\Model\DevModel;
use App\Services\Mcp\McpRequestContext;

/** A scripted language model: answers are queued against a phrase of the system prompt; anything unscripted fails the test. */
final class QueuedDevModel implements DevModel
{
    /** @var array<int, array{match: string, answer: array<string, mixed>|null}> */
    private array $queue = [];

    /** @var array<int, array{system: string, user: string}> */
    public array $calls = [];

    /** @param array<string, mixed>|null $answer */
    public function queue(string $match, ?array $answer): void
    {
        $this->queue[] = ['match' => $match, 'answer' => $answer];
    }

    public function json(McpRequestContext $scope, string $system, string $user, int $maxTokens = 3000): ?array
    {
        $this->calls[] = ['system' => $system, 'user' => $user];
        foreach ($this->queue as $i => $item) {
            if (str_contains($system, $item['match'])) {
                array_splice($this->queue, $i, 1);

                return $item['answer'];
            }
        }
        throw new \LogicException('Unscripted model call: ' . substr($system, 0, 80));
    }
}
