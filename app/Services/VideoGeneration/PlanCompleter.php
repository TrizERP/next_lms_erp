<?php

namespace App\Services\VideoGeneration;

use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\Configuration\AiModuleRegistry;
use App\Domain\AI\Configuration\ModelRegistry;
use App\Domain\AI\Configuration\ProviderModelDiscovery;
use App\Domain\AI\Support\FallbackChainModelClient;
use App\Services\StudyDeck\Contracts\Completer;
use RuntimeException;

final class PlanCompleter
{
    public const MODULE = 'video_generation';

    public static function make(int|string|null $subInstituteId): Completer
    {
        $client = self::client($subInstituteId);
        // Never send a stored key that could not be decrypted (ciphertext) to Google; the local development key has no such problem.
        VideoGeminiKey::assertUsable($client->configurations());
        self::assertAvailableModel($client);

        return new AiProviderCompleter(
            $client,
            max(1, (int) config('video_generation.plan_timeout_seconds', 300)),
            new VideoUsageMeter()
        );
    }

    public static function configured(int|string|null $subInstituteId): bool
    {
        return self::client($subInstituteId)->isConfigured();
    }

    public static function keyName(): string
    {
        return 'Video Generation (ai_module=video_generation) in AI Providers';
    }

    private static function client(int|string|null $subInstituteId): FallbackChainModelClient
    {
        $factory = app(AiModelClientFactory::class);
        // Local development only (see VideoGeminiKey): a separate key from this machine's .env replaces the database lookup for video planning.
        $local = VideoGeminiKey::localConfiguration();
        if ($local !== null) {
            return $factory->fromConfiguration($local, $subInstituteId);
        }

        return $factory->for(self::MODULE, $subInstituteId);
    }

    private static function assertAvailableModel(FallbackChainModelClient $client): void
    {
        $configurations = array_values(array_filter(
            $client->configurations(),
            static fn ($configuration): bool => $configuration->provider === 'gemini' && $configuration->hasKey()
        ));

        if ($configurations === []) {
            return;
        }

        $discovery = app(ProviderModelDiscovery::class);
        $minimumOutputTokens = app(AiModuleRegistry::class)->minOutputTokens(self::MODULE) ?? 4096;
        $registeredModels = app(ModelRegistry::class)->forProvider('gemini');
        $unavailable = [];
        $invalidKey = false;
        $unreachable = false;

        foreach ($configurations as $configuration) {
            $model = trim((string) ($configuration->model ?? config('ai.provider.gemini.model', '')));
            $modelId = preg_replace('#^models/#', '', $model) ?? $model;

            if ($modelId === '') {
                $unavailable[] = '(no model selected)';

                continue;
            }

            $listing = $discovery->models('gemini', (string) $configuration->apiKey);

            if ($listing['status'] === 'invalid') {
                $invalidKey = true;

                continue;
            }

            if ($listing['status'] !== 'ok') {
                $unreachable = true;

                continue;
            }

            foreach ($listing['models'] as $available) {
                if (($available['id'] ?? null) !== $modelId) {
                    continue;
                }

                $outputLimit = $available['max_output_tokens']
                    ?? ($registeredModels[$modelId]['max_output_tokens'] ?? null);

                if (($available['chat'] ?? false) === true
                    && ($available['structured_output'] ?? false) === true
                    && is_numeric($outputLimit)
                    && (int) $outputLimit >= $minimumOutputTokens) {
                    continue 2;
                }

                break;
            }

            $unavailable[] = $modelId;
        }

        if ($unavailable !== []) {
            throw new RuntimeException(sprintf(
                'The configured Gemini model%s %s %s not available for Video Generation with structured JSON and at least %s output tokens. Select an available model in AI & Intelligence → AI Providers.',
                count($unavailable) === 1 ? '' : 's',
                implode(', ', array_unique($unavailable)),
                count($unavailable) === 1 ? 'is' : 'are',
                number_format($minimumOutputTokens)
            ));
        }

        if ($invalidKey) {
            if (VideoGeminiKey::local() !== null) {
                throw new RuntimeException('Google rejected the local development Gemini key (VIDEO_LOCAL_GEMINI_API_KEY). Check it with: php artisan video:gemini-check');
            }

            throw new RuntimeException('Google rejected the Gemini API key configured for Video Generation. Update the key in AI & Intelligence → AI Providers.');
        }

        if ($unreachable) {
            throw new RuntimeException('Gemini model availability could not be checked for Video Generation. Retry after confirming provider access in AI & Intelligence → AI Providers.');
        }
    }
}
