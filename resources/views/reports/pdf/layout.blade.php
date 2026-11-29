{{--
    Layout of every PDF report (dompdf, see App\Services\PdfService). Not a web page: no Bootstrap, no jeanrose.css.
    dompdf only understands simple CSS, so the styles are here (colours from docs/design/design-tokens.md, pink design).
    Every page repeats:
      - the header: shop name, report title, period (and the filters used, if any)
      - the footer: "Generated on <date time, Asia/Manila> by <user>"; PdfService adds "Page X of Y" on the right.
    Font: DejaVu Sans (comes with dompdf) so the peso sign ₱ prints correctly.
    Needs: $title, $periodText, $generatedAt, $generatedBy; optional $filterText.
    The label above the period is "Period"; a report can change it with @section('periodLabel', 'As of').
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} · Jean Rose Beauty Products Trading</title>
    <style>
        /* Room for the header (top) and the footer (bottom) on every page */
        @page { margin: 96pt 30pt 52pt 30pt; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8.5pt; color: #3B0A2A; line-height: 1.35; }

        /* Header and footer: position fixed = repeated on every page */
        #header { position: fixed; top: -80pt; left: 0; right: 0; height: 70pt; border-bottom: 2pt solid #D1177E; }
        #header table { width: 100%; border-collapse: collapse; }
        #header td { vertical-align: bottom; padding: 0 0 6pt 0; }
        .shop { font-size: 10pt; font-weight: bold; color: #D1177E; }
        .title { font-size: 17pt; font-weight: bold; color: #3B0A2A; margin-top: 2pt; }
        .head-right { text-align: right; }
        .period-label { font-size: 7.5pt; color: #7A3F63; text-transform: uppercase; }
        .period { font-size: 10pt; font-weight: bold; color: #8A0F55; }
        .filters { font-size: 8pt; color: #7A3F63; margin-top: 2pt; }
        #footer { position: fixed; bottom: -32pt; left: 0; right: 0; height: 16pt; padding-top: 4pt;
                  border-top: 0.75pt solid #F5B5D6; font-size: 8pt; color: #7A3F63; }

        /* Tables (the header row repeats on every page) */
        table.report { width: 100%; border-collapse: collapse; margin-bottom: 12pt; }
        table.report thead { display: table-header-group; }
        table.report th { background: #FFE3F1; color: #5C1B43; font-weight: bold; text-align: left;
                          padding: 4pt 5pt; border-bottom: 1pt solid #F5B5D6; }
        table.report td { padding: 3.5pt 5pt; border-bottom: 0.5pt solid #FBD3E8; vertical-align: top; }
        table.report tr { page-break-inside: avoid; }
        /* Accounting look: thin light-grey column lines and a light border around each table
           (the row lines stay pink, the header row stays shaded) */
        table.report { border: 0.75pt solid #C8C8C8; }
        table.report th, table.report td { border-left: 0.75pt solid #D9D9D9; border-right: 0.75pt solid #D9D9D9; }

        /* Page breaks (dompdf):
           - .keep: a small table is never split; if it does not fit, the whole table goes to the next page.
           - a heading (and a note above a table) stays on the same page as the table under it; a note under a table stays with it.
           - the TOTAL row never starts a page alone: the row before it moves with it.
           - Sales Records: a day heading stays with its first sale, and a day's last sale never starts a page alone. */
        table.keep { page-break-inside: avoid; }
        h2, .note-lead { page-break-after: avoid; }
        .note { page-break-before: avoid; } /* a note under a table stays with the table */
        tr.total, tr.day-last { page-break-before: avoid; }
        tr.day { page-break-after: avoid; }

        /* Compact rows (Sales Summary): the short tables fit on page 1, a full month of days on page 2 */
        table.compact th { padding: 2.5pt 5pt; }
        table.compact td { padding: 1pt 5pt; line-height: 1.2; }
        .num, table.report th.num { text-align: right; white-space: nowrap; }
        .nowrap { white-space: nowrap; }
        .sub { font-size: 7.5pt; color: #7A3F63; }
        .empty { text-align: center; color: #7A3F63; padding: 14pt 5pt; }

        /* Day heading row (Sales Records) */
        tr.day td { background: #FFF0F7; color: #8A0F55; font-weight: bold; border-top: 1pt solid #F5B5D6; border-bottom: 1pt solid #F5B5D6; }
        tr.day td + td { border-left: 0; }   /* the day and its subtotal read as one band: no column line between them */
        tr.day td:first-child { border-right: 0; }

        /* Voided sale or item: grey, listed but NOT in the totals */
        tr.voided td { color: #8C7A85; }
        .void-line { font-size: 7.5pt; color: #8C7A85; }
        .badge { font-size: 7pt; font-weight: bold; padding: 1pt 4pt; border-radius: 6pt; white-space: nowrap; }
        .badge-paid { background: #D3F3EF; color: #0A5F63; }
        .badge-voided { background: #EFE8EC; color: #8E0F3E; }
        .badge-okay { background: #D3F3EF; color: #0A5F63; }
        .badge-low { background: #FFD0B0; color: #6B2D00; }
        .badge-near { background: #FFE08A; color: #5A3B00; }
        .badge-out, .badge-expired { background: #8E0F3E; color: #FFFFFF; }

        /* Total rows */
        tr.total td { font-weight: bold; border-top: 1.2pt solid #D1177E; border-bottom: 0; background: #FFF8FC; }
        /* Info line under a total: shown for information, not part of the sum */
        tr.info td { color: #7A3F63; font-style: italic; border-bottom: 0; padding-top: 5pt; }

        /* Section titles and the summary boxes */
        h2 { font-size: 11pt; color: #8A0F55; margin: 14pt 0 6pt 0; }
        h2:first-child { margin-top: 0; }
        table.boxes { width: 100%; border-collapse: separate; border-spacing: 6pt; margin: -6pt -6pt 6pt -6pt; }
        table.boxes td { width: 25%; border: 1pt solid #F5B5D6; border-radius: 8pt; padding: 7pt 8pt; vertical-align: top; }
        .box-label { font-size: 7.5pt; color: #7A3F63; text-transform: uppercase; }
        .box-value { font-size: 13pt; font-weight: bold; color: #3B0A2A; margin-top: 2pt; }
        .box-main .box-value { color: #D1177E; }
        .note { font-size: 7.5pt; color: #7A3F63; margin: 0 0 8pt 0; }
    </style>
</head>
<body>
    <div id="header">
        <table>
            <tr>
                <td>
                    <div class="shop">Jean Rose Beauty Products Trading</div>
                    <div class="title">{{ $title }}</div>
                </td>
                <td class="head-right">
                    <div class="period-label">@yield('periodLabel', 'Period')</div>
                    <div class="period">{{ $periodText }}</div>
                    @if (! empty($filterText))
                        <div class="filters">Filters: {{ $filterText }}</div>
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <div id="footer">Generated on {{ $generatedAt->format('m/d/Y h:i A') }} (Asia/Manila) by {{ $generatedBy }}</div>

    <main>
        @yield('content')
    </main>
</body>
</html>
