{{--
    Reports (screen 11), OWNER only. Not in the mockup: the Export card of docs/design/09-audit-log-export.png moved here
    and now has 6 PDF reports (same pink cards and pill buttons as the rest of the app).
    Top: the period buttons (same as Sales Records). Then one card per report with a Download PDF button for that period.
    Each button is a GET link to reports.download; ReportController builds the PDF and saves an EXPORT row in the audit log.
--}}
@extends('layouts.app')

@section('title', 'Reports')

@php
    // One line under each report title (what is in the PDF).
    $descriptions = [
        'sales' => "Every sale grouped by day with that day's subtotal. Voided sales and items are listed but not counted.",
        'summary' => 'Totals, top 5 products, sales per day, discounts by type and refunds.',
        'discounts' => 'One row per Senior/PWD sale with the customer name and ID number, and totals per type.',
        'voids' => 'Every voided item or sale, by the day it was voided, with the reason and who voided it.',
        'inventory' => 'Every batch with its expiry date, quantity and stock status, and totals per status.',
        'audit' => 'Who did what: logins, sales, voids, stock changes and downloads.',
    ];
@endphp

@section('content')
    <div class="jr-reports">
        <div>
            <h1 class="jr-page-title">Reports</h1>
            <div class="jr-sales-day" id="reportsPeriod">{{ $period->label() }}</div>
        </div>

        {{-- Today / Yesterday / This week / This month / Custom range (a highlighted report stays highlighted) --}}
        @include('partials.period-picker', ['route' => 'reports.index', 'keep' => array_filter(['report' => $selected])])

        @if ($errors->any())
            <div class="alert alert-danger mb-0" role="alert">{{ $errors->first() }}</div>
        @endif

        {{-- A download was refused (for example a date in the future): the message comes back in the "pdf" bag. --}}
        @if ($errors->getBag('pdf')->any())
            <div class="alert alert-danger mb-0" role="alert">{{ $errors->getBag('pdf')->first() }}</div>
        @endif

        <section class="jr-report-cards" aria-label="PDF reports">
            @foreach ($titles as $key => $title)
                {{-- ?report=voids (from the Dashboard): that card has a pink border and a "Selected" tag. --}}
                <article class="jr-report-card {{ $selected === $key ? 'is-selected' : '' }}" id="report-{{ $key }}"{!! $selected === $key ? ' aria-current="true"' : '' !!}>
                    @if ($selected === $key)
                        <span class="jr-report-selected">Selected</span>
                    @endif
                    <h2 class="jr-report-title">{{ $title }}</h2>
                    <p class="jr-report-text">{{ $descriptions[$key] }}</p>
                    {{-- The Inventory list is today's stock: it does not use the period. --}}
                    <p class="jr-report-period">{{ $key === 'inventory' ? 'Current stock (period not used)' : $period->label() }}</p>
                    <a href="{{ route('reports.download', ['report' => $key] + ($key === 'inventory' ? [] : $period->query())) }}"
                       class="btn btn-primary btn-pill jr-report-download">Download PDF</a>
                </article>
            @endforeach
        </section>

        <p class="jr-audit-note mb-0">PDF reports can be printed but not edited. Every download is saved in the audit log.</p>
    </div>
@endsection
