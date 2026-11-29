{{-- Clear: only when a filter is on. Without JavaScript it is a link to the period without filters;
     with JavaScript (data-live-clear) it empties the filters and shows the result right away. --}}
<span id="salesClear" data-live-region>
    @if ($filters)
        <a href="{{ route('sales.index', $period->query()) }}" class="btn btn-outline-primary btn-pill" data-live-clear>Clear</a>
    @endif
</span>
