<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Graph\Enrichment\QuarantineRepository;
use App\Domain\Graph\Enrichment\QuarantineReviewService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

final class GraphQuarantineController extends Controller
{
    public function __construct(
        private readonly QuarantineRepository $repository,
        private readonly QuarantineReviewService $reviewService,
    ) {}

    public function index(string $tenantId): JsonResponse
    {
        return response()->json([
            'data' => $this->repository->listPending($tenantId),
        ]);
    }

    public function show(string $tenantId, string $id): JsonResponse
    {
        $record = $this->repository->findForTenant($tenantId, $id);
        if ($record === null) {
            return response()->json(['message' => 'Quarantine record not found.'], 404);
        }

        return response()->json(['data' => $record]);
    }

    public function approve(Request $request, string $tenantId, string $id): JsonResponse
    {
        $validated = $request->validate([
            'target_entity_id' => ['required', 'string', 'max:128'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        try {
            $updated = $this->reviewService->approve(
                tenantId: $tenantId,
                quarantineId: $id,
                reviewerId: (string) $user->getAuthIdentifier(),
                explicitTargetEntityId: (string) $validated['target_entity_id'],
                isAuthorized: true,
                notes: $validated['notes'] ?? null,
            );

            return response()->json(['data' => $updated]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function reject(Request $request, string $tenantId, string $id): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        try {
            $updated = $this->reviewService->reject(
                tenantId: $tenantId,
                quarantineId: $id,
                reviewerId: (string) $user->getAuthIdentifier(),
                isAuthorized: true,
                notes: $validated['notes'] ?? null,
            );

            return response()->json(['data' => $updated]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
