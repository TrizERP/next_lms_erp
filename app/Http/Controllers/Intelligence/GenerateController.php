<?php

namespace App\Http\Controllers\Intelligence;

use App\Domain\AI\Configuration\AiConfigurationException;
use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\Configuration\AiModuleRegistry;
use App\Domain\AI\Support\AiProviderException;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Generate\TaskRouter;
use App\Domain\Intelligence\Generate\TemplateGenerator;
use App\Domain\Intelligence\Generate\TemplateInputRules;
use App\Http\Controllers\Controller;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * POST /v1/generate
 *
 * Two modes, chosen by `input.mode`:
 *
 *  - `completion`: chat messages sent to the providers configured for a capability, through the same
 *    AiModelClientFactory (credentials, priority, fallback, usage ledger) that /api/ai/complete uses.
 *  - `template`: a managed prompt template, rendered and run by the same GenerationService that
 *    /api/ai/generate uses, with its safety, grounding, validation, provenance and school-policy rules (see
 *    TemplateGenerator).
 *
 * The gateway adds the envelope, the tenant check, the quota and the metering; it adds no prompts and picks no
 * provider itself. `options.async` arrives with the job store and is refused with a clear message until then.
 */
final class GenerateController extends Controller
{
    /** The AI capability used when the caller names none and the task_type maps to none: general text generation. */
    private const DEFAULT_CAPABILITY = 'generative_ai';

    public function __construct(
        private readonly AiModelClientFactory $clients,
        private readonly AiModuleRegistry $modules,
        private readonly TaskRouter $tasks,
        private readonly TemplateGenerator $templates,
        private readonly TemplateInputRules $templateRules,
    ) {
    }

    public function generate(Request $request): JsonResponse
    {
        $envelope = $request->attributes->get('intelligence.envelope');
        $tenant = $request->attributes->get('intelligence.tenant');
        if (! $envelope instanceof Envelope || ! is_int($tenant)) {
            throw GatewayException::internal();
        }

        if ($envelope->options['async']) {
            throw GatewayException::validationFailed(['options.async' => ['Asynchronous generation is not available yet.']]);
        }

        $mode = $envelope->input['mode'] ?? null;

        if ($mode === 'template') {
            return $this->template($request, $envelope, $tenant);
        }

        if ($mode !== 'completion') {
            throw GatewayException::validationFailed(['input.mode' => ['input.mode must be "template" or "completion".']]);
        }

        return $this->completion($envelope, $tenant);
    }

    private function template(Request $request, Envelope $envelope, int $tenant): JsonResponse
    {
        $scope = $request->attributes->get('mcp_context');

        // The scope the generation service reads and writes under must be the tenant the gateway authorised.
        if (! $scope instanceof McpRequestContext || $scope->selectedInstituteId !== $tenant) {
            throw GatewayException::internal();
        }

        $input = $this->templateRules->parse($envelope->input);

        $data = $this->templates->generate($input, $scope, $envelope->product);

        return GatewayResponder::success('Content generated.', $data, $envelope->traceId);
    }

    private function completion(Envelope $envelope, int $tenant): JsonResponse
    {
        $input = $this->completionInput($envelope);

        // An explicit capability wins; otherwise the task_type's own (assessment_ai for generate_questions, ...);
        // otherwise general generation. A task_type with no entry is not an error here: completion has always run
        // under generative_ai and callers send free-form task types.
        $capability = $this->capabilityFor($envelope->taskType, $input['capability'] ?? null);

        $startedAt = microtime(true);
        try {
            // The capability picks the providers; the calling product module (envelope.module) lets a module that chose
            // its own model on its own AI Stack get it, exactly as the module's own screens do.
            $client = $this->clients->for($capability, $tenant, $envelope->module);
            $text = $client->chat(
                array_map(static fn (array $m): array => ['role' => $m['role'], 'content' => $m['content']], $input['messages']),
                null,
                $input['max_tokens'] ?? null,
                isset($input['temperature']) ? (float) $input['temperature'] : null,
                (bool) ($input['json'] ?? false),
                60,
            );
        } catch (AiConfigurationException $exception) {
            // Says what an administrator must set up; never names a provider the environment happens to hold.
            throw GatewayException::notConfigured($exception->getMessage());
        } catch (AiProviderException $exception) {
            if ($exception->status === 429) {
                throw GatewayException::quotaExceeded($exception->retryAfter ?? 60, 'The AI provider quota is exhausted. Try again later.');
            }

            throw GatewayException::providerUnavailable();
        }

        if ($text === null || trim($text) === '') {
            throw GatewayException::providerUnavailable('The AI provider returned no answer.');
        }

        $used = $client->lastUsed();

        return GatewayResponder::success('Generation complete.', [
            'result' => ['text' => $text, 'needs_review' => false],
            'confidence' => null,
            'sources' => [],
            'model_used' => $used === null ? null : ['provider' => $used->provider, 'model' => $used->model],
            // Token counts are not visible through the model-client interface; they are null, never zero.
            'usage' => ['latency_ms' => (int) round((microtime(true) - $startedAt) * 1000)],
            'requires_approval' => false,
        ], $envelope->traceId);
    }

    private function capabilityFor(string $taskType, ?string $explicit): string
    {
        return $explicit ?? $this->tasks->capabilityFor($taskType) ?? self::DEFAULT_CAPABILITY;
    }

    /**
     * @return array{messages: array<int, array{role: string, content: string}>, capability?: string|null, json?: bool, max_tokens?: int, temperature?: float|int}
     */
    private function completionInput(Envelope $envelope): array
    {
        $validator = Validator::make($envelope->input, [
            'mode' => ['required', 'in:completion'],
            // An AI capability key (generative_ai, recruitment_ai, ...), the allow-list /api/ai/complete uses.
            // NOT the product module: that is the envelope's `module`.
            'capability' => ['nullable', 'string', Rule::in($this->modules->keys())],
            'messages' => ['required', 'array', 'min:1', 'max:8'],
            'messages.*' => ['array:role,content'],
            'messages.*.role' => ['required', 'string', Rule::in(['system', 'user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:80000'],
            'json' => ['nullable', 'boolean'],
            'max_tokens' => ['nullable', 'integer', 'min:16', 'max:8192'],
            'temperature' => ['nullable', 'numeric', 'min:0', 'max:2'],
        ]);

        if ($validator->fails()) {
            // Field names are reported under input.* so they match the contract.
            $prefixed = [];
            foreach ($validator->errors()->toArray() as $field => $messages) {
                $prefixed['input.' . $field] = $messages;
            }

            throw GatewayException::validationFailed($prefixed);
        }

        return $validator->validated();
    }
}
