{{-- The Audit log PDF of the dates, user and action shown (owner only, checked on the server).
     Live search swaps this link, so it always has the current filters. --}}
<a href="{{ route('reports.download', array_filter([
        'report' => 'audit',
        'period' => 'custom',
        'from' => $from->format('Y-m-d'),
        'to' => $to->format('Y-m-d'),
        'user' => $userId,
        'action' => $action,
    ])) }}" class="btn btn-outline-primary btn-pill" id="auditPdf" data-live-region>Download PDF</a>
