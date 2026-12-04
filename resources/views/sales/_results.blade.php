{{--
    Sales Records: the table (one row per sale, items in a panel under it), the page links and the void cards.
    Live search swaps this part (id + data-live-region, public/js/live-search.js).
    Used by sales/index.blade.php (full page) and sales/_live.blade.php (live search answer).
--}}
{{-- Read-only helpers for the Original / Refunded numbers (SaleService::originalTotal, itemRefund). --}}
@inject('salesService', 'App\Services\SaleService')

@php
    // 10.00 -> "10%", 0.00 -> "—"
    $percent = fn ($value) => (float) $value > 0 ? rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.').'%' : '—';
    $peso = fn ($value) => '₱'.number_format((float) $value, 2);
    // Money in the item panel: "—" instead of ₱0.00
    $pesoOrDash = fn ($value) => (float) $value != 0 ? '₱'.number_format((float) $value, 2) : '—';
    // "Voided by owner at 10:05 AM · wrong item" (parts that are missing are left out)
    $voidNote = fn ($row, $what = 'Voided') => collect([
        $what.($row->voidedBy ? ' by '.$row->voidedBy->username : '').($row->voided_at ? ' at '.$row->voided_at->format('h:i A') : ''),
        $row->void_reason,
    ])->filter()->implode(' · ');
    $oneDay = $period->isSingleDay();
@endphp
<div class="jr-sales-layout jr-live-region" id="salesResults" data-live-region>
<div class="jr-sales-main">

{{-- One aligned table, one row per sale. The items of each sale are in a hidden row under it,
     with their own sub-header. Fixed column widths (see <colgroup>). --}}
@if ($sales->isEmpty())
    {{-- Empty state: no table at all --}}
    <div class="jr-sales-empty" role="status">
        <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
             stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2h12v20l-3-2-3 2-3-2-3 2z"></path><path d="M9 7h6M9 11h6M9 15h4"></path></svg>
        <strong>No sales for this period</strong>
        @if ($filters)
            <span>No sale in this period matches these filters.</span>
            <a href="{{ route('sales.index', $period->query()) }}" class="btn btn-outline-primary btn-pill" data-live-clear>Clear filters</a>
        @else
            <span>Nothing was sold in this period. Pick another period above.</span>
        @endif
    </div>
@else
<div class="jr-sales-table-wrap">
    <table class="table jr-sales-table">
        <colgroup>
            <col class="jr-col-receipt">
            <col class="jr-col-time">
            <col class="jr-col-cashier">
            <col class="jr-col-qtysold">
            <col class="jr-col-money">
            <col class="jr-col-money">
            <col class="jr-col-status">
            <col class="jr-col-actions">
        </colgroup>
        <thead>
            <tr>
                <th scope="col">Receipt No</th>
                <th scope="col">Time</th>
                <th scope="col">Cashier</th>
                <th scope="col" class="text-end">Qty sold</th>
                <th scope="col" class="text-end">Discount</th>
                <th scope="col" class="text-end">Total</th>
                <th scope="col">Status</th>
                <th scope="col">Actions</th>
            </tr>
        </thead>

        @php
            $lastDay = null; // the day of the previous sale (a new day gets a date heading)
        @endphp
        @foreach ($sales as $sale)
            @php
                $saleDay = $sale->sale_datetime->format('Y-m-d');
            @endphp
            @if (! $oneDay && $saleDay !== $lastDay)
                {{-- Date heading: the first sale of each day (again at the top of the next page if the day goes on).
                     The subtotal is the WHOLE day with these filters, PAID sales only (SaleService::daySubtotals). --}}
                @php
                    $lastDay = $saleDay;
                    $daySub = $daySubtotals[$saleDay] ?? ['paid_count' => 0, 'total' => 0];
                @endphp
                <tbody class="jr-sales-dayhead">
                    <tr>
                        <th colspan="8" scope="rowgroup">
                            <span class="jr-sales-dayhead-date">{{ $sale->sale_datetime->format('l, F j, Y') }}</span>
                            <span class="jr-sales-dayhead-sub">{{ $daySub['paid_count'] }} paid · {{ $peso($daySub['total']) }}</span>
                        </th>
                    </tr>
                </tbody>
            @endif
            @php
                $voided = $sale->sale_status === 'CANCELLED';
                $open = $openSaleId === $sale->sale_id;
                $voidedItems = $sale->items->filter->isVoided()->count();
                $original = $salesService->originalTotal($sale);
                $refund = $voided ? $original : ($salesService->itemRefund($sale) ?? 0.0);
                $final = $voided ? 0.0 : (float) $sale->total_amount;
                // Pieces sold (voided items are left out, except on a fully voided sale).
                $pieces = $voided ? $sale->items->sum('quantity') : $sale->items->reject->isVoided()->sum('quantity');
                // All discounts of the sale (near-expiry + Senior/PWD) = subtotal - total, and their type.
                $discount = max(0, round((float) $sale->subtotal - (float) $sale->total_amount, 2));
                $types = [];
                if ($sale->items->contains(fn ($item) => (float) $item->discount_percent > 0)) {
                    $types[] = 'Near-expiry';
                }
                if ($sale->hasSeniorDiscount()) {
                    $types[] = $sale->discount_type === 'SENIOR' ? 'Senior' : 'PWD';
                }
            @endphp
            <tbody class="jr-sales-group {{ $voided ? 'jr-sales-voided' : '' }} {{ $open ? 'is-open' : '' }}">
                {{-- Tapping anywhere on this row (except a button or link) opens the items (script below). --}}
                <tr class="jr-sales-sale-row" data-items="#saleItems{{ $sale->sale_id }}">
                    <td>
                        {{-- Arrow: shows / hides this sale's items (a real button for keyboard and screen readers) --}}
                        <button type="button" class="jr-sales-chevron" data-bs-toggle="collapse"
                                data-bs-target="#saleItems{{ $sale->sale_id }}"
                                aria-controls="saleItems{{ $sale->sale_id }}"
                                aria-expanded="{{ $open ? 'true' : 'false' }}"
                                aria-label="Show items of {{ $sale->receiptNumber() }}">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"
                                 stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"></path></svg>
                        </button>
                        <span class="jr-sales-receipt">{{ $sale->receiptNumber() }}</span>
                    </td>
                    <td class="text-nowrap">{{ $sale->sale_datetime->format('h:i A') }}</td>
                    <td class="jr-sales-ellipsis">{{ $sale->cashier?->username }}</td>
                    <td class="text-end">{{ $pieces }}</td>
                    <td class="text-end">
                        @if ($discount > 0)
                            <span class="jr-money">-{{ $peso($discount) }}</span>
                            <span class="jr-sales-sub">{{ implode(' + ', $types) }}</span>
                        @else
                            <span class="jr-sales-sub">—</span>
                        @endif
                    </td>
                    <td class="text-end">
                        {{-- Final total: ₱0.00 for every voided sale (whole-sale void and last-item void look the same). --}}
                        <span class="jr-money jr-sales-total-cell">{{ $peso($final) }}</span>
                        @if ($voided || $voidedItems > 0)
                            {{-- What was paid before the void, struck through --}}
                            <span class="jr-sales-sub jr-sales-original"><s>{{ $peso($original) }}</s></span>
                        @endif
                    </td>
                    <td>
                        <div class="jr-sales-status">
                            @if ($voided)
                                <span class="jr-badge-voided">VOIDED</span>
                            @else
                                <span class="jr-badge-ok">PAID</span>
                                @if ($voidedItems > 0)
                                    <span class="jr-badge-itemvoid">{{ $voidedItems }} {{ Str::plural('item', $voidedItems) }} voided</span>
                                @endif
                            @endif
                        </div>
                    </td>
                    <td>
                        <div class="jr-sales-actions">
                            {{-- Reprint: opens the saved receipt (it has its own Print button). --}}
                            <a href="{{ route('receipts.show', $sale) }}" class="btn btn-outline-primary jr-btn-row">Receipt</a>
                            @if ($voided)
                                {{-- Empty slot the size of the Void button, so the buttons line up in every row. --}}
                                <span class="jr-btn-void-sm jr-btn-slot" aria-hidden="true"></span>
                            @else
                                {{-- Small red outline: looks different from Receipt. It only opens the void card (the confirm step). --}}
                                @php($selected = $voidSale?->sale_id === $sale->sale_id)
                                <a href="{{ route('sales.index', $baseQuery + ['void' => $sale->sale_id]) }}"
                                   class="btn jr-btn-void jr-btn-void-sm {{ $selected ? 'jr-btn-void-on' : '' }}"
                                   aria-label="Void sale {{ $sale->receiptNumber() }}"
                                   @if ($selected) aria-current="true" @endif>Void</a>
                            @endif
                        </div>
                    </td>
                </tr>

                {{-- The items of this sale, hidden until the row or its arrow is tapped (Bootstrap collapse). --}}
                <tr class="jr-sales-details-row">
                    <td colspan="8">
                        <div class="collapse {{ $open ? 'show' : '' }}" id="saleItems{{ $sale->sale_id }}">
                            <div class="jr-sales-details">
                                @if ($voided || $sale->hasSeniorDiscount())
                                    <div class="jr-sales-details-note">
                                        @if ($voided)
                                            <span class="jr-sales-reason">{{ $voidNote($sale, 'Sale voided') }}</span>
                                        @endif
                                        @if ($sale->hasSeniorDiscount())
                                            {{-- Senior Citizen / PWD discount saved on the sale --}}
                                            <span class="jr-badge-senior">{{ $sale->discount_type === 'SENIOR' ? 'Senior Citizen' : 'PWD' }} · ID {{ $sale->discount_id_number }} · {{ $sale->discount_customer_name }} · -{{ $peso($sale->discount_amount) }}</span>
                                        @endif
                                    </div>
                                @endif

                                {{-- One row per sale_item (a FEFO split shows the same product twice, one row per batch).
                                     A voided item stays in the list (grey, VOIDED, who / when / why) but is not in the sale's total. --}}
                                <table class="table jr-sales-items">
                                    <colgroup>
                                        <col>
                                        <col class="jr-col-qty">
                                        <col class="jr-col-price">
                                        <col class="jr-col-pct">
                                        <col class="jr-col-amount">
                                        <col class="jr-col-istatus">
                                        <col class="jr-col-iaction">
                                    </colgroup>
                                    <thead>
                                        <tr>
                                            <th scope="col">Product</th>
                                            <th scope="col" class="text-end">Qty</th>
                                            <th scope="col" class="text-end">Price</th>
                                            <th scope="col" class="text-end">Discount</th>
                                            <th scope="col" class="text-end">Amount</th>
                                            <th scope="col">Status</th>
                                            <th scope="col"><span class="visually-hidden">Action</span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($sale->items as $item)
                                            @php($itemVoided = $item->isVoided())
                                            <tr class="{{ $itemVoided ? 'jr-item-voided' : '' }}">
                                                <td>
                                                    <span class="fw-bold">{{ $item->displayName() }}</span>
                                                    @if ($itemVoided)
                                                        <span class="jr-sales-reason d-block">{{ $voidNote($item) }}</span>
                                                    @endif
                                                </td>
                                                <td class="text-end" data-label="Qty">{{ $item->quantity }}</td>
                                                <td class="jr-money" data-label="Price">{{ $pesoOrDash($item->unit_price) }}</td>
                                                <td class="text-end" data-label="Disc.">{{ $percent($item->discount_percent) }}</td>
                                                <td class="jr-money fw-bold jr-item-amount">{{ $pesoOrDash($item->line_amount) }}</td>
                                                <td>
                                                    @if ($itemVoided || $voided)
                                                        <span class="jr-badge-voided">VOIDED</span>
                                                    @else
                                                        <span class="jr-badge-ok">SOLD</span>
                                                    @endif
                                                </td>
                                                <td class="text-end">
                                                    @if (! $voided && ! $itemVoided)
                                                        {{-- Opens the void item card for this line (owner only; the server checks it again). --}}
                                                        @php($itemSelected = $voidItem?->sale_item_id === $item->sale_item_id)
                                                        <a href="{{ route('sales.index', $baseQuery + ['void_item' => $item->sale_item_id]) }}"
                                                           class="btn jr-btn-void jr-btn-void-sm jr-btn-void-item {{ $itemSelected ? 'jr-btn-void-on' : '' }}"
                                                           @if ($itemSelected) aria-current="true" @endif>Void item</a>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>

                                {{-- Phone only (below 600px the Actions column is hidden): the same buttons here --}}
                                <div class="jr-sales-phone-actions">
                                    <a href="{{ route('receipts.show', $sale) }}" class="btn btn-outline-primary btn-pill">Receipt</a>
                                    @unless ($voided)
                                        <a href="{{ route('sales.index', $baseQuery + ['void' => $sale->sale_id]) }}" class="btn jr-btn-void jr-btn-void-sm">Void sale</a>
                                    @endunless
                                </div>

                                {{-- One line with the money story of this sale --}}
                                <div class="jr-sales-money-line">
                                    Original {{ $peso($original) }} · Refunded {{ $peso($refund) }} · Final <strong>{{ $peso($final) }}</strong>
                                </div>
                            </div>
                        </div>
                    </td>
                </tr>
            </tbody>
        @endforeach
    </table>
</div>
@endif

{{-- Page links only appear when the period has more than 20 sales (they keep the period and filters) --}}
@if ($sales->hasPages())
    <div class="jr-sales-pages">{{ $sales->links() }}</div>
@endif

</div>{{-- /.jr-sales-main --}}

@if ($voidSale)
    {{-- Void card (mockup right part). This card is the "confirm before void" step. --}}
    {{-- The URL carries the period and filters, so after the void the owner comes back to the same list. --}}
    <form method="POST" action="{{ route('sales.void', ['sale' => $voidSale] + $baseQuery) }}" class="card jr-void-card" id="voidForm">
        @csrf
        <h2 class="jr-void-title">Void sale {{ $voidSale->receiptNumber() }}</h2>

        <div class="jr-void-selected">
            <span class="jr-void-selected-label">SELECTED SALE</span>
            <span class="fw-bold">{{ $voidSale->sale_datetime->format('m/d/Y h:i A') }}</span>
            <span>{{ $voidItems }}</span>
            <span class="jr-void-selected-total">Total {{ $peso($voidSale->total_amount) }}</span>
        </div>

        <div class="d-flex flex-column gap-2">
            <label for="voidReason" class="jr-void-label">Reason *</label>
            <textarea id="voidReason" name="reason" rows="3" required minlength="5" maxlength="247"
                      placeholder="Example: wrong item entered"
                      class="form-control jr-void-reason @error('reason') is-invalid @enderror"
                      @error('reason') aria-describedby="voidReasonError" @enderror>{{ old('reason') }}</textarea>
            @error('reason')
                <div class="invalid-feedback d-block" id="voidReasonError">{{ $message }}</div>
            @enderror
        </div>

        <div class="jr-void-note">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg>
            <span>Stock will be returned to inventory. This is saved in the audit log.</span>
        </div>

        <div class="jr-void-buttons">
            <a href="{{ route('sales.index', $baseQuery) }}" class="btn btn-outline-primary jr-void-cancel">Cancel</a>
            <button type="submit" class="btn jr-btn-confirm-void" id="confirmVoid">Confirm void</button>
        </div>
    </form>
@endif

@if ($voidItem)
    {{-- Void item card: same look as the void card, for ONE line of the sale. --}}
    <form method="POST" action="{{ route('sales.items.void', ['item' => $voidItem] + $baseQuery) }}" class="card jr-void-card" id="voidItemForm">
        @csrf
        <h2 class="jr-void-title">Void item from {{ $voidItem->sale->receiptNumber() }}</h2>

        <div class="jr-void-selected">
            <span class="jr-void-selected-label">SELECTED ITEM</span>
            <span class="fw-bold">{{ $voidItem->displayName() }} x{{ $voidItem->quantity }}</span>
            <span>{{ $peso($voidItem->unit_price) }} each, discount {{ $percent($voidItem->discount_percent) }}</span>
            {{-- The money really given back: the line amount minus its share of the Senior/PWD discount
                 (SaleService::itemVoidRefund, the same amount the sale total goes down by). --}}
            {{-- ", after the Senior discount" only when the sale had a Senior/PWD discount --}}
            @php($afterDiscount = $voidItem->sale->hasSeniorDiscount() ? ', after the '.($voidItem->sale->discount_type === 'SENIOR' ? 'Senior' : 'PWD').' discount' : '')
            <span class="jr-void-selected-total">Refund {{ $peso($salesService->itemVoidRefund($voidItem)) }}{{ $afterDiscount }}</span>
        </div>

        <div class="d-flex flex-column gap-2">
            <label for="voidItemReason" class="jr-void-label">Reason *</label>
            <textarea id="voidItemReason" name="reason" rows="3" required minlength="5" maxlength="247"
                      placeholder="Example: item entered twice"
                      class="form-control jr-void-reason @error('reason') is-invalid @enderror"
                      @error('reason') aria-describedby="voidItemReasonError" @enderror>{{ old('reason') }}</textarea>
            @error('reason')
                <div class="invalid-feedback d-block" id="voidItemReasonError">{{ $message }}</div>
            @enderror
        </div>

        <div class="jr-void-note">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M12 16v-4M12 8h.01"></path></svg>
            <span>Stock for this item will be returned to inventory and the sale total is recalculated. This is saved in the audit log.</span>
        </div>

        <div class="jr-void-buttons">
            <a href="{{ route('sales.index', $baseQuery + ['open' => $voidItem->sale_id]) }}" class="btn btn-outline-primary jr-void-cancel">Cancel</a>
            <button type="submit" class="btn jr-btn-confirm-void" id="confirmVoidItem">Confirm void item</button>
        </div>
    </form>
@endif
</div>{{-- /.jr-sales-layout --}}
