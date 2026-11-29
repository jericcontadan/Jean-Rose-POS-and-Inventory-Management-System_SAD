<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Adapter\CPDF;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Turns a Blade view into a PDF download (barryvdh/laravel-dompdf). Used by ReportController only.
 *  - Font: DejaVu Sans (comes with dompdf), so the peso sign ₱ prints correctly.
 *  - No remote files and no PHP inside the views (dompdf options), only our own Blade templates.
 *  - "Page X of Y" is stamped on every page after the layout is done (dompdf fills in the numbers).
 *  - The PDF allows print and copy but not editing (a random owner password nobody keeps).
 *    This stops normal editing in PDF readers; it is not a lock that special tools cannot open.
 */
class PdfService
{
    // Muted text colour of the footer (#7A3F63 in jeanrose.css) as red, green, blue from 0 to 1.
    private const FOOTER_COLOR = [0.478, 0.247, 0.388];

    public function download(string $view, array $data, string $fileName, string $orientation = 'portrait'): Response
    {
        $pdf = Pdf::setOption([
            'defaultFont' => 'DejaVu Sans',
            'isFontSubsettingEnabled' => true, // embed only the letters used: about 40 KB instead of 900 KB
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
        ])->loadView($view, $data)->setPaper('a4', $orientation);

        // Lay out every page first, so the total number of pages is known.
        $pdf->render();

        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans');

        // Bottom right of every page, on the same line as "Generated on ... by ..." (see reports/pdf/layout).
        $canvas->page_text($canvas->get_width() - 100, $canvas->get_height() - 34, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, self::FOOTER_COLOR);

        if ($canvas instanceof CPDF) {
            $canvas->get_cpdf()->setEncryption('', Str::random(32), ['print', 'copy']);
        }

        return $pdf->download($fileName);
    }
}
