<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportRequest;
use App\Services\AuditService;
use App\Services\PdfService;
use App\Services\ReportService;
use App\Support\Period;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

// Reports page and PDF downloads (screen 11, FR-06/FR-08). OWNER only (route group can:owner, the cashier gets 403).
// Thin controller: the numbers come from ReportService, the PDF from PdfService, the audit row from AuditService.
// Reports are PDF, so a report cannot be edited after it is downloaded.
class ReportController extends Controller
{
    public function __construct(
        private ReportService $reports,
        private PdfService $pdf,
        private AuditService $audit,
    ) {
    }

    // GET /reports?period=week : the period buttons and one card per report, each with a Download PDF button.
    // Optional ?report=voids highlights that report's card (the Dashboard "Voided today" card links here).
    public function index(Request $request): View
    {
        $input = $request->validate(Period::rules($request->all()) + [
            'report' => ['nullable', Rule::in(array_keys(ReportService::TITLES))],
        ], Period::messages());

        return view('reports.index', [
            'period' => Period::fromInput($input),
            'titles' => ReportService::TITLES,
            'selected' => $input['report'] ?? null,
        ]);
    }

    // GET /reports/sales/pdf?period=custom&from=2026-11-01&to=2026-11-15 : downloads one report as a PDF.
    public function download(ReportRequest $request, string $report): Response
    {
        $period = Period::fromInput($request->validated());
        $user = $request->user();
        $title = ReportService::TITLES[$report];
        $isInventory = $report === 'inventory'; // the stock of today: no period

        // [data for the view, page orientation]. Wide tables (Sales, Voids, Audit) use landscape pages.
        [$data, $orientation] = match ($report) {
            'sales' => [$this->reports->salesRecords($period, $request->salesFilters()), 'landscape'],
            'summary' => [$this->reports->salesSummary($period), 'portrait'],
            'discounts' => [$this->reports->seniorPwd($period), 'portrait'],
            'voids' => [$this->reports->voids($period), 'landscape'],
            'inventory' => [$this->reports->inventory((string) $request->validated('q')), 'portrait'],
            'audit' => [$this->reports->auditLog(
                $period,
                $request->validated('user') ? (int) $request->validated('user') : null,
                $request->validated('action'),
            ), 'landscape'],
        };

        $today = Carbon::today()->format('Y-m-d');
        $fileName = 'JeanRose_'.ReportService::FILE_NAMES[$report].'_'.($isInventory ? $today : $period->fileSuffix()).'.pdf';

        $response = $this->pdf->download('reports.pdf.'.$report, $data + [
            'title' => $title,
            // Inventory has no period: the header shows "AS OF" and the moment of the download.
            'periodText' => $isInventory ? now()->format('m/d/Y h:i A') : $period->pdfText(),
            'generatedAt' => now(),
            'generatedBy' => $user->username,
        ], $fileName, $orientation);

        // Log the download only after the file was made (if building it failed, there is nothing to log).
        // Module: INVENTORY for the Inventory list, SALES for the others (the audit_log ENUM has only these two).
        $details = $title.' PDF '.($isInventory ? $today : $period->text());
        if (! empty($data['filterText'])) {
            $details .= ' ('.$data['filterText'].')';
        }
        $this->audit->log($user, 'EXPORT', $isInventory ? 'INVENTORY' : 'SALES', null, Str::limit($details, 250));

        return $response;
    }
}
