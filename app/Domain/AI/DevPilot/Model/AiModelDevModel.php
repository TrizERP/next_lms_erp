<?php

namespace App\Domain\AI\DevPilot\Model;

use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Sandbox\SecretScrubber;
use App\Domain\AI\Orchestration\OrchestrationUsageContext;
use App\Services\Mcp\McpRequestContext;
use Throwable;

/** Uses whatever provider and model the AI Control Plane has configured for `ai.dev_pilot.ai_module`. Nothing is hard-coded. */
class AiModelDevModel implements DevModel
{
    public function __construct(private readonly AiModelClientFactory $clients, private readonly DevPilotPolicy $policy)
    {
    }

    public function json(McpRequestContext $scope, string $system, string $user, int $maxTokens = 3000): ?array
    {
        try {
            $client = $this->clients->for($this->policy->aiModule(), $scope->selectedInstituteId, null);
            if (! $client->isConfigured()) {
                return null;
            }

            // What leaves the platform for the model is scrubbed first: it never sees a credential-shaped string.
            $raw = OrchestrationUsageContext::within(null, $scope->userId, 'dev_pilot', fn () => $client->json([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => SecretScrubber::scrub($user)],
            ], null, $maxTokens));

            return is_array($raw) ? $raw : null;
        } catch (Throwable) {
            return null;
        }
    }
}
