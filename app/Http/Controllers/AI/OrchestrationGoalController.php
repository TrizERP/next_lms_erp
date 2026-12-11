<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Orchestration\GoalOrchestrator;
use App\Domain\AI\Orchestration\OrchestrationMetrics;
use App\Domain\AI\Orchestration\OrchestrationPolicy;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\WorkflowOrchestrator;
use App\Services\Mcp\AdministratorCheck;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Goal-driven orchestration, resume and monitoring endpoints.
 *
 * The tenant and role always come from the authenticated context (`$this->scope()`); no institute id is ever read from
 * the request. Students never start or resume orchestration.
 */
class OrchestrationGoalController extends AiController
{
    public function __construct(
        private readonly GoalOrchestrator $goals,
        private readonly WorkflowOrchestrator $orchestrator,
        private readonly OrchestrationQueue $queue,
        private readonly OrchestrationRunStore $store,
        private readonly OrchestrationMetrics $metrics,
        private readonly OrchestrationPolicy $policy,
        private readonly AdministratorCheck $adminCheck,
    ) {
    }

    /**
     * Give the system a goal. By default it runs now and returns the finished run; with `queue` it is queued for the
     * supervisor and a ticket is returned (the run then continues the ticket's row and can be followed there).
     */
    public function goal(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if ($scope->isStudent) {
                return $this->failure('Goal orchestration is not available to students.', 403);
            }
            if (! $this->policy->goalEnabled()) {
                return $this->failure('Goal mode is switched off for this installation.', 409);
            }
            $validated = $this->validated($request);

            if ($validated['queue'] ?? false) {
                $entry = $this->queue->submit($validated['goal'], $scope, $this->options($validated) + ['goal' => true]);

                return $this->success('Goal queued.', ['queued' => $entry], 202);
            }

            @set_time_limit($this->policy->runTimeout() + 60);
            $run = $this->goals->run($validated['goal'], $scope, $this->options($validated));

            return $this->success((string) ($run['final_answer'] ?? $run['summary'] ?? 'Goal finished.'), ['run' => $run]);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** The same, streamed: every plan, task, retry, handoff and decision is sent as it happens. */
    public function goalStream(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if ($scope->isStudent) {
                return $this->failure('Goal orchestration is not available to students.', 403);
            }
            if (! $this->policy->goalEnabled()) {
                return $this->failure('Goal mode is switched off for this installation.', 409);
            }
            $validated = $this->validated($request);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }

        return new StreamedResponse(function () use ($validated, $scope): void {
            @ob_end_clean();
            $emit = static function (string $event, array $payload): void {
                echo "event: {$event}\n";
                echo 'data: ' . json_encode($payload) . "\n\n";
                @flush();
            };

            @set_time_limit($this->policy->runTimeout() + 60);
            try {
                $run = $this->goals->run($validated['goal'], $scope, $this->options($validated), $emit);
                $emit('done', ['run' => $run]);
            } catch (Throwable $e) {
                $emit('error', ['message' => $e instanceof \InvalidArgumentException ? $e->getMessage() : 'The goal could not be completed.']);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** Continue a failed, timed-out or interrupted run from its checkpoint. Only what did not finish runs again. */
    public function resume(Request $request, string $runReference)
    {
        try {
            $scope = $this->scope($request);
            if ($scope->isStudent) {
                return $this->failure('Orchestration is not available to students.', 403);
            }

            $checkpoint = $this->orchestrator->checkpointOf($runReference, $scope->selectedInstituteId);
            if ($checkpoint === null) {
                return $this->failure('No resumable run with that reference in your scope.', 404);
            }
            if ((int) ($checkpoint['initiated_by'] ?? 0) !== $scope->userId && ! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Only the person who started a run, or an administrator, can resume it.', 403);
            }

            @set_time_limit($this->policy->runTimeout() + 60);
            $run = isset($checkpoint['goal'])
                ? $this->goals->resume($runReference, $scope)
                : $this->orchestrator->resume($runReference, $scope);

            return $this->success('Run resumed.', ['run' => $run]);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** Runs, agent success rates, durations, retries, tokens, cost and autonomous decisions for the caller's institute. */
    public function metrics(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $days = (int) $request->query('days', 7);

            return $this->success('Orchestration metrics loaded.', ['metrics' => $this->metrics->overview($scope->selectedInstituteId, $days)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** Model calls, tokens and cost attributed to one run. */
    public function usage(Request $request, string $runReference)
    {
        try {
            $scope = $this->scope($request);
            $run = $this->store->find($runReference, $scope->selectedInstituteId);
            if (! $run) {
                return $this->failure('No such orchestration run in your scope.', 404);
            }

            return $this->success('Run usage loaded.', ['usage' => OrchestrationMetrics::usageForRun((int) ($run['workflow_run_id'] ?? 0), $scope->selectedInstituteId)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'goal' => 'required|string|min:3|max:2000',
            'module' => 'nullable|string|max:64',
            'product' => 'nullable|string|in:all,k12,people_competency,enterprise_brain,shared',
            'queue' => 'nullable|boolean',
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function options(array $validated): array
    {
        // `product` narrows which agents may be chosen, and 'shared' would exclude every K12 agent, so only a real
        // product is passed on.
        $product = $validated['product'] ?? null;

        return array_filter([
            'module' => $validated['module'] ?? null,
            'product' => $product === 'shared' ? null : $product,
        ], static fn ($v) => $v !== null);
    }
}
