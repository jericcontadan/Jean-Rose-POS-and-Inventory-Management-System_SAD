<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Inventory;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\UserAccount;
use App\Support\Period;
use Illuminate\Support\Collection;

/**
 * The numbers and rows of the 6 PDF reports (docs/04-business-rules.md, "PDF reports"). READ ONLY.
 *
 * Counting rules (the same as Sales Records and the Dashboard):
 *  - Only PAID sales and their SOLD items are added to the totals.
 *  - Voided sales (CANCELLED) and voided items are LISTED (grey) but never added to the totals.
 *  - Discounts are split by type: Senior, PWD (sale.discount_amount, with the ID number) and Near-expiry
 *    (subtotal - total_amount - discount_amount, the per-line near-expiry percent).
 *  - A sale belongs to the day it was made (sale_datetime). Only the Void Report uses the day of the void (voided_at).
 * Each method returns plain arrays for the Blade views in resources/views/reports/pdf/.
 */
class ReportService
{
    // The reports, in the order of the Reports page: key => title (also the route {report} values).
    public const TITLES = [
        'sales' => 'Sales Records',
        'summary' => 'Sales Summary',
        'discounts' => 'Senior/PWD Discount Report',
        'voids' => 'Void Report',
        'inventory' => 'Inventory List',
        'audit' => 'Audit Log',
    ];

    // Part of the file name: JeanRose_<name>_2026-11-23_to_2026-11-29.pdf
    public const FILE_NAMES = [
        'sales' => 'SalesRecords',
        'summary' => 'SalesSummary',
        'discounts' => 'SeniorPWD',
        'voids' => 'Voids',
        'inventory' => 'Inventory',
        'audit' => 'AuditLog',
    ];

    // Stock statuses in the order of the Inventory list totals.
    private const STATUSES = [
        StockStatusService::OKAY,
        StockStatusService::LOW,
        StockStatusService::NEAR,
        StockStatusService::EXPIRED,
        StockStatusService::OUT,
    ];

    public function __construct(
        private SaleService $sales,
        private InventoryService $inventory,
        private StockStatusService $status,
        private AuditService $audit,
    ) {
    }

    // ---------- 1. Sales Records ----------

    // Every sale of the period (with the Sales Records filters), grouped by day with a subtotal per day.
    public function salesRecords(Period $period, array $filters = []): array
    {
        $sales = $this->sales->allSalesForPeriod($period, $filters);

        $days = $sales
            ->groupBy(fn (Sale $sale) => $sale->sale_datetime->format('Y-m-d'))
            ->map(fn (Collection $daySales) => [
                'date' => $daySales->first()->sale_datetime->format('l, m/d/Y'),
                'rows' => $daySales->map(fn (Sale $sale) => $this->saleRow($sale))->values(),
                'paid_count' => $daySales->where('sale_status', 'PAID')->count(),
                'total' => round($daySales->where('sale_status', 'PAID')->sum(fn (Sale $s) => (float) $s->total_amount), 2),
            ])
            ->values();

        return [
            'days' => $days,
            'totals' => $this->totals($sales),
            // All money given back in the period with these filters, by the day of the void (SaleService::refundsBetween):
            // the same number as the Sales Records "Refunded" card and the Dashboard.
            'refund' => $this->sales->refundsBetween($period->range(), $filters),
            'discounts' => $this->discountsByType($sales->where('sale_status', 'PAID')),
            'filterText' => $this->salesFilterText($filters),
        ];
    }

    // ---------- 2. Sales Summary ----------

    // Totals, top 5 products, sales per day, discounts by type and refunds of the period.
    public function salesSummary(Period $period): array
    {
        $sales = $this->sales->allSalesForPeriod($period);
        $paid = $sales->where('sale_status', 'PAID');

        $topProducts = $this->topProductsOf($paid, 5);

        // One row for EVERY day of the period (a day with no sale shows 0).
        $byDay = $paid->groupBy(fn (Sale $sale) => $sale->sale_datetime->format('Y-m-d'));
        $perDay = collect();
        for ($day = $period->from->copy(); $day->lte($period->to); $day->addDay()) {
            $daySales = $byDay->get($day->format('Y-m-d'), collect());
            $perDay->push([
                'date' => $day->format('D, m/d/Y'),
                'paid_count' => $daySales->count(),
                'discount' => round($daySales->sum(fn (Sale $s) => (float) $s->subtotal - (float) $s->total_amount), 2),
                'total' => round($daySales->sum(fn (Sale $s) => (float) $s->total_amount), 2),
            ]);
        }

        // Refunds given in the period, by the day of the void (the same "Refunded" as every other page).
        $refund = $this->sales->refundsBetween($period->range());

        return [
            'totals' => $this->totals($sales),
            'topProducts' => $topProducts,
            'perDay' => $perDay,
            'discounts' => $this->discountsByType($paid),
            'refunds' => [
                'item_count' => $refund['item_count'],
                'item_amount' => $refund['items'],
                'sale_count' => $refund['sale_count'],
                'sale_amount' => $refund['cancelled'],
                'total' => $refund['total'],
            ],
        ];
    }

    // The best-selling products of a period: the Sales Summary PDF's Top 5 and the Dashboard's "Top sellers this month".
    public function topProducts(Period $period, int $limit): Collection
    {
        return $this->topProductsOf($this->sales->allSalesForPeriod($period)->where('sale_status', 'PAID'), $limit);
    }

    // Top products by pieces sold (SOLD items of PAID sales; $paid holds PAID sales only). Amount = their line amounts.
    // product_number is the product's current number, so a link to Inventory finds it.
    private function topProductsOf(Collection $paid, int $limit): Collection
    {
        return $paid
            ->flatMap(fn (Sale $sale) => $sale->items->where('item_status', 'SOLD'))
            ->groupBy(fn (SaleItem $item) => $item->batch->product_id)
            ->map(fn (Collection $items) => [
                'product_id' => (int) $items->first()->batch->product_id,
                'product_number' => $items->first()->batch->product->product_number,
                'name' => $items->first()->displayName(),
                'quantity' => (int) $items->sum('quantity'),
                'amount' => round($items->sum(fn (SaleItem $item) => (float) $item->line_amount), 2),
            ])
            ->sortBy([['quantity', 'desc'], ['amount', 'desc'], fn ($a, $b) => strnatcasecmp($a['name'], $b['name'])])
            ->take($limit)
            ->values();
    }

    // ---------- 3. Senior/PWD Discount Report ----------

    // One row per Senior/PWD sale of the period, then totals per type (PAID sales only).
    public function seniorPwd(Period $period): array
    {
        $sales = Sale::whereIn('discount_type', ['SENIOR', 'PWD'])
            ->whereBetween('sale_datetime', $period->range())
            ->orderBy('sale_datetime')
            ->orderBy('sale_id')
            ->get();

        $rows = $sales->map(fn (Sale $sale) => [
            'date' => $sale->sale_datetime->format('m/d/Y h:i A'),
            'receipt' => $sale->receiptNumber(),
            'customer' => $sale->discount_customer_name ?: '-',
            'id_number' => $sale->discount_id_number ?: '-',
            'type' => $sale->discount_type === 'SENIOR' ? 'Senior' : 'PWD',
            // Gross = the amount before the Senior/PWD discount, so Gross - Discount = Net on every row.
            'gross' => round((float) $sale->total_amount + (float) $sale->discount_amount, 2),
            'discount' => round((float) $sale->discount_amount, 2),
            'net' => round((float) $sale->total_amount, 2),
            'voided' => $sale->sale_status === 'CANCELLED',
        ]);

        $paidRows = $rows->where('voided', false);
        $sum = fn (Collection $rows) => [
            'count' => $rows->count(),
            'gross' => round($rows->sum('gross'), 2),
            'discount' => round($rows->sum('discount'), 2),
            'net' => round($rows->sum('net'), 2),
        ];

        return [
            'rows' => $rows,
            'totals' => [
                'Senior' => $sum($paidRows->where('type', 'Senior')),
                'PWD' => $sum($paidRows->where('type', 'PWD')),
            ],
            'grand' => $sum($paidRows),
            'voidedCount' => $rows->where('voided', true)->count(),
        ];
    }

    // ---------- 4. Void Report ----------

    /**
     * One row per voided item or voided sale, by the day of the VOID (voided_at), oldest first.
     *  - Item void: that product, its qty and the money given back (SaleService::itemVoidRefund).
     *  - Whole-sale void: a CANCELLED sale that still had SOLD items; amount = its total at the time of the void.
     *    A sale cancelled because its last item was voided has no SOLD item: its item rows already show it.
     */
    public function voids(Period $period): array
    {
        $range = $period->range();

        $saleRows = Sale::with(['voidedBy', 'items.batch.product'])
            ->where('sale_status', 'CANCELLED')
            ->whereBetween('voided_at', $range)
            ->get()
            ->filter(fn (Sale $sale) => $sale->items->contains('item_status', 'SOLD'))
            ->map(fn (Sale $sale) => [
                'voided_at' => $sale->voided_at,
                'receipt' => $sale->receiptNumber(),
                'what' => 'Whole sale',
                'product' => $this->sales->itemsSummary($sale),
                'quantity' => (int) $sale->items->where('item_status', 'SOLD')->sum('quantity'),
                'amount' => round((float) $sale->total_amount, 2),
                'reason' => $sale->void_reason ?: '-',
                'voided_by' => $sale->voidedBy?->username ?? '-',
            ]);

        $itemRows = SaleItem::with(['sale', 'voidedBy', 'batch.product'])
            ->where('item_status', 'VOIDED')
            ->whereBetween('voided_at', $range)
            ->get()
            ->map(fn (SaleItem $item) => [
                'voided_at' => $item->voided_at,
                'receipt' => $item->sale->receiptNumber(),
                'what' => 'Item',
                'product' => $item->displayName(),
                'quantity' => (int) $item->quantity,
                'amount' => $this->sales->itemVoidRefund($item),
                'reason' => $item->void_reason ?: '-',
                'voided_by' => $item->voidedBy?->username ?? '-',
            ]);

        $rows = $saleRows->concat($itemRows)
            ->sortBy([fn ($a, $b) => $a['voided_at'] <=> $b['voided_at'], ['receipt', 'asc']])
            ->map(fn (array $row) => ['date' => $row['voided_at']->format('m/d/Y h:i A')] + $row)
            ->values();

        return [
            'rows' => $rows,
            'totals' => [
                'sale_count' => $saleRows->count(),
                'item_count' => $itemRows->count(),
                'amount' => round($rows->sum('amount'), 2),
            ],
        ];
    }

    // ---------- 5. Inventory list ----------

    // Every batch with its stock status worked out NOW, then the totals per status. No period: it is today's stock.
    // $search: the Inventory search box (empty = every batch). Same rule as the screen: InventoryService::matchesSearch().
    public function inventory(string $search = ''): array
    {
        $search = trim($search);

        $rows = $this->inventory->rowsForReport()
            ->filter(fn (Inventory $row) => $this->inventory->matchesSearch($search, [
                $row->batch?->product?->product_name,
                $row->batch?->product?->product_number,
                $row->batch?->batch_number,
                $row->batch?->product?->supplier?->supplier_name,
            ]))
            ->map(fn (Inventory $row) => [
                'product' => $row->batch?->product?->product_name ?? '-',
                'batch' => $row->batch?->batch_number ?? '-',
                'expiry' => $row->batch?->expiry_date?->format('m/d/Y') ?? '-',
                'quantity' => (int) $row->quantity_on_hand,
                'status' => $this->status->statusForInventory($row),
            ])
            ->values();

        $totals = collect(self::STATUSES)->mapWithKeys(fn (string $status) => [$status => [
            'batches' => $rows->where('status', $status)->count(),
            'quantity' => (int) $rows->where('status', $status)->sum('quantity'),
        ]]);

        return [
            'rows' => $rows,
            'totals' => $totals,
            'grand' => ['batches' => $rows->count(), 'quantity' => (int) $rows->sum('quantity')],
            // Shown in the PDF header and added to the EXPORT audit row (empty search = no filter line).
            'filterText' => $search === '' ? '' : 'Search: "'.$search.'"',
        ];
    }

    // ---------- 6. Audit log ----------

    // The audit rows of the period, newest first, with the Audit Log filters (user, action).
    public function auditLog(Period $period, ?int $userId = null, ?string $action = null): array
    {
        $rows = $this->audit->forReport($period->from, $period->to, $userId, $action)->map(fn (AuditLog $row) => [
            'date' => $row->created_at->format('m/d/Y h:i A'),
            'user' => $row->user?->username ?? '-',
            'action' => $row->action_type,
            'module' => $row->moduleLabel(), // "Account" for LOGIN / LOGOUT rows (display only)
            'reference' => filled($row->transaction_reference) ? $row->transaction_reference : '-',
            'details' => filled($row->details) ? $row->details : '-',
        ]);

        $filters = array_filter([
            $userId ? 'User: '.(UserAccount::find($userId)?->username ?? '-') : null,
            $action ? 'Action: '.$action : null,
        ]);

        return ['rows' => $rows, 'filterText' => implode(' · ', $filters)];
    }

    // ---------- Helpers shared by the reports ----------

    // Totals of a list of sales: money from PAID sales only, CANCELLED ones only counted.
    private function totals(Collection $sales): array
    {
        $paid = $sales->where('sale_status', 'PAID');
        $cancelled = $sales->where('sale_status', 'CANCELLED');

        return [
            'paid_count' => $paid->count(),
            'cancelled_count' => $cancelled->count(),
            'items_sold' => (int) $paid->sum(fn (Sale $s) => $s->items->where('item_status', 'SOLD')->sum('quantity')),
            'gross' => round($paid->sum(fn (Sale $s) => (float) $s->subtotal), 2),
            'discount' => round($paid->sum(fn (Sale $s) => (float) $s->subtotal - (float) $s->total_amount), 2),
            'net' => round($paid->sum(fn (Sale $s) => (float) $s->total_amount), 2),
            // Refunds are NOT worked out here: they count by the day of the void (SaleService::refundsBetween).
        ];
    }

    // Discounts of PAID sales split by type: Senior, PWD and Near-expiry (count of sales and amount).
    private function discountsByType(Collection $paidSales): array
    {
        $near = fn (Sale $s) => max(0.0, round((float) $s->subtotal - (float) $s->total_amount - (float) $s->discount_amount, 2));
        $senior = $paidSales->where('discount_type', 'SENIOR');
        $pwd = $paidSales->where('discount_type', 'PWD');
        $nearSales = $paidSales->filter(fn (Sale $s) => $near($s) > 0);

        $types = [
            'Senior' => ['count' => $senior->count(), 'amount' => round($senior->sum(fn (Sale $s) => (float) $s->discount_amount), 2)],
            'PWD' => ['count' => $pwd->count(), 'amount' => round($pwd->sum(fn (Sale $s) => (float) $s->discount_amount), 2)],
            'Near-expiry' => ['count' => $nearSales->count(), 'amount' => round($nearSales->sum($near), 2)],
        ];

        return $types + ['Total' => [
            'count' => $paidSales->filter(fn (Sale $s) => (float) $s->subtotal - (float) $s->total_amount > 0)->count(),
            'amount' => round(array_sum(array_column($types, 'amount')), 2),
        ]];
    }

    // One sale in the Sales Records PDF.
    private function saleRow(Sale $sale): array
    {
        $near = max(0.0, round((float) $sale->subtotal - (float) $sale->total_amount - (float) $sale->discount_amount, 2));

        // "Senior · ID 1234" and/or "Near-expiry"
        $types = [];
        if ($sale->hasSeniorDiscount()) {
            $types[] = ($sale->discount_type === 'SENIOR' ? 'Senior' : 'PWD').' · ID '.($sale->discount_id_number ?: '-');
        }
        if ($near > 0) {
            $types[] = 'Near-expiry';
        }

        $voided = $sale->sale_status === 'CANCELLED';

        return [
            'receipt' => $sale->receiptNumber(),
            'time' => $sale->sale_datetime->format('h:i A'),
            'cashier' => $sale->cashier?->username ?? '-',
            'items' => $this->sales->itemsSummary($sale),
            // Items voided one by one (listed, not in the total): "Toner x1"
            'voided_items' => $voided ? [] : $sale->items->filter->isVoided()
                ->map(fn (SaleItem $item) => $item->displayName().' x'.$item->quantity)->values()->all(),
            'gross' => round((float) $sale->subtotal, 2),
            'discount' => max(0.0, round((float) $sale->subtotal - (float) $sale->total_amount, 2)),
            'discount_text' => implode(' + ', $types),
            'total' => round((float) $sale->total_amount, 2),
            'voided' => $voided,
            'void_note' => $voided
                ? trim('Voided'.($sale->voidedBy ? ' by '.$sale->voidedBy->username : '').' · '.($sale->void_reason ?? ''), ' ·')
                : null,
        ];
    }

    // "Receipt S-0012 · Status Paid · Cashier ana" (empty when no filter is used).
    private function salesFilterText(array $filters): string
    {
        $names = [
            'status' => ['PAID' => 'Paid', 'CANCELLED' => 'Cancelled', 'VOIDED_ITEMS' => 'With voided items'],
            'discount' => ['SENIOR' => 'Senior', 'PWD' => 'PWD', 'SENIOR_PWD' => 'Senior and PWD', 'NEAR_EXPIRY' => 'Near-expiry', 'NONE' => 'None'],
        ];

        return implode(' · ', array_filter([
            ! empty($filters['q']) ? 'Receipt no. '.$filters['q'] : null,
            ! empty($filters['status']) ? 'Status: '.($names['status'][$filters['status']] ?? $filters['status']) : null,
            ! empty($filters['discount']) ? 'Discount: '.($names['discount'][$filters['discount']] ?? $filters['discount']) : null,
            ! empty($filters['cashier']) ? 'Cashier: '.(UserAccount::find((int) $filters['cashier'])?->username ?? '-') : null,
        ]));
    }
}
