{{--
    Sales Records PDF (landscape). Data: ReportService::salesRecords().
    The sales of the period (with the Sales Records filters, shown in the header), grouped under a heading per day
    with that day's paid count and subtotal. Voided sales and voided items are listed in grey but NOT counted.
--}}
@extends('reports.pdf.layout')

@php
    $peso = fn ($value) => '₱'.number_format((float) $value, 2);
    // Every discount is shown as a negative amount: "-₱30.00" ("₱0.00" when there is none, never "-₱0.00").
    $minus = fn ($value) => (float) $value > 0 ? '-'.$peso($value) : $peso(0);
@endphp

@section('content')
    <table class="report">
        <thead>
            <tr>
                <th style="width: 9%">Receipt No</th>
                <th style="width: 8%">Time</th>
                <th style="width: 10%">Cashier</th>
                <th>Items</th>
                <th class="num" style="width: 10%">Gross</th>
                <th class="num" style="width: 15%">Discount</th>
                <th class="num" style="width: 10%">Total</th>
                <th style="width: 9%">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($days as $day)
                <tr class="day">
                    <td colspan="5">{{ $day['date'] }}</td>
                    <td colspan="3" class="num">{{ $day['paid_count'] }} paid · {{ $peso($day['total']) }}</td>
                </tr>
                @foreach ($day['rows'] as $row)
                    <tr class="{{ $row['voided'] ? 'voided' : '' }} {{ $loop->last && ! $loop->first ? 'day-last' : '' }}">
                        <td class="nowrap">{{ $row['receipt'] }}</td>
                        <td class="nowrap">{{ $row['time'] }}</td>
                        <td>{{ $row['cashier'] }}</td>
                        <td>
                            {{ $row['items'] }}
                            @foreach ($row['voided_items'] as $line)
                                <div class="void-line">Voided item (not counted): {{ $line }}</div>
                            @endforeach
                            @if ($row['void_note'])
                                <div class="void-line">{{ $row['void_note'] }}</div>
                            @endif
                        </td>
                        <td class="num">{{ $peso($row['gross']) }}</td>
                        <td class="num">
                            {{ $minus($row['discount']) }}
                            @if ($row['discount'] > 0)
                                <div class="sub">{{ $row['discount_text'] }}</div>
                            @endif
                        </td>
                        <td class="num">{{ $peso($row['total']) }}</td>
                        <td>
                            @if ($row['voided'])
                                <span class="badge badge-voided">VOIDED</span>
                            @else
                                <span class="badge badge-paid">PAID</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            @empty
                <tr><td colspan="8" class="empty">No sales in this period.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Totals</h2>
    <p class="note note-lead">Only PAID sales and SOLD items are counted. Voided sales and voided items are listed above but not counted.</p>
    <table class="report keep" style="width: 55%">
        <tbody>
            <tr><td>Paid transactions</td><td class="num">{{ $totals['paid_count'] }}</td></tr>
            <tr><td>Cancelled (voided) sales</td><td class="num">{{ $totals['cancelled_count'] }}</td></tr>
            <tr><td>Gross sales (before discounts)</td><td class="num">{{ $peso($totals['gross']) }}</td></tr>
            @foreach (['Senior', 'PWD', 'Near-expiry'] as $type)
                <tr><td>Discount: {{ $type }} ({{ $discounts[$type]['count'] }} {{ Str::plural('sale', $discounts[$type]['count']) }})</td><td class="num">{{ $minus($discounts[$type]['amount']) }}</td></tr>
            @endforeach
            <tr><td>Total discounts</td><td class="num">{{ $minus($totals['discount']) }}</td></tr>
            <tr class="total"><td>TOTAL SALES (PAID ONLY)</td><td class="num">{{ $peso($totals['net']) }}</td></tr>
            {{-- Information only: voided items and voided sales are already left out of the total above, nothing is
                 subtracted again. All money given back in the period (by the day of the void), like every other page. --}}
            <tr class="info"><td>Refunded (already not counted)<br>items {{ $peso($refund['items']) }} · cancelled {{ $peso($refund['cancelled']) }}</td><td class="num">{{ $peso($refund['total']) }}</td></tr>
        </tbody>
    </table>
@endsection
