<?php

namespace App\Http\Controllers\Intelligence;

use App\Domain\Intelligence\Gateway\EngineScope;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Gateway\StaffOnly;
use App\Domain\Intelligence\Recommend\RecommendAdapterRegistry;
use App\Domain\Intelligence\Recommend\RecommendationShaper;
use App\Domain\Intelligence\Recommend\RecommendInputRules;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * POST /v1/recommend
 *
 * Answers "what is the best next action?" for a product module by calling the SAME governed next-best-action
 * resolver that module's own screen calls (one adapter per module, see RecommendAdapterRegistry). The gateway
 * ranks nothing, drafts nothing and calls no AI provider: it reads recommendations and cases that already passed
 * governance, and reshapes them.
 *
 * Approving or rejecting a recommendation stays in the existing approval queue; a pick that needs a person is
 * returned with requires_approval = true and nothing here can bypass that.
 */
final class RecommendController extends Controller
{
    public function __construct(
        private readonly RecommendAdapterRegistry $adapters,
        private readonly RecommendInputRules $rules,
    ) {
    }

    public function recommend(Request $request): JsonResponse
    {
        $envelope = $request->attributes->get('intelligence.envelope');
        $tenant = $request->attributes->get('intelligence.tenant');

        if (! $envelope instanceof Envelope || ! is_int($tenant)) {
            throw GatewayException::internal();
        }

        // The scope the resolvers read must be the tenant the gateway authorised, never any other.
        $scope = EngineScope::from($request, $tenant);

        // These pages rank named students' risks, so they are never served to a student, whether the token or the
        // calling product says the end user is one. Mirrors RequiresFeesStaffAccess, applied to every module here.
        StaffOnly::assert($envelope, $scope, 'Recommendations');

        if ($envelope->taskType !== RecommendAdapterRegistry::TASK_NEXT_BEST_ACTION) {
            throw GatewayException::validationFailed(['task_type' => ['task_type must be "' . RecommendAdapterRegistry::TASK_NEXT_BEST_ACTION . '".']]);
        }

        if ($envelope->options['async']) {
            throw GatewayException::validationFailed(['options.async' => ['Asynchronous recommendations are not available. This call answers immediately.']]);
        }

        $adapter = $this->adapters->find($envelope->module);
        if ($adapter === null) {
            throw GatewayException::validationFailed(['module' => [
                'No recommendations are available for module "' . $envelope->module . '". Available: ' . implode(', ', $this->adapters->modules()) . '.',
            ]]);
        }

        $input = $this->rules->parse($envelope->input, $adapter);

        $startedAt = microtime(true);
        try {
            $resolved = $adapter->topPick($input, $scope);
        } catch (AuthorizationException $exception) {
            throw GatewayException::forbidden($exception->getMessage());
        } catch (GatewayException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // The cause goes to the log; the caller gets a safe message and the trace id to quote.
            report($exception);

            throw GatewayException::engineUnavailable();
        }

        $data = RecommendationShaper::shape($resolved, (bool) $envelope->options['include_sources']);
        $data['usage'] = ['latency_ms' => (int) round((microtime(true) - $startedAt) * 1000)];

        return GatewayResponder::success('Recommendations loaded.', $data, $envelope->traceId);
    }
}
