<?php

namespace App\Domain\Intelligence\Jobs;

use App\Domain\Intelligence\Gateway\CallContext;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Workflow\WorkflowEngine;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Starts, reads, cancels and approves the asynchronous work behind the gateway.
 *
 * Two engines run asynchronous work today, with two id spaces: named workflows (WorkflowEngine, `workflow_runs.id`)
 * and free-text goals (the orchestration queue, a ticket). A caller sees one job id for either. The engines keep
 * their own state and their own rules; this class adds only what the contract promises on top of them:
 *
 *   - a job id a caller can use, valid for the tenant and product that created it and no other;
 *   - Idempotency-Key: a retried start returns the job it already started instead of starting a second one;
 *   - an approval that only the person the gate is for can decide;
 *   - a status vocabulary and error messages that never carry an engine's own text.
 */
final class JobService
{
    /** The product name in the API to the orchestrator's product space. */
    private const AGENT_PRODUCT = ['k12' => 'k12', 'g2g' => 'people_competency', 'eb' => 'enterprise_brain'];

    /** A reservation with no engine reference this old belongs to a request that died before it could start the job. */
    private const STALE_RESERVATION_SECONDS = 120;

    public function __construct(
        private readonly JobStore $jobs,
        private readonly WorkflowEngine $workflows,
        private readonly GoalEngine $goals,
        private readonly AdministratorCheck $administrators,
    ) {
    }

    /**
     * @return array{job: array<string, mixed>, created: bool}
     *
     * @throws GatewayException
     */
    public function start(WorkflowStart $request, Envelope $envelope, McpRequestContext $scope, int $tenant, string $product, ?string $idempotencyKey): array
    {
        $hash = $idempotencyKey === null ? null : $this->requestHash($request, $envelope);

        $reservation = $this->jobs->reserve(
            tenant: $tenant,
            product: $product,
            kind: 'workflow',
            engine: $request->isGoal() ? 'orchestration' : 'workflow',
            workflowKey: $request->workflowKey,
            idempotencyKey: $idempotencyKey,
            requestHash: $hash,
            traceId: $envelope->traceId,
            userId: $scope->userId > 0 ? $scope->userId : null,
        );
        $job = $reservation['job'];

        if (! $reservation['created']) {
            return ['job' => $this->replay($job, $hash, $scope), 'created' => false];
        }

        CallContext::attachJob($job['job_id']);

        try {
            if ($request->isGoal()) {
                $this->startGoal($job['job_id'], $request, $scope, $product);
            } else {
                $this->startWorkflow($job['job_id'], $request, $scope);
            }
        } catch (GatewayException $refusal) {
            // The engine never took the job, so the key is free again once the request is fixed.
            $this->jobs->release($job['job_id']);

            throw $refusal;
        } catch (Throwable $exception) {
            // The engine may or may not have taken it. The key stays spent on a failed job, so a blind retry cannot
            // start the work twice; the caller starts again with a new key.
            $this->jobs->markStatus($job['job_id'], JobStatus::FAILED);
            report($exception);

            throw GatewayException::engineUnavailable();
        }

        return ['job' => $this->view($job['job_id'], $tenant, $product, $scope), 'created' => true];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GatewayException not_found
     */
    public function show(string $jobId, int $tenant, string $product, McpRequestContext $scope): array
    {
        return $this->view($jobId, $tenant, $product, $scope);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GatewayException not_found, conflict
     */
    public function cancel(string $jobId, int $tenant, string $product, McpRequestContext $scope): array
    {
        $job = $this->require($jobId, $tenant, $product);
        $live = $this->live($job, $scope);

        if (JobStatus::isTerminal($live['status'])) {
            $this->persist($job, $live['status']);

            throw GatewayException::conflict('This job has already finished.');
        }

        if ($job['engine_ref'] === null) {
            throw GatewayException::conflict('This job is still being started. Try again shortly.');
        }

        try {
            if ($job['engine'] === 'workflow') {
                $outcome = $this->workflows->cancel((int) $job['engine_ref'], $scope, 'Cancelled through the Intelligence API.')['status'];
            } else {
                $outcome = $this->goals->cancel($job['engine_ref'], $tenant);
            }
        } catch (Throwable $exception) {
            report($exception);

            throw GatewayException::engineUnavailable();
        }

        if ($outcome !== 'cancelled') {
            // A goal the supervisor already took, or a workflow that is mid-step, runs to its end.
            throw GatewayException::conflict('This job has already started and cannot be cancelled. It will finish.');
        }

        $this->jobs->markStatus($jobId, JobStatus::CANCELLED);

        return $this->view($jobId, $tenant, $product, $scope);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GatewayException not_found, forbidden, conflict
     */
    public function decide(
        string $jobId,
        int $tenant,
        string $product,
        int $approvalId,
        string $decision,
        ?string $comment,
        McpRequestContext $scope,
        bool $serviceCaller,
    ): array {
        $job = $this->require($jobId, $tenant, $product);

        // The decision is audited as a person's. A service token is a product, not a person, so it cannot be one.
        if ($serviceCaller || $scope->userId <= 0) {
            throw GatewayException::forbidden('An approval is decided by a signed-in user, not by a service token.');
        }

        if ($job['engine'] !== 'workflow' || $job['engine_ref'] === null) {
            throw GatewayException::conflict('This job has no approval step.');
        }

        // The approval must be one of THIS job's: the engine alone only checks the tenant.
        $approval = Schema::hasTable('workflow_approvals')
            ? DB::table('workflow_approvals')
                ->where('id', $approvalId)
                ->where('run_id', (int) $job['engine_ref'])
                ->where('sub_institute_id', $tenant)
                ->first()
            : null;
        if ($approval === null) {
            throw GatewayException::notFound('No such approval on this job.');
        }

        if (! $this->mayDecide($approval, $scope)) {
            throw GatewayException::forbidden('This approval is assigned to someone else or needs a different role.');
        }

        $target = $decision === 'approve' ? 'approved' : 'rejected';
        if ($approval->status !== 'pending' && $approval->status !== $target) {
            throw GatewayException::conflict('This approval has already been decided.');
        }
        if ($approval->status === 'pending' && $approval->expires_at !== null && Carbon::parse((string) $approval->expires_at)->isPast()) {
            throw GatewayException::conflict('This approval has expired.');
        }

        try {
            // A decision already recorded as the same one is returned by the engine as a no-op, so a retry is safe.
            $this->workflows->resolveApproval($approvalId, $target, $scope, $comment);
        } catch (Throwable $exception) {
            report($exception);

            throw GatewayException::engineUnavailable();
        }

        return $this->view($jobId, $tenant, $product, $scope);
    }

    // ---------------------------------------------------------------- start

    private function startWorkflow(string $jobId, WorkflowStart $request, McpRequestContext $scope): void
    {
        $links = ['trigger_type' => 'manual'];
        if ($request->subjectEntity !== null) {
            $links['subject_entity_key'] = $request->subjectEntity;
            $links['subject_id'] = $request->subjectId;
        }

        $result = $this->workflows->start((string) $request->workflowKey, $scope, $request->input, $links);

        if ($result['run_id'] === null && $result['status'] === 'rejected') {
            // The engine's own refusal (the caller's role is not allowed, or an entry condition failed) is written for
            // the caller and is what the in-app screen shows.
            throw GatewayException::forbidden((string) $result['message']);
        }

        if ($result['run_id'] === null) {
            throw GatewayException::validationFailed(['input.workflow_key' => ['No runnable workflow has this key for this tenant.']]);
        }

        $this->jobs->attach($jobId, (string) $result['run_id'], JobStatus::fromWorkflowRun((string) $result['status']));
    }

    private function startGoal(string $jobId, WorkflowStart $request, McpRequestContext $scope, string $product): void
    {
        $options = ['product' => self::AGENT_PRODUCT[$product] ?? 'shared'];
        $input = $request->input;
        if ($request->subjectEntity !== null) {
            $input['subject'] = ['entity' => $request->subjectEntity, 'id' => $request->subjectId];
        }
        if ($input !== []) {
            $options['input'] = $input;
        }
        if ($request->maxAgents !== null) {
            $options['max_agents'] = $request->maxAgents;
        }

        try {
            // An impossible goal is refused now, while the caller can still fix it, not failed later in the queue.
            $this->goals->validate((string) $request->goal, $scope, $options);
        } catch (InvalidArgumentException $exception) {
            throw GatewayException::validationFailed(['input.goal' => [$exception->getMessage()]]);
        }

        $this->jobs->attach($jobId, $this->goals->submit((string) $request->goal, $scope, $options), JobStatus::QUEUED);
    }

    /**
     * A retry of a start that already has a job. Same request: the job it made. A different request on the same key
     * is a client bug worth failing loudly rather than answering with an unrelated job.
     *
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function replay(array $job, ?string $hash, McpRequestContext $scope): array
    {
        if ($job['request_hash'] !== $hash) {
            throw GatewayException::conflict('This Idempotency-Key was already used for a different request.');
        }

        CallContext::attachJob($job['job_id']);

        if ($job['engine_ref'] === null && $job['status'] !== JobStatus::FAILED) {
            $age = Carbon::parse($job['updated_at'])->diffInSeconds(Carbon::now(), true);
            if ($age < self::STALE_RESERVATION_SECONDS) {
                throw GatewayException::conflict('A request with this Idempotency-Key is still being started. Try again shortly.');
            }

            $this->jobs->markStatus($job['job_id'], JobStatus::FAILED);
        }

        return $this->view($job['job_id'], $job['tenant'], $job['product'], $scope);
    }

    // ---------------------------------------------------------------- read

    /**
     * @return array<string, mixed>
     */
    private function view(string $jobId, int $tenant, string $product, McpRequestContext $scope): array
    {
        $job = $this->require($jobId, $tenant, $product);
        $live = $this->live($job, $scope);

        $this->persist($job, $live['status']);

        // Read again so updated_at reflects the status just recorded.
        return JobPresenter::present($this->require($jobId, $tenant, $product), $live);
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array{status: string, progress?: array<string, mixed>, approval?: array<string, string>|null, result?: array<string, mixed>|null, error_code?: string|null}
     */
    private function live(array $job, McpRequestContext $scope): array
    {
        if ($job['engine_ref'] === null) {
            // Never reached an engine: either still being reserved, or the request that made it died.
            return $job['status'] === JobStatus::FAILED
                ? ['status' => JobStatus::FAILED, 'error_code' => 'start_interrupted']
                : ['status' => JobStatus::QUEUED];
        }

        try {
            return $job['engine'] === 'workflow' ? $this->liveWorkflow($job, $scope) : $this->liveGoal($job);
        } catch (Throwable $exception) {
            report($exception);

            throw GatewayException::engineUnavailable();
        }
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function liveWorkflow(array $job, McpRequestContext $scope): array
    {
        $runId = (int) $job['engine_ref'];
        $run = $this->workflows->status($runId, $scope);

        if ($run === null) {
            return ['status' => JobStatus::FAILED, 'error_code' => 'job_unavailable'];
        }

        $status = JobStatus::fromWorkflowRun((string) $run['status']);

        $steps = array_map(static fn (array $step): array => [
            'key' => (string) $step['step_key'],
            'label' => $step['label'] === null ? null : (string) $step['label'],
            'type' => (string) $step['step_type'],
            'status' => (string) $step['status'],
        ], (array) $run['steps']);

        $progress = [
            'steps_done' => count(array_filter($steps, static fn (array $s): bool => in_array($s['status'], ['completed', 'skipped'], true))),
        ];
        if ($run['current_step_key'] !== null && ! JobStatus::isTerminal($status)) {
            $progress['current_step'] = (string) $run['current_step_key'];
        }
        $total = $this->stepsTotal($runId);
        if ($total !== null) {
            $progress['steps_total'] = $total;
        }

        $live = ['status' => $status, 'progress' => $progress];

        if ($status === JobStatus::AWAITING_APPROVAL) {
            $live['approval'] = $this->pendingApproval((array) $run['approvals']);
        }

        if ($status === JobStatus::COMPLETED) {
            $live['result'] = JobPresenter::workflowResult(
                (string) $run['workflow_key'],
                $steps,
                $run['case_id'] === null ? null : (int) $run['case_id'],
                $run['recommendation_id'] === null ? null : (int) $run['recommendation_id'],
            );
        }

        if ($status === JobStatus::FAILED) {
            $live['error_code'] = match ((string) $run['status']) {
                'timed_out' => 'timed_out',
                'rejected' => 'approval_rejected',
                default => 'workflow_failed',
            };
        }

        return $live;
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function liveGoal(array $job): array
    {
        $entry = $this->goals->find((string) $job['engine_ref'], (int) $job['tenant']);

        if ($entry === null) {
            return ['status' => JobStatus::FAILED, 'error_code' => 'job_unavailable'];
        }

        $status = JobStatus::fromQueue($entry['status']);

        return match ($status) {
            JobStatus::COMPLETED => ['status' => $status, 'result' => JobPresenter::goalResult($entry['summary'])],
            JobStatus::FAILED => ['status' => $status, 'error_code' => 'orchestration_failed'],
            default => ['status' => $status],
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $approvals
     * @return array<string, string>|null
     */
    private function pendingApproval(array $approvals): ?array
    {
        foreach ($approvals as $approval) {
            if ($approval['status'] !== 'pending') {
                continue;
            }
            if ($approval['expires_at'] !== null && Carbon::parse((string) $approval['expires_at'])->isPast()) {
                continue;
            }

            $gate = ['approval_id' => (string) $approval['id'], 'summary' => 'Approval needed at step "' . $approval['step_key'] . '".'];
            if (is_string($approval['approver_role']) && $approval['approver_role'] !== '') {
                $gate['required_role'] = $approval['approver_role'];
            }

            return $gate;
        }

        return null;
    }

    private function stepsTotal(int $runId): ?int
    {
        try {
            if (! Schema::hasTable('workflow_versions')) {
                return null;
            }

            $versionId = DB::table('workflow_runs')->where('id', $runId)->value('version_id');
            $steps = $versionId === null ? null : DB::table('workflow_versions')->where('id', $versionId)->value('steps');
            $decoded = is_string($steps) ? json_decode($steps, true) : $steps;

            return is_array($decoded) ? count($decoded) : null;
        } catch (Throwable) {
            return null;
        }
    }

    // ---------------------------------------------------------------- rules

    /**
     * Who may decide an approval. An approval assigned to a person is that person's; one for a role is for that role
     * (or an administrator); one with neither is open to any staff user of the tenant. Mirrors who the in-app approval
     * list shows it to, tightened so a role-gated approval with no named assignee is not open to everyone.
     */
    private function mayDecide(object $approval, McpRequestContext $scope): bool
    {
        if ($approval->assigned_to !== null) {
            return (int) $approval->assigned_to === $scope->userId;
        }

        $role = (string) ($approval->approver_role ?? '');
        if ($role !== '') {
            return strcasecmp($role, $scope->role) === 0 || $this->administrators->isAdministrator($scope);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws GatewayException not_found
     */
    private function require(string $jobId, int $tenant, string $product): array
    {
        // The id is ours (job_ + hex); anything else cannot exist, and need not reach the database.
        $job = preg_match('/^job_[a-f0-9]{24}$/D', $jobId) === 1 ? $this->jobs->find($jobId, $tenant, $product) : null;

        if ($job === null) {
            throw GatewayException::notFound('No such job.');
        }

        return $job;
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function persist(array $job, string $status): void
    {
        if ($status !== $job['status']) {
            $this->jobs->markStatus($job['job_id'], $status);
        }
    }

    /** The request, reduced to what makes two starts "the same". Key order and the trace id do not. */
    private function requestHash(WorkflowStart $request, Envelope $envelope): string
    {
        return hash('sha256', (string) json_encode(self::canonical([
            'module' => $envelope->module,
            'task_type' => $envelope->taskType,
            'user' => $envelope->userContext['user_id'],
            'workflow_key' => $request->workflowKey,
            'goal' => $request->goal,
            'subject' => [$request->subjectEntity, $request->subjectId],
            'input' => $request->input,
            'max_agents' => $request->maxAgents,
        ])));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map([self::class, 'canonical'], $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
