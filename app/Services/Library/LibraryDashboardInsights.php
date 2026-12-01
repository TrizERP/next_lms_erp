<?php

namespace App\Services\Library;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What the Library dashboard says: what needs the librarian first, how borrowing is going, how late the overdue books are, and
 * which titles are read most.
 *
 * Aggregates over the circulation register for the school and academic year, the same register the dashboard's figures and the
 * assistant's `library.circulation` tool read, so a number here is the number the chat gives. The ranking is rules over those
 * figures; no model writes it, and an item is only there because a figure puts it there.
 *
 * "Not yet returned" is `return_date IS NULL OR return_date LIKE '0000-00%'`: this legacy table stores an unreturned copy as
 * either a NULL or a zero-date string (the rule LibraryReportController::bookIssueDueReport uses).
 */
class LibraryDashboardInsights
{
    private const NOT_RETURNED = "(c.return_date IS NULL OR c.return_date LIKE '0000-00%')";

    private const TOP_TITLES = 10;

    private const OVERDUE_ROWS = 10;

    /** @return array<string, mixed> */
    public function build(string $tenant, string $syear, ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        try {
            if (! Schema::hasTable('library_book_circulations') || ! Schema::hasTable('library_books')) {
                return ['available' => false, 'reason' => 'This school has no library register.'];
            }

            $loans = fn () => DB::table('library_book_circulations as c')->where('c.sub_institute_id', $tenant)->where('c.syear', $syear);
            $notReturned = self::NOT_RETURNED;
            $weekEnd = date('Y-m-d', strtotime($today.' +7 days'));
            $from30 = date('Y-m-d', strtotime($today.' -29 days'));
            $from60 = date('Y-m-d', strtotime($today.' -59 days'));

            $totals = $loans()->selectRaw(
                "COUNT(*) as loans,
                 COUNT(DISTINCT c.student_id) as borrowers,
                 SUM(CASE WHEN {$notReturned} THEN 1 ELSE 0 END) as on_loan,
                 SUM(CASE WHEN {$notReturned} AND DATE(c.due_date) < ? THEN 1 ELSE 0 END) as overdue,
                 SUM(CASE WHEN {$notReturned} AND DATE(c.due_date) >= ? AND DATE(c.due_date) <= ? THEN 1 ELSE 0 END) as due_week,
                 MAX(CASE WHEN {$notReturned} AND DATE(c.due_date) < ? THEN DATEDIFF(?, DATE(c.due_date)) END) as longest_late,
                 SUM(CASE WHEN {$notReturned} AND DATE(c.due_date) < ? AND DATEDIFF(?, DATE(c.due_date)) <= 7 THEN 1 ELSE 0 END) as late_1_7,
                 SUM(CASE WHEN {$notReturned} AND DATEDIFF(?, DATE(c.due_date)) BETWEEN 8 AND 30 THEN 1 ELSE 0 END) as late_8_30,
                 SUM(CASE WHEN {$notReturned} AND DATEDIFF(?, DATE(c.due_date)) BETWEEN 31 AND 60 THEN 1 ELSE 0 END) as late_31_60,
                 SUM(CASE WHEN {$notReturned} AND DATEDIFF(?, DATE(c.due_date)) > 60 THEN 1 ELSE 0 END) as late_61_plus,
                 SUM(CASE WHEN DATE(c.issued_date) >= ? AND DATE(c.issued_date) <= ? THEN 1 ELSE 0 END) as issued_30,
                 SUM(CASE WHEN DATE(c.issued_date) >= ? AND DATE(c.issued_date) < ? THEN 1 ELSE 0 END) as issued_prev_30,
                 SUM(CASE WHEN c.return_date NOT LIKE '0000-00%' AND DATE(c.return_date) >= ? AND DATE(c.return_date) <= ? THEN 1 ELSE 0 END) as returned_30",
                [$today, $today, $weekEnd, $today, $today, $today, $today, $today, $today, $today, $from30, $today, $from60, $from30, $from30, $today]
            )->first();

            // Six months, so the chart has something to show whenever in the year it is opened.
            $from6m = date('Y-m-01', strtotime($today.' -5 months'));

            $issuedByMonth = $loans()->whereRaw('DATE(c.issued_date) >= ? AND DATE(c.issued_date) <= ?', [$from6m, $today])
                ->selectRaw("DATE_FORMAT(c.issued_date, '%Y-%m') as m, COUNT(*) as n")->groupBy(DB::raw("DATE_FORMAT(c.issued_date, '%Y-%m')"))->pluck('n', 'm')->all();

            $returnedByMonth = $loans()->whereRaw("c.return_date NOT LIKE '0000-00%' AND DATE(c.return_date) >= ? AND DATE(c.return_date) <= ?", [$from6m, $today])
                ->selectRaw("DATE_FORMAT(c.return_date, '%Y-%m') as m, COUNT(*) as n")->groupBy(DB::raw("DATE_FORMAT(c.return_date, '%Y-%m')"))->pluck('n', 'm')->all();

            $top = $loans()->join('library_books as lb', 'lb.id', '=', 'c.book_id')
                ->selectRaw('lb.id as book_id, lb.title, COUNT(*) as issues')
                ->groupBy('lb.id', 'lb.title')
                ->orderByDesc('issues')->orderBy('lb.title')->limit(self::TOP_TITLES)->get();

            $overdueRows = $loans()->join('library_books as lb', 'lb.id', '=', 'c.book_id')
                ->leftJoin('tblstudent as s', 's.id', '=', 'c.student_id')
                ->whereRaw("{$notReturned} AND DATE(c.due_date) < ?", [$today])
                ->selectRaw("c.id, lb.title as book_title, CONCAT_WS(' ', s.first_name, s.last_name) as student_name, DATE(c.due_date) as due_on, DATEDIFF(?, DATE(c.due_date)) as days_late", [$today])
                ->orderByDesc('days_late')->limit(self::OVERDUE_ROWS)->get();

            $copies = (int) DB::table('library_items')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->count();
            $titles = (int) DB::table('library_books')->where('sub_institute_id', $tenant)->count();
        } catch (Throwable $exception) {
            report($exception);

            return ['available' => false, 'reason' => 'The library register could not be read just now. This is not a finding that nothing is overdue.'];
        }

        $kpis = [
            'titles' => $titles,
            'copies' => $copies,
            'loans' => (int) $totals->loans,
            'borrowers' => (int) $totals->borrowers,
            'on_loan' => (int) $totals->on_loan,
            'overdue' => (int) $totals->overdue,
            'due_week' => (int) $totals->due_week,
            'longest_late' => $totals->longest_late === null ? null : (int) $totals->longest_late,
            'issued_30' => (int) $totals->issued_30,
            'issued_prev_30' => (int) $totals->issued_prev_30,
            'returned_30' => (int) $totals->returned_30,
        ];

        return [
            'available' => true,
            'syear' => $syear,
            'kpis' => $kpis,
            'ageing' => self::ageing($totals),
            'series' => self::series($issuedByMonth, $returnedByMonth, $today),
            'top_titles' => $top->map(static fn ($r) => ['book_id' => (int) $r->book_id, 'title' => (string) $r->title, 'issues' => (int) $r->issues])->all(),
            'overdue_books' => $overdueRows->map(static fn ($r) => ['id' => (int) $r->id, 'title' => (string) $r->book_title, 'student' => trim((string) $r->student_name), 'due_on' => (string) $r->due_on, 'days_late' => (int) $r->days_late])->all(),
            'attention' => self::attention($kpis),
        ];
    }

    /**
     * How old the overdue books are, in the bands a librarian chases by.
     *
     * @return array<int, array{label: string, count: int}>
     */
    public static function ageing(object|array $t): array
    {
        $t = (array) $t;

        return [
            ['label' => '1–7 days late', 'count' => (int) ($t['late_1_7'] ?? 0)],
            ['label' => '8–30 days', 'count' => (int) ($t['late_8_30'] ?? 0)],
            ['label' => '31–60 days', 'count' => (int) ($t['late_31_60'] ?? 0)],
            ['label' => 'Over 60 days', 'count' => (int) ($t['late_61_plus'] ?? 0)],
        ];
    }

    /**
     * Issues and returns for each of the last six months, with a quiet month present as zero so the chart keeps its shape.
     *
     * @param array<string, int|string> $issued   Y-m => count
     * @param array<string, int|string> $returned Y-m => count
     * @return array<int, array{month: string, label: string, issued: int, returned: int}>
     */
    public static function series(array $issued, array $returned, string $today): array
    {
        $months = [];

        for ($i = 5; $i >= 0; $i--) {
            $first = strtotime(date('Y-m-01', strtotime($today)).' -'.$i.' months');
            $key = date('Y-m', $first);
            $months[] = ['month' => $key, 'label' => date('M Y', $first), 'issued' => (int) ($issued[$key] ?? 0), 'returned' => (int) ($returned[$key] ?? 0)];
        }

        return $months;
    }

    /**
     * What to do first, ranked. Each says what the figures show, why it matters and the step to take.
     *
     * @param array<string, mixed> $k
     * @return array<int, array{title: string, detail: string, do: string, tone: string, score: int, figure: string, figure_label: string}>
     */
    public static function attention(array $k): array
    {
        $items = [];
        $overdue = (int) ($k['overdue'] ?? 0);
        $onLoan = (int) ($k['on_loan'] ?? 0);
        $longest = $k['longest_late'] ?? null;

        if ($overdue > 0) {
            $share = $onLoan > 0 ? $overdue / $onLoan * 100 : 0;
            $items[] = [
                'title' => $overdue === 1 ? '1 book is overdue' : $overdue.' books are overdue',
                'detail' => sprintf(
                    '%s of the %d on loan %s past due%s.',
                    $overdue === $onLoan ? 'All' : $overdue,
                    $onLoan,
                    $overdue === 1 && $overdue !== $onLoan ? 'is' : 'are',
                    $longest !== null ? ', the longest by '.$longest.' days' : ''
                ),
                'do' => 'Chase the longest-overdue books first.',
                'tone' => ($longest !== null && $longest >= 30) || $share >= 50 ? 'danger' : 'warning',
                'score' => (int) min(95, 60 + ($longest ?? 0) / 3 + $share / 10),
                'figure' => (string) $overdue,
                'figure_label' => 'books overdue',
            ];
        }

        $dueWeek = (int) ($k['due_week'] ?? 0);

        if ($dueWeek > 0) {
            $items[] = [
                'title' => $dueWeek === 1 ? '1 book falls due in the next 7 days' : $dueWeek.' books fall due in the next 7 days',
                'detail' => 'A reminder before the due date is the cheapest way to stop them becoming overdue.',
                'do' => 'Remind those borrowers before the due date.',
                'tone' => 'neutral',
                'score' => 55,
                'figure' => (string) $dueWeek,
                'figure_label' => 'due this week',
            ];
        }

        $issued = (int) ($k['issued_30'] ?? 0);
        $before = (int) ($k['issued_prev_30'] ?? 0);

        if ($before >= 10 && $issued < $before * 0.5) {
            $items[] = [
                'title' => $issued === 0 ? 'No book was issued in the last 30 days' : 'Borrowing has fallen by more than half',
                'detail' => sprintf('%d books were issued in the last 30 days, against %d in the 30 days before.', $issued, $before),
                'do' => 'Find out why: is the counter open, are the shelves current, are classes sent to the library?',
                'tone' => 'warning',
                'score' => 65,
                'figure' => (string) $issued,
                'figure_label' => 'issued in 30 days',
            ];
        }

        usort($items, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($items, 0, 4);
    }
}
