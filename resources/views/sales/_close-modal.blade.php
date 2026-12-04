{{-- End-of-day summary: shows the day's summary only (one day only). Nothing is saved (the schema has no table for it).
     Live search swaps this part (the period can change). --}}
@php
    $peso = fn ($value) => '₱'.number_format((float) $value, 2);
@endphp
<div id="salesClose" data-live-region>
    @if ($period->isSingleDay())
    <div class="modal fade" id="closeSalesModal" tabindex="-1" aria-labelledby="closeSalesTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered jr-pay-dialog">
            <div class="modal-content jr-modal jr-pay-card">
                <h2 class="jr-pay-title" id="closeSalesTitle">End-of-day summary</h2>
                <p class="jr-sales-close-date mb-0">{{ $period->from->format('m/d/Y') }}</p>

                <dl class="jr-sales-close-list mb-0">
                    <div><dt>Paid transactions</dt><dd>{{ $summary['paid_count'] }}</dd></div>
                    <div><dt>Cancelled</dt><dd>{{ $summary['cancelled_count'] }}</dd></div>
                    <div><dt>Total discount</dt><dd>{{ $peso($summary['total_discount']) }}</dd></div>
                    {{-- All money given back today (voided items + cancelled sales, by the day of the void). --}}
                    <div>
                        <dt>Refunded</dt>
                        <dd>{{ $peso($summary['refunded']) }}<br>@include('partials.refund-breakdown', ['refund' => $summary['refund']])</dd>
                    </div>
                </dl>

                <div class="jr-pay-total">
                    <span class="jr-pay-label">TOTAL SALES (PAID ONLY)</span>
                    <span class="jr-pay-total-amount">{{ $peso($summary['total_sales']) }}</span>
                </div>

                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button>
            </div>
        </div>
    </div>
    @endif
</div>
