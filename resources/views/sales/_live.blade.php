{{-- Live search answer for Sales Records (SalesRecordController + Controller::pageOrLive): only the parts that change.
     public/js/live-search.js puts each [data-live-region] in place of the element with the same id. --}}
@include('sales._head')
@include('partials.period-picker', ['route' => 'sales.index', 'keep' => $filters, 'live' => true])
@include('sales._cards')
@include('sales._cashier-select')
@include('sales._clear')
@include('sales._results')
@include('sales._close-modal')
