<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\UserAccount;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\CreatesPosData;
use Tests\TestCase;

// Live search (public/js/live-search.js) on Sales Records, Inventory and Audit Log.
// The script asks for the page with the header "X-Requested-With: XMLHttpRequest"; the controller then sends
// only the parts that change (Controller::pageOrLive, <page>/_live.blade.php). These tests ask the same way.
// Sales and audit rows use dates in 2030 so they never mix with other rows in the test database.
// DatabaseTransactions rolls everything back after each test.
class LiveSearchTest extends TestCase
{
    use CreatesPosData;
    use DatabaseTransactions;

    private UserAccount $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->makeUser('OWNER');
        $this->actingAs($this->owner);
    }

    // ---------- helpers ----------

    // GET with the same headers as the live search script (only the parts that change come back).
    // flushHeaders(): the next normal get() in the same test is a full page again.
    private function live(string $url): TestResponse
    {
        $response = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => '*/*'])->get($url);
        $this->flushHeaders();

        return $response;
    }

    // One PAID (or CANCELLED) sale of one item, made directly with a fixed date.
    private function makeSale(string $datetime, Product $product, string $status = 'PAID'): Sale
    {
        $sale = Sale::create([
            'user_id' => $this->owner->user_id,
            'sale_datetime' => $datetime,
            'subtotal' => 100,
            'total_amount' => 100,
            'discount_percent' => 0,
            'sale_status' => $status,
            'cash_received' => 100,
            'change_amount' => 0,
            'void_reason' => $status === 'CANCELLED' ? 'test void' : null,
            'voided_at' => $status === 'CANCELLED' ? $datetime : null,
            'voided_by' => $status === 'CANCELLED' ? $this->owner->user_id : null,
        ]);

        SaleItem::create([
            'sale_id' => $sale->sale_id,
            'batch_id' => $product->batches()->first()->batch_id,
            'quantity' => 1,
            'unit_price' => 100,
            'line_amount' => 100,
            'discount_percent' => 0,
        ]);

        return $sale;
    }

    private function auditRow(string $createdAt, string $action, string $ref): AuditLog
    {
        return AuditLog::create([
            'user_id' => $this->owner->user_id,
            'action_type' => $action,
            'module' => $action === 'INVENTORY_UPDATE' ? 'INVENTORY' : 'SALES',
            'transaction_reference' => $ref,
            'details' => 'live search test',
            'created_at' => $createdAt,
        ]);
    }

    // The href of the link with this id in the HTML (the &amp; turned back into &).
    private function hrefOf(string $html, string $id): string
    {
        $this->assertMatchesRegularExpression('/<a href="([^"]+)"[^>]*id="'.$id.'"/s', $html, "Link #{$id} not found");
        preg_match('/<a href="([^"]+)"[^>]*id="'.$id.'"/s', $html, $match);

        return html_entity_decode($match[1]);
    }

    // ---------- Sales Records ----------

    public function test_sales_live_answer_has_only_the_parts_and_the_matching_sale(): void
    {
        $product = $this->makeProduct('Live Serum', 100, [[200, 50, 2]]);
        $wanted = $this->makeSale('2030-01-15 09:00:00', $product);
        $other = $this->makeSale('2030-01-15 10:00:00', $product);

        $response = $this->live('/sales?date=2030-01-15&q='.$wanted->receiptNumber())->assertOk();

        // Only the parts: no layout, never kept by the browser.
        $this->assertStringNotContainsString('<html', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertSee('id="salesResults"', false)
            ->assertSee('id="salesCards"', false)
            ->assertSee('id="salesHead"', false)
            ->assertSee($wanted->receiptNumber())
            ->assertDontSee($other->receiptNumber());
    }

    public function test_sales_live_answer_shows_the_empty_state(): void
    {
        $product = $this->makeProduct('Live Serum', 100, [[200, 50, 2]]);
        $this->makeSale('2030-01-15 09:00:00', $product);

        $this->live('/sales?date=2030-01-15&status=CANCELLED')
            ->assertOk()
            ->assertSee('No sale in this period matches these filters.')
            ->assertDontSee('jr-sales-table', false);
    }

    public function test_sales_page_links_keep_the_filters_and_a_new_search_starts_at_page_one(): void
    {
        $product = $this->makeProduct('Live Serum', 100, [[200, 50, 2]]);
        for ($i = 0; $i < 25; $i++) {
            $this->makeSale('2030-01-15 '.sprintf('%02d', 8 + intdiv($i, 4)).':'.sprintf('%02d', ($i % 4) * 10).':00', $product);
        }

        // Page 2 of 25 PAID sales (20 per page) = 5 sales; the page links keep the period and the filter.
        $response = $this->live('/sales?date=2030-01-15&status=PAID&page=2')->assertOk();
        $sales = $response->viewData('sales');
        $this->assertSame(2, $sales->currentPage());
        $this->assertCount(5, $sales->items());
        $this->assertStringContainsString('status=PAID', html_entity_decode($response->getContent()));
        $this->assertStringContainsString('date=2030-01-15', html_entity_decode($response->getContent()));

        // The filter form has no "page" field, so the next search (which sends the form) is page 1 again.
        $page = $this->get('/sales?date=2030-01-15&status=PAID&page=2')->assertOk()->getContent();
        preg_match('/<form[^>]*id="salesFilters".*?<\/form>/s', $page, $form);
        $this->assertNotEmpty($form);
        $this->assertStringNotContainsString('name="page"', $form[0]);

        // And the same search without page = page 1.
        $this->assertSame(1, $this->live('/sales?date=2030-01-15&status=PAID')->viewData('sales')->currentPage());
    }

    public function test_sales_download_pdf_link_keeps_the_period_and_filters(): void
    {
        $product = $this->makeProduct('Live Serum', 100, [[200, 50, 2]]);
        $sale = $this->makeSale('2030-01-15 09:00:00', $product);

        $html = $this->live('/sales?date=2030-01-15&q='.$sale->receiptNumber().'&status=PAID&cashier='.$this->owner->user_id)
            ->assertOk()->getContent();

        $href = $this->hrefOf($html, 'salesPdf');
        $this->assertStringContainsString('/reports/sales/pdf', $href);
        foreach (['date=2030-01-15', 'q='.$sale->receiptNumber(), 'status=PAID', 'cashier='.$this->owner->user_id] as $part) {
            $this->assertStringContainsString($part, $href);
        }
    }

    public function test_sales_refused_period_answers_422_json(): void
    {
        $this->live('/sales?period=custom&from=2999-01-01&to=2999-01-02')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from']);
    }

    // ---------- Audit Log ----------

    public function test_audit_live_answer_filters_rows_and_pdf_link_keeps_filters(): void
    {
        $sale = $this->auditRow('2030-03-10 09:00:00', 'SALE', 'LIVE-SALE-1');
        $void = $this->auditRow('2030-03-10 10:00:00', 'VOID', 'LIVE-VOID-1');

        $url = '/audit-log?from=2030-03-10&to=2030-03-10&user='.$this->owner->user_id.'&action=VOID';
        $response = $this->live($url)->assertOk()
            ->assertSee('id="auditResults"', false)
            ->assertSee($void->transaction_reference)
            ->assertDontSee($sale->transaction_reference);
        $this->assertStringNotContainsString('<html', $response->getContent());

        $href = $this->hrefOf($response->getContent(), 'auditPdf');
        foreach (['/reports/audit/pdf', 'from=2030-03-10', 'to=2030-03-10', 'user='.$this->owner->user_id, 'action=VOID'] as $part) {
            $this->assertStringContainsString($part, $href);
        }
    }

    public function test_audit_empty_state_and_to_before_from_answers_422(): void
    {
        $this->live('/audit-log?from=2030-03-11&to=2030-03-11&action=VOID&user='.$this->owner->user_id)
            ->assertOk()
            ->assertSee('No audit records for these filters.');

        $this->live('/audit-log?from=2030-03-12&to=2030-03-10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to']);
    }

    // ---------- Inventory ----------

    public function test_inventory_live_answer_has_only_matching_rows_and_pdf_link_with_search(): void
    {
        $tag = Str::lower(Str::random(6));
        $this->makeProduct("Glow {$tag}", 120, [[200, 10, 2]]);
        $this->makeProduct("Matte {$tag}", 80, [[300, 6, 2]]);

        $response = $this->live('/inventory?q=glow+'.$tag)->assertOk()
            ->assertSee('id="invResults"', false)
            ->assertSee('id="invCards"', false)
            ->assertSee("Glow {$tag}")
            ->assertDontSee("Matte {$tag}");
        $this->assertStringNotContainsString('<html', $response->getContent());

        $href = $this->hrefOf($response->getContent(), 'invPdf');
        $this->assertStringContainsString('/reports/inventory/pdf', $href);
        $this->assertStringContainsString('q=glow '.$tag, urldecode($href));

        // Nothing matches: the empty state.
        $this->live('/inventory?q=zz-no-such-product-'.$tag)->assertOk()->assertSee('No products found.');
    }

    public function test_inventory_pdf_follows_the_search(): void
    {
        $tag = Str::lower(Str::random(6));
        $glow = $this->makeProduct("Glow {$tag}", 120, [[200, 10, 2]]);
        $this->makeProduct("Matte {$tag}", 80, [[300, 6, 2]]);
        ProductBatch::where('product_id', $glow->product_id)->update(['batch_number' => "GB-{$tag}"]);

        // Same rule as the screen: product name, product number, batch number or supplier (case ignored).
        $data = app(ReportService::class)->inventory("glow {$tag}");
        $this->assertSame(["Glow {$tag}"], $data['rows']->pluck('product')->all());
        $this->assertSame(1, $data['grand']['batches']);
        $this->assertSame('Search: "glow '.$tag.'"', $data['filterText']);
        $this->assertSame(["Glow {$tag}"], app(ReportService::class)->inventory("gb-{$tag}")['rows']->pluck('product')->all());

        // The download writes the search in the EXPORT audit row.
        $this->get(route('reports.download', ['report' => 'inventory', 'q' => "glow {$tag}"]))->assertOk();
        $this->assertStringContainsString(
            '(Search: "glow '.$tag.'")',
            AuditLog::where('user_id', $this->owner->user_id)->where('action_type', 'EXPORT')->value('details'),
        );
    }

    // ---------- without JavaScript, and roles ----------

    public function test_full_pages_still_have_the_search_buttons_for_no_javascript(): void
    {
        $this->get('/sales')->assertOk()->assertSee('data-live-form', false)
            ->assertSeeInOrder(['data-live-submit', 'Search'], false);
        $this->get('/audit-log')->assertOk()->assertSeeInOrder(['data-live-submit', 'Apply'], false);
        $this->get('/inventory')->assertOk()->assertSee('data-live-form', false)->assertSee('id="invSearchClear"', false);
    }

    public function test_cashier_cannot_get_the_live_answers(): void
    {
        $this->actingAs($this->makeUser('CASHIER'));

        $this->live('/sales')->assertForbidden();
        $this->live('/inventory?q=a')->assertForbidden();
        $this->live('/audit-log')->assertForbidden();
    }
}
