<?php

namespace App\Services\Admissions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What the Admissions dashboard says: which families are waiting for a call, how enquiries become registrations, where they come
 * from, and whether enquiries are slowing.
 *
 * Aggregates over the enquiry register for the school and academic year, the same register the existing summary reads. The ranking
 * is rules over those figures; no model writes it, and an item is only there because a figure puts it there.
 *
 * A follow-up is "overdue" only for an enquiry that has not become a registration: once a family has registered, an old follow-up
 * date is history, not work.
 */
class AdmissionsDashboardInsights
{
    private const OVERDUE_ROWS = 8;

    private const SOURCES = 8;

    /** @return array<string, mixed> */
    public function build(string $tenant, string $syear, ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        try {
            if (! Schema::hasTable('admission_enquiry')) {
                return ['available' => false, 'reason' => 'This school has no admission enquiry register.'];
            }

            $enquiries = fn () => DB::table('admission_enquiry as ae')->where('ae.sub_institute_id', $tenant)->where('ae.syear', $syear)->whereNull('ae.deleted_at');
            $notRegistered = static fn ($q) => $q->whereNotExists(static fn ($s) => $s->select(DB::raw(1))->from('admission_registration as ar')->whereColumn('ar.enquiry_id', 'ae.id'));
            $validFollowUp = "ae.followup_date IS NOT NULL AND ae.followup_date NOT LIKE '0000-00%' AND ae.followup_date <> ''";

            $from30 = date('Y-m-d', strtotime($today.' -29 days'));
            $from60 = date('Y-m-d', strtotime($today.' -59 days'));
            $from6m = date('Y-m-01', strtotime($today.' -5 months'));

            $totals = $enquiries()->selectRaw(
                'COUNT(*) as enquiries,
                 SUM(CASE WHEN DATE(ae.created_on) >= ? AND DATE(ae.created_on) <= ? THEN 1 ELSE 0 END) as new_30,
                 SUM(CASE WHEN DATE(ae.created_on) >= ? AND DATE(ae.created_on) < ? THEN 1 ELSE 0 END) as new_prev_30',
                [$from30, $today, $from60, $from30]
            )->first();

            $registrations = (int) DB::table('admission_registration as ar')
                ->join('admission_enquiry as ae', 'ae.id', '=', 'ar.enquiry_id')
                ->where('ae.sub_institute_id', $tenant)->where('ae.syear', $syear)->whereNull('ae.deleted_at')
                ->distinct()->count('ae.id');

            $applications = Schema::hasTable('admission_form')
                ? (int) DB::table('admission_form as af')->join('admission_enquiry as ae', 'ae.enquiry_no', '=', 'af.enquiry_id')
                    ->where('ae.sub_institute_id', $tenant)->where('ae.syear', $syear)->whereNull('ae.deleted_at')->distinct()->count('ae.id')
                : 0;

            $overdue = $notRegistered($enquiries())->whereRaw("{$validFollowUp} AND DATE(ae.followup_date) < ?", [$today])
                ->selectRaw('COUNT(*) as n, MAX(DATEDIFF(?, DATE(ae.followup_date))) as oldest', [$today])->first();

            $noFollowUp = (int) $notRegistered($enquiries())->whereRaw("NOT ({$validFollowUp})")->count();

            $overdueRows = $notRegistered($enquiries())->whereRaw("{$validFollowUp} AND DATE(ae.followup_date) < ?", [$today])
                ->leftJoin('standard as st', static fn ($j) => $j->on('st.id', '=', 'ae.admission_standard')->on('st.sub_institute_id', '=', 'ae.sub_institute_id'))
                ->selectRaw("ae.id, ae.enquiry_no, CONCAT_WS(' ', ae.first_name, ae.last_name) as student_name, COALESCE(st.name, ae.admission_standard) as admission_standard, COALESCE(NULLIF(TRIM(ae.source_of_enquiry), ''), 'Unspecified') as source, DATE(ae.followup_date) as followup_on, DATEDIFF(?, DATE(ae.followup_date)) as days_overdue", [$today])
                ->orderByDesc('days_overdue')->limit(self::OVERDUE_ROWS)->get();

            $byMonth = $enquiries()->whereRaw('DATE(ae.created_on) >= ? AND DATE(ae.created_on) <= ?', [$from6m, $today])
                ->selectRaw("DATE_FORMAT(ae.created_on, '%Y-%m') as m, COUNT(*) as n")->groupBy(DB::raw("DATE_FORMAT(ae.created_on, '%Y-%m')"))->pluck('n', 'm')->all();

            $bySource = $enquiries()->selectRaw("COALESCE(NULLIF(TRIM(ae.source_of_enquiry), ''), 'Unspecified') as label, COUNT(*) as total")
                ->groupBy(DB::raw("COALESCE(NULLIF(TRIM(ae.source_of_enquiry), ''), 'Unspecified')"))->orderByDesc('total')->limit(self::SOURCES)->get();

            $byStandard = $enquiries()->whereNotNull('ae.admission_standard')
                ->leftJoin('standard as st', static fn ($j) => $j->on('st.id', '=', 'ae.admission_standard')->on('st.sub_institute_id', '=', 'ae.sub_institute_id'))
                ->selectRaw('COALESCE(st.name, ae.admission_standard) as label, COUNT(*) as total')
                ->groupBy(DB::raw('COALESCE(st.name, ae.admission_standard)'))->orderByRaw('MIN(COALESCE(st.sort_order, 9999)), label')->get();
        } catch (Throwable $exception) {
            report($exception);

            return ['available' => false, 'reason' => 'The enquiry register could not be read just now. This is not a finding that nobody is waiting.'];
        }

        $kpis = [
            'enquiries' => (int) $totals->enquiries,
            'applications' => $applications,
            'registrations' => $registrations,
            'conversion' => $totals->enquiries > 0 ? round($registrations / $totals->enquiries * 100, 1) : null,
            'overdue_followups' => (int) ($overdue->n ?? 0),
            'oldest_overdue' => ($overdue->oldest ?? null) === null ? null : (int) $overdue->oldest,
            'no_followup' => $noFollowUp,
            'new_30' => (int) $totals->new_30,
            'new_prev_30' => (int) $totals->new_prev_30,
        ];

        return [
            'available' => true,
            'syear' => $syear,
            'kpis' => $kpis,
            'funnel' => self::funnel($kpis),
            'series' => self::series($byMonth, $today),
            'by_source' => $bySource->map(static fn ($r) => ['label' => (string) $r->label, 'total' => (int) $r->total])->all(),
            'by_standard' => $byStandard->map(static fn ($r) => ['label' => (string) $r->label, 'total' => (int) $r->total])->all(),
            'overdue_followups' => $overdueRows->map(static fn ($r) => [
                'id' => (int) $r->id, 'enquiry_no' => (string) $r->enquiry_no, 'student' => trim((string) $r->student_name),
                'standard' => (string) $r->admission_standard, 'source' => (string) $r->source, 'followup_on' => (string) $r->followup_on, 'days_overdue' => (int) $r->days_overdue,
            ])->all(),
            'attention' => self::attention($kpis),
        ];
    }

    /**
     * Enquiry → application → registration, with how many of the one before each step keeps.
     *
     * A school that records no applications (it goes from enquiry to registration) is not shown an "Applications 0" step, which
     * would read as every family dropping out there.
     *
     * @param array<string, mixed> $k
     * @return array<int, array{label: string, count: int, kept: float|null}>
     */
    public static function funnel(array $k): array
    {
        $enquiries = (int) ($k['enquiries'] ?? 0);
        $applications = (int) ($k['applications'] ?? 0);
        $registrations = (int) ($k['registrations'] ?? 0);

        $steps = [['label' => 'Enquiries', 'count' => $enquiries, 'kept' => null]];

        if ($applications > 0) {
            $steps[] = ['label' => 'Applications', 'count' => $applications, 'kept' => $enquiries > 0 ? round($applications / $enquiries * 100, 1) : null];
            $steps[] = ['label' => 'Registrations', 'count' => $registrations, 'kept' => round($registrations / $applications * 100, 1)];

            return $steps;
        }

        $steps[] = ['label' => 'Registrations', 'count' => $registrations, 'kept' => $enquiries > 0 ? round($registrations / $enquiries * 100, 1) : null];

        return $steps;
    }

    /**
     * Enquiries for each of the last six months, a quiet month present as zero.
     *
     * @param array<string, int|string> $byMonth Y-m => count
     * @return array<int, array{month: string, label: string, enquiries: int}>
     */
    public static function series(array $byMonth, string $today): array
    {
        $months = [];

        for ($i = 5; $i >= 0; $i--) {
            $first = strtotime(date('Y-m-01', strtotime($today)).' -'.$i.' months');
            $key = date('Y-m', $first);
            $months[] = ['month' => $key, 'label' => date('M Y', $first), 'enquiries' => (int) ($byMonth[$key] ?? 0)];
        }

        return $months;
    }

    /**
     * What to do first, ranked.
     *
     * @param array<string, mixed> $k
     * @return array<int, array{title: string, detail: string, do: string, tone: string, score: int, figure: string, figure_label: string}>
     */
    public static function attention(array $k): array
    {
        $items = [];
        $overdue = (int) ($k['overdue_followups'] ?? 0);
        $oldest = $k['oldest_overdue'] ?? null;

        if ($overdue > 0) {
            $items[] = [
                'title' => $overdue === 1 ? '1 family is past its follow-up date' : $overdue.' families are past their follow-up date',
                'detail' => sprintf('None of them has registered yet%s. An enquiry not followed up on time usually goes elsewhere.', $oldest !== null ? ', and the oldest is '.$oldest.' days overdue' : ''),
                'do' => 'Call these families, oldest first.',
                'tone' => ($oldest !== null && $oldest >= 14) || $overdue >= 10 ? 'danger' : 'warning',
                'score' => (int) min(95, 62 + min($overdue, 20) + ($oldest ?? 0) / 4),
                'figure' => (string) $overdue,
                'figure_label' => 'follow-ups overdue',
            ];
        }

        $none = (int) ($k['no_followup'] ?? 0);

        if ($none > 0) {
            $items[] = [
                'title' => $none === 1 ? '1 enquiry has no follow-up date' : $none.' enquiries have no follow-up date',
                'detail' => 'With no date set, nobody is due to call them, so they only get a call if someone remembers.',
                'do' => 'Set a follow-up date for each.',
                'tone' => 'warning',
                'score' => 58,
                'figure' => (string) $none,
                'figure_label' => 'with no follow-up date',
            ];
        }

        $enquiries = (int) ($k['enquiries'] ?? 0);
        $registrations = (int) ($k['registrations'] ?? 0);

        if ($enquiries >= 20 && $registrations / $enquiries < 0.10) {
            $rate = round($registrations / $enquiries * 100, 1);
            $items[] = [
                'title' => sprintf('Only %s%% of enquiries have registered', rtrim(rtrim(number_format($rate, 1, '.', ''), '0'), '.')),
                'detail' => sprintf('%d registrations from %d enquiries this year.', $registrations, $enquiries),
                'do' => 'Look at where families drop out, and at the follow-up calls above.',
                'tone' => 'warning',
                'score' => 55,
                'figure' => rtrim(rtrim(number_format($rate, 1, '.', ''), '0'), '.').'%',
                'figure_label' => 'of enquiries registered',
            ];
        }

        $new = (int) ($k['new_30'] ?? 0);
        $before = (int) ($k['new_prev_30'] ?? 0);

        if ($before >= 10 && $new < $before * 0.5) {
            $items[] = [
                'title' => $new === 0 ? 'No new enquiry in the last 30 days' : 'New enquiries have fallen by more than half',
                'detail' => sprintf('%d new enquiries in the last 30 days, against %d in the 30 days before.', $new, $before),
                'do' => 'Check the enquiry form, the phone line and where the school is advertised.',
                'tone' => 'warning',
                'score' => 60,
                'figure' => (string) $new,
                'figure_label' => 'new in 30 days',
            ];
        }

        usort($items, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($items, 0, 4);
    }
}
