{{-- The Inventory list as a PDF (today's stock) with the search in the box. Owner only, also checked on the server.
     Live search swaps this link, so it always has the current search. --}}
<a href="{{ route('reports.download', array_filter(['report' => 'inventory', 'q' => $search])) }}"
   class="btn btn-outline-primary btn-pill" id="invPdf" data-live-region>Download PDF</a>
