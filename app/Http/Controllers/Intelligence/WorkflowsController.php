<?php

namespace App\Http\Controllers\Intelligence;

use App\Domain\Intelligence\Auth\Principal;
use App\Domain\Intelligence\Gateway\EngineScope;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Gateway\StaffOnly;
use App\Domain\Intelligence\Jobs\JobService;
use App\Domain\Intelligence\Jobs\WorkflowStartRules;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /v1/workflows
 *
 * Starts a named workflow or hands a goal to the orchestrator, and answers with a job. A named workflow runs through
 * WorkflowEngine exactly as the in-app "run workflow" action does (the engine checks the caller's role and the
 * workflow's entry conditions), so by the time this answers it may already be completed, failed or parked on a human
 * approval: the job says which. A goal is queued for the supervisor and answers `queued`.
 *
 * The workflow's approval gates, role checks and audit rows are the engine's and are not repeated or relaxed here.
 */
final class WorkflowsController extends Controller
{
    public function __construct(
        private readonly JobService $jobs,
        private readonly WorkflowStartRules $rules,
    ) {
    }

    public function start(Request $request): JsonResponse
    {
        $envelope = $request->attributes->get('intelligence.envelope');
        $tenant = $request->attributes->get('intelligence.tenant');
        $principal = $request->attributes->get('intelligence.principal');
        $call = (array) $request->attributes->get('intelligence.call', []);

        if (! $envelope instanceof Envelope || ! is_int($tenant) || ! $principal instanceof Principal || ! is_string($call['product'] ?? null)) {
            throw GatewayException::internal();
        }

        $scope = EngineScope::from($request, $tenant);
        StaffOnly::assert($envelope, $scope, 'Workflows');

        $start = $this->rules->parse($envelope->input);
        $key = $this->rules->idempotencyKey($request->header('Idempotency-Key'));

        $outcome = $this->jobs->start($start, $envelope, $scope, $tenant, $call['product'], $key);

        $response = GatewayResponder::success(
            $outcome['created'] ? 'Job accepted.' : 'Job already started for this Idempotency-Key.',
            $outcome['job'],
            $envelope->traceId,
            202
        );
        $response->headers->set('Location', '/' . trim((string) config('intelligence.route_prefix', 'api/intelligence/v1'), '/') . '/jobs/' . $outcome['job']['job_id']);
        if (! $outcome['created']) {
            $response->headers->set('Idempotent-Replay', 'true');
        }

        return $response;
    }
}
