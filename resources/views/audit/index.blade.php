{{--
    Audit Log (screen 13), OWNER only. Mockup: docs/design/09-audit-log-export.png.
    Filters (Date From/To, User, Action) and the table, newest first, 50 per page.
    Live search (public/js/live-search.js): changing a date or a list shows the result right away, without reloading the
    page; only the table, the page links and the Download PDF link are replaced. Without JavaScript, Apply does the same.
    Download PDF: the Audit log PDF with the same dates and filters (ReportController). The other PDF reports are on the
    Reports page (the old Export card of the mockup moved there).
    READ ONLY: no edit or delete buttons. All data comes from AuditLogController / AuditService; this view only shows it.
--}}
@extends('layouts.app')

@section('title', 'Audit Log')

@section('content')
    <div class="jr-audit">
        <h1 class="jr-page-title">Audit Log</h1>

        <div class="jr-audit-layout">
            {{-- ========== Left: filters and table ========== --}}
            <section class="jr-audit-main" aria-label="Audit records">
                {{-- GET form: nothing is saved. data-live-form: live search (Apply is hidden when JavaScript runs). --}}
                <form method="GET" action="{{ route('audit.index') }}" class="jr-audit-filters" id="auditFilters" data-live-form autocomplete="off">
                    <fieldset class="jr-audit-field">
                        <legend class="jr-audit-label">Date</legend>
                        <div class="jr-audit-dates">
                            <label for="auditFrom" class="visually-hidden">From</label>
                            <input id="auditFrom" name="from" type="date"
                                   class="form-control jr-audit-date @error('from') is-invalid @enderror"
                                   value="{{ $from->format('Y-m-d') }}">
                            <span class="jr-audit-to" aria-hidden="true">to</span>
                            <label for="auditTo" class="visually-hidden">To</label>
                            <input id="auditTo" name="to" type="date"
                                   class="form-control jr-audit-date @error('to') is-invalid @enderror"
                                   value="{{ $to->format('Y-m-d') }}">
                        </div>
                    </fieldset>

                    <div class="jr-audit-field">
                        <label for="auditUser" class="jr-audit-label">User</label>
                        <select id="auditUser" name="user" class="form-select jr-audit-select @error('user') is-invalid @enderror">
                            <option value="">All users</option>
                            @foreach ($users as $user)
                                <option value="{{ $user->user_id }}" @selected($userId === (int) $user->user_id)>{{ $user->username }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="jr-audit-field">
                        <label for="auditAction" class="jr-audit-label">Action</label>
                        <select id="auditAction" name="action" class="form-select jr-audit-select-wide @error('action') is-invalid @enderror">
                            <option value="">All actions</option>
                            @foreach ($actions as $value)
                                <option value="{{ $value }}" @selected($action === $value)>{{ $value }}</option>
                            @endforeach
                        </select>
                    </div>

                    <button type="submit" class="btn btn-primary btn-pill" data-live-submit>Apply</button>

                    @include('audit._pdf-link')

                    {{-- Small spinner while live search waits for the server --}}
                    @include('partials.live-loading')
                </form>

                {{-- Live search: a refused filter (for example To before From) is shown here. --}}
                <div class="alert alert-danger mb-0" role="alert" data-live-error hidden></div>

                @if ($errors->any())
                    <div class="alert alert-danger mb-0" role="alert">
                        @foreach ($errors->all() as $message)
                            <div>{{ $message }}</div>
                        @endforeach
                    </div>
                @endif

                {{-- Download PDF refused (for example a date in the future): the message comes back in the "pdf" bag. --}}
                @if ($errors->getBag('pdf')->any())
                    <div class="alert alert-danger mb-0" role="alert">{{ $errors->getBag('pdf')->first() }}</div>
                @endif

                @include('audit._results')

                <p class="jr-audit-note mb-0">Read-only list. Newest records first.</p>
            </section>

        </div>
    </div>
@endsection

@push('scripts')
    {{-- Live search: shared by Sales Records, Inventory and Audit Log --}}
    <script src="{{ asset('js/live-search.js') }}"></script>
@endpush
