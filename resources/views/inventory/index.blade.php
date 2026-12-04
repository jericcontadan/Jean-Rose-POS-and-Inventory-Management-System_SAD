{{--
    Inventory (screen 9), OWNER only. Mockup: docs/design/05-inventory-owner.png.
    One table row per batch (stock and expiry are kept per batch). The status pill is inventory.stock_status as stored.
    Update stock and Update price (screen 10), + Add product, Edit and the trash (screen 12) work.
    Live search (public/js/live-search.js): typing asks the server for the matching rows 300 ms after the last key and
    replaces only the cards, the table and the Download PDF link. Without JavaScript, Enter sends the form.
    Download PDF downloads the Inventory list PDF with the same search (ReportController).
    All data comes from InventoryController / InventoryService; this view only shows it.
--}}
@extends('layouts.app')

@section('title', 'Inventory')

@section('content')
    <div class="jr-inv">
        {{-- Title and the page buttons --}}
        <div class="jr-inv-head">
            <h1 class="jr-page-title">Inventory</h1>
            <div class="jr-inv-head-actions">
                <a href="{{ route('products.create') }}" class="btn btn-primary btn-pill">+ Add product</a>
                @can('owner')
                    @include('inventory._pdf-link')
                @endcan
            </div>
        </div>

        {{-- Download PDF refused: the message comes back in the "pdf" bag. --}}
        @if ($errors->getBag('pdf')->any())
            <div class="alert alert-danger mb-0" role="alert">{{ $errors->getBag('pdf')->first() }}</div>
        @endif

        @include('inventory._cards')

        {{-- Search (GET form, nothing is saved). data-live-form: live search while typing; Escape or Clear empties it. --}}
        <form method="GET" action="{{ route('inventory.index') }}" class="jr-inv-search" role="search" id="invSearchForm" data-live-form autocomplete="off">
            <div class="jr-search jr-inv-search-box">
                <label for="q" class="visually-hidden">Search product</label>
                <svg class="jr-search-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="7"></circle><path d="M21 21l-4.3-4.3"></path>
                </svg>
                <input id="q" name="q" type="search" class="form-control jr-inv-search-input" placeholder="Search product"
                       value="{{ $search }}" maxlength="100" autocomplete="off">
            </div>
            {{-- Without JavaScript: a plain link back to the whole list. With JavaScript: empties the box (live-search.js). --}}
            <a href="{{ route('inventory.index') }}" class="btn jr-btn-clear btn-pill" id="invSearchClear" data-live-clear>Clear</a>
            @include('partials.live-loading')
        </form>

        {{-- Live search: an error while loading is shown here. --}}
        <div class="alert alert-danger mb-0" role="alert" data-live-error hidden></div>

        @include('inventory._rows')
    </div>

    {{-- Pink confirm box for the trash (the same look as "Cancel this order?" on the POS). Tap to open, no hover.
         The script below fills in the text of the row (its data-confirm) and sends that row's form on "Yes, delete". --}}
    <div class="modal fade" id="deleteBatchModal" tabindex="-1" aria-labelledby="deleteBatchTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content jr-modal">
                <div class="modal-header border-0">
                    <h2 class="modal-title fs-4" id="deleteBatchTitle">Delete this batch?</h2>
                </div>
                <div class="modal-body" id="deleteBatchText"></div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Keep batch</button>
                    <button type="button" class="btn btn-danger" id="deleteBatchYes">Yes, delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    {{-- Live search: shared by Sales Records, Inventory and Audit Log --}}
    <script src="{{ asset('js/live-search.js') }}"></script>
    <script>
        // Trash: ask in the pink confirm box before deleting a batch (the text is in each form's data-confirm).
        // Listened on the page, not on each form, so it also works on rows that live search put in.
        (function () {
            const modalEl = document.getElementById('deleteBatchModal');
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            const yes = document.getElementById('deleteBatchYes');
            let pending = null; // the form waiting for "Yes, delete"

            document.addEventListener('submit', function (event) {
                const form = event.target.closest('form[data-confirm]');
                if (!form) return;

                event.preventDefault(); // not yet: ask first
                pending = form;
                document.getElementById('deleteBatchText').textContent = form.dataset.confirm;
                yes.disabled = false;
                modal.show();
            });

            yes.addEventListener('click', function () {
                if (!pending) return;
                yes.disabled = true;  // one tap only (the server also refuses a second delete)
                pending.submit();     // form.submit() does not fire "submit" again, so the box does not reopen
            });

            modalEl.addEventListener('hidden.bs.modal', function () { pending = null; });
        })();
    </script>
@endpush
