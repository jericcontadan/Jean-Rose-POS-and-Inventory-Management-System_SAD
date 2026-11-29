{{--
    Audit log PDF (landscape). Data: ReportService::auditLog().
    The audit rows of the period, newest first (with the user / action filters of the Audit Log page, if any).
    Time is 12-hour with AM/PM; LOGIN / LOGOUT rows show "Account" as the module (both done in ReportService::auditLog).
--}}
@extends('reports.pdf.layout')

@section('content')
    <table class="report">
        <thead>
            <tr>
                <th style="width: 16%">Date and time</th>
                <th style="width: 10%">User</th>
                <th style="width: 12%">Action</th>
                <th style="width: 9%">Module</th>
                <th style="width: 10%">Reference</th>
                <th>Details</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="nowrap">{{ $row['date'] }}</td>
                    <td>{{ $row['user'] }}</td>
                    <td>{{ $row['action'] }}</td>
                    <td>{{ $row['module'] }}</td>
                    <td class="nowrap">{{ $row['reference'] }}</td>
                    <td>{{ $row['details'] }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">No audit records in this period.</td></tr>
            @endforelse
        </tbody>
    </table>
    <p class="note">{{ $rows->count() }} {{ Str::plural('record', $rows->count()) }}. The audit log is read-only.</p>
@endsection
