<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\UserAccount;
use App\Services\ReportService;
use App\Services\SaleService;
use App\Support\Period;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\CreatesPosData;
use Tests\TestCase;

// T20 from docs/06-testing.md: PDF reports (owner only), totals without voids, periods and the EXPORT audit row.
// Sales go through the real SaleService (pay, void, voidItem), so the numbers are the ones the shop would see.
// The dates are in 2030 so they never mix with other rows in the test database; DatabaseTransactions rolls back.
class PdfReportsTest extends TestCase
{
    use CreatesPosData;
    use DatabaseTransactions;

    private const REPORTS = ['sales', 'summary', 'discounts', 'voids', 'inventory', 'audit'];

    private UserAccount $owner;
    private UserAccount $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2030-01-15 10:00:00'); // a Tuesday
        // Fixed rules for the tests, whatever .env says.
        config([
            'pos.near_expiry_days' => 30,
            'pos.near_expiry_discount_percent' => 10,
            'pos.senior_pwd_discount_percent' => 20,
            'pos.senior_pwd_category_ids' => [],
        ]);

        $this->owner = $this->makeUser('OWNER');
        $this->cashier = $this->makeUser('CASHIER');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------- helpers ----------

    private function sell(array $cart, array $discount = []): Sale
    {
        return app(SaleService::class)->pay($this->cashier, $cart, 1000, $discount);
    }

    /**
     * The sales of Tuesday 2030-01-15 (sale day), then two whole-sale voids on Wednesday 2030-01-16:
     *   A  Serum x2                         PAID 200.00
     *   B  Serum x1 + Toner x2 (200.00)     PAID, Toner voided on Tuesday -> 100.00 (refund 100.00)
     *   C  Serum x3                         voided on WEDNESDAY (cancelled) 300.00
     *   D  Serum x1, Senior 20% (ID SC-123) PAID 80.00 (discount 20.00)
     *   E  Cream x1, near expiry 10%        PAID 180.00 (discount 20.00)
     *   F  Serum x1, PWD 20% (ID PWD-9)     voided on WEDNESDAY (cancelled) 80.00
     * Totals of Tuesday: 4 paid, 2 cancelled, gross 600.00, discounts 40.00, TOTAL 560.00.
     * Afterwards "now" is Wednesday 2030-01-16, so Tuesday is "yesterday".
     */
    private function makeTuesdayAndWednesday(): array
    {
        $serum = $this->makeProduct('Test Serum', 100, [[200, 50, 2]]);
        $toner = $this->makeProduct('Test Toner', 50, [[200, 50, 2]]);
        $cream = $this->makeProduct('Test Cream', 200, [[10, 50, 2]]); // expires in 10 days: near expiry

        $sales = app(SaleService::class);
        $a = $this->sell([$serum->product_id => 2]);
        $b = $this->sell([$serum->product_id => 1, $toner->product_id => 2]);
        $c = $this->sell([$serum->product_id => 3]);
        $d = $this->sell([$serum->product_id => 1], ['type' => 'SENIOR', 'id_number' => 'SC-123', 'customer_name' => 'Lola Rosa']);
        $e = $this->sell([$cream->product_id => 1]);
        $f = $this->sell([$serum->product_id => 1], ['type' => 'PWD', 'id_number' => 'PWD-9', 'customer_name' => 'Juan Cruz']);

        $tonerItem = SaleItem::where('sale_id', $b->sale_id)->where('product_name', 'Test Toner')->firstOrFail();
        $sales->voidItem($this->owner, $tonerItem, 'Customer changed mind');

        Carbon::setTestNow('2030-01-16 09:00:00'); // Wednesday
        $sales->void($this->owner, $c, 'Wrong items entered');
        $sales->void($this->owner, $f, 'Duplicate sale');

        return compact('a', 'b', 'c', 'd', 'e', 'f');
    }

    // Render a PDF view as HTML (the PDF itself is compressed, so its text cannot be searched).
    private function html(string $report, array $data): string
    {
        return view('reports.pdf.'.$report, $data + [
            'title' => ReportService::TITLES[$report],
            'periodText' => 'Test period',
            'generatedAt' => now(),
            'generatedBy' => $this->owner->username,
        ])->render();
    }

    private function exportRows(): int
    {
        return AuditLog::where('user_id', $this->owner->user_id)->where('action_type', 'EXPORT')->count();
    }

    // ---------- totals exclude voids ----------

    public function test_sales_records_totals_count_only_paid_sales_and_sold_items(): void
    {
        ['b' => $b, 'c' => $c] = $this->makeTuesdayAndWednesday();

        $data = app(ReportService::class)->salesRecords(Period::fromInput(['period' => 'yesterday']));

        $this->assertSame(4, $data['totals']['paid_count']);
        $this->assertSame(2, $data['totals']['cancelled_count']);
        $this->assertSame(5, $data['totals']['items_sold']);            // the voided Toner x2 is not counted
        $this->assertEquals(600.00, $data['totals']['gross']);
        $this->assertEquals(40.00, $data['totals']['discount']);
        $this->assertEquals(560.00, $data['totals']['net']);
        // Refunded = money given back ON Tuesday (by the day of the void): only the Toner item. C and F were voided Wednesday.
        $this->assertEquals(['items' => 100.00, 'cancelled' => 0.00, 'total' => 100.00, 'item_count' => 1, 'sale_count' => 0], $data['refund']);
        // Discounts by type (PAID only: the voided PWD sale is not counted).
        $this->assertEquals(20.00, $data['discounts']['Senior']['amount']);
        $this->assertEquals(0.00, $data['discounts']['PWD']['amount']);
        $this->assertEquals(20.00, $data['discounts']['Near-expiry']['amount']);

        // One day, 6 sales listed (voided ones too) and the day subtotal is PAID only.
        $this->assertCount(1, $data['days']);
        $this->assertCount(6, $data['days'][0]['rows']);
        $this->assertEquals(560.00, $data['days'][0]['total']);

        // The voided sale and the voided item are LISTED but not in the totals.
        $html = $this->html('sales', $data);
        $this->assertStringContainsString($c->receiptNumber(), $html);
        $this->assertStringContainsString('VOIDED', $html);
        $this->assertStringContainsString('Voided item (not counted): Test Toner x2', $html);
        $this->assertStringContainsString('Senior · ID SC-123', $html);
        $this->assertStringContainsString('Near-expiry', $html);
        $this->assertMatchesRegularExpression('/TOTAL SALES \(PAID ONLY\)<\/td>\s*<td class="num">₱560\.00/', $html);
        $this->assertStringContainsString($b->receiptNumber(), $html);

        // Discounts are negative amounts everywhere; "no discount" is ₱0.00 (never "-₱0.00").
        $this->assertStringContainsString('<td class="num">-₱40.00</td>', $html);  // Total discounts
        $this->assertStringContainsString('<td class="num">-₱20.00</td>', $html);  // Discount: Senior
        $this->assertStringNotContainsString('-₱0.00', $html);
        // Refunded is an info line UNDER the total (already not counted), not a line above it.
        $this->assertMatchesRegularExpression('/TOTAL SALES \(PAID ONLY\).*?<tr class="info"><td>Refunded \(already not counted\)<br>items ₱100\.00 · cancelled ₱0\.00<\/td><td class="num">₱100\.00/s', $html);
        $this->assertStringNotContainsString('Refunded (voided items)', $html);
        // The Totals table is never split over two pages.
        $this->assertStringContainsString('<table class="report keep"', $html);
    }

    public function test_sales_summary_has_top_products_per_day_discounts_and_refunds(): void
    {
        $this->makeTuesdayAndWednesday();

        $data = app(ReportService::class)->salesSummary(Period::fromInput(['period' => 'yesterday']));

        $this->assertEquals(560.00, $data['totals']['net']);
        // Serum: A x2 + B x1 + D x1 = 4 (C and F were voided). Cream x1. The voided Toner is not there.
        $this->assertSame('Test Serum', $data['topProducts'][0]['name']);
        $this->assertSame(4, $data['topProducts'][0]['quantity']);
        $this->assertSame(['Test Serum', 'Test Cream'], $data['topProducts']->pluck('name')->all());
        $this->assertCount(1, $data['perDay']);
        $this->assertSame(4, $data['perDay'][0]['paid_count']);
        $this->assertEquals(40.00, $data['discounts']['Total']['amount']);
        // Refunds given ON Tuesday (by the day of the void): only the Toner item. The two whole sales were voided Wednesday.
        $this->assertSame(1, $data['refunds']['item_count']);
        $this->assertEquals(100.00, $data['refunds']['item_amount']);
        $this->assertSame(0, $data['refunds']['sale_count']);
        $this->assertEquals(0.00, $data['refunds']['sale_amount']);
        $this->assertEquals(100.00, $data['refunds']['total']);

        $html = $this->html('summary', $data);
        $this->assertStringContainsString('Top 5 products', $html);
        $this->assertStringContainsString('by the day of the void', $html);

        // Wednesday (today): the two whole-sale voids, 300.00 + 80.00, even though the sales were made on Tuesday.
        $today = app(ReportService::class)->salesSummary(Period::fromInput(['period' => 'today']))['refunds'];
        $this->assertSame(2, $today['sale_count']);
        $this->assertEquals(380.00, $today['sale_amount']);
        $this->assertEquals(380.00, $today['total']);
        $this->assertStringContainsString('₱380.00', $this->html('summary', app(ReportService::class)->salesSummary(Period::fromInput(['period' => 'today']))));
        // Discounts are negative amounts: the "Discounts given" box, the per-type rows and TOTAL DISCOUNTS.
        $this->assertStringContainsString('<div class="box-label">Discounts given</div><div class="box-value">-₱40.00</div>', $html);
        $this->assertMatchesRegularExpression('/TOTAL DISCOUNTS<\/td>\s*<td class="num">\d+<\/td>\s*<td class="num">-₱40\.00/', $html);
        $this->assertStringNotContainsString('-₱0.00', $html);
        // Short tables first and kept whole; then Sales per day in compact rows, kept on one page (up to 31 days).
        $this->assertSame(4, substr_count($html, '<table class="report compact keep">')); // Top 5, Discounts, Refunds, Sales per day
        $this->assertStringContainsString('<table class="report compact keep">', substr($html, strpos($html, 'Sales per day')));
        $this->assertTrue(strpos($html, 'Refunds</h2>') < strpos($html, 'Sales per day</h2>'));
    }

    public function test_senior_pwd_report_lists_each_sale_and_totals_per_type_without_voided_ones(): void
    {
        $this->makeTuesdayAndWednesday();

        $data = app(ReportService::class)->seniorPwd(Period::fromInput(['period' => 'yesterday']));

        $this->assertCount(2, $data['rows']); // D (Senior) and F (PWD, voided)
        $senior = $data['rows']->firstWhere('type', 'Senior');
        $this->assertSame(['Lola Rosa', 'SC-123'], [$senior['customer'], $senior['id_number']]);
        $this->assertEquals([100.00, 20.00, 80.00], [$senior['gross'], $senior['discount'], $senior['net']]);

        $this->assertSame(1, $data['totals']['Senior']['count']);
        $this->assertSame(0, $data['totals']['PWD']['count']);      // the PWD sale was voided: listed, not counted
        $this->assertEquals(20.00, $data['grand']['discount']);
        $this->assertSame(1, $data['voidedCount']);

        $html = $this->html('discounts', $data);
        $this->assertStringContainsString('Juan Cruz', $html);
        $this->assertStringContainsString('PWD-9', $html);
    }

    public function test_void_report_uses_the_day_of_the_void(): void
    {
        ['b' => $b, 'c' => $c, 'f' => $f] = $this->makeTuesdayAndWednesday();
        $reports = app(ReportService::class);

        // Tuesday: only the Toner item was voided that day.
        $tuesday = $reports->voids(Period::fromInput(['period' => 'yesterday']));
        $this->assertCount(1, $tuesday['rows']);
        $this->assertSame([$b->receiptNumber(), 'Item', 'Test Toner', 2], [
            $tuesday['rows'][0]['receipt'], $tuesday['rows'][0]['what'], $tuesday['rows'][0]['product'], $tuesday['rows'][0]['quantity'],
        ]);
        $this->assertEquals(100.00, $tuesday['totals']['amount']);
        $this->assertSame('Customer changed mind', $tuesday['rows'][0]['reason']);
        $this->assertSame($this->owner->username, $tuesday['rows'][0]['voided_by']);

        // Wednesday: the two whole sales made on Tuesday but voided on Wednesday.
        $wednesday = $reports->voids(Period::fromInput(['period' => 'today']));
        $this->assertSame([$c->receiptNumber(), $f->receiptNumber()], $wednesday['rows']->pluck('receipt')->all());
        $this->assertSame(['Whole sale', 'Whole sale'], $wednesday['rows']->pluck('what')->all());
        $this->assertSame(2, $wednesday['totals']['sale_count']);
        $this->assertEquals(380.00, $wednesday['totals']['amount']);

        $html = $this->html('voids', $wednesday);
        $this->assertStringContainsString('Wrong items entered', $html);
        $this->assertStringContainsString('01/16/2030 09:00 AM', $html);
    }

    public function test_inventory_list_has_status_per_batch_and_totals_per_status(): void
    {
        $this->makeProduct('Test Expired Toner', 50, [[-5, 4, 1]]); // expired 5 days ago, 4 left
        $this->makeProduct('Test Low Serum', 100, [[200, 1, 5]]);   // 1 left, reorder at 5

        $data = app(ReportService::class)->inventory();

        $this->assertSame('EXPIRED', $data['rows']->firstWhere('product', 'Test Expired Toner')['status']);
        $this->assertSame('LOW STOCK', $data['rows']->firstWhere('product', 'Test Low Serum')['status']);
        $this->assertSame(['OKAY', 'LOW STOCK', 'NEAR EXPIRY', 'EXPIRED', 'OUT OF STOCK'], $data['totals']->keys()->all());
        $this->assertGreaterThanOrEqual(1, $data['totals']['EXPIRED']['batches']);
        $this->assertSame($data['rows']->count(), $data['grand']['batches']);

        // No period for the stock: the header label says "As of" instead of "Period".
        $html = $this->html('inventory', $data + ['periodText' => '01/15/2030 10:00 AM']);
        $this->assertStringContainsString('<div class="period-label">As of</div>', $html);
        $this->assertStringNotContainsString('<div class="period-label">Period</div>', $html);
        $this->assertStringContainsString('<div class="period-label">Period</div>', $this->html('summary', app(ReportService::class)->salesSummary(Period::fromInput([]))));
    }

    // ---------- downloads, owner only, audit row ----------

    public function test_owner_downloads_every_report_as_a_locked_pdf_and_each_download_is_audited(): void
    {
        $this->makeTuesdayAndWednesday();
        $this->actingAs($this->owner);

        $names = [
            'sales' => 'JeanRose_SalesRecords_2030-01-15_to_2030-01-15.pdf',
            'summary' => 'JeanRose_SalesSummary_2030-01-15_to_2030-01-15.pdf',
            'discounts' => 'JeanRose_SeniorPWD_2030-01-15_to_2030-01-15.pdf',
            'voids' => 'JeanRose_Voids_2030-01-15_to_2030-01-15.pdf',
            'inventory' => 'JeanRose_Inventory_2030-01-16.pdf',
            'audit' => 'JeanRose_AuditLog_2030-01-15_to_2030-01-15.pdf',
        ];

        foreach ($names as $report => $fileName) {
            $before = $this->exportRows();

            $response = $this->get(route('reports.download', ['report' => $report, 'period' => 'yesterday']));

            $response->assertOk()->assertDownload($fileName);
            $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF', $response->getContent());
            $this->assertStringContainsString('/Encrypt', $response->getContent()); // print and copy only, no editing
            $this->assertSame($before + 1, $this->exportRows(), "{$report}: one EXPORT row per download");
        }

        $rows = AuditLog::where('user_id', $this->owner->user_id)->where('action_type', 'EXPORT')
            ->orderBy('audit_log_id')->get(['module', 'details']);
        $this->assertSame([
            ['SALES', 'Sales Records PDF 2030-01-15 to 2030-01-15'],
            ['SALES', 'Sales Summary PDF 2030-01-15 to 2030-01-15'],
            ['SALES', 'Senior/PWD Discount Report PDF 2030-01-15 to 2030-01-15'],
            ['SALES', 'Void Report PDF 2030-01-15 to 2030-01-15'],
            ['INVENTORY', 'Inventory List PDF 2030-01-16'],
            ['SALES', 'Audit Log PDF 2030-01-15 to 2030-01-15'],
        ], $rows->map(fn ($row) => [$row->module, $row->details])->all());
    }

    public function test_sales_records_pdf_uses_the_page_filters(): void
    {
        $this->makeTuesdayAndWednesday();
        $this->actingAs($this->owner);

        $this->get(route('reports.download', ['report' => 'sales', 'period' => 'yesterday', 'discount' => 'SENIOR']))
            ->assertOk();

        $this->assertSame(
            'Sales Records PDF 2030-01-15 to 2030-01-15 (Discount: Senior)',
            AuditLog::where('user_id', $this->owner->user_id)->where('action_type', 'EXPORT')->value('details'),
        );

        $data = app(ReportService::class)->salesRecords(Period::fromInput(['period' => 'yesterday']), ['discount' => 'SENIOR']);
        $this->assertSame(1, $data['totals']['paid_count']);
        $this->assertSame('Discount: Senior', $data['filterText']);
    }

    public function test_cashier_gets_403_and_guest_goes_to_login(): void
    {
        $this->actingAs($this->cashier);
        $this->get('/reports')->assertForbidden();
        foreach (self::REPORTS as $report) {
            $this->get(route('reports.download', ['report' => $report]))->assertForbidden();
        }
        $this->assertSame(0, AuditLog::where('user_id', $this->cashier->user_id)->where('action_type', 'EXPORT')->count());

        auth()->logout();
        $this->get(route('reports.download', ['report' => 'sales']))->assertRedirect(route('login'));
        $this->get('/reports')->assertRedirect(route('login'));
    }

    public function test_unknown_report_is_404(): void
    {
        $this->actingAs($this->owner)->get('/reports/payroll/pdf')->assertNotFound();
    }

    public function test_bad_periods_are_refused_without_an_audit_row(): void
    {
        $this->actingAs($this->owner)->from('/reports');

        $url = fn (array $query) => route('reports.download', ['report' => 'summary'] + $query);

        $this->get($url(['period' => 'custom']))->assertRedirect('/reports')
            ->assertSessionHasErrors(['from', 'to'], null, 'pdf');
        $this->get($url(['period' => 'custom', 'from' => '2030-01-10', 'to' => '2030-01-05']))
            ->assertSessionHasErrors(['to' => "The To date can't be before the From date."], null, 'pdf');
        $this->get($url(['period' => 'custom', 'from' => '2030-01-10', 'to' => '2030-01-20']))
            ->assertSessionHasErrors(['to' => "Dates can't be in the future."], null, 'pdf');
        $this->get($url(['period' => 'custom', 'from' => '2028-01-01', 'to' => '2030-01-15']))
            ->assertSessionHasErrors(['to' => 'Choose a range of 366 days or less.'], null, 'pdf');
        $this->get($url(['period' => 'decade']))->assertSessionHasErrors('period', null, 'pdf');

        $this->assertSame(0, $this->exportRows());
    }

    // ---------- the Reports page ----------

    public function test_reports_page_has_period_buttons_and_six_download_buttons(): void
    {
        $response = $this->actingAs($this->owner)->get('/reports?period=week')->assertOk()
            ->assertSee('This week · Jan 14 – Jan 15, 2030')
            ->assertSee('Custom range')
            ->assertSee('Every download is saved in the audit log.');

        foreach (ReportService::TITLES as $report => $title) {
            $query = $report === 'inventory' ? ['report' => $report] : ['report' => $report, 'period' => 'week'];
            $response->assertSee($title)->assertSee('href="'.e(route('reports.download', $query)).'"', false);
        }

        // The header has a Reports tab (owner only).
        $response->assertSee('href="'.url('/reports').'"', false);
    }

    public function test_reports_page_can_highlight_one_report(): void
    {
        // No ?report: no card is highlighted. An unknown report is refused.
        $this->actingAs($this->owner)->get('/reports')->assertOk()->assertDontSee('is-selected');
        $this->get('/reports?report=payroll')->assertSessionHasErrors('report');

        $this->get('/reports?period=today&report=voids')->assertOk()
            ->assertSee('class="jr-report-card is-selected" id="report-voids" aria-current="true"', false)
            ->assertDontSee('class="jr-report-card is-selected" id="report-sales"', false);
    }
}
