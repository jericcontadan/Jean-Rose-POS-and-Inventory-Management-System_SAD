{{--
    Senior/PWD Discount Report PDF (portrait). Data: ReportService::seniorPwd().
    One row per Senior Citizen / PWD sale of the period, then totals per type.
    Gross = the amount before the Senior/PWD discount, so Gross - Discount = Net on every row.
    A voided (cancelled) sale is listed in grey but NOT counted in the totals.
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
                <th style="width: 14%">Date</th>
                <th class="nowrap" style="width: 10%">Receipt No</th>
                <th>Customer name</th>
                <th style="width: 13%">ID number</th>
                <th style="width: 8%">Type</th>
                <th class="num" style="width: 12%">Gross amount</th>
                <th class="num" style="width: 11%">Discount</th>
                <th class="num" style="width: 12%">Net amount</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr class="{{ $row['voided'] ? 'voided' : '' }}">
                    <td>{{ $row['date'] }}</td>
                    <td class="nowrap">
                        {{ $row['receipt'] }}
                        @if ($row['voided'])
                            <div><span class="badge badge-voided">VOIDED</span></div>
                        @endif
                    </td>
                    <td>{{ $row['customer'] }}</td>
                    <td>{{ $row['id_number'] }}</td>
                    <td>{{ $row['type'] }}</td>
                    <td class="num">{{ $peso($row['gross']) }}</td>
                    <td class="num">{{ $minus($row['discount']) }}</td>
                    <td class="num">{{ $peso($row['net']) }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty">No Senior Citizen or PWD discounts in this period.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Totals per type</h2>
    <p class="note note-lead">PAID sales only.@if ($voidedCount > 0) {{ $voidedCount }} voided {{ Str::plural('sale', $voidedCount) }} listed above {{ $voidedCount === 1 ? 'is' : 'are' }} not counted.@endif</p>
    <table class="report keep">
        <thead>
            <tr>
                <th>Type</th>
                <th class="num" style="width: 12%">Sales</th>
                <th class="num" style="width: 18%">Gross amount</th>
                <th class="num" style="width: 18%">Discount</th>
                <th class="num" style="width: 18%">Net amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach (['Senior' => 'Senior Citizen', 'PWD' => 'PWD'] as $key => $label)
                <tr>
                    <td>{{ $label }}</td>
                    <td class="num">{{ $totals[$key]['count'] }}</td>
                    <td class="num">{{ $peso($totals[$key]['gross']) }}</td>
                    <td class="num">{{ $minus($totals[$key]['discount']) }}</td>
                    <td class="num">{{ $peso($totals[$key]['net']) }}</td>
                </tr>
            @endforeach
            <tr class="total">
                <td>TOTAL</td>
                <td class="num">{{ $grand['count'] }}</td>
                <td class="num">{{ $peso($grand['gross']) }}</td>
                <td class="num">{{ $minus($grand['discount']) }}</td>
                <td class="num">{{ $peso($grand['net']) }}</td>
            </tr>
        </tbody>
    </table>
@endsection
