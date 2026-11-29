{{--
    Receipt (screen 4). Mockup: docs/design/04-payment-receipt.png (right side).
    Compact like an 80mm thermal receipt, no pictures.
    Needs $sale, $lines (name, quantity, unit_price, amount, voided from ReceiptController), $discount and $refunded (null when no item was voided). Only the receipt card is printed (see @media print in jeanrose.css).
--}}
@extends('layouts.app')

@section('title', 'Receipt '.$sale->receiptNumber())

@section('content')
    <div class="jr-receipt-page">
        <article class="jr-receipt" aria-label="Sales receipt {{ $sale->receiptNumber() }}">
            <div class="jr-receipt-shop">JEAN ROSE BEAUTY PRODUCTS<br>TRADING</div>
            <div class="jr-receipt-heading">SALES RECEIPT</div>

            @if ($sale->sale_status === 'CANCELLED')
                {{-- Voided sale: a big VOIDED stamp (it is printed too), with the reason and when it was voided. --}}
                <div class="jr-receipt-void" role="note">
                    <span class="jr-receipt-void-stamp">VOIDED</span>
                    <span>Reason: {{ $sale->void_reason }}</span>
                    @if ($sale->voided_at)
                        <span>Voided {{ $sale->voided_at->format('m/d/Y h:i A') }}</span>
                    @endif
                </div>
            @endif

            <div class="jr-receipt-block">
                <div class="jr-receipt-row"><span>Receipt no.</span><span>{{ $sale->receiptNumber() }}</span></div>
                {{-- 12-hour time with AM/PM, like Sales Records and the Audit Log (11/28/2026 11:31 PM) --}}
                <div class="jr-receipt-row"><span>Date</span><span>{{ $sale->sale_datetime->format('m/d/Y h:i A') }}</span></div>
                <div class="jr-receipt-row"><span>Cashier</span><span>{{ $sale->cashier->username }}</span></div>
            </div>

            <div class="jr-receipt-block">
                @foreach ($lines as $line)
                    {{-- A voided item is printed grey and struck through; it is not in the totals below. --}}
                    {{-- One line per item: name | qty x price | amount --}}
                    <div class="jr-receipt-item {{ $line['voided'] ? 'jr-receipt-row-voided' : '' }}">
                        <span>{{ $line['name'] }}</span>
                        <span>{{ $line['quantity'] }} x {{ number_format($line['unit_price'], 2) }}</span>
                        <span>{{ number_format($line['amount'], 2) }}</span>
                    </div>
                @endforeach
            </div>

            <div class="jr-receipt-block">
                <div class="jr-receipt-row"><span>Subtotal</span><span>{{ number_format($sale->subtotal, 2) }}</span></div>
                {{-- Near-expiry discount: only printed when there is one (no "0.00" line). --}}
                @if ($discount > 0)
                    <div class="jr-receipt-row"><span>Near-expiry discount</span><span>-{{ number_format($discount, 2) }}</span></div>
                @endif
                @if ($sale->hasSeniorDiscount())
                    {{-- Senior Citizen / PWD: never on the same item as a near-expiry discount (the higher one was used). --}}
                    <div class="jr-receipt-row"><span>{{ $seniorLabel }} discount (ID {{ $sale->discount_id_number }})</span><span>{{ (float) $sale->discount_amount > 0 ? '-' : '' }}{{ number_format($sale->discount_amount, 2) }}</span></div>
                    {{-- The name on the ID ("Senior name" or "PWD name"), then a line for the customer to sign. --}}
                    <div class="jr-receipt-row"><span>{{ $sale->discount_type === 'PWD' ? 'PWD' : 'Senior' }} name</span><span>{{ $sale->discount_customer_name }}</span></div>
                    <div class="jr-receipt-sign">Signature: ________________</div>
                @endif
                @if ($refunded === null)
                    <div class="jr-receipt-row jr-receipt-total"><span>TOTAL</span><span>{{ number_format($sale->total_amount, 2) }}</span></div>
                @else
                    {{-- Some items were voided: the total is the new one (voided items left out), and the refund is shown under it. --}}
                    <div class="jr-receipt-row jr-receipt-total"><span>NEW TOTAL</span><span>{{ number_format($sale->total_amount, 2) }}</span></div>
                    <div class="jr-receipt-row"><span>Refunded (voided items)</span><span>{{ number_format($refunded, 2) }}</span></div>
                @endif
                <div class="jr-receipt-row"><span>Cash</span><span>{{ number_format($sale->cash_received, 2) }}</span></div>
                <div class="jr-receipt-row"><span>Change</span><span>{{ number_format($sale->change_amount, 2) }}</span></div>
            </div>

            <div class="jr-receipt-thanks">Thank you!</div>
        </article>

        <div class="jr-receipt-saved jr-no-print">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                 stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"></path></svg>
            Receipt is stored with the sale record
        </div>

        <div class="d-flex gap-3 jr-no-print">
            <button type="button" class="btn btn-outline-primary jr-receipt-btn" id="printReceipt">Print receipt</button>
            {{-- The cashier starts the next order; the owner (who never sells) goes back to Sales Records. --}}
            @can('cashier')
                <a href="{{ route('pos.index') }}" class="btn btn-primary jr-receipt-btn">New order</a>
            @else
                <a href="{{ route('sales.index', ['date' => $sale->sale_datetime->format('Y-m-d')]) }}" class="btn btn-primary jr-receipt-btn">Back to Sales Records</a>
            @endcan
        </div>
    </div>
@endsection

@push('scripts')
<script>
    // Browser print. The print CSS hides everything except the receipt card.
    document.getElementById('printReceipt').addEventListener('click', function () { window.print(); });
</script>
@endpush
