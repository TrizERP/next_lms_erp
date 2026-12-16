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

    /**
     * Answer the question a paused task asked (for example which academic year to use). The answer is stored against
     * that run and that task only, then the run is resumed from its checkpoint: finished stages are kept and the waiting
     * agent continues with the answer. Administrators only.
     */
    public function answer(Request $request, string $runReference)
    {
        try {
            $scope = $this->scope($request);
            if ($scope->isStudent || ! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Only an administrator can answer a question raised by an orchestration run.', 403);
            }

            $field = (string) $request->input('field', '');
            $value = trim((string) $request->input('value', ''));
            $taskId = (string) $request->input('task_id', '');
            if (! array_key_exists($field, \App\Domain\AI\Orchestration\PipelineStageRunner::ANSWERABLE)) {
                return $this->failure('That field cannot be answered here.', 422);
            }
            if ($field === 'academic_year' && ! preg_match('/^(19|20)\d{2}$/', $value)) {
                return $this->failure('Enter the academic year as four digits, for example 2025.', 422);
            }

            $checkpoint = $this->orchestrator->checkpointOf($runReference, $scope->selectedInstituteId);
            $task = $checkpoint['tasks'][$taskId] ?? null;
            if ($checkpoint === null || ! is_array($task) || ($task['status'] ?? '') !== 'awaiting_input') {
                return $this->failure('That run has no task waiting for an answer.', 409);
            }
            if (($task['result']['_orchestration']['input_request']['field'] ?? null) !== $field) {
                return $this->failure('That task is not asking for this field.', 409);
            }

            $ledgers = new \App\Domain\AI\Orchestration\PipelineStageLedger();
            $agent = (string) $task['agent_key'];
            $ledger = $ledgers->load($scope->selectedInstituteId, $runReference, $agent);
            if ($ledger === null) {
                return $this->failure('The saved stage record for that task could not be found.', 409);
            }
            $ledger['input_answers'][$field] = $value;
            $ledger['answered_by'] = $scope->userId;
            $ledger['answered_at'] = now()->toIso8601String();
            $ledgers->save($scope->selectedInstituteId, $runReference, $agent, $ledger);

            @set_time_limit($this->policy->runTimeout() + 60);
            $run = $this->orchestrator->resume($runReference, $scope);

            return $this->success('Answer saved; the run continued from its checkpoint.', ['run' => $run]);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Answer the input an EXISTING module automation is stuck on (an academic year). The answer is saved into that
     * automation's own options and its next cycle is made due; its own scheduler runs it. Administrators only.
     */
    public function answerAutomation(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if ($scope->isStudent || ! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Only an administrator can answer a question raised by an automation.', 403);
            }
            $key = (string) $request->input('agent_key', '');
            if (! preg_match('/^pipeline:[a-z0-9\-]+$/', $key)) {
                return $this->failure('Unknown automation.', 422);
            }
            $r = app(\App\Domain\AI\Orchestration\FleetMonitor::class)->answerAutomationInput($key, $scope->selectedInstituteId, (string) $request->input('field', ''), trim((string) $request->input('value', '')));
            if (empty($r['saved'])) {
                return $this->failure((string) ($r['reason'] ?? 'The answer was not saved.'), 422);
            }

            return $this->success('Answer saved. The automation will run its next cycle with it.', ['result' => $r]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Administrator-pressed recovery of ONE existing automation, through the supervisor's own mechanisms: continue a cut-off cycle
     * from its last finished stage, or start the existing pipeline worker. The press is the approval; nothing else runs.
     */
    public function recoverAutomation(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if ($scope->isStudent || ! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Only an administrator can recover an automation.', 403);
            }
            $key = (string) $request->input('agent_key', '');
            if (! preg_match('/^pipeline:[a-z0-9\-]+$/', $key)) {
                return $this->failure('Unknown automation.', 422);
            }
            @set_time_limit(660);
            $r = app(\App\Domain\AI\Orchestration\FleetMonitor::class)->recoverAutomation($key, $scope->selectedInstituteId);
            \Illuminate\Support\Facades\Log::info('Orchestrator recovery requested by an administrator', ['agent_key' => $key, 'sub_institute_id' => $scope->selectedInstituteId, 'user_id' => $scope->userId, 'action' => $r['action'], 'done' => $r['done']]);

            return $this->success((string) $r['reason'], ['result' => $r]);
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
