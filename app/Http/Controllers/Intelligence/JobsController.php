<?php

namespace App\Http\Controllers\Intelligence;

use App\Domain\Intelligence\Auth\Principal;
use App\Domain\Intelligence\Gateway\EngineScope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Gateway\StaffOnly;
use App\Domain\Intelligence\Jobs\ApprovalDecisionRules;
use App\Domain\Intelligence\Jobs\JobService;
use App\Http\Controllers\Controller;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /v1/jobs/{job_id}, POST /v1/jobs/{job_id}/cancel, POST /v1/jobs/{job_id}/approval
 *
 * None of these takes the request envelope: the token says who and which tenant, and the job id says which job. A job
 * is found by id AND the caller's tenant AND product, so another school's job, another product's job and an id that
 * never existed all answer the same 404.
 */
final class JobsController extends Controller
{
    public function __construct(
        private readonly JobService $jobs,
        private readonly ApprovalDecisionRules $decisions,
    ) {
    }

    public function show(Request $request, string $jobId): JsonResponse
    {
        [$tenant, $product, $scope] = $this->caller($request);

        return GatewayResponder::success('Job loaded.', $this->jobs->show($jobId, $tenant, $product, $scope), $this->traceId($request));
    }

    public function cancel(Request $request, string $jobId): JsonResponse
    {
        [$tenant, $product, $scope] = $this->caller($request);

        return GatewayResponder::success('Cancel requested.', $this->jobs->cancel($jobId, $tenant, $product, $scope), $this->traceId($request));
    }

    public function approval(Request $request, string $jobId): JsonResponse
    {
        [$tenant, $product, $scope] = $this->caller($request);

        $principal = $request->attributes->get('intelligence.principal');
        if (! $principal instanceof Principal) {
            throw GatewayException::internal();
        }

        $body = $request->json()->all();
        $decision = $this->decisions->parse($body);

        $job = $this->jobs->decide(
            $jobId,
            $tenant,
            $product,
            $decision['approval_id'],
            $decision['decision'],
            $decision['comment'],
            $scope,
            $principal->isService(),
        );

        return GatewayResponder::success('Decision recorded.', $job, $this->traceId($request));
    }

    /**
     * @return array{0: int, 1: string, 2: McpRequestContext}
     */
    private function caller(Request $request): array
    {
        $tenant = $request->attributes->get('intelligence.tenant');
        $call = (array) $request->attributes->get('intelligence.call', []);

        if (! is_int($tenant) || ! is_string($call['product'] ?? null)) {
            throw GatewayException::internal();
        }

        $scope = EngineScope::from($request, $tenant);
        StaffOnly::assert(null, $scope, 'Jobs');

        return [$tenant, $call['product'], $scope];
    }

    private function traceId(Request $request): string
    {
        return (string) $request->attributes->get('intelligence.trace_id');
    }
}
