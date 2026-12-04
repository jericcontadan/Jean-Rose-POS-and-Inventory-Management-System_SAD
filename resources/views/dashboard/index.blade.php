{{--
    Dashboard, OWNER only (the owner's home page after login). No mockup screen: built from the same
    pink cards, badges and table as Inventory and Sales Records (docs/design/design-tokens.md).
    Needs $today, $dashboard (SaleService::dashboard), $previous (the numbers the top cards compare with), $alertCounts, $topSellers and $insights
    (InventoryService::insights: Reorder soon and Slow movers). The view only shows them.
    Money counts PAID sales and SOLD items only, the same rules as Sales Records.
    Exception: "Voided today (any sale day)" counts by the day of the void (voided_at), not the sale day.
--}}
@extends('layouts.app')

@section('title', 'Dashboard')

@php
    $peso = fn ($value) => '₱'.number_format((float) $value, 2);
    $salesToday = route('sales.index', ['date' => $today->format('Y-m-d')]);
    $summary = $dashboard['today'];

    // The comparison line under each top card, the same as on Sales Records (App\Support\Comparison):
    // [text, colour class]. Colour by meaning: sales up = green; voids (refunded) down = green; Senior/PWD always grey.
    $vs = [
        'today' => \App\Support\Comparison::make($summary['total_sales'], $previous['today_total'], 'up', 'vs yesterday'),
        'month' => \App\Support\Comparison::make($dashboard['month_total'], $previous['month_total'], 'up', 'vs last month'),
        'voided' => \App\Support\Comparison::make($dashboard['refund_total'], $previous['refund_total'], 'down', 'vs yesterday'),
        'senior' => \App\Support\Comparison::make($dashboard['senior_amount'], $previous['senior_amount'], 'neutral', 'vs yesterday'),
    ];

    // Alert type -> badge class and the text shown on the card.
    $alertCards = [
        'EXPIRED' => ['class' => 'jr-badge-expired', 'label' => 'Expired'],
        'OUT OF STOCK' => ['class' => 'jr-badge-out', 'label' => 'Out of stock'],
        'NEAR EXPIRY' => ['class' => 'jr-badge-near', 'label' => 'Near expiry'],
        'LOW STOCK' => ['class' => 'jr-badge-low', 'label' => 'Low stock'],
    ];
@endphp

@section('content')
    <div class="jr-dash">
        <div class="jr-inv-head">
            <h1 class="jr-page-title">Dashboard</h1>
            <span class="jr-dash-date">{{ $today->format('l, F j, Y') }}</span>
        </div>

        {{-- Sales numbers. Each card opens Sales Records with the matching period and filter,
             and has the same "vs yesterday" / "vs last month" line as the Sales Records cards. --}}
        <section class="jr-dash-cards" aria-label="Sales today">
            <a href="{{ route('sales.index', ['period' => 'today']) }}" class="jr-dash-card" id="dashCardToday">
                <span class="jr-dash-label">Today's sales</span>
                <span class="jr-dash-value" id="dashTodayTotal">{{ $peso($summary['total_sales']) }}</span>
                <span class="jr-dash-note"><strong id="dashTodayPaid">{{ $summary['paid_count'] }}</strong> paid {{ Str::plural('sale', $summary['paid_count']) }}</span>
                <span class="jr-sales-change {{ $vs['today'][1] }}">{{ $vs['today'][0] }}</span>
            </a>
            <a href="{{ route('sales.index', ['period' => 'month']) }}" class="jr-dash-card" id="dashCardMonth">
                <span class="jr-dash-label">This month</span>
                <span class="jr-dash-value" id="dashMonthTotal">{{ $peso($dashboard['month_total']) }}</span>
                <span class="jr-dash-note">{{ $today->format('F Y') }}, paid sales</span>
                <span class="jr-sales-change {{ $vs['month'][1] }}">{{ $vs['month'][0] }}</span>
            </a>
            {{-- Counted by the day of the VOID, not the sale day (a sale from yesterday voided today is here).
                 The comparison is on the money refunded; less is better. It opens Reports with the Void Report and Today
                 selected: that report also lists voids by the day of the void, so both show the same voids. --}}
            <a href="{{ route('reports.index', ['period' => 'today', 'report' => 'voids']) }}" class="jr-dash-card" id="dashCardVoided">
                <span class="jr-dash-label">Voided today (any sale day)</span>
                <span class="jr-dash-value">
                    <span id="dashVoidedSales">{{ $dashboard['voided_sales'] }}</span> {{ Str::plural('sale', $dashboard['voided_sales']) }}
                    · <span id="dashVoidedItems">{{ $dashboard['voided_items'] }}</span> {{ Str::plural('item', $dashboard['voided_items']) }}
                </span>
                {{-- Refunded = all money given back today (voided items + cancelled sales), the same number and the same
                     breakdown as the Sales Records "Refunded" card for Today (SaleService::refundsBetween). --}}
                <span class="jr-dash-note">
                    Refunded <strong id="dashRefund">{{ $peso($dashboard['refund_total']) }}</strong>
                    · @include('partials.refund-breakdown', ['refund' => $dashboard['refund']])
                </span>
                <span class="jr-sales-change {{ $vs['voided'][1] }}">{{ $vs['voided'][0] }}</span>
            </a>
            <a href="{{ route('sales.index', ['period' => 'today', 'discount' => 'SENIOR_PWD']) }}" class="jr-dash-card" id="dashCardSenior">
                <span class="jr-dash-label">Senior / PWD today</span>
                <span class="jr-dash-value" id="dashSeniorAmount">{{ $peso($dashboard['senior_amount']) }}</span>
                <span class="jr-dash-note"><strong id="dashSeniorCount">{{ $dashboard['senior_count'] }}</strong> discounted {{ Str::plural('sale', $dashboard['senior_count']) }}</span>
                <span class="jr-sales-change {{ $vs['senior'][1] }}">{{ $vs['senior'][0] }}</span>
            </a>
        </section>

        {{-- Open alerts by type. Each card opens the Alerts page (its "View" links go to Inventory for the owner). --}}
        <section aria-labelledby="dashAlertsTitle">
            <h2 id="dashAlertsTitle" class="jr-dash-title">Open alerts</h2>
            <div class="jr-dash-cards">
                @foreach ($alertCards as $type => $card)
                    <a href="{{ route('alerts.index') }}" class="jr-dash-card" aria-label="{{ $card['label'] }}: {{ $alertCounts[$type] }}">
                        <span class="{{ $card['class'] }} align-self-start">{{ $card['label'] }}</span>
                        <span class="jr-dash-value">{{ $alertCounts[$type] }}</span>
                        <span class="jr-dash-note">{{ $type === 'EXPIRED' ? 'Remove from the shelf' : 'View alerts' }}</span>
                    </a>
                @endforeach
            </div>
        </section>

        {{-- Insights (PAID sales, SOLD items only). Reorder soon and Slow movers use the last 30 days and stock that is
             not expired; Top sellers uses this month (the same calculation as the Sales Summary PDF's Top 5).
             At most 5 lines per list; each line opens Inventory filtered to that product. --}}
        @php
            $insightLists = [];
            if ($insights['has_sales']) {
                $insightLists[] = ['id' => 'dashReorder', 'title' => 'Reorder soon', 'hint' => 'Stock for fewer than 7 days at the current speed',
                    'lines' => $insights['reorder'], 'empty' => 'Nothing to reorder this week.', 'lowTag' => false];
                $insightLists[] = ['id' => 'dashSlow', 'title' => 'Slow movers', 'hint' => 'In stock, but no sales in the last 30 days',
                    'lines' => $insights['slow'], 'empty' => 'No slow movers.', 'lowTag' => true];
            }
            // Top sellers: "1. Conditioner: 3 sold · ₱345.00"
            $insightLists[] = ['id' => 'dashTop', 'title' => 'Top sellers this month', 'hint' => 'Most pieces sold in '.$today->format('F').' (paid sales)',
                'lines' => $topSellers->map(fn (array $product, int $i) => [
                    'product_number' => $product['product_number'],
                    'text' => ($i + 1).". {$product['name']}: {$product['quantity']} sold · ".$peso($product['amount']),
                    'low_stock' => false,
                ]),
                'empty' => 'No sales this month yet.', 'lowTag' => false];
        @endphp
        <section aria-labelledby="dashInsightsTitle">
            <h2 id="dashInsightsTitle" class="jr-dash-title">Insights</h2>
            <div class="jr-dash-insights" id="dashInsights">
                <div class="jr-dash-insight-cols">
                    {{-- No sale in 30 days: no estimate, this message takes the place of Reorder soon and Slow movers. --}}
                    @unless ($insights['has_sales'])
                        <p class="jr-dash-note mb-0 jr-dash-insight-wide" id="dashInsightsEmpty">Not enough sales yet to estimate.</p>
                    @endunless
                    @foreach ($insightLists as $list)
                        <div id="{{ $list['id'] }}">
                            <h3 class="jr-dash-insight-title">{{ $list['title'] }}</h3>
                            <p class="jr-dash-insight-hint">{{ $list['hint'] }}</p>
                            @forelse ($list['lines']->take(5) as $line)
                                {{-- Pink text and a › arrow show that the line opens Inventory. Slow movers that are
                                     also low stock get a small "Low stock" tag. --}}
                                <a href="{{ route('inventory.index', ['q' => $line['product_number']]) }}" class="jr-dash-insight-line">
                                    <span class="jr-dash-insight-text">{{ $line['text'] }}</span>
                                    @if ($list['lowTag'] && $line['low_stock'])
                                        <span class="jr-badge-low jr-dash-insight-tag">Low stock</span>
                                    @endif
                                    <span class="jr-dash-insight-arrow" aria-hidden="true">›</span>
                                </a>
                            @empty
                                <p class="jr-dash-note mb-0">{{ $list['empty'] }}</p>
                            @endforelse
                            @if ($list['lines']->count() > 5)
                                <p class="jr-dash-note mb-0">and {{ $list['lines']->count() - 5 }} more</p>
                            @endif
                        </div>
                    @endforeach
                </div>
                <a href="{{ route('inventory.index') }}" class="btn btn-outline-primary btn-pill jr-btn-row align-self-start">View all in Inventory</a>
            </div>
        </section>

        {{-- The 5 newest sales, paid or voided, each with a link to its receipt. --}}
        <section aria-labelledby="dashLatestTitle">
            <div class="d-flex justify-content-between align-items-center">
                <h2 id="dashLatestTitle" class="jr-dash-title">Latest sales</h2>
                <a href="{{ $salesToday }}" class="btn btn-outline-primary btn-pill jr-btn-row">All sales today</a>
            </div>
            <div class="jr-inv-table-wrap mt-2">
                <table class="table align-middle mb-0 jr-dash-table">
                    <thead>
                        <tr>
                            <th scope="col">Receipt</th>
                            <th scope="col">Date and time</th>
                            <th scope="col">Cashier</th>
                            <th scope="col" class="text-end">Total</th>
                            <th scope="col">Status</th>
                            <th scope="col"><span class="visually-hidden">Action</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($dashboard['latest'] as $sale)
                            <tr>
                                <td class="fw-bold">{{ $sale->receiptNumber() }}</td>
                                <td>{{ $sale->sale_datetime->format('M j, Y g:i A') }}</td>
                                <td>{{ $sale->cashier?->username ?? '-' }}</td>
                                <td class="text-end">{{ $peso($sale->total_amount) }}</td>
                                <td>
                                    @if ($sale->sale_status === 'PAID')
                                        <span class="jr-badge-ok jr-badge-table">PAID</span>
                                    @else
                                        <span class="jr-badge-voided">VOIDED</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <a href="{{ route('receipts.show', $sale) }}" class="btn btn-outline-primary btn-pill jr-btn-row">Receipt</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center jr-dash-note py-4">No sales yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection
