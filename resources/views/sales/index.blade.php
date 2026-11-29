{{--
    Sales Records (screen 7), OWNER only. Mockup: docs/design/07-sales-records-void.png (left part).
    Top: title with the period in words, Download PDF, End-of-day summary (only for one day); then the period buttons
    (Today, Yesterday, This week, This month, Custom range); then 5 summary cards for the whole period (each compared with
    the previous period, coloured by meaning, App\Support\Comparison); then search and filters for the table.
    A period longer than one day: the sales are grouped under a heading per day with that day's paid count and subtotal.
    No sale matches: an empty state instead of the table. Below 600px each sale is a card (see jeanrose.css).
    Table: one row per sale: Receipt No | Time | Cashier | Qty sold | Discount | Total | Status | Actions (20 sales per page).
    Tapping the arrow or anywhere on a sale row opens its items (Product, Qty, Price, Discount, Amount, Status) in a panel under it.
    Price is sale_item.unit_price (the price when it was sold), never today's product price.
    CANCELLED (voided) sales are shown grey with who voided them, when and why, and are NOT in the totals.
    Void (screen 8): the Void button opens the void card (?void=<sale id>, mockup right part). That card is the confirm step.
    Confirm void posts to sales.void; SaleService::void() does the work.
    Void one item: each SOLD item of a PAID sale has a "Void item" button (?void_item=<sale_item id>) that opens the
    void item card; it posts to sales.items.void and SaleService::voidItem() does the work.
    A sale with voided items shows "1 item voided" and its original total struck through; the panel ends with Original / Refunded / Final.
    Download PDF downloads the Sales Records PDF of this period with these filters (ReportController).
    Live search (public/js/live-search.js): typing a receipt number (300 ms after the last key), changing a list, a period
    button or the custom dates asks the server for the result and replaces only the parts that change (sales/_live.blade.php).
    Without JavaScript the Search and Show buttons and the period links do the same with a page reload.
    The parts are in sales/_head, _cards, _cashier-select, _clear, _results and _close-modal.
    All data comes from SalesRecordController / SaleService; this view only shows it.
--}}
@extends('layouts.app')

@section('title', 'Sales Records')

@section('content')
    <div class="jr-sales">
        @include('sales._head')

        {{-- Today / Yesterday / This week / This month / Custom range (they keep the filters) --}}
        @include('partials.period-picker', ['route' => 'sales.index', 'keep' => $filters, 'live' => true])

        @if ($errors->hasAny(['period', 'from', 'to', 'date']))
            <div class="alert alert-danger mb-0" role="alert">{{ $errors->first() }}</div>
        @endif

        {{-- Download PDF refused (for example a date in the future): the message comes back in the "pdf" bag. --}}
        @if ($errors->getBag('pdf')->any())
            <div class="alert alert-danger mb-0" role="alert">{{ $errors->getBag('pdf')->first() }}</div>
        @endif

        @include('sales._cards')

        {{-- Search and filters (GET form: nothing is saved). They keep the period; the page links keep them.
             data-live-form: live search (the Search button is hidden when JavaScript runs). --}}
        <form method="GET" action="{{ route('sales.index') }}" class="jr-sales-filters" id="salesFilters" role="search" data-live-form autocomplete="off">
            {{-- The period. Always these 4 fields (empty when not used), so a period button can change them. --}}
            @foreach (['period', 'from', 'to', 'date'] as $name)
                <input type="hidden" name="{{ $name }}" value="{{ $period->query()[$name] ?? '' }}">
            @endforeach
            <div class="jr-sales-filter jr-sales-filter-q">
                <label for="filterQ" class="jr-sales-date-label">Receipt no.</label>
                <input id="filterQ" name="q" type="search" class="form-control" maxlength="20" autocomplete="off"
                       placeholder="e.g. S-0012" value="{{ $filters['q'] ?? '' }}">
            </div>
            <div class="jr-sales-filter">
                <label for="filterStatus" class="jr-sales-date-label">Status</label>
                <select id="filterStatus" name="status" class="form-select">
                    @foreach (['' => 'All', 'PAID' => 'Paid', 'CANCELLED' => 'Cancelled', 'VOIDED_ITEMS' => 'With voided items'] as $value => $text)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $text }}</option>
                    @endforeach
                </select>
            </div>
            <div class="jr-sales-filter">
                <label for="filterDiscount" class="jr-sales-date-label">Discount</label>
                <select id="filterDiscount" name="discount" class="form-select">
                    @foreach (['' => 'All', 'SENIOR' => 'Senior', 'PWD' => 'PWD', 'SENIOR_PWD' => 'Senior and PWD', 'NEAR_EXPIRY' => 'Near-expiry', 'NONE' => 'None'] as $value => $text)
                        <option value="{{ $value }}" @selected(($filters['discount'] ?? '') === $value)>{{ $text }}</option>
                    @endforeach
                </select>
            </div>
            <div class="jr-sales-filter">
                <label for="filterCashier" class="jr-sales-date-label">Cashier</label>
                @include('sales._cashier-select')
            </div>
            <div class="jr-sales-filter-buttons">
                <button type="submit" class="btn btn-primary btn-pill" data-live-submit>Search</button>
                @include('sales._clear')
                @include('partials.live-loading')
            </div>
        </form>

        {{-- Live search: a refused period (for example a date in the future) is shown here. --}}
        <div class="alert alert-danger mb-0" role="alert" data-live-error hidden></div>

        {{-- Left: the table. Right (or under it on a tablet): the void card, only when a sale was chosen. --}}
        @include('sales._results')
    </div>

    @include('sales._close-modal')
@endsection

@push('scripts')
{{-- Live search: shared by Sales Records, Inventory and Audit Log --}}
<script src="{{ asset('js/live-search.js') }}"></script>
<script>
    (function () {
        // The listeners below are on the page (document), not on each row, so they keep working
        // on the rows that live search puts in.

        // Tapping a sale row opens / closes its items (taps on the Receipt or Void buttons and the arrow are left alone).
        document.addEventListener('click', function (event) {
            const row = event.target.closest('.jr-sales-sale-row');
            if (!row || event.target.closest('a, button')) {
                return;
            }
            // toggle: false = do not open on create; .toggle() below does it once.
            bootstrap.Collapse.getOrCreateInstance(document.querySelector(row.dataset.items), { toggle: false }).toggle();
        });

        // Keep the row highlighted (pink) while its items are open, and the arrow pointing up.
        function markOpen(event, open) {
            const group = event.target.closest('.jr-sales-group');
            if (!group || !event.target.matches('.jr-sales-details-row .collapse')) {
                return;
            }
            group.classList.toggle('is-open', open);
            group.querySelector('.jr-sales-chevron').setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        document.addEventListener('show.bs.collapse', function (event) { markOpen(event, true); });
        document.addEventListener('hide.bs.collapse', function (event) { markOpen(event, false); });

        // On a tablet the void card sits under the table: scroll to it so the owner sees it right away.
        const card = document.querySelector('.jr-void-card');
        if (card && card.getBoundingClientRect().bottom > window.innerHeight) {
            card.scrollIntoView({ block: 'nearest' });
        }

        // Confirm void: disable the button after the first tap so it is sent only once.
        // (The server also refuses a second void of the same sale.)
        const voidForm = document.getElementById('voidForm');
        if (voidForm) {
            voidForm.addEventListener('submit', function () {
                document.getElementById('confirmVoid').disabled = true;
            });
        }

        // Confirm void item: same, sent only once (the server also refuses a second void of the same item).
        const voidItemForm = document.getElementById('voidItemForm');
        if (voidItemForm) {
            voidItemForm.addEventListener('submit', function () {
                document.getElementById('confirmVoidItem').disabled = true;
            });
        }
    })();
</script>
@endpush
