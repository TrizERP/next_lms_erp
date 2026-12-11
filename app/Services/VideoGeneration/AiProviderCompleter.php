<?php

namespace App\Services\VideoGeneration;

use App\Domain\AI\Support\GeminiClient;
use App\Domain\AI\Support\ModelClient;
use App\Services\StudyDeck\Contracts\Completer;
use RuntimeException;
use Throwable;

final class AiProviderCompleter implements Completer
{
    /** Stages that only judge or check: a small, high-quota model is enough and keeps the writing models' free daily allowance for the script. */
    public const CHECK_STAGES = ['fact_check'];

    private string $stage = 'plan';

    public function __construct(
        private readonly ModelClient $client,
        private readonly int $timeoutSeconds,
        private readonly ?VideoUsageMeter $meter = null,
    ) {
    }

    public function stage(string $stage): void
    {
        $this->stage = $stage;
    }

    public function usage(): ?VideoUsageMeter
    {
        return $this->meter;
    }

    public function complete(string $system, string $prompt, int $maxTokens = 16000): string
    {
        $call = fn () => $this->client->chat(
            [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $prompt],
            ],
            null,
            $maxTokens,
            0.2,
            true,
            $this->timeoutSeconds,
        );
        // Long JSON plans need the output allowance for the document, not Gemini's reasoning tokens.
        // The model plan applies to Gemini legs only; it never changes which API key the chain tries next.
        $plan = $this->modelPlan();
        // Check stages run on Flash-Lite, which answers HTTP 400 to an explicit thinkingBudget; its replies are short, so no limit is needed there.
        $limited = in_array($this->stage, self::CHECK_STAGES, true) ? $call : fn () => GeminiClient::withThinkingBudget(0, $call);
        $run = fn () => GeminiClient::withModels($plan['primary'], $plan['siblings'], $limited);

        $failed = true;
        try {
            $text = $run();
            $failed = false;
        } finally {
            $this->record($failed);
        }

        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('The Video Generation AI Provider returned no usable plan.');
        }

        return $text;
    }

    /** @return array{primary:?string,siblings:?array<int,string>} */
    private function modelPlan(): array
    {
        if (in_array($this->stage, self::CHECK_STAGES, true)) {
            $models = $this->list('check_models');

            return ['primary' => $models[0] ?? null, 'siblings' => $models ?: null];
        }

        // Writing stages start on the model each key row names (3.8 on the primary key, 3.6 on the secondary) and fall back through this list.
        return ['primary' => null, 'siblings' => $this->list('write_fallback_models') ?: null];
    }

    /** @return list<string> */
    private function list(string $key): array
    {
        return array_values(array_filter(array_map('trim', (array) config('video_generation.models.' . $key, [])), fn ($m) => $m !== ''));
    }

    private function record(bool $failed): void
    {
        if ($this->meter === null) {
            return;
        }
        try {
            $call = GeminiClient::lastCall() ?? ['model' => null, 'input_tokens' => 0, 'output_tokens' => 0, 'requests' => 0, 'quota_errors' => 0];
            $used = method_exists($this->client, 'lastUsed') ? $this->client->lastUsed() : null;
            $failures = method_exists($this->client, 'lastFailures') ? (array) $this->client->lastFailures() : [];
            // The Gemini client counts the 429s it met itself (including sibling-model attempts); the chain also reports a key it skipped because
            // that key is paused on quota. Whichever saw more is the number of quota errors.
            $quota = max($call['quota_errors'], count(array_filter($failures, fn ($f) => preg_match('/quota|429|paused/i', (string) ($f['reason'] ?? '')) === 1)));
            $this->meter->record($this->stage, [
                'model' => $call['model'] ?? ($used->model ?? null),
                'key_id' => $used->keyId ?? null,
                'input_tokens' => (int) $call['input_tokens'],
                'output_tokens' => (int) $call['output_tokens'],
                'requests' => (int) $call['requests'],
                'quota_errors' => $quota,
                'failed' => $failed,
            ]);
        } catch (Throwable) {
            // Metering must never fail a plan.
        }
    }
}
