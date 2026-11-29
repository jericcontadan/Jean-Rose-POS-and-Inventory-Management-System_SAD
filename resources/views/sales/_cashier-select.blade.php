{{-- Cashier filter: only the cashiers with sales in this period. Live search swaps this list when the period changes. --}}
<select id="filterCashier" name="cashier" class="form-select" data-live-region>
    <option value="">All</option>
    @foreach ($cashiers as $cashier)
        <option value="{{ $cashier->user_id }}" @selected((int) ($filters['cashier'] ?? 0) === $cashier->user_id)>{{ $cashier->username }}</option>
    @endforeach
</select>
