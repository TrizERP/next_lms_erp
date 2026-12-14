<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\DevPilot\Work\WorkException;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Throwable;

/**
 * Shared base for the Autonomous Development API (`/autonomous-dev/*`).
 *
 * Every action goes through `guarded()`: the pilot must be switched on, the caller must be an administrator of the
 * institute in their token (never one named in the request), and a refusal from the work services becomes the response
 * it already carries (404, 409, 422...). Anything unexpected is logged and reported as a plain 500.
 */
abstract class AutonomousDevController extends AiController
{
    public function __construct(protected readonly DevPilotPolicy $policy, protected readonly AdministratorCheck $adminCheck)
    {
    }

    /**
     * @param  Closure(McpRequestContext): array{0: string, 1?: mixed, 2?: int}  $work  message, data, HTTP status (200)
     */
    protected function guarded(Request $request, Closure $work): JsonResponse
    {
        try {
            $scope = $this->scope($request);
            if (! $this->policy->enabled()) {
                return $this->failure('Autonomous Development is switched off for this installation.', 409);
            }
            if ($scope->isStudent || ! $this->adminCheck->isAdministrator($scope)) {
                return $this->failure('Autonomous Development is for administrators only.', 403);
            }
            // The development agents accept only the admin role. An administrator whose token names another role (an administrator
            // by profile, role 'staff') passed the check above, so the run carries the admin role; everything else in the scope stays.
            if ($scope->role !== 'admin') {
                $scope = new McpRequestContext($scope->userId, 'admin', $scope->selectedInstituteId, $scope->allowedInstituteIds, $scope->userProfileId, $scope->clientId, $scope->academicYear, $scope->termId, $scope->isAdmin, $scope->isStudent, $scope->isPlatformAdmin);
            }
            // Agents can run for minutes; the workflow bounds itself with ai.dev_pilot.run_timeout.
            @set_time_limit($this->policy->runTimeout() + 120);

            $out = $work($scope);

            return $this->success($out[0], $out[1] ?? null, $out[2] ?? 200);
        } catch (WorkException $e) {
            return $this->failure($e->getMessage(), $e->status);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** @return array{items: array<int, mixed>, meta: array<string, int>} */
    protected function page(LengthAwarePaginator $page): array
    {
        return [
            'items' => $page->items(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ];
    }

    /** @return array{0: int, 1: int} page, per page */
    protected function paging(Request $request): array
    {
        $v = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return [(int) ($v['page'] ?? 1), (int) ($v['per_page'] ?? 20)];
    }

    protected function id(string $value): int
    {
        return (int) $value;
    }
}
