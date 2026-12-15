<?php

namespace App\Domain\AI\Support;

use App\Domain\AI\Configuration\ModelRegistry;
use App\Domain\AI\Configuration\ProviderCatalog;
use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Client for Anthropic Claude via its Messages API.
 *
 * Implements ModelClient and SupportsVisionAnalysis.
 * Separates system messages into the top-level 'system' parameter required by Anthropic,
 * formats image attachments into base64 content blocks, caps max_tokens to the target model's
 * output ceiling, retries transient 5xx/529 overload responses, and raises AiProviderException
 * so FallbackChainModelClient and ProviderGovernor react accurately.
 */
class AnthropicClient implements ModelClient, SupportsVisionAnalysis
{
    use RemembersSwallowedFailure;

    private const DEFAULT_MODEL = 'claude-sonnet-4-20250514';

    private const DEFAULT_MAX_TOKENS = 8192;

    private const DEFAULT_TIMEOUT = 120;

    private const API_VERSION = '2023-06-01';

    private const RETRY_STATUSES = [500, 502, 503, 504, 529];

    private const MAX_ATTEMPTS = 3;

    private int|string|null $subInstituteId = null;

    private ?ResolvedAiConfiguration $configuration = null;

    public function __construct(private readonly ProviderCatalog $providers)
    {
    }

    public function forInstitute(int|string|null $subInstituteId): static
    {
        $clone = clone $this;
        $clone->subInstituteId = $subInstituteId;

        return $clone;
    }

    public function withConfiguration(ResolvedAiConfiguration $configuration): static
    {
        $clone = clone $this;
        $clone->configuration = $configuration;

        return $clone;
    }

    public function isConfigured(): bool
    {
        return $this->resolveApiKey() !== null;
    }

    public function defaultModel(): string
    {
        return $this->configuration?->model
            ?? $this->providers->defaultModel('anthropic')
            ?? self::DEFAULT_MODEL;
    }

    public function chat(
        array $messages,
        ?string $model = null,
        ?int $maxTokens = null,
        ?float $temperature = null,
        bool $expectJson = false,
        ?int $timeout = null,
    ): ?string {
        $key = $this->requireKey();
        $resolvedModel = $model ?? $this->defaultModel();
        $formatted = $this->formatMessages($messages, $expectJson);

        $body = [
            'model' => $resolvedModel,
            'max_tokens' => $this->capMaxTokens($resolvedModel, $maxTokens),
            'messages' => $formatted['messages'],
        ];

        if ($formatted['system'] !== null && $formatted['system'] !== '') {
            $body['system'] = $formatted['system'];
        }

        if ($temperature !== null) {
            $body['temperature'] = min(1.0, max(0.0, $temperature));
        }

        return $this->extractText($this->postMessages($key, $body, $timeout));
    }

    public function stream(
        array $messages,
        callable $onDelta,
        ?string $model = null,
        ?int $maxTokens = null,
        ?float $temperature = null,
    ): ?string {
        // Fall back to non-streaming chat and call onDelta once with the complete answer
        $text = $this->chat($messages, $model, $maxTokens, $temperature);

        if ($text !== null && $text !== '') {
            $onDelta($text);
        }

        return $text;
    }

    public function json(
        array $messages,
        ?string $model = null,
        ?int $maxTokens = null,
        ?float $temperature = null,
        ?int $timeout = null,
    ): ?array {
        $this->forgetFailure();

        try {
            $text = $this->chat($messages, $model, $maxTokens, $temperature, expectJson: true, timeout: $timeout);

            if ($text === null || trim($text) === '') {
                return null;
            }

            return $this->decodeJson($text);
        } catch (Throwable $e) {
            $this->rememberFailure($e);

            return null;
        }
    }

    public function chatWithVision(
        array $messages,
        array $images,
        ?string $model = null,
        ?int $maxTokens = null,
        ?float $temperature = null,
        ?int $timeout = null,
    ): ?string {
        $key = $this->requireKey();
        $resolvedModel = $model ?? $this->defaultModel();
        $formatted = $this->formatMessages($messages, false);

        // Append images to the last user message
        $imageBlocks = [];
        foreach ($images as $img) {
            $mime = $img['mime_type'] ?? 'image/jpeg';
            $data = $img['data'] ?? '';
            if (is_string($data) && $data !== '') {
                // If data is base64 encoded already or raw bytes
                $decoded = base64_decode($data, true);
                $base64 = base64_encode($decoded !== false ? $decoded : $data);
                $imageBlocks[] = [
                    'type' => 'image',
                    'source' => [
                        'type' => 'base64',
                        'media_type' => $mime,
                        'data' => $base64,
                    ],
                ];
            }
        }

        $anthropicMessages = $formatted['messages'];
        if ($imageBlocks !== [] && $anthropicMessages !== []) {
            $lastIndex = count($anthropicMessages) - 1;
            $currentContent = $anthropicMessages[$lastIndex]['content'];

            $contentBlocks = is_string($currentContent)
                ? [['type' => 'text', 'text' => $currentContent]]
                : (array) $currentContent;

            $anthropicMessages[$lastIndex]['content'] = array_merge($imageBlocks, $contentBlocks);
        }

        $body = [
            'model' => $resolvedModel,
            'max_tokens' => $this->capMaxTokens($resolvedModel, $maxTokens),
            'messages' => $anthropicMessages,
        ];

        if ($formatted['system'] !== null && $formatted['system'] !== '') {
            $body['system'] = $formatted['system'];
        }

        if ($temperature !== null) {
            $body['temperature'] = min(1.0, max(0.0, $temperature));
        }

        return $this->extractText($this->postMessages($key, $body, $timeout));
    }

    public function analyzeImage(
        string $prompt,
        string $imageBytes,
        string $mimeType,
        ?string $model = null,
        ?int $timeout = null,
    ): ?string {
        $key = $this->requireKey();
        $resolvedModel = $model ?? $this->defaultModel();

        $body = [
            'model' => $resolvedModel,
            'max_tokens' => $this->capMaxTokens($resolvedModel, null),
            'messages' => [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'image',
                            'source' => [
                                'type' => 'base64',
                                'media_type' => $mimeType,
                                'data' => base64_encode($imageBytes),
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => $prompt,
                        ],
                    ],
                ],
            ],
        ];

        return $this->extractText($this->postMessages($key, $body, $timeout));
    }

    // ---------------------------------------------------------------------

    private function endpoint(): string
    {
        $base = rtrim((string) ($this->providers->baseUrl('anthropic') ?? 'https://api.anthropic.com/v1'), '/');

        return $base . '/messages';
    }

    private function headers(string $apiKey): array
    {
        return [
            'x-api-key' => $apiKey,
            'anthropic-version' => self::API_VERSION,
            'content-type' => 'application/json',
            'accept' => 'application/json',
        ];
    }

    /**
     * @param  array<int, array{role:string, content:string}>  $messages
     * @return array{system:string|null, messages:array<int, array{role:string, content:string}>}
     */
    private function formatMessages(array $messages, bool $expectJson): array
    {
        $systemParts = [];
        $chatMessages = [];

        if ($expectJson) {
            $systemParts[] = 'You must respond strictly with valid JSON. Do not include markdown formatting, code fences, or commentary outside the JSON.';
        }

        foreach ($messages as $m) {
            $role = strtolower((string) ($m['role'] ?? 'user'));
            $content = (string) ($m['content'] ?? '');

            if ($role === 'system') {
                $systemParts[] = $content;
            } else {
                $anthropicRole = $role === 'assistant' ? 'assistant' : 'user';

                // Merge consecutive messages with the same role (Anthropic requires strict alternating roles)
                $count = count($chatMessages);
                if ($count > 0 && $chatMessages[$count - 1]['role'] === $anthropicRole) {
                    $chatMessages[$count - 1]['content'] .= "\n\n" . $content;
                } else {
                    $chatMessages[] = [
                        'role' => $anthropicRole,
                        'content' => $content,
                    ];
                }
            }
        }

        // Anthropic requires the first message to have role 'user'
        if ($chatMessages === []) {
            $chatMessages[] = ['role' => 'user', 'content' => 'Hello'];
        } elseif ($chatMessages[0]['role'] !== 'user') {
            array_unshift($chatMessages, ['role' => 'user', 'content' => 'Continue']);
        }

        return [
            'system' => $systemParts !== [] ? implode("\n\n", $systemParts) : null,
            'messages' => $chatMessages,
        ];
    }

    private function postMessages(string $apiKey, array $body, ?int $timeout): ?array
    {
        $timeoutSeconds = $timeout ?? (int) config('ai.provider.anthropic.timeout', self::DEFAULT_TIMEOUT);

        $response = Http::withHeaders($this->headers($apiKey))
            ->timeout($timeoutSeconds)
            ->retry(self::MAX_ATTEMPTS, self::backoff(...), function ($exception): bool {
                $status = $exception instanceof RequestException && $exception->response !== null
                    ? $exception->response->status()
                    : null;

                return in_array($status, self::RETRY_STATUSES, true);
            }, throw: false)
            ->post($this->endpoint(), $body);

        if (! $response->successful()) {
            throw $this->failure($response);
        }

        return $response->json();
    }

    private static function backoff(int $attempt): int
    {
        $base = (int) (700 * (2.5 ** ($attempt - 1)));

        return $base + random_int(0, (int) ($base * 0.25));
    }

    private function failure(Response $response): AiProviderException
    {
        $status = $response->status();
        $detail = trim(mb_substr($response->body(), 0, 300));
        [$retryAfter, $quotaMetric, $providerStatus] = AiProviderException::metadataFrom($response);

        $explanation = match (true) {
            in_array($status, self::RETRY_STATUSES, true) => 'Anthropic Claude is busy and did not answer after several attempts. Nothing is wrong with the request or configuration — try again in a moment.',
            $status === 429 => 'Anthropic Claude rate limit or usage quota has been reached for this key. Wait before trying again or check your Anthropic plan.',
            in_array($status, [401, 403], true) => 'Anthropic rejected the configured API key. An administrator can fix it in AI & Intelligence → AI Providers.',
            $status === 404 => 'Anthropic does not recognise the configured model. Choose a current Claude model in AI & Intelligence → AI Providers.',
            default => sprintf('Anthropic API returned %d', $status),
        };

        $message = $detail !== '' && ! str_contains($explanation, (string) $status)
            ? sprintf('%s (HTTP %d: %s)', $explanation, $status, $detail)
            : ($detail !== '' ? sprintf('%s: %s', $explanation, $detail) : $explanation);

        return new AiProviderException($message, $status, $retryAfter, $quotaMetric, $providerStatus);
    }

    private function capMaxTokens(string $model, ?int $requested): int
    {
        $ceiling = $this->modelCeiling($model);
        $base = $requested !== null && $requested > 0
            ? $requested
            : ($this->configuration?->maxOutputTokens
                ?? ((int) config('ai.provider.anthropic.max_output_tokens', self::DEFAULT_MAX_TOKENS) ?: self::DEFAULT_MAX_TOKENS));

        return max(1, min($base, $ceiling));
    }

    private function modelCeiling(string $model): int
    {
        $registered = app(ModelRegistry::class)->find('anthropic', $model);
        if (is_array($registered) && ! empty($registered['max_output_tokens'])) {
            return (int) $registered['max_output_tokens'];
        }

        $lower = strtolower($model);
        if (str_contains($lower, 'claude-3-opus') || str_contains($lower, 'claude-3-haiku') || str_contains($lower, 'claude-3-sonnet')) {
            return 4096;
        }
        if (str_contains($lower, '3-5')) {
            return 8192;
        }
        if (str_contains($lower, 'opus-4')) {
            return 32000;
        }
        if (str_contains($lower, '3-7') || str_contains($lower, 'sonnet-4') || str_contains($lower, 'haiku-4') || str_contains($lower, 'claude-4')) {
            return 64000;
        }

        return self::DEFAULT_MAX_TOKENS;
    }

    private function decodeJson(string $text): ?array
    {
        $trimmed = trim($text);
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/', $trimmed, $matches)) {
            $decoded = json_decode(trim($matches[1]), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $objPos = strpos($trimmed, '{');
        $arrPos = strpos($trimmed, '[');
        $start = match (true) {
            $objPos !== false && $arrPos !== false => min($objPos, $arrPos),
            $objPos !== false => $objPos,
            $arrPos !== false => $arrPos,
            default => false,
        };
        if ($start === false) {
            return null;
        }

        $close = $trimmed[$start] === '{' ? '}' : ']';
        $end = strrpos($trimmed, $close);
        if ($end !== false && $end > $start) {
            $decoded = json_decode(substr($trimmed, $start, $end - $start + 1), true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    private function extractText(?array $data): ?string
    {
        if ($data === null) {
            return null;
        }

        $usage = $data['usage'] ?? null;
        if (is_array($usage) && isset($usage['input_tokens'])) {
            \App\Domain\AI\Orchestration\OrchestrationUsageContext::reportTokens((int) $usage['input_tokens'], (int) ($usage['output_tokens'] ?? 0));
        }

        $text = '';
        foreach ((array) ($data['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }

        return $text !== '' ? $text : null;
    }

    private function requireKey(): string
    {
        $key = $this->resolveApiKey();

        if ($key === null || $key === '') {
            throw new RuntimeException('No usable AI API key is configured for Anthropic Claude.');
        }

        return $key;
    }

    private function resolveApiKey(): ?string
    {
        if ($this->configuration !== null && $this->configuration->hasKey()) {
            return $this->configuration->apiKey;
        }

        $resolver = app(ProviderKeyResolver::class);
        foreach (array_unique([$this->providers->apiType('anthropic'), 'anthropic', 'ANTHROPIC_API_KEY']) as $type) {
            $found = $resolver->resolve($type, $this->subInstituteId, $this->providers->envKey('anthropic'));
            if ($found !== null && trim((string) ($found['api_key'] ?? '')) !== '') {
                return trim((string) $found['api_key']);
            }
        }

        return null;
    }
}
