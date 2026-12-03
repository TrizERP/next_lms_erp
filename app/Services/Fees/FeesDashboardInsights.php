<?php

namespace App\Services\Fees;

use App\Brain\Intelligence\FeesIntelligence;
use Throwable;

/**
 * What the Fees dashboard says needs the bursar: the school's fee position, which classes carry it, how fast money is coming
 * in, and a short ranked list of what to do first.
 *
 * It reads `FeesIntelligence`, the same ledger the `fees.position` tool (and so the chat) reads, so the dashboard and the
 * assistant give the same figure for the same question. The ranking is rules over those figures; no model writes it, and an
 * item is only there because a figure puts it there.
 */
class FeesDashboardInsights
{
    private const TOP_CLASSES = 8;

    private const TOP_ACCOUNTS = 8;

    /** @return array<string, mixed> */
    public function build(string $tenant, string $syear, ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        try {
            $fees = new FeesIntelligence($tenant, $syear);
            $coverage = $fees->coverage();

            if (! ($coverage['available'] ?? false)) {
                return ['available' => false, 'reason' => (string) ($coverage['reason'] ?? 'This school has no fee data for the selected academic year.')];
            }

            $position = $fees->position();
            $classes = $fees->classes();
            $velocity = $fees->velocity();
            $accounts = $fees->outstandingAccounts(self::TOP_ACCOUNTS);
        } catch (Throwable $exception) {
            report($exception);

            return ['available' => false, 'reason' => 'The fee figures could not be read just now. This is not a finding that nothing is owed.'];
        }

        $trend = $this->trend($velocity, $today);

        return [
            'available' => true,
            'syear' => $syear,
            'kpis' => [
                'demand' => (float) $position['demandAmount'],
                'collected' => (float) $position['collectedAmount'],
                'outstanding' => (float) $position['outstandingAmount'],
                'overdue' => (float) $position['overdueAmount'],
                'collection_rate' => $position['collectionRate'] === null ? null : (float) $position['collectionRate'],
                'students_owing' => (int) $position['defaulterAccounts'],
                'students_paying' => (int) $position['payingAccounts'],
                'fully_paid' => (int) $position['fullySettledAccounts'],
                'accounts' => (int) $position['feeAccounts'],
                'receipts' => (int) $position['receipts'],
                'average_owed' => $position['averageOutstandingPerDefaulter'] === null ? null : (float) $position['averageOutstandingPerDefaulter'],
            ],
            'aging' => array_values(array_map(static fn (array $b) => ['label' => (string) $b['label'], 'amount' => min((float) $b['amount'], (float) $position['outstandingAmount'])], (array) ($position['agingBands'] ?? []))),
            'classes' => array_map(static fn (array $c) => [
                'standard_id' => (int) $c['standardId'],
                'label' => (string) $c['label'],
                'outstanding' => (float) $c['outstandingAmount'],
                'owing' => (int) $c['defaulterAccounts'],
                'accounts' => (int) $c['accounts'],
                'collection_rate' => $c['collectionRate'] === null ? null : (float) $c['collectionRate'],
            ], array_slice($classes, 0, self::TOP_CLASSES)),
            'classes_total' => count($classes),
            'trend' => $trend,
            'top_accounts' => array_map(static fn (array $r) => [
                'student_id' => (int) $r['studentId'],
                'name' => (string) $r['name'],
                'class' => (string) $r['className'],
                'outstanding' => (float) $r['outstandingAmount'],
            ], (array) ($accounts['rows'] ?? [])),
            'attention' => self::attention($position, $classes, $trend),
        ];
    }

    /**
     * The last 30 days of receipts, with today's and the week's totals worked out here so the page need not.
     *
     * @param array<string, mixed> $velocity
     * @return array<string, mixed>
     */
    public function trend(array $velocity, string $today): array
    {
        if (! ($velocity['available'] ?? false)) {
            return ['available' => false, 'days' => [], 'today' => null, 'last_7_days' => null, 'average_daily' => null, 'last_receipt_date' => null];
        }

        $days = array_values(array_map(static fn (array $d) => ['date' => (string) $d['date'], 'receipts' => (int) $d['receipts'], 'amount' => (float) $d['amount']], (array) ($velocity['dailyTrend'] ?? [])));

        $weekFrom = date('Y-m-d', strtotime($today.' -6 days'));
        $week = 0.0;
        $weekReceipts = 0;
        $todayAmount = 0.0;
        $todayReceipts = 0;
        $last = null;

        foreach ($days as $d) {
            if ($d['date'] >= $weekFrom && $d['date'] <= $today) {
                $week += $d['amount'];
                $weekReceipts += $d['receipts'];
            }

            if ($d['date'] === $today) {
                $todayAmount = $d['amount'];
                $todayReceipts = $d['receipts'];
            }

            if ($d['amount'] > 0 && ($last === null || $d['date'] > $last)) {
                $last = $d['date'];
            }
        }

        return [
            'available' => true,
            'days' => $days,
            'today' => ['amount' => $todayAmount, 'receipts' => $todayReceipts],
            'last_7_days' => ['amount' => round($week, 2), 'receipts' => $weekReceipts],
            'average_daily' => isset($velocity['averageDailyCollection']) ? (float) $velocity['averageDailyCollection'] : null,
            'last_receipt_date' => $last,
        ];
    }

    /**
     * What to do first, ranked. Each item says what the figures show, why it matters and the step to take.
     *
     * @param array<string, mixed> $position
     * @param array<int, array<string, mixed>> $classes
     * @param array<string, mixed> $trend
     * @return array<int, array{title: string, detail: string, do: string, tone: string, score: int, figure: string, figure_label: string}>
     */
    public static function attention(array $position, array $classes, array $trend): array
    {
        $items = [];
        $outstanding = (float) ($position['outstandingAmount'] ?? 0);
        $owing = (int) ($position['defaulterAccounts'] ?? 0);

        if ($outstanding <= 0 || $owing <= 0) {
            return [];
        }

        // 1. Money that has been owed the longest is the hardest to get back.
        $old = 0.0;

        foreach ((array) ($position['agingBands'] ?? []) as $band) {
            if (($band['key'] ?? '') === 'beyond') {
                $old = (float) $band['amount'];
            }
        }

        if ($old > 0) {
            // Overdue is counted per student, so a family that overpaid never offsets one that owes, and it can add up to a
            // little more than the net pending. Never say more is overdue than is pending.
            $old = min($old, $outstanding);
            $share = $old / $outstanding * 100;
            $items[] = [
                'title' => $share >= 99.5
                    ? sprintf('Almost all of the pending %s is more than 90 days overdue', self::rupees($outstanding))
                    : sprintf('%s is more than 90 days overdue', self::rupees($old)),
                'detail' => sprintf('That is %s of the %s still pending, across %d students. The longer a due waits, the less of it is paid.', $share >= 99.5 ? 'nearly all' : self::num($share).'%', self::rupees($outstanding), $owing),
                'do' => 'Start with the largest accounts below and call those parents this week.',
                'figure' => self::rupees($old),
                'figure_label' => 'pending for over 90 days',
                'tone' => $share >= 50 ? 'danger' : 'warning',
                'score' => (int) min(95, 60 + $share / 3),
            ];
        }

        // 2. One class carrying a large share of the pending money.
        if ($classes !== []) {
            $top = $classes[0];
            $share = $outstanding > 0 ? (float) $top['outstandingAmount'] / $outstanding * 100 : 0;

            // Only a class that is itself behind: a well-paid class with the biggest balance is not a problem.
            $behind = $top['collectionRate'] === null || (float) $top['collectionRate'] < 70;

            if ($share >= 15 && $behind) {
                $items[] = [
                    'title' => sprintf('%s owes the most: %s', $top['label'], self::rupees((float) $top['outstandingAmount'])),
                    'detail' => sprintf('%d students, %s%% of everything pending in the school%s.', (int) $top['defaulterAccounts'], self::num($share), $top['collectionRate'] !== null ? sprintf(' (this class has collected %s%% of its fees)', self::num((float) $top['collectionRate'])) : ''),
                    'do' => 'Send that class\'s parents a fee reminder first.',
                    'figure' => self::rupees((float) $top['outstandingAmount']),
                    'figure_label' => $top['label'].' pending',
                    'tone' => 'warning',
                    'score' => (int) min(85, 50 + $share),
                ];
            }
        }

        // 3. Money is coming in more slowly than usual.
        if (($trend['available'] ?? false) && ($trend['average_daily'] ?? 0) > 0) {
            $week = (float) ($trend['last_7_days']['amount'] ?? 0);
            $usual = (float) $trend['average_daily'] * 7;

            if ($week < $usual * 0.5) {
                $items[] = [
                    'title' => $week > 0 ? sprintf('Only %s collected in the last 7 days', self::rupees($week)) : 'No fee was collected in the last 7 days',
                    'detail' => sprintf('A usual week brings in about %s (%s a day).%s', self::rupees($usual), self::rupees((float) $trend['average_daily']), ($trend['last_receipt_date'] ?? null) ? ' The last receipt was on '.date('j M Y', strtotime((string) $trend['last_receipt_date'])).'.' : ''),
                    'do' => 'Check whether the counter or online payment is working, and remind parents of the due date.',
                    'figure' => self::rupees($week),
                    'figure_label' => 'collected in the last 7 days',
                    'tone' => 'warning',
                    'score' => 70,
                ];
            }
        }

        // 4. The overall rate is low.
        $rate = $position['collectionRate'] ?? null;

        if ($rate !== null && (float) $rate < 50) {
            $items[] = [
                'title' => sprintf('Only %s%% of the fees demanded have been collected', self::num((float) $rate)),
                'detail' => sprintf('%s collected of %s demanded for the year.', self::rupees((float) ($position['collectedAmount'] ?? 0)), self::rupees((float) ($position['demandAmount'] ?? 0))),
                'do' => 'Plan a school-wide reminder, and check that the fee structure for the year is right.',
                'figure' => self::num((float) $rate).'%',
                'figure_label' => 'of the year\'s fees collected',
                'tone' => (float) $rate < 25 ? 'danger' : 'warning',
                'score' => (int) (80 - (float) $rate / 5),
            ];
        }

        usort($items, static fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($items, 0, 4);
    }

    /** ₹ in lakh / crore, the way Indian schools read money. */
    public static function rupees(float $amount): string
    {
        $abs = abs($amount);

        if ($abs >= 10000000) {
            return '₹'.self::num($amount / 10000000, 2).' crore';
        }

        if ($abs >= 100000) {
            return '₹'.self::num($amount / 100000, 2).' lakh';
        }

        return '₹'.number_format($amount, 0, '.', ',');
    }

    private static function num(float $n, int $decimals = 1): string
    {
        return rtrim(rtrim(number_format($n, $decimals, '.', ''), '0'), '.');
    }
}
