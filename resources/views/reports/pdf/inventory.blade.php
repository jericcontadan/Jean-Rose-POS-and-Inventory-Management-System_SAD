{{--
    Inventory list PDF (portrait). Data: ReportService::inventory().
    One row per batch with its stock status worked out now (StockStatusService), then the totals per status.
    No period: it is the stock at the moment of the download, so the header says "AS OF <date time>" instead of "PERIOD".
--}}
@extends('reports.pdf.layout')

@section('periodLabel', 'As of')

@php
    // Badge colour for each status (same colours as the Inventory screen).
    $badge = [
        'OKAY' => 'badge-okay',
        'LOW STOCK' => 'badge-low',
        'NEAR EXPIRY' => 'badge-near',
        'EXPIRED' => 'badge-expired',
        'OUT OF STOCK' => 'badge-out',
    ];
@endphp

@section('content')
    <table class="report">
        <thead>
            <tr>
                <th>Product</th>
                <th style="width: 18%">Batch</th>
                <th style="width: 14%">Expiry</th>
                <th class="num" style="width: 10%">Quantity</th>
                <th style="width: 16%">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>{{ $row['product'] }}</td>
                    <td>{{ $row['batch'] }}</td>
                    <td>{{ $row['expiry'] }}</td>
                    <td class="num">{{ $row['quantity'] }}</td>
                    <td><span class="badge {{ $badge[$row['status']] ?? '' }}">{{ $row['status'] }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty">No products in the inventory.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Totals per status</h2>
    <table class="report keep" style="width: 60%">
        <thead>
            <tr>
                <th>Status</th>
                <th class="num">Batches</th>
                <th class="num">Quantity</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($totals as $status => $total)
                <tr>
                    <td><span class="badge {{ $badge[$status] ?? '' }}">{{ $status }}</span></td>
                    <td class="num">{{ $total['batches'] }}</td>
                    <td class="num">{{ $total['quantity'] }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td>TOTAL</td>
                <td class="num">{{ $grand['batches'] }}</td>
                <td class="num">{{ $grand['quantity'] }}</td>
            </tr>
        </tbody>
    </table>
@endsection
