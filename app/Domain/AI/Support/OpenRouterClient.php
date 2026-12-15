<?php

namespace App\Domain\AI\Support;

use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * The estate's one way of talking to a model.
 *
 * Key resolution follows what the platform already does: the `ai_api_keys` pool through
 * `getAIKey()`, with an env fallback so a key-table outage does not take the feature
 * down with it. Both callers — governed generation and lifecycle planning — come through
 * here, so a change to the provider, the headers or the key pool happens once.
 *
 * Two entry points, because the two callers want opposite things from a failure:
 *
 *   - `chat()` **throws**. Generation records a failed request row against the audit
 *     trail and surfaces the reason to the user, so it needs the exception.
 *   - `json()` **returns null**. Planning has a deterministic fallback, and a planner
 *     that threw would turn a degraded model into a failed turn — which is exactly the
 *     outcome the fallback exists to prevent.
 */
class OpenRouterClient implements ModelClient
{
    use RemembersSwallowedFailure;

    private const ENDPOINT = 'https://openrouter.ai/api/v1/chat/completions';

    private const DEFAULT_MAX_TOKENS = 1466;

    private const DEFAULT_TIMEOUT = 45;

    /** The school this client resolves credentials for. Null means platform keys only. */
    private int|string|null $subInstituteId = null;

    public function forInstitute(int|string|null $subInstituteId): static
    {
        $clone = clone $this;
        $clone->subInstituteId = $subInstituteId;

        return $clone;
    }

    /**
     * The configuration a module resolved to, when one was resolved.
     *
     * Null for every call site that predates centralised configuration, and each
     * method that reads it falls back to exactly what it did before — so an
     * unconfigured caller cannot tell this field exists.
     */
    private ?ResolvedAiConfiguration $configuration = null;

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

    /**
     * Send a chat completion and return the content.
     *
     * @param  array<int, array{role:string, content:string}>  $messages
     * @param  int|null  $maxTokens  Falls back to the key's own daily limit, then to a default.
     *
     * @throws RuntimeException when no key is configured or the provider refuses.
     */
    public function defaultModel(): string
    {
        return $this->configuration?->model
            ?? (string) config('ai.provider.openrouter.model', 'deepseek/deepseek-chat');
    }

    public function chat(
        array $messages,
        ?string $model = null,
        ?int $maxTokens = null,
        ?float $temperature = null,
        bool $expectJson = false,
        ?int $timeout = null,
    ): ?string {
        $key = $this->resolveApiKey();

        if ($key === null) {
            throw new RuntimeException('No usable AI API key is configured.');
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $key['api_key'],
            'Content-Type' => 'application/json',
            'HTTP-Referer' => config('app.url', 'https://nextlms.in'),
            'X-Title' => config('app.name', 'Next LMS ERP'),
        ])
            ->timeout($timeout ?? self::DEFAULT_TIMEOUT)
            ->post(self::ENDPOINT, array_filter([
                'model' => $model ?? $this->defaultModel(),
                'messages' => $messages,
                'max_tokens' => $maxTokens ?? $key['api_limit'] ?? self::DEFAULT_MAX_TOKENS,
                'temperature' => $temperature,
                // Asking for JSON explicitly materially reduces the "prose wrapped
                // around JSON" failure a validator would otherwise have to recover from.
                'response_format' => $expectJson ? ['type' => 'json_object'] : null,
            ], static fn ($value) => $value !== null));

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'The AI provider returned %d: %s',
                $response->status(),
                mb_substr($response->body(), 0, 300)
            ));
        }

        $usage = $response->json('usage');
        if (is_array($usage) && isset($usage['prompt_tokens'])) {
            \App\Domain\AI\Orchestration\OrchestrationUsageContext::reportTokens((int) $usage['prompt_tokens'], (int) ($usage['completion_tokens'] ?? 0));
        }

        return $response->json('choices.0.message.content');
    }

    /**
     * Ask for a JSON object back, and return it decoded.
     *
     * Never throws — see the class docblock. A null means "no usable answer", and the
     * caller is expected to have somewhere else to go.
     *
     * @param  array<int, array{role:string, content:string}>  $messages
     * @return array<string, mixed>|null
     */
    /**
     * Stream a completion, calling `$onDelta` with each fragment.
     *
     * OpenAI-shaped SSE: `data: {json}` with the text at `choices.0.delta.content`, and
     * a literal `data: [DONE]` to finish. Kept in step with GeminiClient so the rollback
     * driver streams too — a provider switch that silently stopped streaming would look
     * like a frontend bug.
     *
     * @param  array<int, array{role:string, content:string}>  $messages
     * @param  callable(string): void  $onDelta
     */
    public function stream(
        array $messages,
        callable $onDelta,
        ?string $model = null,
        ?int $maxTokens = null,
        ?float $temperature = null,
    ): ?string {
        $key = $this->resolveApiKey();

        if ($key === null) {
            throw new RuntimeException('No usable AI API key is configured.');
        }

        $emitted = false;
        $onDelta = function (string $delta) use ($onDelta, &$emitted): void {
            $emitted = true;
            $onDelta($delta);
        };

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $key['api_key'],
                'Content-Type' => 'application/json',
                'HTTP-Referer' => config('app.url', 'https://nextlms.in'),
                'X-Title' => config('app.name', 'Next LMS ERP'),
            ])
                ->timeout(self::DEFAULT_TIMEOUT)
                ->withOptions(['stream' => true])
                ->post(self::ENDPOINT, array_filter([
                    'model' => $model ?? $this->defaultModel(),
                    'messages' => $messages,
                    'max_tokens' => $maxTokens ?? $key['api_limit'] ?? self::DEFAULT_MAX_TOKENS,
                    'temperature' => $temperature,
                    'stream' => true,
                ], static fn ($value) => $value !== null));

            if (! $response->successful()) {
                throw new RuntimeException(sprintf(
                    'The AI provider returned %d: %s',
                    $response->status(),
                    mb_substr($response->body(), 0, 300)
                ));
            }

            $body = $response->toPsrResponse()->getBody();
            $buffer = '';
            $full = '';

            while (! $body->eof()) {
                $buffer .= $body->read(8192);

                // Only whole lines are consumed; a partial event carries forward.
                while (($newline = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $newline));
                    $buffer = substr($buffer, $newline + 1);

                    if ($line === '' || ! str_starts_with($line, 'data:')) {
                        continue;
                    }

                    $payload = trim(substr($line, 5));

                    if ($payload === '' || $payload === '[DONE]') {
                        continue;
                    }

                    $decoded = json_decode($payload, true);
                    $text = $decoded['choices'][0]['delta']['content'] ?? null;

                    if (is_string($text) && $text !== '') {
                        $full .= $text;
                        $onDelta($text);
                    }
                }
            }

            return $full;
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Text already reached the caller: asking again would show it twice. Report the failure instead.
            if ($emitted) {
                throw new RuntimeException('The stream broke after part of the answer was sent: ' . $exception->getMessage(), 0, $exception);
            }

            $text = $this->chat($messages, $model, $maxTokens, $temperature);

            if (is_string($text) && $text !== '') {
                $onDelta($text);
            }

            return $text;
        }
    }

    public function json(array $messages, ?string $model = null, int $maxTokens = 900, float $temperature = 0.0): ?array
    {
        $this->forgetFailure();

        try {
            $content = $this->chat(
                $messages,
                $model,
                maxTokens: $maxTokens,
                temperature: $temperature,
                expectJson: true,
                timeout: 30,
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->rememberFailure($exception);

            return null;
        }

        return is_string($content) ? $this->decode($content) : null;
    }

    /**
     * Decode the model's reply, tolerating the prose-around-JSON habit.
     *
     * `response_format: json_object` makes this rare rather than impossible, and one
     * salvage attempt is cheaper than a discarded turn.
     *
     * @return array<string, mixed>|null
     */
    private function decode(string $content): ?array
    {
        $decoded = json_decode(trim($content), true);

        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{.*\}/s', $content, $matches)) {
            $decoded = json_decode($matches[0], true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @return array{api_key:string, api_limit:int|null, id:int|string|null}|null
     */
    private function resolveApiKey(): ?array
    {
        // A module's saved configuration has already been through the full precedence
        // chain — including this pool — so it is taken as decided rather than looked up
        // a second time and possibly disagreed with.
        if ($this->configuration?->hasKey()) {
            return [
                'api_key' => $this->configuration->apiKey,
                'id' => $this->configuration->keyId,
                'api_limit' => $this->configuration->maxOutputTokens ?? self::DEFAULT_MAX_TOKENS,
            ];
        }

        // Was `getAIKey('OPENROUTER_API_KEY', 1)`, which is an unordered first() with
        // no tenant filter. ProviderKeyResolver keeps the env fallback and adds both
        // the ordering and the school branch.
        $key = app(ProviderKeyResolver::class)->resolve(
            'OPENROUTER_API_KEY',
            $this->subInstituteId,
            config('openrouter.api_key') ?: env('OPENROUTER_API_KEY'),
        );

        if ($key === null) {
            return null;
        }

        // An env key carries no recorded limit, so the client's own ceiling applies.
        return $key + ['api_limit' => self::DEFAULT_MAX_TOKENS];
    }
}
