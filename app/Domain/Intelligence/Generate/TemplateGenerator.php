<?php

namespace App\Domain\Intelligence\Generate;

use App\Domain\AI\Configuration\AiConfigurationException;
use App\Domain\AI\Support\AiProviderException;
use App\Domain\GenerativeAI\GenerationRequest;
use App\Domain\GenerativeAI\GenerationService;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Templates\TemplateRegistry;
use App\Services\AI\AiPolicyResolver;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /v1/generate, template mode: the same governed path as /api/ai/generate.
 *
 * The gateway adds no prompt and no safety rule. The template, the prompt-safety and grounding checks, the output
 * validation, the provenance rows and the school's AI policy all stay in GenerationService, TemplateRegistry and
 * AiPolicyResolver. What this class does is refuse what it can refuse early with a precise message (unknown
 * template, missing variables, an image template, a policy block), run the service, and translate its outcome to the
 * gateway's error contract WITHOUT passing through any text that came from an exception or a provider.
 */
final class TemplateGenerator
{
    /** The policy operation a text template is checked under; image templates (the other operation) are refused. */
    public const POLICY_OPERATION = 'generate_answers';

    public function __construct(
        private readonly TemplateRegistry $templates,
        private readonly AiPolicyResolver $policies,
        private readonly GenerationService $generation,
    ) {
    }

    /**
     * @return array{result: array<string, mixed>, confidence: null, sources: array<int, mixed>, model_used: array<string, string>, usage: array<string, int>, requires_approval: bool}
     *
     * @throws GatewayException
     */
    public function generate(TemplateRequest $request, McpRequestContext $scope, string $product): array
    {
        $template = $this->templates->find($request->templateKey, $scope->selectedInstituteId);
        if ($template === null) {
            throw GatewayException::validationFailed(['input.template_key' => ['No published template has this key.']]);
        }

        // An image template stores a file on the public disk and answers with its URL. That needs its own contract
        // (storage, caching, who may fetch it), so it is left on /api/ai/generate until it has one.
        if ($template->outputFormat === 'image') {
            throw GatewayException::validationFailed(['input.template_key' => ['Image templates are not available through the Intelligence API yet.']]);
        }

        $missing = $template->missingVariables($request->variables);
        if ($missing !== []) {
            $errors = [];
            foreach ($missing as $name) {
                $errors['input.variables.' . $name] = ['This variable is required by the template.'];
            }

            throw GatewayException::validationFailed($errors);
        }

        $policy = $this->policies->resolve($scope->selectedInstituteId, [
            'operation' => self::POLICY_OPERATION,
            'academic_year' => $scope->academicYear,
        ]);
        if (! ($policy['allowed'] ?? false)) {
            // The policy message is written for the school's own staff and is the same one /api/ai/generate returns.
            throw GatewayException::forbidden((string) ($policy['message'] ?? 'AI generation is blocked by this school\'s policy.'));
        }

        // The provider retries a busy model with backoff; that can outlast PHP's default limit, which would cut the
        // connection before this class could answer. Same reason GenerationController raises it.
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $startedAt = microtime(true);
        try {
            $result = $this->generation->generate(new GenerationRequest(
                templateKey: $request->templateKey,
                purpose: $request->purpose,
                variables: $request->variables,
                domain: $this->domainFor($product),
                subjectEntityKey: $request->subjectEntity,
                subjectId: $request->subjectId,
                caseId: $request->caseId,
            ), $scope);
        } catch (AiConfigurationException $exception) {
            throw GatewayException::notConfigured($exception->getMessage());
        } catch (AiProviderException $exception) {
            if ($exception->status === 429) {
                throw GatewayException::quotaExceeded($exception->retryAfter ?? 60, 'The AI provider quota is exhausted. Try again later.');
            }

            throw GatewayException::providerUnavailable();
        } catch (GatewayException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // The cause goes to the log; the caller gets a safe message and the trace id to quote.
            report($exception);

            throw GatewayException::engineUnavailable();
        }

        if (! $result->succeeded) {
            throw $this->failureFor($result);
        }

        // Came back, but failed the output safety or format checks: never returned as content.
        if (! $result->isUsable()) {
            throw GatewayException::engineUnavailable(
                $result->safetyPassed
                    ? 'The generated content did not match the expected format. Try again.'
                    : 'The generated content did not pass the safety checks. Try again.'
            );
        }

        $text = (string) $result->content;
        $body = [
            'text' => $text,
            'structured' => $result->structured,
            'needs_review' => $result->requiresReview,
            'is_generated' => true,
        ];
        if ($result->outputId !== null) {
            $body['output_id'] = (string) $result->outputId;
        }

        return [
            'result' => $body,
            'confidence' => null,
            'sources' => [],
            'model_used' => ['provider' => (string) $result->provider, 'model' => (string) $result->model],
            'usage' => ['latency_ms' => $result->latencyMs ?? (int) round((microtime(true) - $startedAt) * 1000)],
            'requires_approval' => false,
        ];
    }

    /**
     * A GenerationResult failure carries an `error` string that is sometimes designed for the caller (a refusal) and
     * sometimes an exception's or a provider's own message. The service marks the designed ones by attaching a
     * non-empty safety report, so only those are translated; every other failure becomes a generic, safe message.
     */
    private function failureFor(\App\Domain\GenerativeAI\GenerationResult $result): GatewayException
    {
        $report = $result->safetyReport;

        if (isset($report['missing_grounding']) && is_array($report['missing_grounding'])) {
            $errors = [];
            foreach ($report['missing_grounding'] as $name) {
                if (is_string($name) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $name) === 1) {
                    $errors['input.variables.' . $name] = ['This variable carries the source data and has none.'];
                }
            }

            return GatewayException::validationFailed(
                $errors === [] ? ['input.variables' => ['The template received no source data.']] : $errors,
                'There is nothing to generate from: the variables that carry the source data are empty.'
            );
        }

        if ($report !== []) {
            // Prompt safety. The findings quote the caller's own text and are not echoed back.
            return GatewayException::validationFailed(
                ['input.variables' => ['The variables could not be used safely.']],
                'This request could not be generated safely.'
            );
        }

        Log::channel(config('logging.default') ?: 'stack')->warning('Intelligence gateway template generation failed', [
            'request_id' => $result->requestId,
        ]);

        return GatewayException::providerUnavailable('The generation could not be completed. Try again shortly.');
    }

    /** The product's own name inside the engines (k12, people_competency, enterprise_brain), as the orchestrator uses it. */
    private function domainFor(string $product): string
    {
        $domain = config('intelligence.products.' . $product);

        return is_string($domain) && $domain !== '' ? $domain : 'k12';
    }
}
