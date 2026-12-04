{{--
    Sales Summary PDF (portrait). Data: ReportService::salesSummary().
    Totals, top 5 products, discounts by type and refunds of the period (by the day of the void) come first, so the short
    tables fit on page 1; then the sales per day (compact rows: a full month fits on one page).
    Only PAID sales and SOLD items are counted.
--}}
@extends('reports.pdf.layout')

@php
    $peso = fn ($value) => '₱'.number_format((float) $value, 2);
    // Every discount is shown as a negative amount: "-₱30.00" ("₱0.00" when there is none, never "-₱0.00").
    $minus = fn ($value) => (float) $value > 0 ? '-'.$peso($value) : $peso(0);
    $average = $totals['paid_count'] > 0 ? $totals['net'] / $totals['paid_count'] : 0;
@endphp

@section('content')
    <h2>Totals</h2>
    <table class="boxes keep">
        <tr>
            <td class="box-main"><div class="box-label">Total sales (paid only)</div><div class="box-value">{{ $peso($totals['net']) }}</div></td>
            <td><div class="box-label">Paid transactions</div><div class="box-value">{{ $totals['paid_count'] }}</div></td>
            <td><div class="box-label">Items sold</div><div class="box-value">{{ $totals['items_sold'] }}</div></td>
            <td><div class="box-label">Average per sale</div><div class="box-value">{{ $peso($average) }}</div></td>
        </tr>
        <tr>
            <td><div class="box-label">Gross sales (before discounts)</div><div class="box-value">{{ $peso($totals['gross']) }}</div></td>
            <td><div class="box-label">Discounts given</div><div class="box-value">{{ $minus($totals['discount']) }}</div></td>
            <td><div class="box-label">Cancelled (voided) sales</div><div class="box-value">{{ $totals['cancelled_count'] }}</div></td>
            <td><div class="box-label">Total refunds</div><div class="box-value">{{ $peso($refunds['total']) }}</div></td>
        </tr>
    </table>
    <p class="note">Only PAID sales and SOLD items are counted. A sale belongs to the day it was made.</p>

    <h2>Top 5 products</h2>
    <table class="report compact keep">
        <thead>
            <tr>
                <th style="width: 6%">#</th>
                <th>Product</th>
                <th class="num" style="width: 16%">Qty sold</th>
                <th class="num" style="width: 22%">Amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($topProducts as $index => $product)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $product['name'] }}</td>
                    <td class="num">{{ $product['quantity'] }}</td>
                    <td class="num">{{ $peso($product['amount']) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="empty">No products sold in this period.</td></tr>
            @endforelse
        </tbody>
    </table>
    <p class="note">Amount = the line amounts of the product (after near-expiry discounts, before the Senior/PWD discount of the sale).</p>

    <h2>Discounts by type</h2>
    <table class="report compact keep">
        <thead>
            <tr>
                <th>Type</th>
                <th class="num" style="width: 20%">Sales</th>
                <th class="num" style="width: 22%">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach (['Senior' => 'Senior Citizen', 'PWD' => 'PWD', 'Near-expiry' => 'Near-expiry'] as $key => $label)
                <tr>
                    <td>{{ $label }}</td>
                    <td class="num">{{ $discounts[$key]['count'] }}</td>
                    <td class="num">{{ $minus($discounts[$key]['amount']) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td>TOTAL DISCOUNTS</td>
                <td class="num">{{ $discounts['Total']['count'] }}</td>
                <td class="num">{{ $minus($discounts['Total']['amount']) }}</td>
            </tr>
        </tbody>
    </table>
    <p class="note">A sale with Senior/PWD and near-expiry items is counted in both rows, but only once in the total.</p>

    <h2>Refunds</h2>
    <table class="report compact keep">
        <thead>
            <tr>
                <th>What was voided</th>
                <th class="num" style="width: 20%">Count</th>
                <th class="num" style="width: 22%">Money given back</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Voided items (the rest of the sale stayed paid)</td>
                <td class="num">{{ $refunds['item_count'] }}</td>
                <td class="num">{{ $peso($refunds['item_amount']) }}</td>
            </tr>
            <tr>
                <td>Voided whole sales (cancelled)</td>
                <td class="num">{{ $refunds['sale_count'] }}</td>
                <td class="num">{{ $peso($refunds['sale_amount']) }}</td>
            </tr>
            <tr class="total">
                <td>TOTAL REFUNDS</td>
                <td class="num"></td>
                <td class="num">{{ $peso($refunds['total']) }}</td>
            </tr>
        </tbody>
    </table>
    <p class="note">All money given back in this period, by the day of the void (any sale day): the same "Refunded" as the Dashboard, Sales Records and the Void Report.</p>

    <h2>Sales per day</h2>
    {{-- Compact rows. Up to a full month (31 days) the table is kept on one page; a longer custom range may continue. --}}
    <table class="report compact {{ count($perDay) <= 31 ? 'keep' : '' }}">
        <thead>
            <tr>
                <th>Date</th>
                <th class="num" style="width: 20%">Paid transactions</th>
                <th class="num" style="width: 22%">Discounts</th>
                <th class="num" style="width: 22%">Total sales</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($perDay as $day)
                <tr>
                    <td>{{ $day['date'] }}</td>
                    <td class="num">{{ $day['paid_count'] }}</td>
                    <td class="num">{{ $minus($day['discount']) }}</td>
                    <td class="num">{{ $peso($day['total']) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td>TOTAL</td>
                <td class="num">{{ $totals['paid_count'] }}</td>
                <td class="num">{{ $minus($totals['discount']) }}</td>
                <td class="num">{{ $peso($totals['net']) }}</td>
            </tr>
        </tbody>
    </table>
@endsection
