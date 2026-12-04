<?php

namespace App\Http\Controllers;

use App\Exceptions\VoidException;
use App\Http\Requests\VoidRequest;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\SaleService;
use App\Support\Period;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Throwable;

// Sales Records (screen 7, FR-08), Void a Sale (screen 8, FR-08/FR-09) and Void one item. OWNER only (route group can:owner).
// Thin controller: the void rules live in SaleService::void(). Download PDF: ReportController (Sales Records PDF).
class SalesRecordController extends Controller
{
    // The filter bar above the table (kept by the page links, the period buttons and Download PDF).
    private const FILTERS = ['q', 'status', 'discount', 'cashier'];

    public function __construct(private SaleService $sales)
    {
    }

    // GET /sales?period=week&void=5 : the sales of the period grouped by receipt (and by day), plus the summary cards.
    // Period: ?period=today|yesterday|week|month or ?period=custom&from=&to= (the old ?date=2026-11-12 = one day).
    // With ?void=<sale id> the void card for that sale opens on the right (only for a PAID sale).
    // Live search asks for sales._live (only the parts that change), see Controller::pageOrLive().
    public function index(Request $request): Response
    {
        $filters = $request->validate(Period::rules($request->all()) + [
            'void' => ['nullable', 'integer', 'min:1'],
            'void_item' => ['nullable', 'integer', 'min:1'], // opens the "void item" card for that sale_item
            'open' => ['nullable', 'integer', 'min:1'],      // shows the items of that sale already expanded
            // Filter bar above the table (all optional; empty = All)
            'q' => ['nullable', 'string', 'max:20'],                                   // receipt number
            'status' => ['nullable', Rule::in(SaleService::STATUS_FILTERS)],
            'discount' => ['nullable', Rule::in(SaleService::DISCOUNT_FILTERS)],
            'cashier' => ['nullable', 'integer', 'min:1'],
        ], Period::messages());

        // No period chosen: today in Asia/Manila (the app timezone in config/app.php).
        $period = Period::fromInput($filters);
        $previous = $period->previous();

        $voidSale = $this->sales->saleToVoid(isset($filters['void']) ? (int) $filters['void'] : null);
        $voidItem = $voidSale ? null : $this->sales->itemToVoid(isset($filters['void_item']) ? (int) $filters['void_item'] : null);

        // The filters in use (empty ones left out). Page links, the Void links and Download PDF keep them.
        $active = array_filter(
            array_intersect_key($filters, array_flip(self::FILTERS)),
            fn ($value) => $value !== null && $value !== '',
        );

        return $this->pageOrLive($request, 'sales.index', 'sales._live', [
            'period' => $period,
            'filters' => $active,
            // period + filters: the query string the Void / Void item / Cancel / Download PDF links start from
            'baseQuery' => $period->query() + $active,
            'cashiers' => $this->sales->cashiersForPeriod($period),
            'sales' => $this->sales->salesForPeriod($period, $active),
            // Date headings (only when the period is longer than one day): paid count and subtotal of each day.
            'daySubtotals' => $period->isSingleDay() ? [] : $this->sales->daySubtotals($period, $active),
            // The cards show the period with the filters in use (the same totals as the PDF; a small "Filtered" tag says so)
            // and compare with the previous period with the same filters. A period that includes today is compared up to
            // the same time of day (today until 12:58 PM vs yesterday until 12:58 PM).
            'summary' => $this->sales->periodSummary($period, $active),
            'previous' => $this->sales->periodSummary($previous, $active),
            'voidSale' => $voidSale,
            'voidItems' => $voidSale ? $this->sales->itemsSummary($voidSale) : null,
            'voidItem' => $voidItem,
            // The sale whose items start expanded: the one from ?open= or the one of the item being voided.
            'openSaleId' => $voidItem?->sale_id ?? (isset($filters['open']) ? (int) $filters['open'] : null),
        ]);
    }

    // POST /sales/{sale}/void : "Confirm void" in the void card. VoidRequest has already checked the reason.
    public function void(VoidRequest $request, Sale $sale): RedirectResponse
    {
        // Go back to the period and filters the owner was looking at (without the void card).
        $back = route('sales.index', $this->backQuery($request, $sale));

        try {
            $this->sales->void($request->user(), $sale, $request->validated('reason'));
        } catch (VoidException $e) {
            // For example: already voided. Nothing was changed.
            return redirect($back)->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e); // write the real error to the log for us, show a simple message to the owner
            return redirect($back)->with('error', 'Void failed. Nothing was changed. Please try again.');
        }

        return redirect($back)->with('success', "Sale {$sale->receiptNumber()} was voided.");
    }

    // POST /sales/items/{item}/void : "Confirm void item" in the void item card. VoidRequest has already checked the reason.
    public function voidItem(VoidRequest $request, SaleItem $item): RedirectResponse
    {
        // Go back to the period and filters the owner was looking at, with this sale's items expanded (without the card).
        $sale = $item->sale;
        $back = route('sales.index', $this->backQuery($request, $sale) + ['open' => $sale->sale_id]);

        try {
            $sale = $this->sales->voidItem($request->user(), $item, $request->validated('reason'));
        } catch (VoidException $e) {
            // For example: the item or the sale is already voided. Nothing was changed.
            return redirect($back)->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            return redirect($back)->with('error', 'Void failed. Nothing was changed. Please try again.');
        }

        $message = "Item {$item->displayName()} x{$item->quantity} was voided from sale {$sale->receiptNumber()}.";
        if ($sale->sale_status === 'CANCELLED') {
            $message .= ' No items are left, so the sale is now cancelled.';
        }

        return redirect($back)->with('success', $message);
    }

    // The query string to go back to after a void: the period, filters and page that came in the form's URL
    // (the void forms post to /sales/5/void?period=week&...). None there: the day of the sale.
    private function backQuery(Request $request, Sale $sale): array
    {
        $kept = array_filter(
            Arr::only($request->query(), ['period', 'from', 'to', 'date', 'page', ...self::FILTERS]),
            fn ($value) => is_string($value) && $value !== '',
        );

        if (! array_intersect_key($kept, array_flip(['period', 'from', 'to', 'date']))) {
            $kept = ['date' => $sale->sale_datetime->format('Y-m-d')] + $kept;
        }

        return $kept;
    }
}
