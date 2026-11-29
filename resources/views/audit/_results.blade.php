{{--
    Audit Log: the table and the page links. Live search swaps this part (id + data-live-region, public/js/live-search.js).
    Used by audit/index.blade.php (full page) and audit/_live.blade.php (live search answer).
--}}
@php
    // Badge colour for each action (classes in public/css/jeanrose.css, section 11).
    $badgeClass = [
        'LOGIN' => 'jr-audit-login',
        'SALE' => 'jr-audit-sale',
        'VOID' => 'jr-audit-void',
        'INVENTORY_UPDATE' => 'jr-audit-inventory',
        'EXPORT' => 'jr-audit-action-export',
        'PASSWORD_RESET' => 'jr-audit-action-reset',
    ];
@endphp
<div id="auditResults" data-live-region class="jr-live-region">
    <div class="jr-audit-table-wrap">
        <table class="table jr-audit-table">
            <thead>
                <tr>
                    <th scope="col">Date / Time</th>
                    <th scope="col">User</th>
                    <th scope="col">Action</th>
                    <th scope="col">Module</th>
                    <th scope="col">Reference</th>
                    <th scope="col">Details</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        {{-- 12-hour time with AM/PM, like Sales Records (11/29/2026 10:04 PM) --}}
                        <td class="text-nowrap">{{ $row->created_at->format('m/d/Y h:i A') }}</td>
                        <td>{{ $row->user?->username ?? '-' }}</td>
                        <td><span class="jr-audit-badge {{ $badgeClass[$row->action_type] ?? '' }}">{{ $row->action_type }}</span></td>
                        {{-- "Account" for LOGIN / LOGOUT rows; the stored module is not changed --}}
                        <td>{{ $row->moduleLabel() }}</td>
                        {{-- "-" when there is no reference (for example LOGIN rows) --}}
                        <td class="text-nowrap">{{ filled($row->transaction_reference) ? $row->transaction_reference : '-' }}</td>
                        <td>{{ filled($row->details) ? $row->details : '-' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="jr-empty">No audit records for these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- Page links only appear when there are more than 50 rows --}}
    @if ($rows->hasPages())
        <div class="jr-audit-pages">{{ $rows->links() }}</div>
    @endif
</div>
