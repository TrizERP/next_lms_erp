<?php

namespace App\Console\Commands\Brain;

use App\Brain\Intelligence\IntelligencePipeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-runs the Brain intelligence loop against the live vivek_erp data.
 *
 * This is the "data refresh" mechanism: LMS rows change continuously, and a
 * signal raised last night is only true until someone assigns the department
 * head it complained about. The pipeline is idempotent, so this is safe to
 * schedule as often as the institute wants its intelligence to be current.
 *
 *   php artisan brain:intelligence            # every institute with staff
 *   php artisan brain:intelligence --tenant=1 # one institute
 *   php artisan brain:intelligence --active   # only institutes the Brain already tracks (the nightly run)
 *   php artisan brain:intelligence --tenant=1 --year=2022
 *
 * THE ACADEMIC YEAR MATTERS. A signal's identity includes its year (SignalWriter), so a run with no year writes a second, year-less
 * copy of every finding next to the ones the screens already show. The year is therefore always resolved: --year, else the
 * latest year that institute already has signals for, else its latest academic year.
 */
class RunIntelligence extends Command
{
    protected $signature = 'brain:intelligence
        {--tenant= : sub_institute_id to run for; omit to run every institute that has staff}
        {--year= : academic year (syear) to run for; omit to use the latest year known for the institute}
        {--active : only institutes that already have Brain signals (what the nightly schedule runs)}';

    protected $description = 'Run the Enterprise Brain intelligence loop over the live LMS data';

    public function handle(): int
    {
        $tenants = $this->option('tenant')
            ? [(string) $this->option('tenant')]
            : DB::table('tbluser')->whereNotNull('sub_institute_id')
                ->distinct()->orderBy('sub_institute_id')->pluck('sub_institute_id')
                ->map(fn ($id) => (string) $id)->all();

        if ($this->option('active')) {
            $tracked = DB::table('hpbrain_signals')->distinct()->pluck('tenant_id')->map(fn ($id) => (string) $id)->all();
            $tenants = array_values(array_intersect($tenants, $tracked));
        }

        if ($tenants === []) {
            $this->warn('No institutes found.');

            return self::SUCCESS;
        }

        foreach ($tenants as $tenantId) {
            $year = $this->yearFor($tenantId);
            $this->info("── institute {$tenantId}, academic year ".($year ?? 'not known'));

            if ($year === null) {
                $this->warn('   skipped: no academic year to run for (pass --year).');

                continue;
            }

            $result = (new IntelligencePipeline($tenantId, $year))->run();

            $this->line(sprintf(
                '   rules evaluated %d · signals created %d · refreshed %d',
                $result['rules']['evaluated'],
                $result['rules']['signalsCreated'],
                $result['rules']['signalsRefreshed'],
            ));
            $this->line(sprintf(
                '   cases %d · hypotheses %d · reasoning steps %d · recommendations %d · undetermined %d',
                $result['reasoning']['cases'],
                $result['reasoning']['hypotheses'],
                $result['reasoning']['steps'],
                $result['reasoning']['recommendations'],
                $result['reasoning']['undetermined'],
            ));
            $this->line(sprintf(
                '   knowledge assets written %d · updated %d · %dms',
                $result['knowledge']['written'],
                $result['knowledge']['updated'],
                $result['elapsedMs'],
            ));

            foreach ($result['rules']['outcomes'] as $outcome) {
                if (! empty($outcome['error'])) {
                    $this->error(sprintf('   ! %s: %s', $outcome['rule'], $outcome['error']));
                }
            }
        }

        return self::SUCCESS;
    }

    /** The year to run for: --year, else the latest year this institute already has signals for, else its latest academic year. */
    private function yearFor(string $tenantId): ?string
    {
        if ($this->option('year')) {
            return (string) $this->option('year');
        }

        $year = DB::table('hpbrain_signals')->where('tenant_id', $tenantId)->whereNotNull('syear')->max('syear')
            ?? DB::table('academic_year')->where('sub_institute_id', $tenantId)->max('syear');

        return $year === null ? null : (string) $year;
    }
}
