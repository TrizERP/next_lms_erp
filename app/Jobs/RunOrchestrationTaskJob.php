<?php

namespace App\Jobs;

use App\Domain\AI\Orchestration\OrchestrationPolicy;
use App\Domain\AI\Orchestration\OrchestrationQueue;
use App\Domain\AI\Orchestration\OrchestrationRunStore;
use App\Domain\AI\Orchestration\TaskExecutionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * One independent task of a parallel wave, run by a queue worker.
 *
 * The job carries only identifiers and the caller's scope; the task's resolved input lives on its workflow_steps row.
 * It first claims the step with an atomic UPDATE, so a task runs exactly once even when the dispatcher decides to run
 * it itself because no worker was free, and it writes its outcome only while the step is still `running`, so a result
 * that arrives after the dispatcher timed the step out is discarded rather than overwriting that decision.
 */
final class RunOrchestrationTaskJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** The dispatcher owns retries (with backoff, inside TaskExecutionService); the queue must not add its own. */
    public int $tries = 1;

    /** Seconds the worker may spend on this job (set in the constructor from the task timeout and retry limit). */
    public int $timeout = 300;

    /**
     * @param  array<string, mixed>  $ctx  McpRequestContext::toArray() of the person the run belongs to
     */
    public function __construct(
        public readonly string $runReference,
        public readonly string $taskId,
        public readonly int $stepId,
        public readonly int $runId,
        public readonly string $agentKey,
        public readonly array $ctx,
        public readonly ?int $maxRetries,
        public readonly ?int $deadline,
    ) {
        $this->timeout = OrchestrationPolicy::fromConfig()->taskTimeout() * (1 + OrchestrationPolicy::fromConfig()->retriesFor($maxRetries)) + 60;
    }

    public function handle(OrchestrationRunStore $store, TaskExecutionService $tasks): void
    {
        if (! $store->claimStep($this->stepId)) {
            return; // the dispatcher (or another worker) already has it
        }

        $startedAt = microtime(true);
        try {
            $scope = OrchestrationQueue::scopeFromContext($this->ctx);
            $outcome = $tasks->execute(
                $this->agentKey,
                $scope,
                $store->stepInput($this->stepId),
                $this->runReference,
                $this->runId,
                $this->maxRetries,
                $this->deadline
            );
        } catch (Throwable $e) {
            $outcome = ['status' => 'failed', 'summary' => 'The worker could not run the task.', 'error' => $e->getMessage(), 'attempts' => 1];
        }

        $store->finishStep($this->stepId, $outcome, (int) round((microtime(true) - $startedAt) * 1000));
    }
}
