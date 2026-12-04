{{-- Sales Records title with the period in words; page buttons on the right.
     Live search swaps this part (the period and the Download PDF filters change). --}}
<div class="jr-sales-head" id="salesHead" data-live-region>
    <div>
        <h1 class="jr-page-title">Sales Records</h1>
        <div class="jr-sales-day" id="salesDay">{{ $period->label() }}</div>
    </div>

    <div class="jr-sales-head-actions">
        {{-- The Sales Records PDF of this period WITH these filters. Owner only, also checked on the server. --}}
        @can('owner')
            <a href="{{ route('reports.download', ['report' => 'sales'] + $baseQuery) }}"
               class="btn btn-outline-primary btn-pill" id="salesPdf">Download PDF</a>
        @endcan

        {{-- Opens the "End-of-day summary" box: the day's totals to read out when closing the shop (nothing is saved).
             Only for ONE day: a week or a month is not "end of day". --}}
        @if ($period->isSingleDay())
            <button type="button" class="btn btn-outline-primary btn-pill" data-bs-toggle="modal" data-bs-target="#closeSalesModal">End-of-day summary</button>
        @endif
    </div>
</div>
