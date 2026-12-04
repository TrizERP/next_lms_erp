<?php

namespace App\Services\Mcp;

use App\Services\Fees\FeesDashboardInsights;

/**
 * The answers to the questions the operations modules suggest (Inventory, Library, Transportation), built from what each
 * module's own read tools returned. Rules over figures; no model writes any of it, and nothing is said that the figures do not
 * show. Pure functions of the tool results, so they are tested with invented figures.
 *
 * Same contract as `ModuleBriefings` (a headline and sections of kind records / key_values / text), which delegates to this class
 * for the topics listed here. A topic may name EXTRA tools whose results it also needs ("route usage" reads the routes and how many
 * students are assigned); they arrive under `$extra` by the name given here.
 */
class OperationsBriefings
{
    use BriefingHelpers;

    /** topic => [module, primary tool, the question it answers, optional extra tools by name => [tool, arguments]]. */
    public const TOPICS = [
        'inv_low' => ['inventory', 'inventory.items', 'Which items are running low on stock?'],
        'inv_po_pending' => ['inventory', 'inventory.purchase_orders', 'Which purchase orders are pending?'],
        'inv_req_waiting' => ['inventory', 'inventory.requisitions', 'What requisitions are waiting for an approval date?'],
        'inv_movement' => ['inventory', 'inventory.requisitions', 'Summarise stock movement this month.', ['orders' => ['inventory.purchase_orders', ['limit' => 200]]]],
        'inv_po_year' => ['inventory', 'inventory.purchase_orders', 'What purchase orders have been raised this year?'],
        'lib_overdue' => ['library', 'library.circulation', 'Which library books are overdue?'],
        'lib_on_loan' => ['library', 'library.circulation', 'How many books are currently on loan?'],
        'lib_month' => ['library', 'library.circulation', 'Summarise library activity this month.'],
        'lib_copies' => ['library', 'library.catalogue', 'How many copies do we hold of this title?'],
        'lib_top' => ['library', 'library.circulation', 'Which titles are most borrowed?'],
        'tr_usage' => ['transportation', 'transport.routes', 'Summarise transport route usage.', ['assignments' => ['transport.assignments', ['limit' => 1]], 'vehicles' => ['transport.vehicles', ['limit' => 100]]]],
        'tr_over_vehicles' => ['transportation', 'transport.vehicles', 'Which buses have more students assigned than seats?'],
        'tr_over_routes' => ['transportation', 'transport.vehicles', 'Which routes are over capacity?'],
        'tr_stops' => ['transportation', 'transport.routes', 'What stops does each route call at?'],
        'tr_students' => ['transportation', 'transport.assignments', 'How many students are assigned to transport this year?'],
    ];

    /**
     * The arguments the primary tool is asked for this topic.
     *
     * @return array<string, mixed>
     */
    public static function arguments(string $topic, string $question, string $today): array
    {
        return match ($topic) {
            'inv_low' => ['at_or_below_minimum_only' => true, 'limit' => 50],
            'inv_po_pending', 'inv_po_year', 'inv_req_waiting', 'inv_movement' => ['limit' => 200],
            'lib_overdue' => ['state' => 'overdue', 'limit' => 50],
            'lib_on_loan' => ['state' => 'out', 'limit' => 1],
            'lib_month' => ['from_date' => date('Y-m-01', strtotime($today)), 'to_date' => $today, 'limit' => 200],
            'lib_copies' => ($title = self::titleIn($question)) === null ? ['limit' => 1] : ['search_text' => $title, 'limit' => 10],
            'lib_top' => ['limit' => 200],
            'tr_usage', 'tr_stops' => ['limit' => 50],
            'tr_over_vehicles', 'tr_over_routes' => ['limit' => 100],
            'tr_students' => ['limit' => 1],
            default => [],
        };
    }

    /** The title a sentence names ("copies of Malgudi Days"), or null for "this title". */
    public static function titleIn(string $question): ?string
    {
        if (preg_match('/\bcop(?:y|ies)\b.*?\b(?:of|for)\s+(?:the\s+)?(?:book|title|novel)?\s*["“\']?([^"”\'?]+?)["”\']?\s*\??$/iu', trim($question), $m) !== 1) {
            return null;
        }

        $title = trim($m[1]);

        return $title === '' || preg_match('/^(this|that|a|an|the|each|every|any|one)\b(\s+(title|book|one))?$/i', $title) === 1 ? null : $title;
    }

    /**
     * @param array<string, mixed> $p     The primary tool's result.
     * @param array<string, mixed> $args  The arguments it was asked with.
     * @param array<string, array<string, mixed>|null> $extra The extra tools' results by name.
     * @return array{headline: string, sections: array<int, array<string, mixed>>}
     */
    public static function build(string $topic, array $p, array $args = [], array $extra = [], ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        return match ($topic) {
            'inv_low' => self::invLow($p),
            'inv_po_pending' => self::invPoPending($p, $today),
            'inv_req_waiting' => self::invReqWaiting($p, $today),
            'inv_movement' => self::invMovement($p, $extra['orders'] ?? null, $today),
            'inv_po_year' => self::invPoYear($p),
            'lib_overdue' => self::libOverdue($p),
            'lib_on_loan' => self::libOnLoan($p),
            'lib_month' => self::libMonth($p, $today),
            'lib_copies' => self::libCopies($p, (string) ($args['search_text'] ?? '')),
            'lib_top' => self::libTop($p),
            'tr_usage' => self::trUsage($p, $extra['assignments'] ?? null, $extra['vehicles'] ?? null),
            'tr_over_vehicles' => self::trOverVehicles($p),
            'tr_over_routes' => self::trOverRoutes($p),
            'tr_stops' => self::trStops($p),
            'tr_students' => self::trStudents($p),
            default => ['headline' => 'I do not have an answer for that on this page.', 'sections' => []],
        };
    }

    // ---- Inventory -------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function invLow(array $p): array
    {
        $items = array_values(array_filter((array) ($p['items'] ?? []), 'is_array'));
        $n = (int) ($p['at_or_below_minimum'] ?? count($items));

        if ($n === 0) {
            return self::none('No item is at or below its recorded minimum stock.', 'Only items with a minimum recorded can be flagged; an item with none set is never reported as low.');
        }

        usort($items, static fn (array $a, array $b) => (($a['recorded_stock'] ?? 0) - ($a['minimum_stock'] ?? 0)) <=> (($b['recorded_stock'] ?? 0) - ($b['minimum_stock'] ?? 0)));

        return [
            'headline' => sprintf('%s at or below the recorded minimum stock.', self::plural($n, 'item is', 'items are')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Items to reorder, shortest first', 'items' => array_map(static function (array $i): array {
                    $stock = (float) ($i['recorded_stock'] ?? 0);
                    $min = (float) ($i['minimum_stock'] ?? 0);

                    return array_filter([
                        'title' => (string) ($i['title'] ?? 'Item'),
                        'badge' => $stock <= 0 ? 'Out of stock' : ($stock < $min ? 'Below minimum' : 'At minimum'),
                        'tone' => $stock <= 0 ? 'danger' : 'warning',
                        'lines' => [sprintf('Stock %s, minimum %s', self::num($stock), self::num($min)), trim(($i['category'] ?? '').' · '.($i['sub_category'] ?? ''), ' ·')],
                    ], static fn ($v) => $v !== null && $v !== '' && $v !== ['']);
                }, array_slice($items, 0, 12))],
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => 'Stock is the recorded figure, not a count of the shelf, and an item with no minimum recorded is never flagged.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function invPoPending(array $p, string $today): array
    {
        $lines = array_values(array_filter((array) ($p['purchase_orders'] ?? []), 'is_array'));

        if ($lines === [] && (int) ($p['count'] ?? 0) === 0) {
            return self::none('No purchase order has been raised this academic year.');
        }

        $pending = array_values(array_filter($lines, static fn (array $l) => empty($l['approval_status']) && empty($l['approved_on'])));

        if ($pending === []) {
            return self::none(sprintf('Every one of the %s has an approval decision recorded.', self::plural(count($lines), 'purchase order line')));
        }

        $orders = self::byOrder($pending);
        uasort($orders, static fn (array $a, array $b) => strcmp((string) $a['raised'], (string) $b['raised']));

        return [
            'headline' => sprintf('%s no approval decision recorded, across %s.', self::plural(count($pending), 'purchase order line has', 'purchase order lines have'), self::plural(count($orders), 'order')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Waiting for a decision, oldest first', 'items' => array_map(static fn (array $o) => array_filter([
                    'title' => 'Order '.$o['number'],
                    'badge' => $o['raised'] !== '' ? self::days($o['raised'], $today).' waiting' : null,
                    'tone' => 'warning',
                    'lines' => [$o['vendor'].' · '.self::plural($o['lines'], 'line').' · '.FeesDashboardInsights::rupees($o['amount']), 'Items: '.implode(', ', array_slice($o['items'], 0, 4))],
                ], static fn ($v) => $v !== null && $v !== ''), array_slice(array_values($orders), 0, 10))],
                ['kind' => 'text', 'title' => 'How "pending" is read', 'body' => 'A line is pending when neither an approval status nor an approval date is recorded for it. Lines with any recorded decision are not listed.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function invPoYear(array $p): array
    {
        $lines = array_values(array_filter((array) ($p['purchase_orders'] ?? []), 'is_array'));
        $total = (int) ($p['count'] ?? count($lines));

        if ($total === 0) {
            return self::none('No purchase order has been raised this academic year.');
        }

        $orders = self::byOrder($lines);
        $pending = count(array_filter($lines, static fn (array $l) => empty($l['approval_status']) && empty($l['approved_on'])));
        $listedAll = count($lines) >= $total;

        return [
            'headline' => sprintf(
                '%s across %s%s this academic year, %s in all.',
                self::plural($total, 'purchase order line'),
                self::plural(count($orders), 'order'),
                $listedAll ? '' : ' (among those listed)',
                FeesDashboardInsights::rupees((float) ($p['total_amount'] ?? array_sum(array_column($orders, 'amount'))))
            ),
            'sections' => [
                ['kind' => 'records', 'title' => 'Orders, most recent first', 'items' => array_map(static fn (array $o) => array_filter([
                    'title' => 'Order '.$o['number'],
                    'badge' => $o['pending'] > 0 ? 'No decision yet' : 'Decided',
                    'tone' => $o['pending'] > 0 ? 'warning' : 'neutral',
                    'lines' => [$o['vendor'].' · '.self::plural($o['lines'], 'line').' · '.FeesDashboardInsights::rupees($o['amount']), $o['raised'] !== '' ? 'Raised '.self::day($o['raised']) : ''],
                ], static fn ($v) => $v !== null && $v !== '' && $v !== ['']), array_slice(array_reverse(array_values($orders)), 0, 10))],
                ['kind' => 'key_values', 'title' => 'Figures', 'pairs' => array_filter([
                    'Order lines' => (string) $total,
                    'With no decision recorded' => $listedAll ? (string) $pending : null,
                ], static fn ($v) => $v !== null)],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function invReqWaiting(array $p, string $today): array
    {
        $rows = array_values(array_filter((array) ($p['requisitions'] ?? []), static fn ($r) => is_array($r) && empty($r['approved_on'])));
        $n = (int) ($p['no_approval_date_recorded'] ?? count($rows));

        if ($n === 0) {
            return self::none('Every requisition has an approval date recorded.');
        }

        usort($rows, static fn (array $a, array $b) => strcmp((string) ($a['requisition_date'] ?? ''), (string) ($b['requisition_date'] ?? '')));

        return [
            'headline' => sprintf('%s waiting for an approval date%s.', self::plural($n, 'requisition is', 'requisitions are'), $rows !== [] && ! empty($rows[0]['requisition_date']) ? ', the oldest raised '.self::days((string) $rows[0]['requisition_date'], $today).' ago' : ''),
            'sections' => [
                ['kind' => 'records', 'title' => 'Waiting, oldest first', 'items' => array_map(static fn (array $r) => array_filter([
                    'title' => trim('Requisition '.($r['requisition_no'] ?? '').' · '.($r['item'] ?? 'item'), ' ·'),
                    'badge' => (string) ($r['status'] ?? ''),
                    'tone' => 'warning',
                    'lines' => [sprintf('%s %s requested by %s', self::num((float) ($r['quantity_requested'] ?? 0)), $r['unit'] ?? '', $r['requested_by'] ?? 'someone'), ! empty($r['requisition_date']) ? 'Raised '.self::day((string) $r['requisition_date']) : ''],
                ], static fn ($v) => $v !== null && $v !== '' && $v !== ['']), array_slice($rows, 0, 12))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Approve, hold or reject each, so the store knows what to order. A status of PENDING or ON HOLD with no approval date means nobody has signed it off.'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @param array<string, mixed>|null $orders
     */
    private static function invMovement(array $p, ?array $orders, string $today): array
    {
        $month = date('Y-m', strtotime($today));
        $monthName = date('F Y', strtotime($today));
        $requisitions = array_values(array_filter((array) ($p['requisitions'] ?? []), static fn ($r) => is_array($r) && str_starts_with((string) ($r['requisition_date'] ?? ''), $month)));
        $lines = array_values(array_filter((array) ($orders['purchase_orders'] ?? []), static fn ($l) => is_array($l) && str_starts_with((string) ($l['raised_on'] ?? ''), $month)));

        $requested = array_sum(array_map(static fn (array $r) => (float) ($r['quantity_requested'] ?? 0), $requisitions));
        $approved = array_sum(array_map(static fn (array $r) => (float) ($r['quantity_approved'] ?? 0), $requisitions));
        $money = array_sum(array_map(static fn (array $l) => (float) ($l['line_amount'] ?? 0), $lines));

        $latest = [];
        $lastRequisition = self::latest((array) ($p['requisitions'] ?? []), 'requisition_date');
        $lastOrder = self::latest((array) ($orders['purchase_orders'] ?? []), 'raised_on');

        if ($lastRequisition !== null) {
            $latest[] = 'the latest requisition was raised on '.self::day($lastRequisition);
        }

        if ($lastOrder !== null) {
            $latest[] = 'the latest purchase order line on '.self::day($lastOrder);
        }

        $pairs = [
            'Requisitions raised' => (string) count($requisitions),
            'Units requested' => self::num($requested),
            'Units approved' => self::num($approved),
            'Purchase order lines raised' => $orders === null ? 'could not be read' : (string) count($lines),
            'Ordered value' => $orders === null ? 'could not be read' : FeesDashboardInsights::rupees($money),
        ];

        return [
            'headline' => $requisitions === [] && $lines === []
                ? sprintf('Nothing was requested or ordered in %s so far.', $monthName)
                : sprintf('In %s: %s%s.', $monthName, self::plural(count($requisitions), 'requisition').' ('.self::num($requested).' units requested, '.self::num($approved).' approved)', $orders === null ? '' : ' and '.self::plural(count($lines), 'purchase order line').' worth '.FeesDashboardInsights::rupees($money)),
            'sections' => [
                ['kind' => 'key_values', 'title' => 'This month', 'pairs' => $pairs],
                ...($requisitions === [] && $lines === [] && $latest !== [] ? [['kind' => 'text', 'title' => 'Most recent activity', 'body' => ucfirst(implode('; ', $latest)).'.']] : []),
                ['kind' => 'text', 'title' => 'What this does not say', 'body' => 'This school\'s inventory records requests and orders, not stock issued or received, so there is no stock ledger to total. These are the requisitions raised and purchase order lines made this month.'],
            ],
        ];
    }

    // ---- Library ---------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $p */
    private static function libOverdue(array $p): array
    {
        $loans = array_values(array_filter((array) ($p['loans'] ?? []), static fn ($l) => is_array($l) && ($l['overdue'] ?? false)));
        $n = (int) ($p['overdue'] ?? count($loans));

        if ($n === 0) {
            return self::none('No book is overdue.');
        }

        usort($loans, static fn (array $a, array $b) => ($b['days_past_due'] ?? 0) <=> ($a['days_past_due'] ?? 0));
        $partial = $n > count($loans);
        $longest = $loans === [] ? null : (int) ($loans[0]['days_past_due'] ?? 0);

        return [
            'headline' => sprintf('%s overdue%s.', self::plural($n, 'book is', 'books are'), $longest === null ? '' : sprintf('; the longest %s %d days late', $partial ? 'listed is' : 'is', $longest)),
            'sections' => [
                ['kind' => 'records', 'title' => 'Overdue books, longest first', 'items' => array_map(static fn (array $l) => array_filter([
                    'title' => (string) ($l['book_title'] ?? 'Book'),
                    'badge' => (int) ($l['days_past_due'] ?? 0).' days late',
                    'tone' => ($l['days_past_due'] ?? 0) >= 30 ? 'danger' : 'warning',
                    'lines' => [trim(($l['student_name'] ?? '').' · due '.self::day((string) ($l['due_on'] ?? '')), ' ·')],
                ], static fn ($v) => $v !== null && $v !== '' && $v !== ['']), array_slice($loans, 0, 10))],
                ['kind' => 'text', 'title' => 'What to do', 'body' => 'Chase the longest-overdue books first, starting with the borrowers above.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function libOnLoan(array $p): array
    {
        $out = (int) ($p['currently_out'] ?? 0);
        $late = (int) ($p['overdue'] ?? 0);

        return [
            'headline' => $out === 0 ? 'No book is on loan right now.' : sprintf('%s currently on loan%s.', self::plural($out, 'book is', 'books are'), $late > 0 ? ', '.($late === $out ? 'all of them overdue' : $late.' of them overdue') : ', none overdue'),
            'sections' => $out === 0 ? [] : [
                ['kind' => 'key_values', 'title' => 'On loan', 'pairs' => ['On loan now' => (string) $out, 'Of which overdue' => (string) $late, 'Not yet due' => (string) max($out - $late, 0)]],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function libMonth(array $p, string $today): array
    {
        $monthName = date('F Y', strtotime($today));
        $issued = (int) ($p['count'] ?? 0);
        $loans = array_values(array_filter((array) ($p['loans'] ?? []), 'is_array'));

        if ($issued === 0) {
            return self::none(sprintf('No book was issued in %s so far.', $monthName));
        }

        $returned = count(array_filter($loans, static fn (array $l) => $l['returned'] ?? false));
        $partial = $issued > count($loans);

        return [
            'headline' => sprintf('%s issued in %s%s.', self::plural($issued, 'book was', 'books were'), $monthName, $partial ? '' : sprintf(', %d of them already returned', $returned)),
            'sections' => [
                ['kind' => 'key_values', 'title' => 'This month', 'pairs' => array_filter([
                    'Books issued' => (string) $issued,
                    'Returned already' => $partial ? null : (string) $returned,
                    'Still out' => $partial ? null : (string) ($issued - $returned),
                    'Overdue' => (string) ((int) ($p['overdue'] ?? 0)),
                ], static fn ($v) => $v !== null)],
                ['kind' => 'text', 'title' => 'How this was worked out', 'body' => 'Loans issued between the first of the month and today. Returns of books issued in earlier months are not counted here.'],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function libCopies(array $p, string $title): array
    {
        if ($title === '') {
            return ['headline' => 'Tell me the title and I will say how many copies the library holds, for example "How many copies do we hold of Malgudi Days?"', 'sections' => []];
        }

        $titles = array_values(array_filter((array) ($p['titles'] ?? []), 'is_array'));

        if ($titles === []) {
            return self::none(sprintf('No title matching "%s" is in the catalogue.', $title));
        }

        $copies = array_sum(array_column($titles, 'copies'));
        $onLoan = array_sum(array_column($titles, 'copies_currently_on_loan'));

        return [
            'headline' => sprintf('%s for "%s": %s held, %d on loan.', self::plural(count($titles), 'title matches', 'titles match'), $title, self::plural((int) $copies, 'copy', 'copies'), $onLoan),
            'sections' => [
                ['kind' => 'records', 'title' => 'Matching titles', 'items' => array_map(static fn (array $t) => array_filter([
                    'title' => (string) ($t['title'] ?? 'Title'),
                    'badge' => self::plural((int) ($t['copies'] ?? 0), 'copy', 'copies'),
                    'tone' => 'neutral',
                    'lines' => [trim(($t['author'] ?? '').(! empty($t['publisher']) ? ' · '.$t['publisher'] : ''), ' ·'), ($t['copies_currently_on_loan'] ?? 0).' on loan'],
                ], static fn ($v) => $v !== null && $v !== '' && $v !== ['']), array_slice($titles, 0, 8))],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function libTop(array $p): array
    {
        $loans = array_values(array_filter((array) ($p['loans'] ?? []), 'is_array'));

        if ($loans === []) {
            return self::none('No book has been issued this academic year.');
        }

        $count = [];

        foreach ($loans as $l) {
            $title = (string) ($l['book_title'] ?? 'Unknown');
            $count[$title] = ($count[$title] ?? 0) + 1;
        }

        arsort($count);
        $partial = (int) ($p['count'] ?? count($loans)) > count($loans);
        $top = array_slice($count, 0, 8, true);

        return [
            'headline' => sprintf('"%s" is borrowed most, %s%s.', array_key_first($count), self::plural(reset($count), 'time'), $partial ? ' among the loans listed' : ' this academic year'),
            'sections' => [
                ['kind' => 'records', 'title' => 'Most borrowed', 'items' => array_map(static fn (string $t, int $n) => ['title' => $t, 'badge' => self::plural($n, 'issue'), 'tone' => 'neutral'], array_keys($top), array_values($top))],
                ['kind' => 'text', 'title' => 'How this was worked out', 'body' => $partial ? sprintf('Counted over the %d most recent loans, not every loan of the year, so a title borrowed earlier may be missing.', count($loans)) : 'Counted over every loan recorded this academic year.'],
            ],
        ];
    }

    // ---- Transportation --------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $p
     * @param array<string, mixed>|null $assignments
     * @param array<string, mixed>|null $vehicles
     */
    private static function trUsage(array $p, ?array $assignments, ?array $vehicles): array
    {
        $routes = array_values(array_filter((array) ($p['routes'] ?? []), 'is_array'));

        if ($routes === []) {
            return self::none('No transport route is set up for this academic year.');
        }

        $students = $assignments === null ? null : (int) ($assignments['count'] ?? 0);
        $fleet = $vehicles === null ? null : (int) ($vehicles['count'] ?? count((array) ($vehicles['vehicles'] ?? [])));
        $seats = $vehicles === null ? null : array_sum(array_map(static fn (array $v) => (int) ($v['sitting_capacity'] ?? 0), array_filter((array) ($vehicles['vehicles'] ?? []), 'is_array')));

        return [
            'headline' => sprintf(
                '%s%s%s.',
                self::plural((int) ($p['count'] ?? count($routes)), 'route'),
                $students === null ? '' : ' carry '.self::plural($students, 'student'),
                $fleet === null ? '' : ' on '.self::plural($fleet, 'vehicle')
            ),
            'sections' => [
                ['kind' => 'key_values', 'title' => 'Transport this year', 'pairs' => array_filter([
                    'Routes' => (string) ($p['count'] ?? count($routes)),
                    'Vehicles' => $fleet === null ? null : (string) $fleet,
                    'Students assigned' => $students === null ? null : (string) $students,
                    'Seats on all vehicles' => $seats === null ? null : (string) $seats,
                ], static fn ($v) => $v !== null)],
                ['kind' => 'records', 'title' => 'Routes', 'items' => array_map(static fn (array $r) => array_filter([
                    'title' => (string) ($r['route_name'] ?? 'Route'),
                    'badge' => self::plural((int) ($r['stop_count'] ?? 0), 'stop'),
                    'tone' => 'neutral',
                    'lines' => [self::plural((int) ($r['vehicle_count'] ?? 0), 'vehicle').(! empty($r['scheduled_from']) ? ' · starts '.$r['scheduled_from'] : '')],
                ], static fn ($v) => $v !== null && $v !== ''), array_slice($routes, 0, 10))],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function trOverVehicles(array $p): array
    {
        $vehicles = array_values(array_filter((array) ($p['vehicles'] ?? []), 'is_array'));

        if ($vehicles === []) {
            return self::none('No vehicle is set up for this academic year.');
        }

        $over = array_values(array_filter($vehicles, static fn (array $v) => $v['over_capacity'] ?? false));
        usort($vehicles, static fn (array $a, array $b) => self::load($b) <=> self::load($a));

        return [
            'headline' => $over === []
                ? sprintf('No bus carries more students than seats; all %d vehicles are within capacity.', count($vehicles))
                : sprintf('%s more students than seats: %s.', self::plural(count($over), 'vehicle carries', 'vehicles carry'), implode(', ', array_slice(array_map(static fn (array $v) => (string) ($v['title'] ?? 'A vehicle'), $over), 0, 5))),
            'sections' => [
                ['kind' => 'records', 'title' => 'Fullest vehicles', 'items' => array_map(static fn (array $v) => array_filter([
                    'title' => (string) ($v['title'] ?? 'Vehicle'),
                    'badge' => ($v['over_capacity'] ?? false) ? 'Over capacity' : null,
                    'tone' => ($v['over_capacity'] ?? false) ? 'danger' : 'neutral',
                    'lines' => [sprintf('%d seats · morning %d, afternoon %d', (int) ($v['sitting_capacity'] ?? 0), (int) ($v['students_assigned_morning'] ?? 0), (int) ($v['students_assigned_afternoon'] ?? 0))],
                ], static fn ($x) => $x !== null && $x !== ''), array_slice($vehicles, 0, 6))],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function trOverRoutes(array $p): array
    {
        $vehicles = array_values(array_filter((array) ($p['vehicles'] ?? []), 'is_array'));

        if ($vehicles === []) {
            return self::none('No vehicle is set up for this academic year, so no route can be over capacity.');
        }

        $routes = [];

        foreach ($vehicles as $v) {
            if ($v['over_capacity'] ?? false) {
                foreach ((array) ($v['routes'] ?? []) as $route) {
                    $routes[(string) $route][] = (string) ($v['title'] ?? 'a vehicle');
                }
            }
        }

        if ($routes === []) {
            return [
                'headline' => 'No route is over capacity: no vehicle on any route carries more students than seats.',
                'sections' => [['kind' => 'text', 'title' => 'How this was worked out', 'body' => 'Capacity is the seats on each vehicle. A route is over capacity when a vehicle serving it has more students assigned than seats; the records hold no seat count for a route itself.']],
            ];
        }

        return [
            'headline' => sprintf('%s over capacity because of an overfull vehicle.', self::plural(count($routes), 'route is', 'routes are')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Routes over capacity', 'items' => array_map(static fn (string $r, array $vs) => ['title' => $r, 'badge' => 'Over capacity', 'tone' => 'danger', 'lines' => ['Overfull vehicle: '.implode(', ', array_unique($vs))]], array_keys($routes), array_values($routes))],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function trStops(array $p): array
    {
        $routes = array_values(array_filter((array) ($p['routes'] ?? []), 'is_array'));

        if ($routes === []) {
            return self::none('No transport route is set up for this academic year.');
        }

        $stops = array_sum(array_map(static fn (array $r) => count((array) ($r['stops'] ?? [])), $routes));

        return [
            'headline' => sprintf('%s call at %s in all.', self::plural(count($routes), 'route'), self::plural($stops, 'stop')),
            'sections' => [
                ['kind' => 'records', 'title' => 'Stops on each route', 'items' => array_map(static fn (array $r) => array_filter([
                    'title' => (string) ($r['route_name'] ?? 'Route'),
                    'badge' => self::plural(count((array) ($r['stops'] ?? [])), 'stop'),
                    'tone' => 'neutral',
                    'lines' => array_map(static fn (array $s) => trim(($s['stop_name'] ?? 'Stop').(! empty($s['pickup_time']) ? ' · pickup '.$s['pickup_time'] : '').(! empty($s['drop_time']) ? ' · drop '.$s['drop_time'] : '')), array_slice(array_values(array_filter((array) ($r['stops'] ?? []), 'is_array')), 0, 8)),
                ], static fn ($v) => $v !== null && $v !== []), array_slice($routes, 0, 10))],
            ],
        ];
    }

    /** @param array<string, mixed> $p */
    private static function trStudents(array $p): array
    {
        $n = (int) ($p['count'] ?? 0);

        return [
            'headline' => $n === 0 ? 'No student is assigned to transport this academic year.' : sprintf('%s assigned to transport this academic year.', self::plural($n, 'student is', 'students are')),
            'sections' => [],
        ];
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /**
     * Purchase order lines grouped into orders.
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, array{number: string, vendor: string, lines: int, amount: float, raised: string, pending: int, items: array<int, string>}>
     */
    private static function byOrder(array $lines): array
    {
        $orders = [];

        foreach ($lines as $l) {
            $key = (string) ($l['po_number'] ?? $l['po_line_id'] ?? '?');
            $orders[$key] ??= ['number' => $key, 'vendor' => (string) ($l['vendor'] ?? 'Vendor not recorded'), 'lines' => 0, 'amount' => 0.0, 'raised' => '', 'pending' => 0, 'items' => []];
            $orders[$key]['lines']++;
            $orders[$key]['amount'] += (float) ($l['line_amount'] ?? 0);
            $orders[$key]['items'][] = (string) ($l['item'] ?? 'item');
            $raised = (string) ($l['raised_on'] ?? '');

            if ($raised !== '' && ($orders[$key]['raised'] === '' || $raised < $orders[$key]['raised'])) {
                $orders[$key]['raised'] = $raised;
            }

            if (empty($l['approval_status']) && empty($l['approved_on'])) {
                $orders[$key]['pending']++;
            }
        }

        return $orders;
    }

    /** @param array<string, mixed> $v */
    private static function load(array $v): float
    {
        $seats = max((int) ($v['sitting_capacity'] ?? 0), 1);

        return max((int) ($v['students_assigned_morning'] ?? 0), (int) ($v['students_assigned_afternoon'] ?? 0)) / $seats;
    }

}
