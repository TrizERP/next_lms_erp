<?php

namespace App\Http\Controllers\Intelligence;

use App\Domain\AI\Configuration\AiModuleRegistry;
use App\Domain\AI\Configuration\ModelCatalog;
use App\Domain\AI\Configuration\ProviderCompatibility;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Generate\TaskRouter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /v1/models
 *
 * What the calling tenant can use, and, when a capability is named, which provider and model the router would
 * pick for it and the ordered fallbacks. Read from the same catalogue and ranking the AI Providers console
 * uses (ModelCatalog, ProviderCompatibility), so the gateway cannot disagree with the screen.
 *
 * Credentials are never read here. Readiness comes from the compatibility ranking's cached verdicts
 * (`live` = false), so this call never asks a provider anything.
 */
final class ModelsController extends Controller
{
    private const MAX_FALLBACKS = 3;

    public function __construct(
        private readonly ModelCatalog $models,
        private readonly ProviderCompatibility $compatibility,
        private readonly AiModuleRegistry $modules,
        private readonly TaskRouter $tasks,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('intelligence.tenant');
        $traceId = (string) $request->attributes->get('intelligence.trace_id');
        if (! is_int($tenant)) {
            throw GatewayException::internal();
        }

        $module = $this->resolveCapability($request->query('capability'), $request->query('task_type'));

        $grouped = $this->models->grouped($tenant, false);

        if ($module === null) {
            return GatewayResponder::success('Models loaded.', [
                'models' => $this->flatten($grouped, null),
                'recommended' => null,
                'capability' => null,
            ], $traceId);
        }

        $rows = $this->compatibility->forModule($module, $tenant, false)['providers'] ?? [];
        $byProvider = [];
        foreach ($rows as $row) {
            $byProvider[(string) $row['provider']] = $row;
        }

        // Only providers able to serve this module, each marked ready when it holds a working credential.
        $capable = array_filter($grouped, static fn (string $provider): bool => ($byProvider[$provider]['capable'] ?? false) === true, ARRAY_FILTER_USE_KEY);
        $readiness = array_map(static fn (array $row): bool => (bool) ($row['ready'] ?? false), $byProvider);

        $recommended = $this->recommend($rows, $grouped, $tenant);

        return GatewayResponder::success(
            $recommended === null ? 'Models loaded. No provider has a working credential for this module.' : 'Models loaded.',
            [
                'models' => $this->flatten($capable, $readiness),
                'recommended' => $recommended,
                'capability' => $module,
            ],
            $traceId,
        );
    }

    /**
     * The AI capability to rank for. `capability` is an AI capability key (generative_ai, recruitment_ai, ...): what
     * the AI Providers console ranks providers for; it is not the calling product module. `task_type` alone is
     * looked up in the gateway's task table. When both are sent the explicit capability wins, so a caller can always
     * override the table.
     *
     * @throws GatewayException validation_failed for an unknown capability or an unknown task_type
     */
    public function resolveCapability(mixed $capability, mixed $taskType): ?string
    {
        if ($capability !== null) {
            if (! is_string($capability) || ! $this->modules->exists($capability)) {
                throw GatewayException::validationFailed(['capability' => ['capability is not a known AI capability.']]);
            }

            return $capability;
        }

        if ($taskType === null) {
            return null;
        }

        $mapped = is_string($taskType) ? $this->tasks->capabilityFor($taskType) : null;
        if ($mapped === null) {
            throw GatewayException::validationFailed(['task_type' => [
                'task_type is not one the router knows. Known: ' . implode(', ', $this->tasks->taskTypes()) . '. Or pass capability.',
            ]]);
        }

        return $mapped;
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $grouped
     * @param  array<string, bool>|null  $readiness  Provider => holds a working credential. Null when no module was named.
     * @return array<int, array<string, mixed>>
     */
    private function flatten(array $grouped, ?array $readiness): array
    {
        $out = [];
        foreach ($grouped as $provider => $models) {
            foreach ($models as $model) {
                $out[] = $this->present($provider, $model, $readiness === null ? null : ($readiness[$provider] ?? false));
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $model
     * @return array<string, mixed>
     */
    private function present(string $provider, array $model, ?bool $available): array
    {
        $info = [
            'provider' => $provider,
            'model' => (string) $model['model_id'],
            'label' => (string) $model['label'],
            'max_output_tokens' => $model['max_output_tokens'],
            'input_cost_per_1k_usd' => $model['input_cost_per_1k'],
            'output_cost_per_1k_usd' => $model['output_cost_per_1k'],
        ];

        return $available === null ? $info : $info + ['available' => $available];
    }

    /**
     * The first provider the ranking marks ready, then the next ready ones as fallbacks. The ranking
     * already orders providers best-fit first for the module, so the gateway adds no routing of its own.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<int, array<string, mixed>>>  $grouped
     * @return array{primary: array<string, mixed>, fallbacks: array<int, array<string, mixed>>, reason: string}|null
     */
    private function recommend(array $rows, array $grouped, int $tenant): ?array
    {
        $ready = array_values(array_filter($rows, static fn (array $row): bool => ($row['ready'] ?? false) === true));
        if ($ready === []) {
            return null;
        }

        $choices = array_map(function (array $row) use ($grouped, $tenant): array {
            $provider = (string) $row['provider'];
            $modelId = $row['configured']['model'] ?? $this->models->defaultFor($provider, $tenant);
            $match = null;
            foreach ($grouped[$provider] ?? [] as $candidate) {
                if ($candidate['model_id'] === $modelId) {
                    $match = $candidate;
                    break;
                }
            }

            return $match !== null
                ? $this->present($provider, $match, true)
                : ['provider' => $provider, 'model' => (string) ($modelId ?? ''), 'available' => true];
        }, $ready);

        return [
            'primary' => $choices[0],
            'fallbacks' => array_slice($choices, 1, self::MAX_FALLBACKS),
            'reason' => 'Best-ranked provider with a working credential for this module.',
        ];
    }
}
