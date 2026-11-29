{{-- Summary of the WHOLE period (not only this page, filters do not change them). Money counts PAID sales only.
     Live search swaps this part (the period can change). --}}
@php
    $peso = fn ($value) => '₱'.number_format((float) $value, 2);
    // The 5 cards. The last value says which way is GOOD for the comparison colour (App\Support\Comparison):
    // up = more is good (green when up), down = less is good (green when down), neutral = always grey.
    $cards = [
        ['Total sales', 'summaryTotal', $peso($summary['total_sales']), 'Paid sales only', 'total_sales', 'up'],
        ['Paid transactions', 'summaryPaid', $summary['paid_count'], 'Receipts paid', 'paid_count', 'up'],
        ['Cancelled', 'summaryCancelled', $summary['cancelled_count'], 'Whole sales voided', 'cancelled_count', 'down'],
        ['Discounts given', 'summaryDiscount', $peso($summary['total_discount']), 'Senior/PWD + near-expiry', 'total_discount', 'neutral'],
        ['Refunded', 'summaryRefunded', $peso($summary['refunded']), 'Voided items', 'refunded', 'down'],
    ];
@endphp
<section class="jr-sales-cards jr-live-region" aria-label="Period summary" id="salesCards" data-live-region>
    @foreach ($cards as [$label, $id, $value, $note, $key, $goodWhen])
        @php
            // "vs yesterday" for Today, "vs day before" for a past day, "vs previous period" for longer periods
            [$changeText, $changeClass] = \App\Support\Comparison::make($summary[$key], $previous[$key], $goodWhen, $period->versusText());
        @endphp
        <div class="jr-dash-card">
            <span class="jr-dash-label">{{ $label }}</span>
            <span class="jr-dash-value {{ $key === 'total_sales' ? 'jr-sales-card-total' : '' }}" id="{{ $id }}">{{ $value }}</span>
            <span class="jr-dash-note">{{ $note }}</span>
            <span class="jr-sales-change {{ $changeClass }}">{{ $changeText }}</span>
        </div>
    @endforeach
</section>
