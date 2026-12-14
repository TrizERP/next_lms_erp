<?php

namespace App\Http\Controllers\AI;

use App\Domain\GenerativeAI\GenerationRequest;
use App\Services\AI\AiPolicyResolver;
use App\Domain\GenerativeAI\GenerationService;
use App\Domain\Templates\PromptTemplate;
use App\Domain\Templates\TemplateRegistry;
use Illuminate\Http\Request;
use Throwable;

/**
 * The generation API.
 *
 * Callers name a template, not a prompt. That is what keeps generation governable:
 * an administrator can see and change every prompt the platform can issue, and a
 * caller cannot smuggle instructions in through a free-text prompt field.
 *
 * Responses always carry `is_generated: true` so the frontend can badge them.
 */
class GenerationController extends AiController
{
    /**
     * Templates a student or parent session may render. Everything else is staff
     * authoring material; the "are you stuck?" helper is the one student-facing use.
     */
    private const STUDENT_TEMPLATES = ['k12.stuck_user_help'];

    public function __construct(
        private readonly GenerationService $generation,
        private readonly TemplateRegistry $templates,
        private readonly AiPolicyResolver $policyResolver,
    ) {
    }

    public function templates(Request $request)
    {
        try {
            $scope = $this->scope($request);

            return $this->success('Templates loaded.', [
                'templates' => array_values(array_map(
                    fn (PromptTemplate $template) => $template->toArray(),
                    array_filter(
                        $this->templates->all($scope->selectedInstituteId, $request->input('category')),
                        fn (PromptTemplate $template) => ! $scope->isStudent
                            || in_array($template->key ?? null, self::STUDENT_TEMPLATES, true)
                    )
                )),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function generate(Request $request)
    {
        $this->allowTimeForProviderRetries();

        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'template_key' => 'required|string|max:120',
                'purpose' => 'required|string|max:120',
                'variables' => 'nullable|array',
                'domain' => 'nullable|string|max:40',
                'subject_entity_key' => 'nullable|string|max:100',
                'subject_id' => 'nullable|integer|min:1',
                'case_id' => 'nullable|integer|min:1',
                // The person has been shown the policy's disclosure and accepted it.
                'acknowledged' => 'nullable|boolean',
            ]);

            if ($scope->isStudent && ! in_array($validated['template_key'], self::STUDENT_TEMPLATES, true)) {
                return $this->failure('That template is not available to this account.', 403);
            }

            $generationRequest = new GenerationRequest(
                templateKey: $validated['template_key'],
                purpose: $validated['purpose'],
                variables: $validated['variables'] ?? [],
                domain: $validated['domain'] ?? 'k12',
                subjectEntityKey: $validated['subject_entity_key'] ?? null,
                subjectId: $validated['subject_id'] ?? null,
                caseId: $validated['case_id'] ?? null,
            );

            // Derived from the template itself, never from the request body: a caller
            // could otherwise dodge the images policy by asking for an image template
            // under an innocuous-sounding operation. A template is looked up here
            // purely to read its output_format — GenerationService::generate() looks
            // the same row up again to actually render and call it.
            $requestedTemplate = $this->templates->find($validated['template_key'], $scope->selectedInstituteId);
            $operation = $requestedTemplate?->outputFormat === 'image' ? 'images' : 'generate_answers';

            $policy = $this->policyResolver->resolve($scope->selectedInstituteId, [
                'operation' => $operation,
                'scope_type' => $validated['scope_type'] ?? null,
                'scope_id' => $validated['scope_id'] ?? null,
                'assignment_id' => $validated['assignment_id'] ?? null,
                'assessment_id' => $validated['assessment_id'] ?? null,
                'activity_id' => $validated['activity_id'] ?? null,
                'class_id' => $validated['class_id'] ?? null,
                'course_id' => $validated['course_id'] ?? null,
                'grade_id' => $validated['grade_id'] ?? null,
                'academic_year' => $validated['academic_year'] ?? $scope->academicYear,
            ]);

            if (! $policy['allowed']) {
                return $this->failure(
                    $policy['message'] ?? 'AI generation blocked by policy.',
                    403,
                    ['policy' => $policy]
                );
            }

            // What the school's policy obliges the server to do about disclosure, acknowledgement and detection.
            $obligations = \App\Services\AI\AiPolicyObligations::from($policy);

            if (\App\Services\AI\AiPolicyObligations::acknowledgementMissing($obligations, $request->boolean('acknowledged'))) {
                return $this->failure(
                    'This school requires you to acknowledge that AI is being used before anything is generated.',
                    428,
                    \App\Services\AI\AiPolicyObligations::acknowledgementRequired($obligations)
                );
            }

            $result = $this->generation->generate($generationRequest, $scope);

            if (! $result->succeeded) {
                return $this->failure($result->error ?? 'Generation failed.', 422, $result->safetyReport);
            }

            // A generation that came back but failed safety or validation is returned
            // as a failure with its report, not as usable content.
            if (! $result->isUsable()) {
                return $this->failure(
                    $result->safetyPassed
                        ? 'The generated content did not match the expected format.'
                        : 'The generated content did not pass safety checks.',
                    422,
                    [
                        'schema_errors' => $result->schemaErrors,
                        'safety_report' => $result->safetyReport,
                    ]
                );
            }

            $payload = $result->toArray();

            // Generated TEXT carries the disclosure in the content itself; structured output carries it in `policy_obligations`.
            if (is_string($payload['content'] ?? null) && ($payload['structured'] ?? null) === null) {
                $payload['content'] = \App\Services\AI\AiPolicyObligations::disclose($payload['content'], $obligations);
            }
            $payload['policy_obligations'] = $obligations;

            return $this->success('Content generated.', $payload);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Mark generated content as reviewed by a person — the only route by which it
     * can ever become a candidate for verification.
     */
    public function review(Request $request, int $output)
    {
        try {
            $scope = $this->scope($request);

            $validated = $request->validate([
                'status' => 'required|string|in:accepted,edited,rejected',
                'note' => 'nullable|string|max:1000',
            ]);

            if (! $this->generation->review($output, $validated['status'], $scope, $validated['note'] ?? null)) {
                return $this->failure('No such generated output.', 404);
            }

            return $this->success('Review recorded.');
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * A provider under "high demand" is retried with real backoff — 700ms, ~1.75s,
     * with jitter on each — by design, to ride out exactly the kind of spike that
     * produced a clean, honest "busy, try again" response the one time this was
     * measured end to end. Even a shortened retry adds up past PHP's default
     * 60-second execution limit on some hosts, which does not wait for that honest
     * response — it kills the script first, so the caller sees a bare connection
     * reset instead of the failure `GenerationService` would otherwise have reported.
     *
     * Same fix, same reasoning as `AskController::allowTimeForACohortSweep()` and
     * `McpController::allowTimeForACohortSweep()` — raised here because this is the
     * route that owns the retrying call, matching this codebase's own convention of
     * raising the limit in the controller that needs it rather than on every request.
     */
    private function allowTimeForProviderRetries(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }
    }
}
