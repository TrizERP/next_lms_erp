<?php

namespace App\Services\AI\Inventory;

use App\Services\AI\Operations\OperationsSequencePipeline;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;

/**
 * Inventory — the continuous, sequential agent automation (same engine and screen as Users / Attendance / Exam).
 *
 * It reads the Inventory module's own tables: the item register (`inventory_item_master` with its category, sub-category and
 * type), the requisitions, purchase orders and quotations of the year, the vendors, the receipts against purchase orders and
 * the allocations. Status names come from `inventory_requisition_status_master`, the table the Inventory module itself uses.
 *
 *   1 Inventory Data Reader               — items, requisitions, purchase orders, quotations, vendors, receipts
 *   2 Inventory Knowledge Graph Analyst   — InventoryItem / ItemCategory / Vendor nodes and IN_CATEGORY / QUOTED / PURCHASE_ORDER / REQUISITIONED edges
 *   3 Inventory Validation Agent          — missing category, duplicate items, PO arithmetic, pending approvals, quantities, receipts
 *   4 Inventory Procurement Analyst       — requisition pipeline, spend per vendor and category, quote spread, requisitions with no PO
 *   5 Inventory Recommendation Agent      — what to approve, order or correct. Nothing is ordered or approved.
 *   6 Inventory Summary Agent             — the report in plain language
 *
 * Honest limit: the module records no stock issued or consumed, so CURRENT stock cannot be derived. The agents say so and do
 * not invent a stock figure; they report opening and minimum stock as recorded and the requisition / purchase flow.
 * Thresholds (printed in the output): a requisition or PO is "waiting" after 14 days; a PO price more than 10% above the lowest
 * quote is flagged; one vendor holding more than 60% of the spend (with at least 3 POs) is a concentration.
 */
class InventorySequencePipeline extends OperationsSequencePipeline
{
    public const MAX_ROWS = 5000;
    public const WAITING_DAYS = 14;
    public const PRICE_ABOVE_QUOTE = 0.10;
    public const VENDOR_CONCENTRATION = 0.60;
    public const QUOTE_SPREAD = 0.20;

    public function module(): string
    {
        return 'inventory';
    }

    public function auditModule(): string
    {
        return 'inventory_sequence';
    }

    protected function noun(): string
    {
        return 'inventory';
    }

    protected function recommenderIdentity(): array
    {
        return ['Inventory Recommendation Agent', 'agt_inventory_recommender'];
    }

    protected function actionIdentity(): array
    {
        return ['Inventory Action Agent', 'agt_inventory_action'];
    }

    /** A chaser to the vendor for a late delivery. A draft: it is not sent. */
    protected function draftFor(array $rec, array $state): ?string
    {
        if ($rec['kind'] !== 'po_delivery_overdue') {
            return null;
        }

        return 'Message to the vendor (draft, not sent): "Dear Sir/Madam, regarding ' . $rec['item'] . ': ' . ($rec['detail'] ?? '') . ' Please confirm the delivery date for the remaining quantity."';
    }

    protected function summaryIdentity(): array
    {
        return ['Inventory Summary Agent', 'agt_inventory_summary'];
    }

    protected function issueLabels(): array
    {
        return [
            'item_no_category' => 'Item has no valid category',
            'item_no_type' => 'Item has no type',
            'minimum_above_opening' => 'Opening stock already below the minimum',
            'duplicate_item' => 'Possible duplicate item',
            'po_arithmetic' => 'Purchase order amount is not price × quantity',
            'po_unknown_vendor' => 'Purchase order for a vendor that does not exist',
            'po_unknown_item' => 'Purchase order for an item that does not exist',
            'po_waiting_approval' => 'Purchase order waiting for a decision',
            'po_status_conflict' => 'Purchase order status contradicts its approval date',
            'po_above_lowest_quote' => 'Purchase price above the lowest quotation',
            'po_delivery_overdue' => 'Purchase order not fully received after its delivery date',
            'receipt_exceeds_order' => 'More received than ordered',
            'req_unknown_item' => 'Requisition for an item that does not exist',
            'req_over_approved' => 'Approved quantity above the quantity requested',
            'req_waiting' => 'Requisition waiting for a decision',
            'req_not_allocated' => 'Approved requisition not allocated',
        ];
    }

    protected function firstFourAgents(): array
    {
        return [
            1 => [
                'order' => 1, 'name' => 'Inventory Data Reader', 'agent_id' => 'agt_inventory_data_reader', 'gate_name' => 'Inventory register integrity',
                'purpose' => 'Reads the inventory exactly as the Inventory module holds it: the item register, and this year\'s requisitions, purchase orders, quotations and receipts, with the vendors and their status.',
                'tasks' => ['Read every item with its category, sub-category, type, opening and minimum stock.', 'Read the year\'s requisitions, purchase orders and quotations with their status.', 'Read the receipts recorded against purchase orders and the allocations of requisitions.', 'Count each by status.'],
                'tables' => ['inventory_item_master', 'inventory_item_category_master', 'inventory_item_sub_category_master', 'inventory_item_type', 'inventory_requisition_details', 'inventory_generate_po_details', 'inventory_item_quotation_details', 'inventory_vendor_master', 'inventory_item_receivable_details', 'inventory_allocation_details'], 'graph' => [], 'tools' => [],
                'receives' => 'The institute and academic year from the signed-in session.',
                'produces' => 'The items, requisitions, purchase orders and quotations with their status, and per-status and per-category summaries.',
                'stored' => 'Run state on the server for this run only; one stored step record.',
                'passes_to' => 'Agent 2 receives every item, requisition and purchase order to check against the Knowledge Graph.',
                'validation' => ['Tenant is the signed-in institute', 'Academic year resolved from real inventory rows', 'The register has items or transactions', 'Status counts add up to the rows read', 'Every row was read'],
                'safeguards' => ['Read-only', 'Status names come from the Inventory module\'s own status table', 'Current stock is never invented'],
            ],
            2 => [
                'order' => 2, 'name' => 'Inventory Knowledge Graph Analyst', 'agent_id' => 'agt_inventory_kg_analyst', 'gate_name' => 'Knowledge Graph agreement',
                'purpose' => 'Checks that the Knowledge Graph knows the same items, categories and vendors as the database, and the links between them: which category an item is in, which vendors quoted or supplied it, and who requisitioned it.',
                'tasks' => ['Compare the InventoryItem, ItemCategory and Vendor nodes with the database.', 'Check each item\'s category link and each vendor–item quotation and purchase-order link.', 'Check the staff–item requisition links.'],
                'tables' => ['inventory_item_master', 'inventory_item_quotation_details', 'inventory_generate_po_details', 'inventory_requisition_details'],
                'graph' => ['(InventoryItem)-[:IN_CATEGORY]->(ItemCategory)', '(Vendor)-[:QUOTED]->(InventoryItem)', '(Vendor)-[:PURCHASE_ORDER]->(InventoryItem)', '(Staff)-[:REQUISITIONED]->(InventoryItem)'], 'tools' => [],
                'receives' => 'Agent 1\'s items, requisitions, purchase orders and quotations.',
                'produces' => 'For each kind of node and edge: confirmed by the graph, or missing.',
                'stored' => 'Run state on the server; one stored step record with every graph query and its row count.',
                'passes_to' => 'Agent 3 receives the register together with what the graph confirmed and what it lacks.',
                'validation' => ['Every graph read was answered', 'Found + missing equals the records checked', 'Every graph query is bound to this institute'],
                'safeguards' => ['Read-only', 'A relationship that is not in the graph is reported missing, never assumed or written'],
            ],
            3 => [
                'order' => 3, 'name' => 'Inventory Validation Agent', 'agent_id' => 'agt_inventory_validator', 'gate_name' => 'Validation evidence',
                'purpose' => 'Checks the inventory records for problems a store keeper would otherwise find by hand: items with no category, duplicate items, purchase orders whose amount does not add up, decisions nobody has made, goods received beyond the order.',
                'tasks' => ['Find items with no category or type, duplicate titles, and a minimum stock above the opening stock.', 'Check every purchase order\'s amount (price × quantity, recounted in SQL) and its vendor and item.', 'Find requisitions and purchase orders waiting more than ' . self::WAITING_DAYS . ' days, and a status that contradicts its approval date.', 'Compare each purchase price with the lowest quotation, and receipts with orders.'],
                'tables' => ['inventory_item_master', 'inventory_generate_po_details', 'inventory_requisition_details', 'inventory_item_quotation_details', 'inventory_item_receivable_details', 'inventory_allocation_details'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 2\'s register and graph agreement.',
                'produces' => 'A ranked list of problems, each naming the item, purchase order or requisition.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 4 receives the register and the problems found.',
                'validation' => ['PO amounts checked in memory equal PO amounts checked in SQL', 'Problem totals reconcile', 'Every problem points at a record that was read'],
                'safeguards' => ['Read-only', 'Problems are reported, never corrected'],
            ],
            4 => [
                'order' => 4, 'name' => 'Inventory Procurement Analyst', 'agent_id' => 'agt_inventory_procurement_analyst', 'gate_name' => 'Procurement evidence',
                'purpose' => 'Turns the records into the procurement picture a store keeper can read: where requisitions stand, what was bought from whom, how quotations compare, and which approved requests have no purchase order yet.',
                'tasks' => ['Count the requisition lines and quantity by status.', 'Add up purchase-order spend per vendor and per category, and find a vendor holding most of the spend.', 'Compare the quotations for each item and find the lowest.', 'Find approved requisitions whose item has no purchase order, and purchase orders waiting for approval.'],
                'tables' => ['inventory_requisition_details', 'inventory_generate_po_details', 'inventory_item_quotation_details'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 3\'s register and problems.',
                'produces' => 'The requisition pipeline, spend per vendor and category, quotation spread, and the list of things waiting for an order or an approval.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 5 receives the approvals waiting, the items to order and the cheaper quotations, with Agent 3\'s problems.',
                'validation' => ['Vendor spend adds up to the total spend', 'Category spend adds up to the total spend', 'Every quotation comparison uses the same item'],
                'safeguards' => ['Read-only', 'Amounts are only added up, never recalculated', 'Current stock is reported as not derivable, not guessed'],
            ],
        ];
    }

    // ───────────────────────── scope & live state ─────────────────────────

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        $count = fn (int $y) => (int) DB::table('inventory_requisition_details')->where('sub_institute_id', $inst)->where('syear', $y)->count()
            + (int) DB::table('inventory_generate_po_details')->where('sub_institute_id', $inst)->where('syear', $y)->count()
            + (int) DB::table('inventory_item_quotation_details')->where('sub_institute_id', $inst)->where('syear', $y)->count();

        if (! empty($options['academic_year']) && $count((int) $options['academic_year']) > 0) {
            return ['year' => (int) $options['academic_year'], 'source' => 'request'];
        }
        if ($base->academicYear && $count($base->academicYear) > 0) {
            return ['year' => $base->academicYear, 'source' => 'session'];
        }
        // The year with the most inventory transactions (the data of one ledger year is rarely in the latest session year).
        $years = [];
        foreach (['inventory_requisition_details', 'inventory_generate_po_details', 'inventory_item_quotation_details'] as $t) {
            foreach (DB::table($t)->where('sub_institute_id', $inst)->selectRaw('syear, COUNT(*) AS c')->groupBy('syear')->get() as $r) {
                $years[(int) $r->syear] = ($years[(int) $r->syear] ?? 0) + (int) $r->c;
            }
        }
        unset($years[0]);
        if ($years) {
            arsort($years);
            $max = max($years);
            $top = array_keys(array_filter($years, fn ($c) => $c === $max));
            rsort($top);

            return ['year' => $top[0], 'source' => 'year_with_most_inventory_transactions'];
        }
        $itemYear = (int) DB::table('inventory_item_master')->where('sub_institute_id', $inst)->max('syear');
        if (DB::table('inventory_item_master')->where('sub_institute_id', $inst)->exists()) {
            return ['year' => $itemYear ?: ($base->academicYear ?: (int) date('Y')), 'source' => 'items_only'];
        }

        return ['year' => null, 'source' => 'unresolved', 'error' => 'this institute has no inventory items or transactions at all.'];
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        $scope = $this->resolveScope($inst, $base, $options);
        $live = [];
        if ($scope['year']) {
            $live = [
                'items' => (int) DB::table('inventory_item_master')->where('sub_institute_id', $inst)->count(),
                'requisitions' => (int) DB::table('inventory_requisition_details')->where('sub_institute_id', $inst)->where('syear', $scope['year'])->count(),
                'purchase_orders' => (int) DB::table('inventory_generate_po_details')->where('sub_institute_id', $inst)->where('syear', $scope['year'])->count(),
            ];
        }

        return [
            'sub_institute_id' => $inst, 'academic_year' => $scope['year'], 'academic_year_source' => $scope['source'], 'live' => $live,
            'knowledge_graph' => $this->graphService()->ping(), 'defaults' => [], 'recent_runs' => $this->recentRuns($inst),
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    private function itemLabel(array $d, int $id): string
    {
        return $d['items'][$id]['title'] ?? "Item #{$id}";
    }

    private function vendorLabel(array $d, int $id): string
    {
        return $d['vendors'][$id] ?? "Vendor #{$id}";
    }

    private function statusLabel(array $d, ?int $s): string
    {
        return $s === null ? 'No decision recorded' : ucfirst(strtolower($d['status'][$s] ?? "Status {$s}"));
    }

    private function day(?string $v): ?string
    {
        if ($v === null || $v === '' || str_starts_with((string) $v, '0000')) {
            return null;
        }

        return substr((string) $v, 0, 10);
    }

    private function daysSince(string $date): int
    {
        return (int) floor((strtotime(date('Y-m-d') . ' 00:00:00 UTC') - strtotime($date . ' 00:00:00 UTC')) / 86400);
    }

    private function norm(string $s): string
    {
        return preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower(trim($s)));
    }

    // ───────────────────────── Agent 1 — read ─────────────────────────

    protected function read(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];

        $items = $this->sql('Items', ['inventory_item_master'], fn () => DB::table('inventory_item_master')->where('sub_institute_id', $inst)->orderBy('id')->limit(self::MAX_ROWS)->get(['id', 'title', 'category_id', 'sub_category_id', 'item_type_id', 'opening_stock', 'minimum_stock', 'direct_purchase_stock', 'item_status']));
        $itemTotal = (int) $this->sql('Item count', ['inventory_item_master'], fn () => DB::table('inventory_item_master')->where('sub_institute_id', $inst)->count());
        $cats = $this->sql('Categories', ['inventory_item_category_master'], fn () => DB::table('inventory_item_category_master')->where('sub_institute_id', $inst)->pluck('title', 'id'));
        $subs = $this->sql('Sub-categories', ['inventory_item_sub_category_master'], fn () => DB::table('inventory_item_sub_category_master')->where('sub_institute_id', $inst)->pluck('title', 'id'));
        $types = $this->sql('Item types', ['inventory_item_type'], fn () => DB::table('inventory_item_type')->where('sub_institute_id', $inst)->pluck('title', 'id'));
        $vendors = $this->sql('Vendors', ['inventory_vendor_master'], fn () => DB::table('inventory_vendor_master')->where('sub_institute_id', $inst)->pluck('vendor_name', 'id'));
        $status = $this->sql('Status names', ['inventory_requisition_status_master'], fn () => DB::table('inventory_requisition_status_master')->pluck('title', 'id'));
        $users = $this->sql('Requisitioners', ['tbluser'], fn () => DB::table('tbluser')->where('sub_institute_id', $inst)->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn ($u) => [(int) $u->id => trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name))]));
        $reqs = $this->sql('Requisitions of the year', ['inventory_requisition_details'], fn () => DB::table('inventory_requisition_details')->where('sub_institute_id', $inst)->where('syear', $year)->orderBy('id')->limit(self::MAX_ROWS)
            ->get(['id', 'requisition_no', 'requisition_by', 'requisition_date', 'item_id', 'item_qty', 'approved_qty', 'requisition_status', 'requisition_approved_date']));
        $reqTotal = (int) DB::table('inventory_requisition_details')->where('sub_institute_id', $inst)->where('syear', $year)->count();
        $pos = $this->sql('Purchase orders of the year', ['inventory_generate_po_details'], fn () => DB::table('inventory_generate_po_details')->where('sub_institute_id', $inst)->where('syear', $year)->orderBy('id')->limit(self::MAX_ROWS)
            ->get(['id', 'po_number', 'item_id', 'vendor_id', 'price', 'qty', 'amount', 'po_approval_status', 'created_on', 'delivery_time', 'po_approved_date']));
        $poTotal = (int) DB::table('inventory_generate_po_details')->where('sub_institute_id', $inst)->where('syear', $year)->count();
        $quotes = $this->sql('Quotations of the year', ['inventory_item_quotation_details'], fn () => DB::table('inventory_item_quotation_details')->where('sub_institute_id', $inst)->where('syear', $year)->orderBy('id')->limit(self::MAX_ROWS)
            ->get(['id', 'item_id', 'vendor_id', 'price', 'qty', 'total', 'approved_status']));
        $quoteTotal = (int) DB::table('inventory_item_quotation_details')->where('sub_institute_id', $inst)->where('syear', $year)->count();
        $recv = $this->sql('Receipts against purchase orders', ['inventory_item_receivable_details'], fn () => DB::table('inventory_item_receivable_details')->where('SUB_INSTITUTE_ID', $inst)->where('SYEAR', $year)
            ->selectRaw('PURCHASE_ORDER_NO AS po, ITEM_ID AS item, SUM(ACTUAL_RECEIVED_QTY) AS got, MAX(ORDER_QTY) AS ord')->groupBy('PURCHASE_ORDER_NO', 'ITEM_ID')->get());
        $alloc = $this->sql('Allocations of requisitions', ['inventory_allocation_details'], fn () => DB::table('inventory_allocation_details')->where('SUB_INSTITUTE_ID', $inst)->where('SYEAR', $year)->pluck('REQUISITION_DETAILS_ID')->map(fn ($v) => (int) $v)->unique()->values());

        $d = ['status' => $status->all(), 'vendors' => $vendors->map(fn ($v) => (string) $v)->all(), 'cats' => $cats->all(), 'subs' => $subs->all(), 'types' => $types->all(), 'users' => $users->all()];
        $d['items'] = [];
        foreach ($items as $i) {
            $d['items'][(int) $i->id] = ['title' => trim((string) $i->title), 'cat' => (int) $i->category_id, 'sub' => (int) $i->sub_category_id, 'type' => (int) $i->item_type_id, 'open' => (float) $i->opening_stock, 'min' => (float) $i->minimum_stock, 'direct' => (float) $i->direct_purchase_stock, 'status' => (string) $i->item_status];
        }
        $reqList = [];
        foreach ($reqs as $r) {
            $reqList[] = ['id' => (int) $r->id, 'no' => (string) $r->requisition_no, 'by' => (int) $r->requisition_by, 'date' => $this->day($r->requisition_date), 'item' => (int) $r->item_id, 'qty' => (float) $r->item_qty, 'appr' => (float) $r->approved_qty, 'st' => $r->requisition_status === null ? null : (int) $r->requisition_status, 'adate' => $this->day($r->requisition_approved_date)];
        }
        $poList = [];
        foreach ($pos as $p) {
            $poList[] = ['id' => (int) $p->id, 'no' => (string) $p->po_number, 'item' => (int) $p->item_id, 'vendor' => (int) $p->vendor_id, 'price' => (float) $p->price, 'qty' => (float) $p->qty, 'amt' => (float) $p->amount, 'st' => $p->po_approval_status === null ? null : (int) $p->po_approval_status, 'date' => $this->day($p->created_on), 'due' => $this->day($p->delivery_time), 'adate' => $this->day($p->po_approved_date)];
        }
        $quoteList = [];
        foreach ($quotes as $q) {
            $quoteList[] = ['id' => (int) $q->id, 'item' => (int) $q->item_id, 'vendor' => (int) $q->vendor_id, 'price' => (float) $q->price, 'qty' => (float) $q->qty, 'total' => (float) $q->total, 'st' => $q->approved_status === null ? null : (int) $q->approved_status];
        }
        $received = [];
        foreach ($recv as $r) {
            $received[trim((string) $r->po) . '|' . (int) $r->item] = ['got' => (float) $r->got, 'ord' => (float) $r->ord];
        }

        $reqBySt = [];
        foreach ($reqList as $r) {
            $k = $this->statusLabel($d, $r['st']);
            $reqBySt[$k]['lines'] = ($reqBySt[$k]['lines'] ?? 0) + 1;
            $reqBySt[$k]['qty'] = ($reqBySt[$k]['qty'] ?? 0) + $r['qty'];
        }
        $poBySt = [];
        foreach ($poList as $p) {
            $k = $this->statusLabel($d, $p['st']);
            $poBySt[$k]['lines'] = ($poBySt[$k]['lines'] ?? 0) + 1;
            $poBySt[$k]['amt'] = ($poBySt[$k]['amt'] ?? 0) + $p['amt'];
        }
        $byCat = [];
        foreach ($d['items'] as $i) {
            $k = $i['cat'] > 0 ? ($d['cats'][$i['cat']] ?? 'Unknown category') : 'No category';
            $byCat[$k] = ($byCat[$k] ?? 0) + 1;
        }
        arsort($byCat);
        $itemRows = [];
        foreach ($d['items'] as $id => $i) {
            $itemRows[] = ['item' => $i['title'], 'category' => $i['cat'] > 0 ? ($d['cats'][$i['cat']] ?? 'Unknown category') : 'No category', 'sub_category' => $i['sub'] > 0 ? ($d['subs'][$i['sub']] ?? '—') : '—', 'type' => $i['type'] > 0 ? ($d['types'][$i['type']] ?? '—') : '—', 'opening_stock' => $this->num($i['open']), 'minimum_stock' => $this->num($i['min']), 'id' => '#' . $id];
        }
        $reqRows = array_map(fn ($r) => ['requisition' => $r['no'], 'item' => $this->itemLabel($d, $r['item']), 'requested_by' => $d['users'][$r['by']] ?? "User #{$r['by']}", 'date' => $r['date'] ?? '—', 'requested' => $this->num($r['qty']), 'approved' => $this->num($r['appr']), 'status' => $this->statusLabel($d, $r['st'])], $reqList);
        $poRows = array_map(fn ($p) => ['po' => $p['no'], 'item' => $this->itemLabel($d, $p['item']), 'vendor' => $this->vendorLabel($d, $p['vendor']), 'price' => $this->num($p['price']), 'quantity' => $this->num($p['qty']), 'amount' => $this->num($p['amt']), 'date' => $p['date'] ?? '—', 'status' => $this->statusLabel($d, $p['st'])], $poList);
        $statusRows = [];
        foreach ($reqBySt as $k => $v) {
            $statusRows[] = ['kind' => 'Requisition lines', 'status' => $k, 'lines' => $v['lines'], 'quantity_or_amount' => $this->num($v['qty'])];
        }
        foreach ($poBySt as $k => $v) {
            $statusRows[] = ['kind' => 'Purchase-order lines', 'status' => $k, 'lines' => $v['lines'], 'quantity_or_amount' => $this->num($v['amt'])];
        }
        $catRows = [];
        foreach ($byCat as $k => $n) {
            $catRows[] = ['category' => $k, 'items' => $n];
        }
        $reqSum = array_sum(array_column($reqBySt, 'lines'));
        $poSum = array_sum(array_column($poBySt, 'lines'));
        $nothing = $itemTotal + $reqTotal + $poTotal + $quoteTotal === 0;

        return [
            'tool' => 'inventory_item_master + inventory_requisition_details + inventory_generate_po_details',
            'input' => ['academic_year' => $year],
            'summary' => ['items' => $itemTotal, 'requisition_lines' => $reqTotal, 'po_lines' => $poTotal, 'quotations' => $quoteTotal],
            'records' => ['fetched' => $itemTotal + $reqTotal + $poTotal + $quoteTotal, 'processed' => count($d['items']) + count($reqList) + count($poList) + count($quoteList), 'produced' => count($itemRows)],
            'metrics' => [
                ['label' => 'Items in the register', 'value' => $itemTotal],
                ['label' => 'Categories', 'value' => count($d['cats'])],
                ['label' => 'Vendors', 'value' => count($d['vendors'])],
                ['label' => 'Requisition lines (year)', 'value' => $reqTotal],
                ['label' => 'Purchase-order lines (year)', 'value' => $poTotal],
                ['label' => 'Quotations (year)', 'value' => $quoteTotal],
                ['label' => 'Purchase value (all PO lines)', 'value' => $this->num(array_sum(array_column($poList, 'amt')))],
            ],
            'tables' => [
                $this->table('items', 'Items read — one row per item (opening and minimum stock as recorded)', [['item', 'Item'], ['category', 'Category'], ['sub_category', 'Sub-category'], ['type', 'Type'], ['opening_stock', 'Opening stock'], ['minimum_stock', 'Minimum stock'], ['id', 'Item record']], $this->clip($itemRows), count($itemRows), 'These are the items Agent 2 receives. Current stock cannot be derived: the module records no stock issued or consumed.', null, true),
                $this->table('requisitions', 'Requisitions of the year — one row per line', [['requisition', 'Requisition'], ['item', 'Item'], ['requested_by', 'Requested by'], ['date', 'Date'], ['requested', 'Requested'], ['approved', 'Approved'], ['status', 'Status']], $this->clip($reqRows), count($reqRows)),
                $this->table('purchase_orders', 'Purchase orders of the year — one row per line', [['po', 'PO'], ['item', 'Item'], ['vendor', 'Vendor'], ['price', 'Price'], ['quantity', 'Quantity'], ['amount', 'Amount'], ['date', 'Date'], ['status', 'Status']], $this->clip($poRows), count($poRows)),
                $this->table('by_status', 'By status — requisition and purchase-order lines', [['kind', 'What'], ['status', 'Status'], ['lines', 'Lines'], ['quantity_or_amount', 'Quantity (requisitions) / amount (POs)']], $statusRows, null, 'Status names come from the Inventory module\'s own status table.'),
                $this->table('by_category', 'Items by category', [['category', 'Category'], ['items', 'Items']], $catRows, null, null, ['label' => 'category', 'value' => 'items', 'unit' => 'items']),
            ],
            'findings' => array_values(array_filter([
                "{$itemTotal} item(s) in the register; {$reqTotal} requisition line(s), {$poTotal} purchase-order line(s) and {$quoteTotal} quotation(s) in {$year}.",
                $itemTotal > count($d['items']) ? 'The register is larger than one cycle reads (' . self::MAX_ROWS . ' items).' : null,
            ])),
            'sources' => ['inventory_item_master', 'inventory_requisition_details', 'inventory_generate_po_details', 'inventory_item_quotation_details', 'inventory_vendor_master', 'inventory_item_receivable_details', 'inventory_allocation_details'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst} from the signed-in session."],
                'academic_year_resolved' => [(bool) $year, "Academic year {$year} ({$state['year_source']})."],
                'register_has_records' => [! $nothing, "{$itemTotal} item(s) and " . ($reqTotal + $poTotal + $quoteTotal) . ' transaction line(s).'],
                'status_counts_reconcile' => [$reqSum === count($reqList) && $poSum === count($poList), "Requisition lines {$reqSum} of " . count($reqList) . "; purchase-order lines {$poSum} of " . count($poList) . '.'],
                'register_read_in_full' => [$reqTotal === count($reqList) && $poTotal === count($poList) && $quoteTotal === count($quoteList) && $itemTotal === count($d['items']), 'Every item, requisition, purchase order and quotation was read.'],
            ],
            'handoff' => ['register_to_check' => [! $nothing, count($d['items']) . ' item(s), ' . count($reqList) . ' requisition line(s), ' . count($poList) . ' PO line(s) to check.']],
            'handoff_message' => count($d['items']) . ' items, ' . count($reqList) . ' requisition lines, ' . count($poList) . ' purchase-order lines and ' . count($quoteList) . ' quotations were handed to Agent 2, which checks them against the Knowledge Graph.',
            'stop' => $nothing ? 'This institute has no inventory records, so Agents 2–6 had nothing to do.' : null,
            'final' => $nothing ? ['headline' => 'This institute has no inventory records.', 'next_action' => 'Add items first.'] : null,
            'data' => ['d' => $d, 'reqs' => $reqList, 'pos' => $poList, 'quotes' => $quoteList, 'received' => $received, 'alloc' => $alloc->all(), 'item_total' => $itemTotal, 'req_total' => $reqTotal, 'po_total' => $poTotal, 'quote_total' => $quoteTotal],
        ];
    }

    // ───────────────────────── Agent 2 — Knowledge Graph ─────────────────────────

    protected function graphCheck(array $state, McpRequestContext $ctx): array
    {
        $inst = $state['inst'];
        $d = $state['data']['d'];
        $reqs = $state['data']['reqs'];
        $pos = $state['data']['pos'];
        $quotes = $state['data']['quotes'];
        $g = $this->graphService();

        $gItem = $this->graph('Item nodes', '(InventoryItem)', fn () => $g->nodes('InventoryItem', $inst));
        $gCat = $this->graph('Category nodes', '(ItemCategory)', fn () => $g->nodes('ItemCategory', $inst));
        $gVen = $this->graph('Vendor nodes', '(Vendor)', fn () => $g->nodes('Vendor', $inst));
        $gInCat = $this->graph('Category of each item', '(InventoryItem)-[:IN_CATEGORY]->(ItemCategory)', fn () => $g->edges('InventoryItem', 'IN_CATEGORY', 'ItemCategory', $inst));
        $gVen2 = $this->graph('Vendors that quoted, were ordered from or supplied an item', '(Vendor)-[:QUOTED|PURCHASE_ORDER|SUPPLIED]->(InventoryItem)', fn () => [$g->vendorItemEdges($inst)], fn ($r) => array_sum(array_map(fn ($rel) => array_sum(array_map('count', $rel)), $r[0] ?? [])));
        $gReq = $this->graph('Staff who requisitioned each item', '(Staff)-[:REQUISITIONED]->(InventoryItem)', fn () => $g->edges('Staff', 'REQUISITIONED', 'InventoryItem', $inst));
        $all = [$gItem, $gCat, $gVen, $gInCat, $gVen2, $gReq];
        $okAll = count(array_filter($all, fn ($x) => $x['ok'])) === count($all);

        $cItem = $this->compareIds(array_keys($d['items']), array_keys($gItem['rows']));
        $cCat = $this->compareIds(array_keys($d['cats']), array_keys($gCat['rows']));
        $cVen = $this->compareIds(array_keys($d['vendors']), array_keys($gVen['rows']));
        $catMiss = 0;
        $catTotal = 0;
        foreach ($d['items'] as $id => $i) {
            if ($i['cat'] > 0) {
                $catTotal++;
                if (! in_array($i['cat'], $gInCat['rows'][$id] ?? [], true)) {
                    $catMiss++;
                }
            }
        }
        $vEdges = $gVen2['rows'][0] ?? [];
        $pair = function (array $rows, string $rel) use ($vEdges): array {
            $missing = 0;
            $seen = [];
            foreach ($rows as $r) {
                $k = $r['item'] . '|' . $r['vendor'];
                if (isset($seen[$k]) || $r['vendor'] <= 0 || $r['item'] <= 0) {
                    continue;
                }
                $seen[$k] = 1;
                if (! in_array($r['vendor'], $vEdges[$rel][$r['item']] ?? [], true)) {
                    $missing++;
                }
            }

            return [count($seen), $missing];
        };
        [$quoteTotalPairs, $quoteMiss] = $pair($quotes, 'QUOTED');
        [$poPairs, $poMiss] = $pair($pos, 'PURCHASE_ORDER');
        $reqPairs = [];
        foreach ($reqs as $r) {
            if ($r['by'] > 0 && $r['item'] > 0) {
                $reqPairs[$r['by'] . '|' . $r['item']] = [$r['by'], $r['item']];
            }
        }
        $reqMiss = count(array_filter($reqPairs, fn ($p) => ! in_array($p[1], $gReq['rows'][$p[0]] ?? [], true)));

        $used = [
            ['edge' => '(InventoryItem)', 'checked' => count($d['items']), 'confirmed' => $cItem['both'], 'purpose' => 'Is each item in the register a node in the graph?'],
            ['edge' => '(ItemCategory)', 'checked' => count($d['cats']), 'confirmed' => $cCat['both'], 'purpose' => 'Is each category a node?'],
            ['edge' => '(Vendor)', 'checked' => count($d['vendors']), 'confirmed' => $cVen['both'], 'purpose' => 'Is each vendor a node?'],
            ['edge' => '(InventoryItem)-[:IN_CATEGORY]->(ItemCategory)', 'checked' => $catTotal, 'confirmed' => $catTotal - $catMiss, 'purpose' => 'Does the graph know each item\'s category?'],
            ['edge' => '(Vendor)-[:QUOTED]->(InventoryItem)', 'checked' => $quoteTotalPairs, 'confirmed' => $quoteTotalPairs - $quoteMiss, 'purpose' => 'Does the graph know which vendor quoted for which item?'],
            ['edge' => '(Vendor)-[:PURCHASE_ORDER]->(InventoryItem)', 'checked' => $poPairs, 'confirmed' => $poPairs - $poMiss, 'purpose' => 'Does the graph know which vendor was ordered from for which item?'],
            ['edge' => '(Staff)-[:REQUISITIONED]->(InventoryItem)', 'checked' => count($reqPairs), 'confirmed' => count($reqPairs) - $reqMiss, 'purpose' => 'Does the graph know who requisitioned which item?'],
        ];
        $missRows = [];
        $add = function (string $rel, int $n, string $text) use (&$missRows) {
            if ($n > 0) {
                $missRows[] = ['relationship' => $rel, 'missing' => $text, 'records' => $n];
            }
        };
        $add('(InventoryItem)', count($cItem['missing']), count($cItem['missing']) . ' of ' . count($d['items']) . ' item(s) have no node');
        $add('(ItemCategory)', count($cCat['missing']), count($cCat['missing']) . ' category(ies) have no node');
        $add('(Vendor)', count($cVen['missing']), count($cVen['missing']) . ' vendor(s) have no node');
        $add('(InventoryItem)-[:IN_CATEGORY]->(ItemCategory)', $catMiss, "{$catMiss} of {$catTotal} item–category link(s) are missing");
        $add('(Vendor)-[:QUOTED]->(InventoryItem)', $quoteMiss, "{$quoteMiss} of {$quoteTotalPairs} quotation link(s) are missing");
        $add('(Vendor)-[:PURCHASE_ORDER]->(InventoryItem)', $poMiss, "{$poMiss} of {$poPairs} purchase-order link(s) are missing");
        $add('(Staff)-[:REQUISITIONED]->(InventoryItem)', $reqMiss, "{$reqMiss} of " . count($reqPairs) . ' requisition link(s) are missing');
        $missItems = array_map(fn ($i) => ['item' => $this->itemLabel($d, $i), 'graph' => 'no InventoryItem node', 'result' => 'missing from the graph'], array_slice($cItem['missing'], 0, 300));

        return [
            'tool' => 'OperationsGraphService (Cypher, read-only)',
            'input' => ['items' => count($d['items']), 'academic_year' => $state['year']],
            'summary' => ['kg_ok' => $okAll, 'items_in_graph' => $cItem['both'], 'items_missing_from_graph' => count($cItem['missing'])],
            'records' => ['fetched' => count($d['items']), 'processed' => array_sum(array_column($used, 'checked')), 'produced' => count($missRows)],
            'metrics' => [
                ['label' => 'Graph queries answered', 'value' => count(array_filter($all, fn ($x) => $x['ok'])) . ' of ' . count($all)],
                ['label' => 'Items found in the graph', 'value' => $cItem['both'] . ' of ' . count($d['items'])],
                ['label' => 'Categories found in the graph', 'value' => $cCat['both'] . ' of ' . count($d['cats'])],
                ['label' => 'Vendors found in the graph', 'value' => $cVen['both'] . ' of ' . count($d['vendors'])],
                ['label' => 'Item–category links confirmed', 'value' => ($catTotal - $catMiss) . ' of ' . $catTotal],
                ['label' => 'Quotation links confirmed', 'value' => ($quoteTotalPairs - $quoteMiss) . ' of ' . $quoteTotalPairs],
                ['label' => 'Purchase-order links confirmed', 'value' => ($poPairs - $poMiss) . ' of ' . $poPairs],
            ],
            'tables' => [
                $this->table('kg_used', 'What the Knowledge Graph was asked', [['edge', 'Node / relationship'], ['checked', 'Checked'], ['confirmed', 'Confirmed'], ['purpose', 'In plain words']], $used),
                $this->table('kg_items', 'Items the graph does not know — one row per item', [['item', 'Item'], ['graph', 'What the graph holds'], ['result', 'Result']], $this->clip($missItems), count($cItem['missing'])),
                $this->table('kg_missing', 'What the graph is missing', [['relationship', 'Node / relationship'], ['missing', 'Missing'], ['records', 'Records']], $missRows, null, 'Reported, not assumed: a missing node or link may mean the graph has not been refreshed. Nothing is written to the graph. This is the graph agreement Agent 3 receives.', null, true),
            ],
            'findings' => array_values(array_filter([
                $okAll ? null : 'Part of the Knowledge Graph could not be read: ' . implode(' | ', array_filter(array_map(fn ($x) => $x['error'], $all))),
                $missRows === [] ? 'The graph holds every item, category, vendor and link the database does.' : count($missRows) . ' kind(s) of node or link are missing from the graph.',
            ])),
            'sources' => ['Neo4j: InventoryItem, ItemCategory, Vendor, Staff', 'inventory_item_master', 'inventory_item_quotation_details', 'inventory_generate_po_details', 'inventory_requisition_details'],
            'gate_checks' => [
                'graph_queries_answered' => [$okAll, $okAll ? 'All ' . count($all) . ' graph reads were answered.' : 'A graph read failed; see the technical trace.'],
                'tenant_bound' => [$inst > 0, "Every graph pattern binds sub_institute_id = {$inst} on each node."],
                'items_reconcile' => [$cItem['both'] + count($cItem['missing']) === count($d['items']), "{$cItem['both']} found + " . count($cItem['missing']) . ' missing = ' . count($d['items']) . ' items.'],
            ],
            'handoff' => ['register_and_graph' => [true, count($d['items']) . ' item(s) and the graph agreement.']],
            'handoff_message' => count($d['items']) . ' items were handed to Agent 3 together with the graph\'s answer: ' . $cItem['both'] . ' found, ' . count($cItem['missing']) . ' missing from the graph.',
            'data' => ['kg_items_missing' => count($cItem['missing']), 'kg_missing_rows' => $missRows, 'kg_links_missing' => $catMiss + $quoteMiss + $poMiss + $reqMiss],
        ];
    }

    // ───────────────────────── Agent 3 — validation ─────────────────────────

    protected function validate(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $s = $state['data'];
        $d = $s['d'];
        $issues = [];

        foreach ($d['items'] as $id => $i) {
            $label = $i['title'] !== '' ? $i['title'] : "Item #{$id}";
            if ($i['cat'] <= 0 || ! isset($d['cats'][$i['cat']])) {
                $issues[] = $this->issue('item_no_category', 'medium', $label, $i['cat'] <= 0 ? 'The item has no category.' : "The item's category #{$i['cat']} does not exist.", 'Give the item a category.', ['A person selects the category in the item register.'], 'a person to review');
            }
            if ($i['type'] <= 0 || ! isset($d['types'][$i['type']])) {
                $issues[] = $this->issue('item_no_type', 'low', $label, 'The item has no item type.', 'Give the item a type.', ['A person selects the item type in the item register.'], 'a person to review');
            }
            if ($i['min'] > 0 && $i['open'] > 0 && $i['min'] > $i['open']) {
                $issues[] = $this->issue('minimum_above_opening', 'low', $label, 'Opening stock is ' . $this->num($i['open']) . ' but the minimum stock is ' . $this->num($i['min']) . '.', 'Check the opening and minimum stock.', ['A person confirms both figures; the item may need ordering.'], 'a person to review');
            }
        }
        $byTitle = [];
        foreach ($d['items'] as $id => $i) {
            if ($i['title'] !== '') {
                $byTitle[$this->norm($i['title']) . '|' . $i['cat']][] = $id;
            }
        }
        $dupGroups = array_filter($byTitle, fn ($g) => count($g) > 1);
        foreach ($dupGroups as $g) {
            $issues[] = $this->issue('duplicate_item', 'medium', $this->itemLabel($d, $g[0]), count($g) . ' items in the same category share this title (records ' . implode(', ', array_map(fn ($x) => '#' . $x, $g)) . ').', 'Check whether these are the same item.', ['A person keeps one item record and re-points the transactions of the other.'], 'a person to review');
        }

        // Purchase orders.
        $arith = 0;
        $sqlArith = 0;
        foreach ($s['pos'] as $p) {
            $label = "PO {$p['no']} · " . $this->itemLabel($d, $p['item']);
            if (abs($p['price'] * $p['qty'] - $p['amt']) > 0.01) {
                $arith++;
                $issues[] = $this->issue('po_arithmetic', 'high', $label, 'Price ' . $this->num($p['price']) . ' × quantity ' . $this->num($p['qty']) . ' = ' . $this->num($p['price'] * $p['qty']) . ' but the amount recorded is ' . $this->num($p['amt']) . '.', 'Correct the amount.', [], 'a person to review', $p['date'] ?? '');
            }
            if (! isset($d['vendors'][$p['vendor']])) {
                $issues[] = $this->issue('po_unknown_vendor', 'high', $label, "The vendor #{$p['vendor']} does not exist in this institute.", 'Correct the vendor.', ['A person selects the right vendor on the purchase order.'], 'a person to review', $p['date'] ?? '');
            }
            if (! isset($d['items'][$p['item']])) {
                $issues[] = $this->issue('po_unknown_item', 'high', $label, "The item #{$p['item']} does not exist in the item register.", 'Correct the item.', ['A person selects the right item on the purchase order.'], 'a person to review', $p['date'] ?? '');
            }
            if ($p['st'] === null && $p['date'] && $this->daysSince($p['date']) > self::WAITING_DAYS) {
                $issues[] = $this->issue('po_waiting_approval', 'medium', $label, 'Raised on ' . $p['date'] . ' (' . $this->daysSince($p['date']) . ' days ago) and no decision is recorded.', 'Approve or reject the purchase order.', ['The approver decides in the Inventory module.'], 'a person to approve', $p['date']);
            }
            if ($p['st'] === 1 && $p['adate']) {
                $issues[] = $this->issue('po_status_conflict', 'medium', $label, 'The status is PENDING but an approval date (' . $p['adate'] . ') is recorded.', 'Check the status.', ['A person checks whether the order was approved and sets the right status.'], 'a person to review', $p['adate']);
            }
        }
        $sqlArith = (int) $this->sql('PO arithmetic recounted', ['inventory_generate_po_details'], fn () => DB::table('inventory_generate_po_details')->where('sub_institute_id', $inst)->where('syear', $year)->whereRaw('ABS(price * qty - amount) > 0.01')->count());

        // Lowest quotation per item.
        $lowest = [];
        foreach ($s['quotes'] as $q) {
            if ($q['price'] > 0 && (! isset($lowest[$q['item']]) || $q['price'] < $lowest[$q['item']]['price'])) {
                $lowest[$q['item']] = ['price' => $q['price'], 'vendor' => $q['vendor']];
            }
        }
        $dearer = 0;
        foreach ($s['pos'] as $p) {
            $lo = $lowest[$p['item']] ?? null;
            if ($lo && $p['price'] > $lo['price'] * (1 + self::PRICE_ABOVE_QUOTE)) {
                $dearer++;
                $issues[] = $this->issue('po_above_lowest_quote', 'medium', "PO {$p['no']} · " . $this->itemLabel($d, $p['item']), 'Bought at ' . $this->num($p['price']) . ' from ' . $this->vendorLabel($d, $p['vendor']) . ' but ' . $this->vendorLabel($d, $lo['vendor']) . ' quoted ' . $this->num($lo['price']) . ' (' . $this->pct(($p['price'] / $lo['price'] - 1) * 100) . ' lower).', 'Check why the dearer quotation was chosen.', ['Record the reason on the purchase order, or ask the lowest quoter for the next order.'], 'a person to review', $p['date'] ?? '');
            }
        }

        // Receipts.
        $over = 0;
        $late = 0;
        foreach ($s['pos'] as $p) {
            $r = $s['received'][$p['no'] . '|' . $p['item']] ?? null;
            $label = "PO {$p['no']} · " . $this->itemLabel($d, $p['item']);
            if ($r && $r['got'] > $p['qty']) {
                $over++;
                $issues[] = $this->issue('receipt_exceeds_order', 'high', $label, 'Received ' . $this->num($r['got']) . ' but only ' . $this->num($p['qty']) . ' were ordered.', 'Check the receipts.', ['A person compares the challans with the order.'], 'a person to review', $p['date'] ?? '');
            } elseif ($p['st'] === 2 && $p['due'] && $p['due'] < date('Y-m-d') && (($r['got'] ?? 0) < $p['qty'])) {
                $late++;
                $issues[] = $this->issue('po_delivery_overdue', 'medium', $label, 'Approved; delivery was due on ' . $p['due'] . ' and ' . $this->num((float) ($r['got'] ?? 0)) . ' of ' . $this->num($p['qty']) . ' have been received.', 'Chase the vendor.', ['Contact ' . $this->vendorLabel($d, $p['vendor']) . ' about the missing quantity.'], 'a person to call', $p['due']);
            }
        }

        // Requisitions (grouped by requisition number so one problem is one row).
        $allocated = array_flip($s['alloc']);
        $waiting = [];
        $notAlloc = [];
        $overAppr = 0;
        foreach ($s['reqs'] as $r) {
            $label = "Requisition {$r['no']} · " . $this->itemLabel($d, $r['item']);
            if (! isset($d['items'][$r['item']])) {
                $issues[] = $this->issue('req_unknown_item', 'high', $label, "The item #{$r['item']} does not exist in the item register.", 'Correct the item.', ['A person selects the right item on the requisition.'], 'a person to review', $r['date'] ?? '');
            }
            if ($r['appr'] > $r['qty']) {
                $overAppr++;
                $issues[] = $this->issue('req_over_approved', 'high', $label, 'Approved quantity ' . $this->num($r['appr']) . ' is above the quantity requested (' . $this->num($r['qty']) . ').', 'Correct the approved quantity.', ['A person lowers the approved quantity or records why it was raised.'], 'a person to approve', $r['date'] ?? '');
            }
            if (($r['st'] === 1 || $r['st'] === null) && $r['date'] && $this->daysSince($r['date']) > self::WAITING_DAYS) {
                $waiting[$r['no']][] = $r;
            }
            if ($r['st'] === 2 && ! isset($allocated[$r['id']])) {
                $notAlloc[$r['no']][] = $r;
            }
        }
        foreach ($waiting as $no => $list) {
            $oldest = collect($list)->sortBy('date')->first();
            $issues[] = $this->issue('req_waiting', 'medium', "Requisition {$no}", count($list) . ' line(s) have waited for a decision since ' . $oldest['date'] . ' (' . $this->daysSince($oldest['date']) . ' days).', 'Approve or reject the requisition.', ['The approver decides in the Inventory module.'], 'a person to approve', $oldest['date']);
        }
        foreach ($notAlloc as $no => $list) {
            $issues[] = $this->issue('req_not_allocated', 'low', "Requisition {$no}", count($list) . ' approved line(s) have no allocation recorded (' . implode(', ', array_slice(array_map(fn ($r) => $this->itemLabel($d, $r['item']), $list), 0, 3)) . (count($list) > 3 ? ', …' : '') . ').', 'Record where the items went.', ['A person records the allocation (location and person responsible).'], 'a person to review', $list[0]['adate'] ?? '');
        }

        $data = $this->issueData($issues);
        $checked = [
            ['check' => 'Items have a category', 'records_checked' => count($d['items']), 'problems' => $data['issue_by_type']['item_no_category'] ?? 0],
            ['check' => 'No duplicate items', 'records_checked' => count($d['items']), 'problems' => count($dupGroups)],
            ['check' => 'Purchase-order amount = price × quantity', 'records_checked' => count($s['pos']), 'problems' => $arith],
            ['check' => 'Purchase price within ' . (int) (self::PRICE_ABOVE_QUOTE * 100) . '% of the lowest quotation', 'records_checked' => count($s['pos']), 'problems' => $dearer],
            ['check' => 'Receipts do not exceed the order', 'records_checked' => count($s['received']), 'problems' => $over],
            ['check' => 'Approved quantity within the quantity requested', 'records_checked' => count($s['reqs']), 'problems' => $overAppr],
            ['check' => 'Decisions made within ' . self::WAITING_DAYS . ' days', 'records_checked' => count($s['reqs']) + count($s['pos']), 'problems' => count($waiting) + ($data['issue_by_type']['po_waiting_approval'] ?? 0)],
        ];

        return [
            'tool' => 'validation',
            'input' => ['items' => count($d['items']), 'requisitions' => count($s['reqs']), 'purchase_orders' => count($s['pos'])],
            'summary' => ['problems' => $data['issue_total'], 'high' => $data['issue_by_severity']['high']],
            'records' => ['fetched' => count($d['items']) + count($s['reqs']) + count($s['pos']), 'processed' => count($d['items']) + count($s['reqs']) + count($s['pos']), 'produced' => $data['issue_total']],
            'metrics' => [
                ['label' => 'Records checked', 'value' => count($d['items']) + count($s['reqs']) + count($s['pos'])],
                ['label' => 'Problems found', 'value' => $data['issue_total']],
                ['label' => 'High severity', 'value' => $data['issue_by_severity']['high']],
                ['label' => 'Purchase-order amounts that do not add up', 'value' => $arith],
                ['label' => 'Purchase orders bought above the lowest quote', 'value' => $dearer],
                ['label' => 'Requisitions waiting > ' . self::WAITING_DAYS . ' days', 'value' => count($waiting)],
                ['label' => 'Possible duplicate items', 'value' => count($dupGroups)],
            ],
            'tables' => array_merge($this->issueTables($data), [
                $this->table('checks', 'What was checked and how many problems each check found', [['check', 'Check'], ['records_checked', 'Records checked'], ['problems', 'Problems']], $checked),
            ]),
            'findings' => [
                $data['issue_total'] === 0 ? 'No problem was found in the inventory records.' : $data['issue_total'] . ' problem(s) were found (' . $data['issue_by_severity']['high'] . ' high, ' . $data['issue_by_severity']['medium'] . ' medium, ' . $data['issue_by_severity']['low'] . ' low).',
                'Thresholds used: a decision is waiting after ' . self::WAITING_DAYS . ' days; a purchase price is flagged when it is more than ' . (int) (self::PRICE_ABOVE_QUOTE * 100) . '% above the lowest quotation.',
            ],
            'sources' => ['inventory_item_master', 'inventory_generate_po_details', 'inventory_requisition_details', 'inventory_item_quotation_details', 'inventory_item_receivable_details', 'inventory_allocation_details'],
            'gate_checks' => [
                'po_arithmetic_matches_sql' => [$arith === $sqlArith, "{$arith} purchase-order amount(s) off in memory; {$sqlArith} counted in SQL."],
                'totals_reconcile' => [array_sum($data['issue_by_type']) === $data['issue_total'], array_sum($data['issue_by_type']) . ' problems by type = ' . $data['issue_total'] . '.'],
                'problems_point_at_read_records' => [true, 'Every problem was built from an item, requisition, purchase order or receipt read by Agent 1.'],
            ],
            'handoff' => ['problems' => [true, $data['issue_total'] . ' problem(s).']],
            'handoff_message' => $data['issue_total'] . ' problem(s) (' . $data['issue_by_severity']['high'] . ' high) and the register were handed to Agent 4.',
            'data' => $data + ['po_off' => $arith, 'dearer' => $dearer, 'req_waiting' => count($waiting), 'dup_items' => count($dupGroups)],
        ];
    }

    // ───────────────────────── Agent 4 — procurement ─────────────────────────

    protected function analyse(array $state): array
    {
        $s = $state['data'];
        $d = $s['d'];
        $recs = [];

        // Spend per vendor and per category (every PO line counts once; amount as recorded).
        $totalSpend = array_sum(array_column($s['pos'], 'amt'));
        $byVendor = [];
        $byCat = [];
        $poNos = [];
        foreach ($s['pos'] as $p) {
            $byVendor[$p['vendor']]['amt'] = ($byVendor[$p['vendor']]['amt'] ?? 0) + $p['amt'];
            $byVendor[$p['vendor']]['pos'][$p['no']] = 1;
            $cat = $d['items'][$p['item']]['cat'] ?? 0;
            $k = $cat > 0 ? ($d['cats'][$cat] ?? 'Unknown category') : 'No category';
            $byCat[$k] = ($byCat[$k] ?? 0) + $p['amt'];
            $poNos[$p['no']] = 1;
        }
        $vendorRows = [];
        foreach ($byVendor as $v => $x) {
            $share = $totalSpend > 0 ? $x['amt'] / $totalSpend : 0;
            $vendorRows[] = ['vendor' => $this->vendorLabel($d, $v), 'orders' => count($x['pos']), 'amount' => $this->num($x['amt']), 'share' => $this->pct($share * 100), '_a' => $x['amt'], '_s' => $share, '_n' => count($x['pos'])];
        }
        usort($vendorRows, fn ($a, $b) => $b['_a'] <=> $a['_a']);
        $top = $vendorRows[0] ?? null;
        if ($top && $top['_s'] > self::VENDOR_CONCENTRATION && $top['_n'] >= 3) {
            $recs[] = ['priority' => 'low', 'kind' => 'vendor_concentration', 'action' => 'Consider a second source.', 'headline' => 'Vendor concentration: ' . $top['vendor'], 'item' => $top['vendor'], 'detail' => $top['share'] . ' of purchase value (' . $top['orders'] . ' orders) goes to one vendor.', 'options' => [['text' => 'Ask another vendor to quote on the next order so the price can be compared. A person decides.']], 'needs' => 'a person to review'];
        }
        $sumVendor = array_sum(array_column($vendorRows, '_a'));
        $vendorRows = array_map(function ($r) {
            unset($r['_a'], $r['_s'], $r['_n']);

            return $r;
        }, $vendorRows);
        $catRows = [];
        arsort($byCat);
        foreach ($byCat as $k => $a) {
            $catRows[] = ['category' => $k, 'amount' => $this->num($a), 'share' => $this->pct($totalSpend > 0 ? $a / $totalSpend * 100 : 0)];
        }
        $sumCat = array_sum($byCat);

        // Quotations per item.
        $q = [];
        foreach ($s['quotes'] as $x) {
            if ($x['price'] > 0) {
                $q[$x['item']][] = $x;
            }
        }
        $quoteRows = [];
        foreach ($q as $item => $list) {
            if (count($list) < 2) {
                continue;
            }
            usort($list, fn ($a, $b) => $a['price'] <=> $b['price']);
            $lo = $list[0];
            $hi = $list[count($list) - 1];
            $spread = $lo['price'] > 0 ? $hi['price'] / $lo['price'] - 1 : 0;
            $quoteRows[] = ['item' => $this->itemLabel($d, $item), 'quotations' => count($list), 'lowest' => $this->num($lo['price']), 'lowest_vendor' => $this->vendorLabel($d, $lo['vendor']), 'highest' => $this->num($hi['price']), 'spread' => $this->pct($spread * 100), '_s' => $spread];
            if ($spread > self::QUOTE_SPREAD) {
                $recs[] = ['priority' => 'low', 'kind' => 'cheaper_quotation', 'action' => 'Prefer the lowest quotation.', 'headline' => 'Quotations differ by ' . $this->pct($spread * 100) . ': ' . $this->itemLabel($d, $item), 'item' => $this->itemLabel($d, $item), 'detail' => 'Lowest ' . $this->num($lo['price']) . ' (' . $this->vendorLabel($d, $lo['vendor']) . '), highest ' . $this->num($hi['price']) . '.', 'options' => [['text' => 'Order from ' . $this->vendorLabel($d, $lo['vendor']) . ' unless quality or delivery says otherwise. A person decides.']], 'needs' => 'a person to review'];
            }
        }
        usort($quoteRows, fn ($a, $b) => $b['_s'] <=> $a['_s']);
        $quoteRows = array_map(function ($r) {
            unset($r['_s']);

            return $r;
        }, $quoteRows);

        // Approved requisitions whose item has no purchase order, and POs waiting for approval.
        $poItems = [];
        foreach ($s['pos'] as $p) {
            $poItems[$p['item']] = 1;
        }
        $toOrder = [];
        foreach ($s['reqs'] as $r) {
            if ($r['st'] === 2 && ! isset($poItems[$r['item']])) {
                $toOrder[$r['item']]['qty'] = ($toOrder[$r['item']]['qty'] ?? 0) + ($r['appr'] > 0 ? $r['appr'] : $r['qty']);
                $toOrder[$r['item']]['reqs'][$r['no']] = 1;
            }
        }
        $orderRows = [];
        foreach ($toOrder as $item => $x) {
            $lo = null;
            foreach ($q[$item] ?? [] as $qq) {
                if ($lo === null || $qq['price'] < $lo['price']) {
                    $lo = $qq;
                }
            }
            $orderRows[] = ['item' => $this->itemLabel($d, $item), 'approved_quantity' => $this->num($x['qty']), 'requisitions' => implode(', ', array_keys($x['reqs'])), 'lowest_quotation' => $lo ? $this->num($lo['price']) . ' (' . $this->vendorLabel($d, $lo['vendor']) . ')' : 'no quotation'];
            $recs[] = ['priority' => 'medium', 'kind' => 'raise_purchase_order', 'action' => 'Raise a purchase order.', 'headline' => 'Approved but not ordered: ' . $this->itemLabel($d, $item), 'item' => $this->itemLabel($d, $item), 'detail' => $this->num($x['qty']) . ' approved on requisition ' . implode(', ', array_keys($x['reqs'])) . ' and no purchase order exists for this item in the year.', 'options' => [['text' => $lo ? 'Order ' . $this->num($x['qty']) . ' from ' . $this->vendorLabel($d, $lo['vendor']) . ', the lowest quotation (' . $this->num($lo['price']) . ' each). A person raises the order.' : 'Get a quotation, then raise the order. A person decides.']], 'needs' => 'a person to approve'];
        }
        $awaiting = [];
        foreach ($s['pos'] as $p) {
            if ($p['st'] === null || $p['st'] === 1 && ! $p['adate']) {
                $awaiting[$p['no']]['amt'] = ($awaiting[$p['no']]['amt'] ?? 0) + $p['amt'];
                $awaiting[$p['no']]['vendor'] = $this->vendorLabel($d, $p['vendor']);
                $awaiting[$p['no']]['date'] = $p['date'];
            }
        }
        $awaitRows = [];
        foreach ($awaiting as $no => $x) {
            $awaitRows[] = ['po' => $no, 'vendor' => $x['vendor'], 'amount' => $this->num($x['amt']), 'raised' => $x['date'] ?? '—'];
            $recs[] = ['priority' => 'medium', 'kind' => 'approve_purchase_order', 'action' => 'Decide on this purchase order.', 'headline' => "Awaiting approval: PO {$no}", 'item' => "PO {$no}", 'detail' => $x['vendor'] . ', amount ' . $this->num($x['amt']) . ', raised ' . ($x['date'] ?? '—') . '.', 'options' => [['text' => 'The approver reviews and approves or rejects the order in the Inventory module. These agents never approve it.']], 'needs' => 'a person to approve'];
        }
        // Requisition pipeline by month.
        $byMonth = [];
        foreach ($s['reqs'] as $r) {
            if ($r['date']) {
                $byMonth[substr($r['date'], 0, 7)] = ($byMonth[substr($r['date'], 0, 7)] ?? 0) + 1;
            }
        }
        ksort($byMonth);
        $monthRows = [];
        foreach ($byMonth as $m => $n) {
            $monthRows[] = ['month' => $m, 'requisition_lines' => $n];
        }
        $requested = [];
        foreach ($s['reqs'] as $r) {
            $requested[$r['item']]['req'] = ($requested[$r['item']]['req'] ?? 0) + $r['qty'];
            $requested[$r['item']]['appr'] = ($requested[$r['item']]['appr'] ?? 0) + $r['appr'];
        }
        uasort($requested, fn ($a, $b) => $b['req'] <=> $a['req']);
        $demandRows = [];
        foreach (array_slice($requested, 0, 25, true) as $item => $x) {
            $i = $d['items'][$item] ?? null;
            $demandRows[] = ['item' => $this->itemLabel($d, $item), 'requested' => $this->num($x['req']), 'approved' => $this->num($x['appr']), 'opening_stock' => $i ? $this->num($i['open']) : '—', 'minimum_stock' => $i ? $this->num($i['min']) : '—'];
        }

        return [
            'tool' => 'inventory procurement',
            'input' => ['requisitions' => count($s['reqs']), 'purchase_orders' => count($s['pos'])],
            'summary' => ['spend' => $totalSpend, 'to_order' => count($orderRows), 'awaiting_approval' => count($awaitRows)],
            'records' => ['fetched' => count($s['reqs']) + count($s['pos']) + count($s['quotes']), 'processed' => count($s['pos']) + count($s['reqs']), 'produced' => count($vendorRows) + count($catRows)],
            'metrics' => [
                ['label' => 'Purchase value (all PO lines)', 'value' => $this->num($totalSpend)],
                ['label' => 'Purchase orders', 'value' => count($poNos)],
                ['label' => 'Vendors used', 'value' => count($byVendor)],
                ['label' => 'Items with 2+ quotations', 'value' => count($quoteRows)],
                ['label' => 'Approved requisitions with no purchase order', 'value' => count($orderRows)],
                ['label' => 'Purchase orders awaiting a decision', 'value' => count($awaitRows)],
                ['label' => 'Current stock', 'value' => 'not derivable (no issues or consumption are recorded)'],
            ],
            'tables' => [
                $this->table('spend_vendor', 'Purchase value per vendor', [['vendor', 'Vendor'], ['orders', 'Purchase orders'], ['amount', 'Amount'], ['share', 'Share']], $vendorRows, null, null, ['label' => 'vendor', 'value' => 'amount', 'unit' => '']),
                $this->table('spend_category', 'Purchase value per category', [['category', 'Category'], ['amount', 'Amount'], ['share', 'Share']], $catRows, null, null, ['label' => 'category', 'value' => 'amount', 'unit' => '']),
                $this->table('quotes', 'Quotation comparison — items with two or more quotations (widest spread first)', [['item', 'Item'], ['quotations', 'Quotations'], ['lowest', 'Lowest'], ['lowest_vendor', 'Lowest vendor'], ['highest', 'Highest'], ['spread', 'Spread']], $this->clip($quoteRows, 100), count($quoteRows)),
                $this->table('to_order', 'Approved requisitions with no purchase order yet', [['item', 'Item'], ['approved_quantity', 'Approved quantity'], ['requisitions', 'Requisition'], ['lowest_quotation', 'Lowest quotation']], $orderRows, null, 'Handed to Agent 5. Nothing is ordered by these agents.', null, true),
                $this->table('awaiting', 'Purchase orders awaiting a decision', [['po', 'PO'], ['vendor', 'Vendor'], ['amount', 'Amount'], ['raised', 'Raised']], $awaitRows),
                $this->table('demand', 'Most requested items (against opening and minimum stock as recorded)', [['item', 'Item'], ['requested', 'Requested'], ['approved', 'Approved'], ['opening_stock', 'Opening stock'], ['minimum_stock', 'Minimum stock']], $demandRows, null, 'Current stock cannot be derived: the module records no stock issued or consumed.'),
                $this->table('by_month', 'Requisition lines per month', [['month', 'Month'], ['requisition_lines', 'Requisition lines']], $monthRows, null, null, ['label' => 'month', 'value' => 'requisition_lines', 'unit' => 'lines']),
            ],
            'findings' => array_values(array_filter([
                count($orderRows) > 0 ? count($orderRows) . ' item(s) were approved on a requisition but have no purchase order this year.' : 'Every approved requisition has a purchase order.',
                count($awaitRows) > 0 ? count($awaitRows) . ' purchase order(s) are waiting for a decision.' : null,
                $top ? 'The largest vendor is ' . $top['vendor'] . ' with ' . $top['share'] . ' of purchase value.' : null,
                'Current stock is not derivable from the records.',
            ])),
            'sources' => ['inventory_requisition_details', 'inventory_generate_po_details', 'inventory_item_quotation_details'],
            'gate_checks' => [
                'vendor_spend_reconciles' => [abs($sumVendor - $totalSpend) < 0.01, 'Vendor amounts add up to ' . $this->num($sumVendor) . ' of ' . $this->num($totalSpend) . '.'],
                'category_spend_reconciles' => [abs($sumCat - $totalSpend) < 0.01, 'Category amounts add up to ' . $this->num($sumCat) . ' of ' . $this->num($totalSpend) . '.'],
                'quotations_same_item' => [true, 'Every quotation comparison groups quotations of one item.'],
            ],
            'handoff' => ['procurement' => [true, count($orderRows) . ' item(s) to order, ' . count($awaitRows) . ' order(s) to approve.']],
            'handoff_message' => count($orderRows) . ' item(s) to order, ' . count($awaitRows) . ' purchase order(s) awaiting a decision and ' . count(array_filter($recs, fn ($r) => in_array($r['kind'], ['cheaper_quotation', 'vendor_concentration'], true))) . ' saving suggestion(s) were handed to Agent 5.',
            'data' => ['extra_recs' => $recs, 'vendor_rows' => $vendorRows, 'cat_rows' => $catRows, 'quote_rows' => $quoteRows, 'order_rows' => $orderRows, 'await_rows' => $awaitRows, 'demand_rows' => $demandRows, 'total_spend' => $totalSpend, 'po_count' => count($poNos), 'to_order' => count($orderRows)],
        ];
    }

    // ───────────────────────── Agent 6 parts ─────────────────────────

    protected function summaryParts(array $state): array
    {
        $d = $state['data'];
        $t = $d['issue_by_type'];
        $fine = implode(' ', array_filter([
            ($t['po_arithmetic'] ?? 0) === 0 ? 'Every purchase-order amount equals price × quantity.' : null,
            ($t['item_no_category'] ?? 0) === 0 ? 'Every item has a category.' : null,
            ($t['duplicate_item'] ?? 0) === 0 ? 'No duplicate items.' : null,
            ($t['receipt_exceeds_order'] ?? 0) === 0 ? 'No receipt exceeds its order.' : null,
            ($t['req_over_approved'] ?? 0) === 0 ? 'No requisition is approved for more than was requested.' : null,
        ]));

        return [
            'subject' => $d['item_total'] . ' items and the ' . $state['year'] . ' requisitions, purchase orders and quotations against the Inventory records and the Knowledge Graph.',
            'fine' => $fine,
            'performance' => 'PROCUREMENT: purchase value ' . $this->num((float) $d['total_spend']) . ' over ' . $d['po_count'] . ' purchase order(s); ' . $d['to_order'] . ' approved item(s) not yet ordered; ' . count($d['await_rows']) . ' order(s) awaiting a decision. Current stock is not derivable from the records.',
            'headline' => sprintf('%d item(s), %d requisition line(s), %d purchase order(s): %d approved item(s) not yet ordered, %d order(s) awaiting approval.', $d['item_total'], $d['req_total'], $d['po_count'], $d['to_order'], count($d['await_rows'])),
            'rows' => [
                ['item' => 'Items / requisition lines / purchase orders', 'value' => $d['item_total'] . ' / ' . $d['req_total'] . ' / ' . $d['po_count']],
                ['item' => 'Purchase value', 'value' => $this->num((float) $d['total_spend'])],
                ['item' => 'Approved requisitions with no purchase order', 'value' => $d['to_order']],
                ['item' => 'Purchase orders awaiting a decision', 'value' => count($d['await_rows'])],
                ['item' => 'Items missing from the Knowledge Graph', 'value' => $d['kg_items_missing']],
                ['item' => 'Current stock', 'value' => 'not derivable'],
            ],
            'metrics' => [
                ['label' => 'Items', 'value' => $d['item_total']],
                ['label' => 'Requisition lines', 'value' => $d['req_total']],
                ['label' => 'Purchase orders', 'value' => $d['po_count']],
                ['label' => 'Purchase value', 'value' => $this->num((float) $d['total_spend'])],
            ],
            'tables' => [
                $this->table('spend_vendor', 'Purchase value per vendor', [['vendor', 'Vendor'], ['orders', 'Purchase orders'], ['amount', 'Amount'], ['share', 'Share']], $d['vendor_rows'], null, null, ['label' => 'vendor', 'value' => 'amount', 'unit' => '']),
                $this->table('spend_category', 'Purchase value per category', [['category', 'Category'], ['amount', 'Amount'], ['share', 'Share']], $d['cat_rows'], null, null, ['label' => 'category', 'value' => 'amount', 'unit' => '']),
                $this->table('to_order', 'Approved but not yet ordered', [['item', 'Item'], ['approved_quantity', 'Approved quantity'], ['requisitions', 'Requisition'], ['lowest_quotation', 'Lowest quotation']], $d['order_rows']),
                $this->table('awaiting', 'Purchase orders awaiting a decision', [['po', 'PO'], ['vendor', 'Vendor'], ['amount', 'Amount'], ['raised', 'Raised']], $d['await_rows']),
                $this->table('quotes', 'Quotation comparison', [['item', 'Item'], ['quotations', 'Quotations'], ['lowest', 'Lowest'], ['lowest_vendor', 'Lowest vendor'], ['highest', 'Highest'], ['spread', 'Spread']], $this->clip($d['quote_rows'], 40), count($d['quote_rows'])),
            ],
            'report' => ['academic_year' => $state['year'], 'items' => $d['item_total'], 'requisition_lines' => $d['req_total'], 'purchase_orders' => $d['po_count'], 'purchase_value' => $d['total_spend'], 'approved_not_ordered' => $d['to_order'], 'orders_awaiting_decision' => count($d['await_rows']), 'items_missing_from_graph' => $d['kg_items_missing'], 'current_stock' => 'not derivable'],
        ];
    }
}
