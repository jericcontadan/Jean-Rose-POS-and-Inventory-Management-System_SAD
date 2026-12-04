<?php

namespace App\Services;

use App\Exceptions\PaymentException;
use App\Exceptions\VoidException;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\UserAccount;
use App\Support\Period;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Pay Now and Void (docs/04-business-rules.md). Each one runs in ONE DB::transaction():
// if any step throws, MySQL rolls back every row written so far and nothing is saved.
// Prices and totals are always worked out here from the database; nothing from the browser is trusted.
class SaleService
{
    // The values of the Status and Discount filters on Sales Records (also allowed on the Sales Records PDF).
    public const STATUS_FILTERS = ['PAID', 'CANCELLED', 'VOIDED_ITEMS'];
    public const DISCOUNT_FILTERS = ['SENIOR', 'PWD', 'SENIOR_PWD', 'NEAR_EXPIRY', 'NONE'];

    public function __construct(
        private BatchPickerService $picker,
        private StockStatusService $status,
        private InventoryService $inventory,
        private AuditService $audit,
        private DiscountService $discounts,
    ) {
    }

    /**
     * Save one paid sale.
     *
     * $cart: [product_id => quantity] from the session (CartService::items()).
     * $cash: cash received from the customer.
     * $discount: Senior Citizen / PWD choice from PayRequest::discount(): ['type', 'id_number', 'customer_name'].
     *            Empty (or type NONE) = no Senior/PWD discount.
     */
    public function pay(UserAccount $user, array $cart, float $cash, array $discount = []): Sale
    {
        if (empty($cart)) {
            throw new PaymentException('The order is empty.');
        }

        $type = $discount['type'] ?? 'NONE';
        $isSenior = $type !== 'NONE';

        return DB::transaction(function () use ($user, $cart, $cash, $discount, $type, $isSenior) {
            // 1. Read the products and LOCK their stock rows, so no other sale can change them until we finish.
            $products = $this->loadAndLock(array_keys($cart));

            // 2. Pick the batches (FEFO) and price every part on the server.
            $parts = [];
            $subtotal = 0.0;
            $lines = 0.0;          // sum of line_amount
            $seniorAmount = 0.0;   // sale.discount_amount (Senior / PWD)

            foreach ($cart as $productId => $quantity) {
                $product = $products->get($productId);
                $quantity = (int) $quantity;

                if ($product === null || $quantity <= 0) {
                    throw new PaymentException('The order has an item that cannot be sold. Please check the order.');
                }

                $available = $this->picker->available($product);
                if ($quantity > $available) {
                    throw new PaymentException(
                        "Stock changed: only {$available} {$product->product_name} left. Please check the order."
                    );
                }

                $unitPrice = (float) $product->unit_price;
                $senior = $isSenior && $this->discounts->qualifies($product);

                foreach ($this->picker->pick($product, $quantity) as $part) {
                    // Near-expiry OR Senior/PWD, whichever is higher, never both (DiscountService::pricePart()).
                    $nearPercent = $this->status->discountPercentFor($part['batch']->expiry_date);
                    $price = $this->discounts->pricePart($part['quantity'], $unitPrice, $nearPercent, $senior);

                    $parts[] = $part + ['product' => $product, 'unit_price' => $unitPrice, 'percent' => $price['percent'], 'line_amount' => $price['line_amount']];
                    $subtotal += $part['quantity'] * $unitPrice;
                    $lines += $price['line_amount'];
                    $seniorAmount += $price['senior_amount'];
                }
            }

            $subtotal = round($subtotal, 2);
            $seniorAmount = round($seniorAmount, 2);
            $total = round($lines - $seniorAmount, 2);
            $cash = round($cash, 2);

            // 3. Cash must cover the total (compare in centavos so decimals do not cause surprises).
            if ((int) round($cash * 100) < (int) round($total * 100)) {
                throw new PaymentException('Cash received is less than the total of ₱'.number_format($total, 2).'.');
            }
            $change = round($cash - $total, 2);

            // 4. Insert the sale.
            $sale = Sale::create([
                'user_id' => $user->user_id,
                'sale_datetime' => now(),
                'subtotal' => $subtotal,
                'total_amount' => $total,
                'discount_percent' => 0, // the sale-level discount is not used
                'discount_type' => $type,
                'discount_id_number' => $isSenior ? $discount['id_number'] : null,
                'discount_customer_name' => $isSenior ? $discount['customer_name'] : null,
                'discount_amount' => $seniorAmount,
                'sale_status' => 'PAID',
                'cash_received' => $cash,
                'change_amount' => $change,
            ]);

            // 5. Insert one sale_item per batch. unit_price, product_name and product_number are copied,
            //    so a later price change or rename does not alter this sale, its receipt or the reports.
            foreach ($parts as $part) {
                SaleItem::create([
                    'sale_id' => $sale->sale_id,
                    'batch_id' => $part['batch']->batch_id,
                    'quantity' => $part['quantity'],
                    'unit_price' => $part['unit_price'],
                    'line_amount' => $part['line_amount'],
                    'discount_percent' => $part['percent'],
                    'product_name' => $part['product']->product_name,
                    'product_number' => $part['product']->product_number,
                ]);
            }

            // 6. Lower the stock of each batch: status, history (SALE) and alerts are done by InventoryService.
            foreach ($parts as $part) {
                $this->inventory->removeForSale($part['batch']->inventory, $part['quantity'], $user);
            }

            // 7. Audit row. A Senior/PWD sale also names the discount, the ID number and the customer (details holds 255 characters).
            $details = sprintf('Items %d, total %s, cash %s, change %s',
                count($cart), number_format($total, 2, '.', ''), number_format($cash, 2, '.', ''), number_format($change, 2, '.', ''));
            if ($isSenior) {
                $details .= sprintf(', %s discount %s, ID %s, name %s',
                    $this->discounts->label($type), number_format($seniorAmount, 2, '.', ''), $discount['id_number'], $discount['customer_name']);
            }
            $this->audit->log($user, 'SALE', 'SALES', $sale->receiptNumber(), Str::limit($details, 252), $sale->sale_id);

            return $sale;
        });
    }

    /**
     * Void a recorded sale (docs/04-business-rules.md, "Void a recorded sale"). OWNER only.
     * Everything runs in ONE DB::transaction(): if any step throws, every row is rolled back.
     * The sale is never deleted: it is marked CANCELLED and its stock goes back to the same batches.
     */
    public function void(UserAccount $owner, Sale $sale, string $reason): Sale
    {
        return DB::transaction(function () use ($owner, $sale, $reason) {
            // 1. Read the sale again and LOCK it. A second void of the same sale waits here,
            //    then sees CANCELLED and is refused, so it is never voided twice.
            $sale = Sale::whereKey($sale->sale_id)->lockForUpdate()->firstOrFail();

            if ($sale->sale_status !== 'PAID') {
                throw new VoidException("Sale {$sale->receiptNumber()} is already voided.");
            }

            // 2. Mark the sale CANCELLED with the reason, the time and the owner.
            $sale->update([
                'sale_status' => 'CANCELLED',
                'void_reason' => $reason,
                'voided_at' => now(),
                'voided_by' => $owner->user_id,
            ]);

            // 3. Lock the stock rows of the sold batches (ordered by inventory_id, like Pay Now).
            $items = $sale->items()->orderBy('sale_item_id')->get();
            $stock = Inventory::with('batch') // the status rule needs the batch's expiry date
                ->whereIn('batch_id', $items->pluck('batch_id'))
                ->orderBy('inventory_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('batch_id');

            // 4. Give each item's quantity back to the same batch: status, history (VOID) and alerts by InventoryService.
            //    Only items still SOLD: an item voided earlier already went back to stock (never return it twice).
            foreach ($items->where('item_status', 'SOLD') as $item) {
                $this->inventory->returnForVoid($stock->get($item->batch_id), (int) $item->quantity, $owner);
            }

            // 5. Audit row with the money given back: the sale total at the moment of the void (items voided earlier
            //    were already taken off), for example "Refund 192.00. Reason: wrong item". Cut at 255 (details column);
            //    the full reason is always on sale.void_reason.
            $this->audit->log(
                $owner,
                'VOID',
                'SALES',
                $sale->receiptNumber(),
                Str::limit('Refund '.number_format((float) $sale->total_amount, 2, '.', '').'. Reason: '.$reason, 252),
                $sale->sale_id,
            );

            return $sale;
        });
    }

    /**
     * Void ONE item (one sale_item row) of a PAID sale. OWNER only. Everything runs in ONE DB::transaction().
     * The item is never deleted: it is marked VOIDED, its quantity goes back to the same batch,
     * and the sale's totals are worked out again from the items that are still SOLD.
     * If no SOLD item is left, the whole sale becomes CANCELLED.
     */
    public function voidItem(UserAccount $owner, SaleItem $item, string $reason): Sale
    {
        return DB::transaction(function () use ($owner, $item, $reason) {
            // 1. Lock the sale first (same order as void(), so the two never wait on each other), then the item.
            $sale = Sale::whereKey($item->sale_id)->lockForUpdate()->firstOrFail();
            $item = SaleItem::whereKey($item->sale_item_id)->lockForUpdate()->firstOrFail();

            if ($sale->sale_status !== 'PAID') {
                throw new VoidException("Sale {$sale->receiptNumber()} is already voided.");
            }
            if ($item->item_status !== 'SOLD') {
                throw new VoidException('This item is already voided.');
            }

            $oldTotal = (float) $sale->total_amount;

            // 2. Mark the item VOIDED with the reason, the time and the owner.
            $item->update([
                'item_status' => 'VOIDED',
                'void_reason' => $reason,
                'voided_at' => now(),
                'voided_by' => $owner->user_id,
            ]);

            // 3. Lock the batch's stock row and give the quantity back (status, history VOID and alerts by InventoryService).
            $stock = Inventory::with('batch')->where('batch_id', $item->batch_id)->lockForUpdate()->firstOrFail();
            $this->inventory->returnForVoid($stock, (int) $item->quantity, $owner);

            // 4. Work out the totals again from the items that are still SOLD.
            $sold = $sale->items()->with('batch.product')->where('item_status', 'SOLD')->get();
            $this->recalculate($sale, $sold);

            // 5. No SOLD item left: the whole sale is cancelled.
            if ($sold->isEmpty()) {
                $sale->sale_status = 'CANCELLED';
                $sale->void_reason = 'All items voided';
                $sale->voided_at = now();
                $sale->voided_by = $owner->user_id;
            }
            $sale->save();

            // 6. Audit row naming the item. The full reason is on sale_item.void_reason; details holds 255 characters.
            $details = sprintf('Item %s x%d voided, refund %s, new total %s. Reason: %s',
                $item->displayName(),
                $item->quantity,
                number_format($oldTotal - (float) $sale->total_amount, 2, '.', ''),
                number_format((float) $sale->total_amount, 2, '.', ''),
                $reason);
            $this->audit->log($owner, 'VOID', 'SALES', $sale->receiptNumber(), Str::limit($details, 252), $sale->sale_id);

            return $sale;
        });
    }

    // New subtotal, discount_amount and total_amount from the SOLD items (the sale is saved by the caller).
    // discount_amount (Senior / PWD) is worked out again with the same rule as Pay Now, from the items still SOLD;
    // it is 0 when the sale has no Senior / PWD discount.
    private function recalculate(Sale $sale, Collection $sold): void
    {
        $subtotal = round($sold->sum(fn (SaleItem $i) => $i->quantity * (float) $i->unit_price), 2);
        $lines = round($sold->sum(fn (SaleItem $i) => (float) $i->line_amount), 2);
        $discount = $sale->hasSeniorDiscount() ? $this->discounts->seniorAmountFor($sold) : 0.0;

        $sale->subtotal = $subtotal;
        $sale->discount_amount = $discount;
        $sale->total_amount = round($lines - $discount, 2);
    }

    // ---------- Sales Records (screen 7): READ ONLY, the methods below never write ----------

    // The item shown in the "void item" card: only a SOLD item of a PAID sale, anything else gives null (no card).
    public function itemToVoid(?int $itemId): ?SaleItem
    {
        if ($itemId === null) {
            return null;
        }

        return SaleItem::with(['sale', 'batch.product']) // batch.product: for the refund after a Senior/PWD discount
            ->where('item_status', 'SOLD')
            ->whereHas('sale', fn ($q) => $q->where('sale_status', 'PAID'))
            ->find($itemId);
    }

    // The sale shown in the void card: only a PAID sale can be voided, anything else gives null (no card).
    public function saleToVoid(?int $saleId): ?Sale
    {
        if ($saleId === null) {
            return null;
        }

        return Sale::with('items.batch.product')->where('sale_status', 'PAID')->find($saleId);
    }

    // "Serum x1, Makeup x3": a product sold from two batches (FEFO split) is shown once with its total quantity.
    // The name is the one saved on the sale_item at the time of sale.
    // Voided items are left out; a sale with no SOLD item left (cancelled) still lists everything it had.
    public function itemsSummary(Sale $sale): string
    {
        $items = $sale->items->where('item_status', 'SOLD');
        if ($items->isEmpty()) {
            $items = $sale->items;
        }

        return $items
            ->groupBy(fn (SaleItem $item) => $item->batch->product_id)
            ->map(fn ($items) => $items->first()->displayName().' x'.$items->sum('quantity'))
            ->implode(', ');
    }

    // The sales of the period (by sale_datetime), NEWEST first like the Dashboard, 20 sales per page.
    // Paginated by SALE, not by item row, so one receipt is never split over two pages.
    // Optional $filters: see applyFilters().
    public function salesForPeriod(Period $period, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $query = Sale::with(['cashier', 'voidedBy', 'items.batch.product.category', 'items.voidedBy'])
            ->whereBetween('sale_datetime', $period->range());

        return $this->applyFilters($query, $filters)
            ->orderByDesc('sale_datetime')
            ->orderByDesc('sale_id')
            ->paginate($perPage)
            ->withQueryString(); // keep the period and the filters on the page links
    }

    // Every sale of the period with the same filters, NOT paginated (Sales Records PDF).
    public function allSalesForPeriod(Period $period, array $filters = []): Collection
    {
        $query = Sale::with(['cashier', 'voidedBy', 'items.batch.product', 'items.voidedBy'])
            ->whereBetween('sale_datetime', $period->range());

        return $this->applyFilters($query, $filters)->orderBy('sale_datetime')->orderBy('sale_id')->get();
    }

    /**
     * Subtotal of each day of the period, for the date headings on Sales Records (period longer than one day).
     * Uses the same filters as the table, so the heading matches the rows under it. PAID sales only.
     * Returns ['2026-11-23' => ['paid_count' => 12, 'total' => 5400.00], ...]; a day without paid sales is missing.
     */
    public function daySubtotals(Period $period, array $filters = []): array
    {
        $query = Sale::where('sale_status', 'PAID')->whereBetween('sale_datetime', $period->range());

        return $this->applyFilters($query, $filters)
            ->selectRaw('DATE(sale_datetime) AS sale_day, COUNT(*) AS paid_count, SUM(total_amount) AS total')
            ->groupByRaw('DATE(sale_datetime)')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->sale_day => [
                'paid_count' => (int) $row->paid_count,
                'total' => round((float) $row->total, 2),
            ]])
            ->all();
    }

    // The cashiers who made a sale in the period (for the Cashier filter), by username.
    public function cashiersForPeriod(Period $period): Collection
    {
        return UserAccount::whereIn('user_id', Sale::whereBetween('sale_datetime', $period->range())->select('user_id'))
            ->orderBy('username')
            ->get(['user_id', 'username']);
    }

    // What the customer paid at Pay Now (before any item was voided): cash received minus change.
    // Very old sales without cash saved: today's total plus the voided lines.
    public function originalTotal(Sale $sale): float
    {
        if ($sale->cash_received === null) {
            $voided = $sale->items->filter(fn (SaleItem $item) => $item->isVoided());

            return round((float) $sale->total_amount + $voided->sum(fn (SaleItem $item) => (float) $item->line_amount), 2);
        }

        return round((float) $sale->cash_received - (float) $sale->change_amount, 2);
    }

    // Money given back for voided ITEMS of this sale, or null when no item was voided.
    // The sale total went down by this amount (voidItem() recalculates it). Used by the receipt and Sales Records.
    public function itemRefund(Sale $sale): ?float
    {
        $voided = $sale->items->filter(fn (SaleItem $item) => $item->isVoided());
        if ($voided->isEmpty()) {
            return null;
        }

        if ($sale->cash_received === null) {
            return round($voided->sum(fn (SaleItem $item) => (float) $item->line_amount), 2);
        }

        return round($this->originalTotal($sale) - (float) $sale->total_amount, 2);
    }

    // Summary of ONE day (the Dashboard's "today" numbers). Same as summary() for that day.
    public function dailySummary(CarbonInterface $date): array
    {
        return $this->summary($date, $date);
    }

    // Summary of the WHOLE days from $from to $to (not only the page shown), by sale day.
    public function summary(CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->summaryBetween($from->copy()->startOfDay(), $to->copy()->endOfDay());
    }

    // Summary of a Period (the Sales Records cards). Uses $period->range(), so the previous period of a period
    // that includes today stops at the same time of day as now (Period::previous()).
    // $filters: the Sales Records filter bar (see applyFilters()). With filters the cards show the filtered totals,
    // the same numbers as the Sales Records PDF with those filters.
    public function periodSummary(Period $period, array $filters = []): array
    {
        [$start, $end] = $period->range();

        return $this->summaryBetween($start, $end, $filters);
    }

    // Summary of the sales made from $start to $end (exact moments), by sale time.
    // CANCELLED (voided) sales are counted but never added to the money totals.
    // Refunded is different on purpose: money given back from $start to $end, by the moment of the VOID
    // (refundsBetween()), the same number as the Dashboard and the PDFs.
    private function summaryBetween(CarbonInterface $start, CarbonInterface $end, array $filters = []): array
    {
        $sales = $this->applyFilters(Sale::whereBetween('sale_datetime', [$start, $end]), $filters);
        $paid = (clone $sales)->where('sale_status', 'PAID');
        $refund = $this->refundsBetween([$start, $end], $filters);

        return [
            'paid_count' => (clone $paid)->count(),
            'cancelled_count' => (clone $sales)->where('sale_status', 'CANCELLED')->count(),
            'total_sales' => round((float) (clone $paid)->sum('total_amount'), 2),
            // Money taken off by near-expiry and Senior/PWD discounts: subtotal (full price) minus total paid.
            'total_discount' => round((float) (clone $paid)->sum(DB::raw('subtotal - total_amount')), 2),
            // All money given back (voided items + cancelled sales). 'refund' has the breakdown for the screen.
            'refunded' => $refund['total'],
            'refund' => $refund,
        ];
    }

    /**
     * "Refunded" has ONE meaning everywhere (Dashboard, Sales Records cards, End-of-day summary, PDFs):
     * all money given back from $range[0] to $range[1], counted by the moment of the VOID (voided_at),
     * whatever day the sale was made.
     *  - items:     single items voided (SaleService::itemVoidRefund: the line amount minus its Senior/PWD discount)
     *  - cancelled: whole sales voided, their total at the moment of the void. Items voided earlier were already
     *               taken off that total; a sale cancelled because its LAST item was voided has a total of 0
     *               (that money is counted under items).
     * $filters: the Sales Records filters, applied to the sale the void belongs to.
     * Returns ['items' => 1030.00, 'cancelled' => 192.00, 'total' => 1222.00, 'item_count' => 3, 'sale_count' => 1].
     */
    public function refundsBetween(array $range, array $filters = []): array
    {
        $sales = $this->applyFilters(Sale::where('sale_status', 'CANCELLED')->whereBetween('voided_at', $range), $filters)->get();

        $items = SaleItem::with(['sale', 'batch.product'])
            ->where('item_status', 'VOIDED')
            ->whereBetween('voided_at', $range)
            ->whereHas('sale', fn ($query) => $this->applyFilters($query, $filters))
            ->get();

        $itemMoney = round($items->sum(fn (SaleItem $item) => $this->itemVoidRefund($item)), 2);
        $saleMoney = round($sales->sum(fn (Sale $sale) => (float) $sale->total_amount), 2);

        return [
            'items' => $itemMoney,
            'cancelled' => $saleMoney,
            'total' => round($itemMoney + $saleMoney, 2),
            'item_count' => $items->count(),
            'sale_count' => $sales->count(),
        ];
    }

    // Money given back when ONE item was voided: the line amount minus the Senior/PWD discount that line had,
    // the same amount the sale total went down by in voidItem() / recalculate(). Needs $item->sale and batch.product.
    public function itemVoidRefund(SaleItem $item): float
    {
        $senior = $item->sale->hasSeniorDiscount() ? $this->discounts->seniorAmountFor(collect([$item])) : 0.0;

        return round((float) $item->line_amount - $senior, 2);
    }

    /**
     * The numbers on the owner's Dashboard. Sales money uses the Sales Records rules: only PAID sales
     * (and their SOLD items), and a sale belongs to the day it was made (sale_datetime).
     * Voids are different on purpose: they count on the day of the VOID (voided_at), whatever day the sale was made,
     * so "Voided today" is the money given back today.
     */
    public function dashboard(CarbonInterface $today): array
    {
        $day = $this->dayRange($today);

        return [
            // Exactly the Sales Records summary for today, so both pages always show the same numbers.
            'today' => $this->dailySummary($today),
            'month_total' => round((float) Sale::where('sale_status', 'PAID')
                ->whereBetween('sale_datetime', [$today->copy()->startOfMonth(), $day[1]])
                ->sum('total_amount'), 2),
            // The 5 newest sales (paid or voided), each links to its receipt.
            'latest' => Sale::with('cashier')->orderByDesc('sale_datetime')->orderByDesc('sale_id')->limit(5)->get(),
        ] + $this->voidsAndDiscounts($day);
    }

    /**
     * The "Voided" and "Senior / PWD" numbers of the Dashboard for [$start, $end]: today on the Dashboard, and
     * yesterday up to the same time of day for its "vs yesterday" line (Period::previous()->range()).
     * Voids count by the moment of the VOID (voided_at), whatever day the sale was made.
     * Senior/PWD counts PAID sales made in the range (sale_datetime).
     */
    public function voidsAndDiscounts(array $range): array
    {
        // Money given back in the range: the same calculation as the Sales Records cards and the PDFs.
        $refund = $this->refundsBetween($range);

        // Senior Citizen / PWD discounts given on the PAID sales made in the range.
        $senior = Sale::whereBetween('sale_datetime', $range)->where('sale_status', 'PAID')->whereIn('discount_type', ['SENIOR', 'PWD']);

        return [
            'voided_sales' => $refund['sale_count'],
            'voided_items' => $refund['item_count'],
            'refund_total' => $refund['total'],
            'refund' => $refund,
            'senior_count' => (clone $senior)->count(),
            'senior_amount' => round((float) (clone $senior)->sum('discount_amount'), 2),
        ];
    }

    /**
     * The filter bar of Sales Records (all optional, empty = All). Used by the table, the day subtotals and the PDF.
     *   q        receipt number: "S-0012", "s12" or "12" -> sale_id 12
     *   status   PAID, CANCELLED or VOIDED_ITEMS (a sale with at least one voided item)
     *   discount SENIOR, PWD, SENIOR_PWD (either one), NEAR_EXPIRY (an item with a near-expiry %) or NONE (no discount at all)
     *   cashier  user_id of the cashier who made the sale
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        if (! empty($filters['q'])) {
            // Keep only the digits: "S-0012" -> 12. No digits at all -> nothing matches.
            $id = (int) preg_replace('/\D/', '', $filters['q']);
            $query->where('sale_id', $id);
        }

        match ($filters['status'] ?? null) {
            'PAID' => $query->where('sale_status', 'PAID'),
            'CANCELLED' => $query->where('sale_status', 'CANCELLED'),
            'VOIDED_ITEMS' => $query->whereHas('items', fn ($q) => $q->where('item_status', 'VOIDED')),
            default => null,
        };

        match ($filters['discount'] ?? null) {
            'SENIOR', 'PWD' => $query->where('discount_type', $filters['discount']),
            'SENIOR_PWD' => $query->whereIn('discount_type', ['SENIOR', 'PWD']), // both (the Dashboard card links here)
            'NEAR_EXPIRY' => $query->whereHas('items', fn ($q) => $q->where('discount_percent', '>', 0)),
            'NONE' => $query->where('discount_type', 'NONE')
                ->whereDoesntHave('items', fn ($q) => $q->where('discount_percent', '>', 0)),
            default => null,
        };

        if (! empty($filters['cashier'])) {
            $query->where('user_id', (int) $filters['cashier']);
        }

        return $query;
    }

    // 00:00:00 to 23:59:59 of that day (app timezone Asia/Manila, the same time sale_datetime and voided_at are saved in).
    private function dayRange(CarbonInterface $date): array
    {
        return [$date->copy()->startOfDay(), $date->copy()->endOfDay()];
    }

    // Load the products with their batches, then lock their inventory rows (SELECT ... FOR UPDATE)
    // in a fixed order (by inventory_id) and put the fresh, locked rows back on the batches.
    private function loadAndLock(array $productIds)
    {
        $products = Product::with('batches')->whereIn('product_id', $productIds)->get()->keyBy('product_id');
        $batches = $products->flatMap(fn (Product $product) => $product->batches)->keyBy('batch_id');

        $locked = Inventory::whereIn('batch_id', $batches->keys())
            ->orderBy('inventory_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('batch_id');

        foreach ($batches as $batchId => $batch) {
            $inventory = $locked->get($batchId);
            $inventory?->setRelation('batch', $batch); // the status rule needs the batch's expiry date
            $batch->setRelation('inventory', $inventory);
        }

        return $products;
    }
}
