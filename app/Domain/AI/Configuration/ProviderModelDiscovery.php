<?php

namespace App\Domain\AI\Configuration;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asks a provider what it actually offers, and whether a key is actually accepted.
 *
 * WHY THIS EXISTS
 *
 * The model catalogue (`ai_models`) says what an administrator wrote down. It cannot say that
 * a model has since been retired, that this particular key is not entitled to it, that its
 * context window is 128k, or that it takes images. Every provider this platform can drive
 * publishes a model list; reading it is how "the model exists in the database" stops being
 * mistaken for "the model is usable".
 *
 * WHAT IT COSTS
 *
 * Listing models spends no generation quota on any of the supported providers. Answers are
 * cached — an hour for a list, ten minutes for a credential verdict — so a screen that asks
 * fourteen times asks the vendor once. A failure is cached briefly rather than not at all, so
 * an outage at the vendor does not turn every page view into a slow request.
 *
 * WHAT IT NEVER DOES
 *
 * It never logs, returns or caches a key: cache entries are keyed by a hash of provider and
 * key, and hold only the verdict. It never throws — an unreachable vendor is a status, because
 * "could not check" and "checked and refused" must not be confused on an admin screen.
 */
final class ProviderModelDiscovery
{
    private const TIMEOUT = 6;

    private const LIST_TTL = 3600;

    private const VERDICT_TTL = 600;

    private const FAILURE_TTL = 120;

    public function __construct(private readonly ProviderCatalog $providers)
    {
    }

    /**
     * The models this key can see at the provider, normalised.
     *
     * @return array{status:string, models:array<int, array<string, mixed>>, message:string|null}
     *         status: `ok`, `invalid` (key refused), `unreachable`, or `unsupported`.
     */
    public function models(string $provider, string $apiKey): array
    {
        $key = $this->cacheKey('models', $provider, $apiKey);
        $cached = $this->recall($key);

        if ($cached !== null) {
            return $cached;
        }

        $result = $this->fetchModels($provider, $apiKey);

        $this->remember($key, $result, $result['status'] === 'ok' ? self::LIST_TTL : self::FAILURE_TTL);

        return $result;
    }

    /**
     * Whether the provider accepts this key.
     *
     * @return array{status:string, message:string|null}
     *         status: `valid`, `invalid`, `unreachable`, or `unverified` (no way to check).
     */
    public function verify(string $provider, string $apiKey, bool $fresh = false): array
    {
        $key = $this->cacheKey('verdict', $provider, $apiKey);

        if (! $fresh) {
            $cached = $this->recall($key);

            if ($cached !== null) {
                return $cached;
            }
        }

        $result = $this->check($provider, $apiKey);

        $this->remember($key, $result, $result['status'] === 'unreachable' ? self::FAILURE_TTL : self::VERDICT_TTL);

        return $result;
    }

    /** The verdict already on hand for a key, without calling the vendor. */
    public function cachedVerdict(string $provider, string $apiKey): ?array
    {
        return $this->recall($this->cacheKey('verdict', $provider, $apiKey));
    }

    /** Drop what is cached for a key — called when it is saved, so the next read is a real one. */
    public function forget(string $provider, string $apiKey): void
    {
        foreach (['models', 'verdict'] as $kind) {
            try {
                Cache::forget($this->cacheKey($kind, $provider, $apiKey));
            } catch (Throwable) {
                // A cache outage must not block saving a configuration.
            }
        }
    }

    /**
     * Verify that an API key is valid AND that the specific model is accessible with that key.
     *
     * @return array{ok:bool, status:string, message:string|null}
     */
    public function verifyModelAccess(string $provider, string $apiKey, string $model): array
    {
        // 1. Verify general key acceptance
        $keyVerdict = $this->verify($provider, $apiKey, fresh: true);
        if (in_array($keyVerdict['status'], ['invalid', 'expired', 'exhausted'], true)) {
            return [
                'ok' => false,
                'status' => 'invalid_key',
                'message' => $keyVerdict['message'] ?? sprintf('%s rejected this API key.', $this->providers->label($provider)),
            ];
        }

        // 2. If provider is unreachable, report it clearly
        if ($keyVerdict['status'] === 'unreachable') {
            return [
                'ok' => false,
                'status' => 'unreachable',
                'message' => $keyVerdict['message'] ?? sprintf('Could not reach %s to verify the key.', $this->providers->label($provider)),
            ];
        }

        // 3. Verify specific model access
        try {
            if ($provider === 'gemini') {
                $cleanModel = preg_replace('#^models/#', '', $model);
                $resp = $this->http('gemini', $apiKey)->get($this->base('gemini') . '/models/' . $cleanModel);
                if ($resp->status() === 404 || ($resp->status() === 400 && str_contains($resp->body(), 'not found'))) {
                    return [
                        'ok' => false,
                        'status' => 'model_unsupported',
                        'message' => sprintf("Model '%s' is not accessible using this Gemini API key or does not exist for API version v1beta.", $model),
                    ];
                }
                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => 'provider_error',
                        'message' => sprintf("Gemini returned %d for model '%s': %s", $resp->status(), $model, mb_substr($resp->body(), 0, 200)),
                    ];
                }
            } elseif ($provider === 'openai') {
                $resp = $this->http('openai', $apiKey)->get($this->base('openai') . '/models/' . $model);
                if ($resp->status() === 404) {
                    return [
                        'ok' => false,
                        'status' => 'model_unsupported',
                        'message' => sprintf("Model '%s' does not exist or this OpenAI API key/organization does not have permission to access it.", $model),
                    ];
                }
                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => 'provider_error',
                        'message' => sprintf("OpenAI returned %d for model '%s': %s", $resp->status(), $model, mb_substr($resp->body(), 0, 200)),
                    ];
                }
            } elseif ($provider === 'groq') {
                $resp = $this->http('groq', $apiKey)->get($this->base('groq') . '/models/' . $model);
                if ($resp->status() === 404) {
                    return [
                        'ok' => false,
                        'status' => 'model_unsupported',
                        'message' => sprintf("Model '%s' is not supported or accessible on Groq.", $model),
                    ];
                }
            } elseif ($provider === 'mistral') {
                $resp = $this->http('mistral', $apiKey)->get($this->base('mistral') . '/models/' . $model);
                if ($resp->status() === 404) {
                    return [
                        'ok' => false,
                        'status' => 'model_unsupported',
                        'message' => sprintf("Model '%s' is not supported or accessible on Mistral.", $model),
                    ];
                }
            } elseif ($provider === 'anthropic') {
                $resp = $this->http('anthropic', $apiKey)->get($this->base('anthropic') . '/models/' . $model);
                if ($resp->status() === 404) {
                    return [
                        'ok' => false,
                        'status' => 'model_unsupported',
                        'message' => sprintf("Model '%s' is not accessible using this Anthropic API key.", $model),
                    ];
                }
                if (! $resp->successful()) {
                    return [
                        'ok' => false,
                        'status' => 'provider_error',
                        'message' => sprintf("Anthropic returned %d for model '%s': %s", $resp->status(), $model, mb_substr($resp->body(), 0, 200)),
                    ];
                }
            } elseif ($provider === 'openrouter') {
                // Check if model is listed in OpenRouter models
                $listing = $this->models('openrouter', $apiKey);
                if ($listing['status'] === 'ok' && ! empty($listing['models'])) {
                    $found = false;
                    foreach ($listing['models'] as $m) {
                        if ($m['id'] === $model) {
                            $found = true;
                            break;
                        }
                    }
                    if (! $found) {
                        return [
                            'ok' => false,
                            'status' => 'model_unsupported',
                            'message' => sprintf("Model '%s' is not in OpenRouter's supported models list.", $model),
                        ];
                    }
                }
            }
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'status' => 'unreachable',
                'message' => sprintf("Could not verify model '%s': %s", $model, $e->getMessage()),
            ];
        }

        return ['ok' => true, 'status' => 'valid', 'message' => null];
    }

    // ---------------------------------------------------------------------

    /** @return array{status:string, message:string|null} */
    private function check(string $provider, string $apiKey): array
    {
        try {
            if ($provider === 'openrouter') {
                // Its model list is public, so a list proves nothing about the key. This
                // endpoint answers for the key itself.
                $response = $this->http($provider, $apiKey)->get($this->base($provider) . '/key');

                if ($response->status() === 404) {
                    $response = $this->http($provider, $apiKey)->get($this->base($provider) . '/auth/key');
                }

                return $this->verdict($response);
            }

            if ($provider === 'gemini') {
                $response = $this->http($provider, $apiKey)->get($this->base($provider) . '/models', ['pageSize' => 1]);

                return $this->verdict($response);
            }

            if ($provider === 'anthropic') {
                $response = $this->http($provider, $apiKey)->get($this->base($provider) . '/models');

                return $this->verdict($response);
            }

            if ($this->providers->driver($provider) === null) {
                return ['status' => 'unverified', 'message' => 'This platform has no client for the provider, so its key cannot be checked.'];
            }

            return $this->verdict($this->http($provider, $apiKey)->get($this->base($provider) . '/models'));
        } catch (ConnectionException $exception) {
            return ['status' => 'unreachable', 'message' => 'The provider could not be reached to check the key.'];
        } catch (Throwable $exception) {
            return ['status' => 'unreachable', 'message' => 'The key could not be checked: ' . class_basename($exception) . '.'];
        }
    }

    /** @return array{status:string, message:string|null} */
    private function verdict(Response $response): array
    {
        if ($response->successful()) {
            return ['status' => 'valid', 'message' => null];
        }

        $status = $response->status();
        $body = $response->body();

        if ($status === 402) {
            return ['status' => 'exhausted', 'message' => 'Credits or billing balance for this API key have ended.'];
        }

        // Google answers an unknown/expired key 400 API_KEY_INVALID rather than 401.
        if (in_array($status, [401, 403], true) || ($status === 400 && preg_match('/API_KEY_INVALID|API_KEY_EXPIRED|api key expired/i', $body) === 1)) {
            if ($status === 403 && preg_match('/insufficient_balance|insufficient balance|credit balance|quota exceeded|exceeded your current quota|billing/i', $body) === 1) {
                return ['status' => 'exhausted', 'message' => 'The credits or quota for this API key have ended.'];
            }

            if (preg_match('/API_KEY_EXPIRED|api key expired|\bexpired\b/i', $body) === 1) {
                return ['status' => 'expired', 'message' => 'This API key has expired. Please renew or replace it.'];
            }

            return ['status' => 'invalid', 'message' => 'The provider rejected this API key (expired, revoked, or stopped).'];
        }

        if ($status === 429) {
            if (preg_match('/insufficient_quota|exceeded your current quota|quota exceeded|RESOURCE_EXHAUSTED|insufficient_balance|credit balance|PerDay|limit:\s*0/i', $body) === 1) {
                return ['status' => 'exhausted', 'message' => 'Usage quota or credits for this API key have ended.'];
            }

            // Per-minute rate-limit means the key was recognised.
            return ['status' => 'valid', 'message' => 'The key is accepted; the provider is rate-limiting it right now.'];
        }

        return ['status' => 'unreachable', 'message' => sprintf('The provider answered %d when the key was checked.', $status)];
    }

    /** @return array{status:string, models:array<int, array<string, mixed>>, message:string|null} */
    private function fetchModels(string $provider, string $apiKey): array
    {
        if ($this->providers->driver($provider) === null) {
            return ['status' => 'unsupported', 'models' => [], 'message' => 'No client for this provider.'];
        }

        try {
            return match ($provider) {
                'gemini' => $this->fetchGemini($apiKey),
                'openrouter' => $this->fetchOpenRouter($apiKey),
                'anthropic' => $this->fetchAnthropic($apiKey),
                default => $this->fetchOpenAiShaped($provider, $apiKey),
            };
        } catch (ConnectionException) {
            return ['status' => 'unreachable', 'models' => [], 'message' => 'The provider could not be reached.'];
        } catch (Throwable $exception) {
            return ['status' => 'unreachable', 'models' => [], 'message' => class_basename($exception)];
        }
    }

    /** @return array{status:string, models:array<int, array<string, mixed>>, message:string|null} */
    private function fetchGemini(string $apiKey): array
    {
        $models = [];
        $pageToken = null;

        for ($page = 0; $page < 6; $page++) {
            $response = $this->http('gemini', $apiKey)->get(
                $this->base('gemini') . '/models',
                array_filter(['pageSize' => 200, 'pageToken' => $pageToken])
            );

            if (! $response->successful()) {
                $verdict = $this->verdict($response);

                return [
                    'status' => in_array($verdict['status'], ['invalid', 'expired', 'exhausted'], true) ? 'invalid' : 'unreachable',
                    'models' => [],
                    'message' => $verdict['message'],
                ];
            }

            foreach ((array) $response->json('models', []) as $row) {
                $id = preg_replace('#^models/#', '', (string) ($row['name'] ?? ''));

                if ($id === '') {
                    continue;
                }

                $methods = (array) ($row['supportedGenerationMethods'] ?? []);
                $embedding = in_array('embedContent', $methods, true);
                $generates = in_array('generateContent', $methods, true);
                $imageOnly = ! $generates && in_array('predict', $methods, true);
                $imageOut = ($generates || $imageOnly) && (bool) preg_match('/image|imagen/i', $id);
                $audioOnly = (bool) preg_match('/tts|native-audio|live|embedding/i', $id) && ! $embedding;

                $chat = $generates && ! $embedding && ! $imageOut && ! $audioOnly;

                $models[] = [
                    'id' => $id,
                    'chat' => $chat,
                    'embedding' => $embedding,
                    'image_output' => $imageOut,
                    'vision_input' => $generates && ! $embedding,
                    'structured_output' => $chat ? true : null,
                    'tools' => $chat ? true : null,
                    'context_tokens' => isset($row['inputTokenLimit']) ? (int) $row['inputTokenLimit'] : null,
                    'max_output_tokens' => isset($row['outputTokenLimit']) ? (int) $row['outputTokenLimit'] : null,
                ];
            }

            $pageToken = $response->json('nextPageToken');

            if (! is_string($pageToken) || $pageToken === '') {
                break;
            }
        }

        return ['status' => 'ok', 'models' => $models, 'message' => null];
    }

    /** @return array{status:string, models:array<int, array<string, mixed>>, message:string|null} */
    private function fetchOpenRouter(string $apiKey): array
    {
        $response = $this->http('openrouter', $apiKey)->get($this->base('openrouter') . '/models');

        if (! $response->successful()) {
            return ['status' => 'unreachable', 'models' => [], 'message' => sprintf('The provider answered %d.', $response->status())];
        }

        $models = [];

        foreach ((array) $response->json('data', []) as $row) {
            $id = (string) ($row['id'] ?? '');

            if ($id === '') {
                continue;
            }

            $inputs = (array) ($row['architecture']['input_modalities'] ?? []);
            $outputs = (array) ($row['architecture']['output_modalities'] ?? []);
            $params = (array) ($row['supported_parameters'] ?? []);

            $models[] = [
                'id' => $id,
                'chat' => in_array('text', $outputs, true),
                'embedding' => in_array('embeddings', $outputs, true),
                'image_output' => in_array('image', $outputs, true),
                'vision_input' => in_array('image', $inputs, true),
                'structured_output' => in_array('structured_outputs', $params, true) || in_array('response_format', $params, true),
                'tools' => in_array('tools', $params, true),
                'context_tokens' => isset($row['context_length']) ? (int) $row['context_length'] : null,
                'max_output_tokens' => isset($row['top_provider']['max_completion_tokens'])
                    ? (int) $row['top_provider']['max_completion_tokens']
                    : null,
            ];
        }

        return ['status' => 'ok', 'models' => $models, 'message' => null];
    }

    /** @return array{status:string, models:array<int, array<string, mixed>>, message:string|null} */
    private function fetchOpenAiShaped(string $provider, string $apiKey): array
    {
        $response = $this->http($provider, $apiKey)->get($this->base($provider) . '/models');

        if (! $response->successful()) {
            $verdict = $this->verdict($response);

            return [
                'status' => in_array($verdict['status'], ['invalid', 'expired', 'exhausted'], true) ? 'invalid' : 'unreachable',
                'models' => [],
                'message' => $verdict['message'],
            ];
        }

        $models = [];

        foreach ((array) $response->json('data', []) as $row) {
            $id = (string) ($row['id'] ?? '');

            if ($id === '') {
                continue;
            }

            // Mistral publishes a capabilities object; the others publish ids only, so for them a
            // model's kind is read from its id and everything else stays unknown (null).
            $caps = is_array($row['capabilities'] ?? null) ? $row['capabilities'] : null;

            $embedding = (bool) preg_match('/embed/i', $id);
            $imageOut = (bool) preg_match('/dall-e|gpt-image|imagen/i', $id);
            $audio = (bool) preg_match('/whisper|tts|transcribe|audio|moderation/i', $id);

            $models[] = [
                'id' => $id,
                'chat' => $caps !== null ? (bool) ($caps['completion_chat'] ?? false) : ! ($embedding || $imageOut || $audio),
                'embedding' => $embedding,
                'image_output' => $imageOut,
                'vision_input' => $caps !== null ? (bool) ($caps['vision'] ?? false) : null,
                'structured_output' => null,
                'tools' => $caps !== null ? (bool) ($caps['function_calling'] ?? false) : null,
                'context_tokens' => isset($row['max_context_length']) ? (int) $row['max_context_length']
                    : (isset($row['context_window']) ? (int) $row['context_window'] : null),
                'max_output_tokens' => null,
            ];
        }

        return ['status' => 'ok', 'models' => $models, 'message' => null];
    }

    /** @return array{status:string, models:array<int, array<string, mixed>>, message:string|null} */
    private function fetchAnthropic(string $apiKey): array
    {
        $response = $this->http('anthropic', $apiKey)->get($this->base('anthropic') . '/models');

        if (! $response->successful()) {
            $verdict = $this->verdict($response);

            return [
                'status' => in_array($verdict['status'], ['invalid', 'expired', 'exhausted'], true) ? 'invalid' : 'unreachable',
                'models' => [],
                'message' => $verdict['message'],
            ];
        }

        $models = [];

        foreach ((array) $response->json('data', []) as $row) {
            $id = (string) ($row['id'] ?? '');

            if ($id === '') {
                continue;
            }

            $maxOut = match (true) {
                (bool) preg_match('/opus-4/i', $id) => 32000,
                (bool) preg_match('/3-7|sonnet-4|haiku-4|claude-4/i', $id) => 64000,
                (bool) preg_match('/3-5/i', $id) => 8192,
                default => 4096,
            };

            $models[] = [
                'id' => $id,
                'chat' => true,
                'embedding' => false,
                'image_output' => false,
                'vision_input' => (bool) preg_match('/sonnet|opus|haiku-4|claude-3|claude-4/i', $id),
                'structured_output' => true,
                'tools' => true,
                'context_tokens' => 200000,
                'max_output_tokens' => $maxOut,
            ];
        }

        return ['status' => 'ok', 'models' => $models, 'message' => null];
    }

    private function http(string $provider, string $apiKey): \Illuminate\Http\Client\PendingRequest
    {
        $headers = match ($provider) {
            'gemini' => ['x-goog-api-key' => $apiKey],
            'anthropic' => [
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
            ],
            default => ['Authorization' => 'Bearer ' . $apiKey],
        };

        return Http::withHeaders($headers)->timeout(self::TIMEOUT)->connectTimeout(4);
    }

    private function base(string $provider): string
    {
        return rtrim((string) $this->providers->baseUrl($provider), '/');
    }

    private function cacheKey(string $kind, string $provider, string $apiKey): string
    {
        return 'ai.discovery.' . $kind . '.' . $provider . '.' . hash('sha256', $provider . '|' . $apiKey);
    }

    private function recall(string $key): ?array
    {
        try {
            $value = Cache::get($key);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    private function remember(string $key, array $value, int $ttl): void
    {
        try {
            Cache::put($key, $value, $ttl);
        } catch (Throwable) {
            // The verdict is still returned; it just is not reused.
        }
    }
}
