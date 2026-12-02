<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Services\Dashboards\AttentionLinks;
use App\Services\Dashboards\CallerRole;
use App\Services\Dashboards\DashboardIntelligence;
use App\Services\Dashboards\ModuleDashboardService;
use App\Services\Dashboards\ModuleRoleLens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The dashboard a module opens on when it is chosen in the main menu: a few figures, what needs attention, and a list worth
 * opening, from that module's own read tools.
 *
 * Who is asking, and for which school and year, come from the login (the JWT hydrated into the session), never from the
 * request; the only thing the request chooses is which module, and that must be one the service knows. Staff only. The role is
 * worked out from the login too, and decides what the dashboard shows (see ModuleRoleLens).
 */
class ModuleDashboardApiController extends Controller
{
    public function summary(Request $request, ModuleDashboardService $dashboards): JsonResponse
    {
        $slug = strtolower(trim((string) $request->input('module', '')));

        if (! $dashboards->has($slug)) {
            return response()->json(['status' => '0', 'message' => 'There is no dashboard for that module.'], 404);
        }

        $caller = CallerRole::fromSession();

        if ($caller === null) {
            return response()->json(['status' => '0', 'message' => 'Sign in as staff with a school selected to see this dashboard.'], 403);
        }

        $summary = $dashboards->summary($caller['context'], $slug, $caller['role']);
        $lens = ModuleRoleLens::lens($slug, $caller['role']);

        if (is_array($summary['attention'] ?? null)) {
            $summary['attention'] = AttentionLinks::apply($slug, $summary['attention'], $lens);
        }

        $summary['intelligence'] = DashboardIntelligence::for($slug, $caller['context']->selectedInstituteId, $caller['context']->academicYear, $lens, is_array($summary['kpis'] ?? null) ? $summary['kpis'] : []);

        return response()->json(['status' => '1', 'message' => 'Success'] + $summary);
    }
}
