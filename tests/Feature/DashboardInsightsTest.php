<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\UserAccount;
use App\Services\InventoryService;
use App\Services\ReportService;
use App\Services\StockStatusService;
use App\Support\Period;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\CreatesPosData;
use Tests\TestCase;

// Dashboard "Insights" (owner only, read only): Reorder soon and Slow movers from the last 30 days.
// "Today" is fixed in 2035, so no other row of the test database falls in the 30-day window.
// Sales are made directly at fixed dates. DatabaseTransactions rolls everything back after each test.
class DashboardInsightsTest extends TestCase
{
    use CreatesPosData;
    use DatabaseTransactions;

    private UserAccount $owner;
    private UserAccount $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2035-06-15 10:00:00'));
        $this->owner = $this->makeUser('OWNER');
        $this->cashier = $this->makeUser('CASHIER');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(); // undo the fixed "now"
        parent::tearDown();
    }

    // ---------- helpers ----------

    // One sale of $quantity pieces of the product's first batch, $daysAgo days before today at 09:00.
    private function saleOf(Product $product, int $quantity, int $daysAgo, string $saleStatus = 'PAID', string $itemStatus = 'SOLD'): void
    {
        $amount = $quantity * (float) $product->unit_price;
        $sale = Sale::create([
            'user_id' => $this->cashier->user_id,
            'sale_datetime' => Carbon::today()->subDays($daysAgo)->setTime(9, 0),
            'subtotal' => $amount,
            'total_amount' => $amount,
            'sale_status' => $saleStatus,
        ]);
        SaleItem::create([
            'sale_id' => $sale->sale_id,
            'batch_id' => $product->batches()->first()->batch_id,
            'quantity' => $quantity,
            'unit_price' => $product->unit_price,
            'line_amount' => $amount,
            'item_status' => $itemStatus,
        ]);
    }

    private function insights(): array
    {
        return app(InventoryService::class)->insights(Carbon::today());
    }

    // The line of one product in a list, or null when the product is not in it.
    private function lineOf(array $insights, string $list, Product $product): ?array
    {
        return $insights[$list]->firstWhere('product_id', $product->product_id);
    }

    // ---------- Reorder soon ----------

    public function test_days_left_is_stock_divided_by_the_average_sold_per_day(): void
    {
        $vitamins = $this->makeProduct('Vitamins', 90, [[300, 2, 5]]);    // 2 in stock
        $toner = $this->makeProduct('Toner', 100, [[300, 1, 5]]);        // 1 in stock
        $lotion = $this->makeProduct('Lotion', 80, [[300, 100, 5]]);     // plenty of stock
        $soap = $this->makeProduct('Soap', 50, [[300, 0, 5]]);           // out of stock

        $this->saleOf($vitamins, 20, 5);  // 20 in 30 days = 0.67 a day -> 2 / 0.67 = 3 days
        $this->saleOf($toner, 60, 2);     // 2 a day -> half a day
        $this->saleOf($lotion, 20, 5);    // 100 / 0.67 = 150 days: not soon
        $this->saleOf($soap, 10, 1);      // out of stock: already in the alerts

        $insights = $this->insights();

        $this->assertTrue($insights['has_sales']);
        $this->assertSame('Vitamins: about 3 days left (2 in stock)', $this->lineOf($insights, 'reorder', $vitamins)['text']);
        $this->assertEqualsWithDelta(3.0, $this->lineOf($insights, 'reorder', $vitamins)['days_left'], 0.001);
        $this->assertSame('Toner: less than 1 day left (1 in stock)', $this->lineOf($insights, 'reorder', $toner)['text']);
        $this->assertNull($this->lineOf($insights, 'reorder', $lotion));
        $this->assertNull($this->lineOf($insights, 'reorder', $soap));
        $this->assertNull($this->lineOf($insights, 'slow', $soap));

        // Fewest days first.
        $this->assertSame([$toner->product_id, $vitamins->product_id], $insights['reorder']->pluck('product_id')->all());
    }

    public function test_voided_items_cancelled_sales_and_old_sales_are_not_counted(): void
    {
        $vitamins = $this->makeProduct('Vitamins', 90, [[300, 2, 5]]);

        $this->saleOf($vitamins, 20, 5);                          // counted
        $this->saleOf($vitamins, 100, 3, 'PAID', 'VOIDED');       // voided item
        $this->saleOf($vitamins, 100, 3, 'CANCELLED', 'SOLD');    // whole sale voided
        $this->saleOf($vitamins, 100, 30);                        // 30 days ago: outside the window

        // Same as with the one counted sale only: 2 / (20 / 30) = 3 days.
        $this->assertSame('Vitamins: about 3 days left (2 in stock)', $this->lineOf($this->insights(), 'reorder', $vitamins)['text']);
    }

    // ---------- Slow movers ----------

    public function test_slow_movers_are_products_in_stock_with_no_sales_in_30_days(): void
    {
        $serum = $this->makeProduct('Serum', 120, [[300, 9, 2]]);           // in stock, never sold
        $expired = $this->makeProduct('Old Cream', 60, [[-5, 9, 2]]);       // only expired stock
        $selling = $this->makeProduct('Shampoo', 110, [[300, 50, 2]]);      // sold this month
        $soldLongAgo = $this->makeProduct('Conditioner', 115, [[300, 7, 2]]);

        $this->saleOf($selling, 1, 2);
        $this->saleOf($soldLongAgo, 5, 40); // the last sale is older than 30 days: slow mover

        $insights = $this->insights();

        $this->assertSame('Serum: 9 in stock, no sales in 30 days', $this->lineOf($insights, 'slow', $serum)['text']);
        $this->assertSame('Conditioner: 7 in stock, no sales in 30 days', $this->lineOf($insights, 'slow', $soldLongAgo)['text']);
        $this->assertNull($this->lineOf($insights, 'slow', $expired));   // expired stock cannot be sold
        $this->assertNull($this->lineOf($insights, 'slow', $selling));
        $this->assertNull($this->lineOf($insights, 'reorder', $selling)); // 50 pieces last for years
    }

    // ---------- No sales history ----------

    public function test_no_sales_in_30_days_shows_not_enough_sales(): void
    {
        $serum = $this->makeProduct('Serum', 120, [[300, 9, 2]]);
        $this->saleOf($serum, 3, 31);                       // too old
        $this->saleOf($serum, 3, 2, 'PAID', 'VOIDED');      // voided: not a sale

        $insights = $this->insights();
        $this->assertFalse($insights['has_sales']);
        $this->assertCount(0, $insights['reorder']);
        $this->assertCount(0, $insights['slow']);

        $this->actingAs($this->owner)->get('/dashboard')
            ->assertOk()
            ->assertSee('Not enough sales yet to estimate.')
            ->assertDontSee('id="dashReorder"', false)
            ->assertDontSee('id="dashSlow"', false)
            ->assertSee('No sales this month yet.') // Top sellers is still shown, with its own empty text
            ->assertSee('View all in Inventory');
    }

    // ---------- Top sellers this month ----------

    public function test_top_sellers_this_month_are_the_top_3_by_pieces_sold_like_the_sales_summary(): void
    {
        // Today is 06/15/2035, so "this month" is June 1 to 15.
        $serum = $this->makeProduct('Serum', 100, [[300, 50, 2]]);
        $toner = $this->makeProduct('Toner', 100, [[300, 50, 2]]);
        $cream = $this->makeProduct('Cream', 100, [[300, 50, 2]]);
        $soap = $this->makeProduct('Soap', 100, [[300, 50, 2]]);

        $this->saleOf($serum, 3, 1);
        $this->saleOf($serum, 2, 10);                            // Serum: 5 this month
        $this->saleOf($toner, 4, 3);                             // Toner: 4
        $this->saleOf($cream, 2, 0);                             // Cream: 2
        $this->saleOf($soap, 1, 5);                              // Soap: 1 (4th, not shown)
        $this->saleOf($soap, 50, 2, 'PAID', 'VOIDED');           // voided item: not counted
        $this->saleOf($cream, 50, 2, 'CANCELLED', 'SOLD');       // voided sale: not counted
        $this->saleOf($soap, 50, 20);                            // May 26: last month

        $response = $this->actingAs($this->owner)->get('/dashboard')->assertOk();

        // Top 3 by pieces sold, the same list as the Sales Summary PDF's Top 5 for this month.
        $top = $response->viewData('topSellers');
        $this->assertSame([$serum->product_id, $toner->product_id, $cream->product_id], $top->pluck('product_id')->all());
        $this->assertSame([5, 4, 2], $top->pluck('quantity')->all());
        $summary = app(ReportService::class)->salesSummary(Period::fromInput(['period' => 'month']));
        $this->assertSame($summary['topProducts']->take(3)->pluck('name')->all(), $top->pluck('name')->all());

        // Same clickable line style as the other lists, with a link to the product in Inventory.
        $html = $response->getContent();
        $topBlock = substr($html, strpos($html, 'id="dashTop"'));
        $this->assertStringContainsString('Top sellers this month', $topBlock);
        $this->assertMatchesRegularExpression(
            '#href="'.preg_quote(e(route('inventory.index', ['q' => $serum->product_number])), '#').'" class="jr-dash-insight-line">\s*'
            .'<span class="jr-dash-insight-text">1\. Serum: 5 sold · ₱500\.00</span>\s*'
            .'<span class="jr-dash-insight-arrow" aria-hidden="true">›</span>#u',
            $topBlock,
        );
        $this->assertSame(3, substr_count(strstr($topBlock, 'View all in Inventory', true), 'class="jr-dash-insight-line"'));
        $this->assertStringNotContainsString('Soap:', strstr($topBlock, 'View all in Inventory', true));
    }

    // ---------- The Dashboard page ----------

    public function test_dashboard_shows_the_box_under_the_alerts_with_at_most_5_lines_and_links(): void
    {
        // 6 products that run out today: only 5 lines are shown, then "and 1 more".
        $products = collect(range(1, 6))->map(function (int $i) {
            $product = $this->makeProduct("Fast Seller {$i}", 100, [[300, 1, 5]]);
            $this->saleOf($product, 60, 1);

            return $product;
        });

        $html = $this->actingAs($this->owner)->get('/dashboard')
            ->assertOk()
            ->assertSeeInOrder(['Open alerts', 'Insights', 'Reorder soon', 'Slow movers', 'View all in Inventory', 'Latest sales'])
            ->assertSee('href="'.e(route('inventory.index')).'"', false)
            ->assertSee('and 1 more')
            ->getContent();

        // Count the lines inside the Reorder soon list only.
        $reorderBlock = substr($html, strpos($html, 'id="dashReorder"'), strpos($html, 'id="dashSlow"') - strpos($html, 'id="dashReorder"'));
        $this->assertSame(5, substr_count($reorderBlock, 'class="jr-dash-insight-line"'));

        // Each line opens Inventory searched to that product, and shows its text and the › arrow.
        $first = $products->first();
        $this->assertMatchesRegularExpression(
            '#href="'.preg_quote(e(route('inventory.index', ['q' => $first->product_number])), '#').'" class="jr-dash-insight-line">\s*'
            .'<span class="jr-dash-insight-text">Fast Seller 1: less than 1 day left \(1 in stock\)</span>\s*'
            .'<span class="jr-dash-insight-arrow" aria-hidden="true">›</span>#',
            $reorderBlock,
        );
    }

    public function test_slow_movers_that_are_also_low_stock_get_a_low_stock_tag(): void
    {
        $vitamins = $this->makeProduct('Vitamins', 90, [[300, 2, 5]]);    // 2 left, reorder at 5: LOW STOCK
        $serum = $this->makeProduct('Serum', 120, [[300, 9, 2]]);         // plenty: OKAY
        $shampoo = $this->makeProduct('Shampoo', 110, [[300, 50, 2]]);
        $this->saleOf($shampoo, 1, 2); // some sales, so the lists are shown

        // Give the batches their real status (makeProduct leaves the default OKAY).
        foreach ([$vitamins, $serum] as $product) {
            app(StockStatusService::class)->refresh($product->batches()->first()->inventory);
        }

        $insights = $this->insights();
        $this->assertTrue($this->lineOf($insights, 'slow', $vitamins)['low_stock']);
        $this->assertFalse($this->lineOf($insights, 'slow', $serum)['low_stock']);

        $html = $this->actingAs($this->owner)->get('/dashboard')->assertOk()->getContent();
        $slowBlock = substr($html, strpos($html, 'id="dashSlow"'));
        $this->assertMatchesRegularExpression(
            '#Vitamins: 2 in stock, no sales in 30 days</span>\s*<span class="jr-badge-low jr-dash-insight-tag">Low stock</span>#',
            $slowBlock,
        );
        $this->assertDoesNotMatchRegularExpression(
            '#Serum: 9 in stock, no sales in 30 days</span>\s*<span class="jr-badge-low#',
            $slowBlock,
        );
    }

    public function test_cashier_cannot_see_the_insights(): void
    {
        $this->actingAs($this->cashier)->get('/dashboard')->assertForbidden();
    }
}
