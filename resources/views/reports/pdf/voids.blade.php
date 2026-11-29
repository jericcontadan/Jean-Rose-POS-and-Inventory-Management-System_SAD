{{--
    Void Report PDF (landscape). Data: ReportService::voids().
    One row per voided item or voided whole sale, by the day of the VOID (voided_at), oldest first.
    Amount = the money given back for that void.
--}}
@extends('reports.pdf.layout')

@php
    $peso = fn ($value) => '₱'.number_format((float) $value, 2);
@endphp

@section('content')
    <table class="report">
        <thead>
            <tr>
                <th style="width: 14%">Date and time</th>
                <th style="width: 8%">Receipt No</th>
                <th>Product</th>
                <th class="num" style="width: 5%">Qty</th>
                <th class="num" style="width: 10%">Amount</th>
                <th style="width: 24%">Reason</th>
                <th style="width: 10%">Voided by</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="nowrap">{{ $row['date'] }}</td>
                    <td class="nowrap">{{ $row['receipt'] }}</td>
                    <td>
                        {{ $row['product'] }}
                        <div class="sub">{{ $row['what'] === 'Whole sale' ? 'Whole sale voided' : 'One item voided' }}</div>
                    </td>
                    <td class="num">{{ $row['quantity'] }}</td>
                    <td class="num">{{ $peso($row['amount']) }}</td>
                    <td>{{ $row['reason'] }}</td>
                    <td>{{ $row['voided_by'] }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty">Nothing was voided in this period.</td></tr>
            @endforelse
            <tr class="total">
                <td colspan="3">
                    TOTAL: {{ $totals['sale_count'] }} whole {{ Str::plural('sale', $totals['sale_count']) }},
                    {{ $totals['item_count'] }} {{ Str::plural('item', $totals['item_count']) }} voided
                </td>
                <td class="num"></td>
                <td class="num">{{ $peso($totals['amount']) }}</td>
                <td colspan="2"></td>
            </tr>
        </tbody>
    </table>
    <p class="note">By the day of the void. Amount = money given back (an item's Senior/PWD discount is already taken off).</p>
@endsection
