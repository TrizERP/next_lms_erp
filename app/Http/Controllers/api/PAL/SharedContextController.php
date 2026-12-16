<?php

namespace App\Http\Controllers\api\PAL;

use App\Domain\SharedContext\ContextAssembler;
use App\Domain\SharedContext\Rejected;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/pal/shared-context/{entityType?}/{entityId?}
 *
 * K-12's endpoint for the shared Context Object (Gate 3+ of the Shared
 * Context Graph initiative -- see docs/context-graph/CONTEXT_LAYER_DESIGN.md
 * §5/§8). Thin wiring only: builds `$scope` from the already-verified
 * `pal_auth` request attribute (never raw request input) plus the route's
 * entity params, calls ContextAssembler::assemble(), and maps the result
 * onto the same success/fail JSON envelope ContextGraphController already
 * uses.
 *
 * Both route segments are optional (see routes/pal_api.php) so that
 * "entity_type without entity_id" (ambiguous_scope) and "no entity at all"
 * (a valid sparse ContextObject) are both reachable through the real HTTP
 * contract, not only by calling the assembler directly.
 *
 * PalApiAuth's own learner-scoping (`resolveTargetLearner()`) only fires for
 * a `{learnerId}`/`learner_id`/`sessionId`-shaped request, which this route
 * is not -- so, same as CourseContextController/AssessmentContextController,
 * the real authorization check happens one layer in (ContextAssembler::
 * assemble(), not here).
 */
class SharedContextController extends Controller
{
    public function __construct(private readonly ContextAssembler $assembler)
    {
    }

    public function show(Request $request, ?string $entityType = null, ?string $entityId = null): JsonResponse
    {
        $auth = $this->auth($request);

        $scope = [
            'tenant_id' => isset($auth['sub_institute_id']) ? (int) $auth['sub_institute_id'] : 0,
            'user_id' => (int) ($auth['user_id'] ?? 0),
            'role' => $auth['role'] ?? 'staff',
            'is_admin' => $auth['is_admin'] ?? 0,
            'is_student' => $auth['is_student'] ?? false,
            'user_profile_id' => $auth['user_profile_id'] ?? null,
            'client_id' => $auth['client_id'] ?? null,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'task_id' => $request->filled('task_id') ? $request->input('task_id') : null,
        ];

        $hints = [
            'intent_hint' => $request->filled('intent_hint') ? (string) $request->input('intent_hint') : null,
            'session_id' => $request->filled('session_id') ? (string) $request->input('session_id') : null,
        ];

        $result = $this->assembler->assemble($scope, $hints);

        if ($result instanceof Rejected) {
            return $this->fail($this->messageFor($result->reason), $this->statusFor($result->reason), $result->reason);
        }

        return $this->ok($result->toArray());
    }

    private function statusFor(string $reason): int
    {
        return match ($reason) {
            Rejected::UNAUTHORIZED => 403,
            Rejected::NOT_FOUND => 404,
            default => 422, // ambiguous_scope
        };
    }

    private function messageFor(string $reason): string
    {
        return match ($reason) {
            Rejected::UNAUTHORIZED => 'You are not authorized to view this context.',
            Rejected::NOT_FOUND => 'The requested entity could not be resolved.',
            default => 'entity_type and entity_id must both be given, or neither.',
        };
    }

    private function auth(Request $request): array
    {
        $auth = $request->attributes->get('pal_auth');

        return is_array($auth) ? $auth : [];
    }

    private function ok($data, string $message = 'Success'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422, ?string $reason = null): JsonResponse
    {
        $payload = ['success' => false, 'message' => $message];

        if ($reason !== null) {
            $payload['reason'] = $reason;
        }

        return response()->json($payload, $status);
    }
}
