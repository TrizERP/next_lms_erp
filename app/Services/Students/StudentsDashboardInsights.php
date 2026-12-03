<?php

namespace App\Services\Students;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What the Students dashboard says: how many students the school has and where, who has left and why, and which classes stand out.
 *
 * Aggregates over the enrolment register for the school and academic year, the register the existing summary reads. An active
 * student is an enrolment with no end date. The ranking is rules over those figures; no model writes it.
 */
class StudentsDashboardInsights
{
    private const RECENT_ROWS = 8;

    /** @return array<string, mixed> */
    public function build(string $tenant, string $syear, ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        try {
            if (! Schema::hasTable('tblstudent_enrollment')) {
                return ['available' => false, 'reason' => 'This school has no enrolment register.'];
            }

            $active = fn () => DB::table('tblstudent_enrollment as se')->join('tblstudent as ts', 'ts.id', '=', 'se.student_id')
                ->where('se.sub_institute_id', $tenant)->where('se.syear', $syear)->whereNull('se.end_date');
            $left = fn () => DB::table('tblstudent_enrollment as se')->where('se.sub_institute_id', $tenant)->where('se.syear', $syear)->whereNotNull('se.end_date');
            $from6m = date('Y-m-01', strtotime($today.' -5 months'));

            $students = (int) $active()->count();
            $leftCount = (int) $left()->count();

            $classes = $active()->join('standard as s', 's.id', '=', 'se.standard_id')
                ->selectRaw('s.id as standard_id, s.name as label, COUNT(se.student_id) as total')
                ->groupBy('s.id', 's.name', 's.sort_order')->orderBy('s.sort_order')->get();

            $gender = $active()->selectRaw("COALESCE(NULLIF(TRIM(ts.gender), ''), 'Unspecified') as label, COUNT(*) as total")
                ->groupBy(DB::raw("COALESCE(NULLIF(TRIM(ts.gender), ''), 'Unspecified')"))->orderByDesc('total')->get();

            $reasons = $left()->selectRaw("COALESCE(NULLIF(TRIM(se.drop_remarks), ''), 'No reason recorded') as label, COUNT(*) as total")
                ->groupBy(DB::raw("COALESCE(NULLIF(TRIM(se.drop_remarks), ''), 'No reason recorded')"))->orderByDesc('total')->limit(8)->get();

            $byMonth = $active()->whereRaw('DATE(se.created_on) >= ? AND DATE(se.created_on) <= ?', [$from6m, $today])
                ->selectRaw("DATE_FORMAT(se.created_on, '%Y-%m') as m, COUNT(*) as n")->groupBy(DB::raw("DATE_FORMAT(se.created_on, '%Y-%m')"))->pluck('n', 'm')->all();

            $recent = $active()->join('standard as s', 's.id', '=', 'se.standard_id')->leftJoin('division as d', 'd.id', '=', 'se.section_id')
                ->selectRaw("se.student_id, CONCAT_WS(' ', ts.first_name, ts.last_name) as student_name, s.name as standard_name, d.name as division_name, DATE(se.created_on) as enrolled_on")
                ->orderByDesc('se.created_on')->limit(self::RECENT_ROWS)->get();
        } catch (Throwable $exception) {
            report($exception);

            return ['available' => false, 'reason' => 'The enrolment register could not be read just now.'];
        }

        $classRows = $classes->map(static fn ($r) => ['standard_id' => (int) $r->standard_id, 'label' => (string) $r->label, 'total' => (int) $r->total])->all();
        $reasonRows = $reasons->map(static fn ($r) => ['label' => (string) $r->label, 'total' => (int) $r->total])->all();
        $genderRows = self::genderMix($gender->map(static fn ($r) => ['label' => (string) $r->label, 'total' => (int) $r->total])->all());
        $girls = (int) (collect($genderRows)->firstWhere('label', 'Female')['total'] ?? 0);

        $kpis = [
            'students' => $students,
            'left' => $leftCount,
            'classes' => count($classRows),
            'average_class' => count($classRows) > 0 ? round($students / count($classRows), 1) : null,
            'girls' => $girls,
            'new_6m' => array_sum(array_map('intval', $byMonth)),
        ];

        return [
            'available' => true,
            'syear' => $syear,
            'kpis' => $kpis,
            'classes' => $classRows,
            'gender' => $genderRows,
            'reasons' => $reasonRows,
            'series' => self::series($byMonth, $today),
            'recent' => $recent->map(static fn ($r) => ['student_id' => (int) $r->student_id, 'name' => trim((string) $r->student_name), 'class' => trim($r->standard_name.' '.$r->division_name), 'enrolled_on' => (string) $r->enrolled_on])->all(),
            'attention' => self::attention($kpis, $classRows, $reasonRows),
        ];
    }

    /**
     * The same gender written four ways ("M", "Male", "F", "Female") is one group each, so the split is not four slices.
     *
     * @param array<int, array{label: string, total: int}> $rows
     * @return array<int, array{label: string, total: int}>
     */
    public static function genderMix(array $rows): array
    {
        $merged = [];

        foreach ($rows as $row) {
            $key = strtolower(trim($row['label']));
            $label = in_array($key, ['m', 'male', 'boy', 'boys'], true) ? 'Male' : (in_array($key, ['f', 'female', 'girl', 'girls'], true) ? 'Female' : $row['label']);
            $merged[$label] = ($merged[$label] ?? 0) + $row['total'];
        }

        arsort($merged);

        return array_map(static fn (string $label, int $total) => ['label' => $label, 'total' => $total], array_keys($merged), array_values($merged));
    }

    /**
     * New enrolments for each of the last six months, a quiet month present as zero.
     *
     * @param array<string, int|string> $byMonth Y-m => count
     * @return array<int, array{month: string, label: string, enrolments: int}>
     */
    public static function series(array $byMonth, string $today): array
    {
        $months = [];

        for ($i = 5; $i >= 0; $i--) {
            $first = strtotime(date('Y-m-01', strtotime($today)).' -'.$i.' months');
            $key = date('Y-m', $first);
            $months[] = ['month' => $key, 'label' => date('M Y', $first), 'enrolments' => (int) ($byMonth[$key] ?? 0)];
        }

        return $months;
    }

    /**
     * What stands out, ranked.
     *
     * @param array<string, mixed> $k
     * @param array<int, array{label: string, total: int}> $classes
     * @param array<int, array{label: string, total: int}> $reasons
     * @return array<int, array{title: string, detail: string, do: string, tone: string, score: int, figure: string, figure_label: string}>
     */
    public static function attention(array $k, array $classes, array $reasons): array
    {
        $items = [];
        $students = (int) ($k['students'] ?? 0);
        $left = (int) ($k['left'] ?? 0);

        if ($left > 0) {
            $share = $students + $left > 0 ? $left / ($students + $left) * 100 : 0;
            $top = $reasons[0] ?? null;
            $recorded = $top !== null && $top['label'] !== 'No reason recorded';

            $items[] = [
                'title' => $left === 1 ? '1 student has left this year' : $left.' students have left this year',
                'detail' => sprintf(
                    '%s%% of everyone enrolled this year. %s',
                    rtrim(rtrim(number_format($share, 1, '.', ''), '0'), '.'),
                    $recorded ? sprintf('The commonest reason given is "%s" (%d).', $top['label'], $top['total']) : 'No reason is recorded for most of them, so the school cannot tell why.'
                ),
                'do' => $recorded ? 'If the same reason keeps coming up, deal with it at its source.' : 'Record why each student leaves, so the pattern can be seen.',
                'tone' => $share >= 3 ? 'warning' : 'neutral',
                'score' => (int) min(80, 50 + $share * 3),
                'figure' => (string) $left,
                'figure_label' => 'students left',
            ];
        }

        $average = $k['average_class'] ?? null;

        if ($average !== null && count($classes) >= 3 && $average > 0) {
            $sorted = $classes;
            usort($sorted, static fn (array $a, array $b) => $b['total'] <=> $a['total']);
            $largest = $sorted[0];
            $smallest = $sorted[count($sorted) - 1];

            if ($largest['total'] >= $average * 1.25 && $largest['total'] - $average >= 5) {
                $over = ($largest['total'] / $average - 1) * 100;
                $items[] = [
                    'title' => sprintf('Class %s is the largest, with %d students', $largest['label'], $largest['total']),
                    'detail' => sprintf('That is %s%% above the average class of %s.', rtrim(rtrim(number_format($over, 1, '.', ''), '0'), '.'), rtrim(rtrim(number_format((float) $average, 1, '.', ''), '0'), '.')),
                    'do' => 'Check whether it needs another division, or whether students can be spread.',
                    'tone' => 'neutral',
                    'score' => 52,
                    'figure' => (string) $largest['total'],
                    'figure_label' => 'students in Class '.$largest['label'],
                ];
            }

            if ($smallest['total'] <= $average * 0.6 && $average - $smallest['total'] >= 5) {
                $items[] = [
                    'title' => sprintf('Class %s has only %d %s', $smallest['label'], $smallest['total'], $smallest['total'] === 1 ? 'student' : 'students'),
                    'detail' => sprintf('The average class has %s.', rtrim(rtrim(number_format((float) $average, 1, '.', ''), '0'), '.')),
                    'do' => 'Check whether admissions for this class are complete, or whether students are enrolled in the wrong class.',
                    'tone' => 'neutral',
                    'score' => 48,
                    'figure' => (string) $smallest['total'],
                    'figure_label' => ($smallest['total'] === 1 ? 'student' : 'students').' in Class '.$smallest['label'],
                ];
            }
        }

        usort($items, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($items, 0, 4);
    }
}
