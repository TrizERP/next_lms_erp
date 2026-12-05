<?php

namespace App\Domain\AI\DevPilot\Model;

use App\Services\Mcp\McpRequestContext;

/** The language-model port the reasoning agents use. Implementations return decoded JSON, or null when unusable. */
interface DevModel
{
    /** @return array<string, mixed>|null */
    public function json(McpRequestContext $scope, string $system, string $user, int $maxTokens = 3000): ?array;
}
