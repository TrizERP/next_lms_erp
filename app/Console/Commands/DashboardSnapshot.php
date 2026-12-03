<?php

namespace App\Console\Commands;

use App\Services\Admissions\AdmissionsDashboardInsights;
use App\Services\Dashboards\DashboardSnapshots;
use App\Services\Dashboards\ModuleDashboards;
use App\Services\Dashboards\ModuleDashboardService;
use App\Services\Fees\FeesDashboardInsights;
use App\Services\Library\LibraryDashboardInsights;
use App\Services\Mcp\McpRequestContext;
use App\Services\Students\StudentsDashboardInsights;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Records today's dashboard figures, so a dashboard can say how a figure has moved since the day before.
 *
 * The same figures are recorded whenever a school-wide dashboard is opened; this makes sure a day is on file even when nobody
 * opened one, which is what "vs yesterday" needs. It reads each dashboard the way an administrator would (the school-wide view),
 * and only figures that are plain numbers are kept (see DashboardSnapshots).
 *
 *   php artisan dashboards:snapshot             # schools the Brain tracks, or that already have snapshots
 *   php artisan dashboards:snapshot --tenant=1 --year=2022
 */
class DashboardSnapshot extends Command
{
    protected $signature = 'dashboards:snapshot
        {--tenant= : sub_institute_id to record for; omit for every school the Brain tracks or that already has snapshots}
        {--year= : academic year; omit to use the latest year known for the school}';

    protected $description = "Record today's dashboard figures for the day-on-day comparison";

    public function handle(ModuleDashboardService $dashboards): int
    {
        $today = date('Y-m-d');
        $tenants = $this->option('tenant')
            ? [(int) $this->option('tenant')]
            : array_values(array_unique(array_map('intval', array_merge(
                DB::table('hpbrain_signals')->distinct()->pluck('tenant_id')->all(),
                DB::table('dashboard_kpi_snapshots')->distinct()->pluck('sub_institute_id')->all(),
            ))));

        foreach ($tenants as $tenant) {
            $year = $this->option('year') !== null ? (int) $this->option('year') : $this->yearFor($tenant);
            $admin = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('user_profile_id', 1)->orderBy('id')->first(['id', 'user_profile_id']);

            if ($year === null || $admin === null) {
                $this->warn("institute {$tenant}: skipped (".($year === null ? 'no academic year' : 'no administrator').').');

                continue;
            }

            $context = new McpRequestContext(
                userId: (int) $admin->id, role: 'admin', selectedInstituteId: $tenant, allowedInstituteIds: [$tenant],
                userProfileId: (int) $admin->user_profile_id, clientId: null, academicYear: $year, termId: null, isAdmin: true, isStudent: false,
            );

            $kept = 0;

            foreach ([
                'fees' => app(FeesDashboardInsights::class),
                'library' => app(LibraryDashboardInsights::class),
                'admissions' => app(AdmissionsDashboardInsights::class),
                'students' => app(StudentsDashboardInsights::class),
            ] as $slug => $insights) {
                $kept += $this->keep($slug, $tenant, $year, $insights->build((string) $tenant, (string) $year)['kpis'] ?? [], $today);
            }

            foreach (array_keys(ModuleDashboards::MODULES) as $slug) {
                $kept += $this->keep($slug, $tenant, $year, $dashboards->summary($context, $slug, 'admin')['kpis'] ?? [], $today);
            }

            $this->info("institute {$tenant}, year {$year}: {$kept} figures recorded for {$today}");
        }

        return self::SUCCESS;
    }

    /** @param array<int|string, mixed> $kpis */
    private function keep(string $slug, int $tenant, int $year, array $kpis, string $today): int
    {
        $metrics = DashboardSnapshots::extract($slug, $kpis);

        if ($metrics !== []) {
            DashboardSnapshots::record($slug, $tenant, $year, $metrics, $today);
        }

        return count($metrics);
    }

    private function yearFor(int $tenant): ?int
    {
        $year = DB::table('dashboard_kpi_snapshots')->where('sub_institute_id', $tenant)->where('syear', '>', 0)->max('syear')
            ?? DB::table('hpbrain_signals')->where('tenant_id', (string) $tenant)->whereNotNull('syear')->max('syear')
            ?? DB::table('academic_year')->where('sub_institute_id', $tenant)->max('syear');

        return $year === null ? null : (int) $year;
    }
}
