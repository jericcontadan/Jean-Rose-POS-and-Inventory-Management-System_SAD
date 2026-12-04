<?php

namespace Tests\Feature;

use App\Models\AlertNotification;
use App\Models\AuditLog;
use App\Models\Inventory;
use App\Models\InventoryHistory;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Services\InventoryService;
use App\Services\StockStatusService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\Feature\Concerns\CreatesPosData;
use Tests\TestCase;

// Inventory screen (screen 9, Step 4): owner only, one row per batch, stored status, live search, read only.
// Every test makes its own products; DatabaseTransactions rolls them back afterwards.
class InventoryTest extends TestCase
{
    use CreatesPosData;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Fixed rules for the tests, whatever .env says.
        config(['pos.near_expiry_days' => 30]);

        $this->actingAs($this->makeUser('OWNER'));
    }

    // ---------- helpers ----------

    // Save the right stock_status on every batch of the product (what Pay Now / restock would do).
    private function refreshStatuses(Product $product): void
    {
        foreach ($product->batches()->with('inventory')->get() as $batch) {
            app(StockStatusService::class)->refresh($batch->inventory);
        }
    }

    // The table rows of one product, as sent to the view.
    private function rowsOf(Collection $rows, Product $product): Collection
    {
        return $rows->where('product_number', $product->product_number)->values();
    }

    // ---------- access ----------

    public function test_cashier_gets_403(): void
    {
        $this->actingAs($this->makeUser('CASHIER'));

        $this->get('/inventory')->assertForbidden();
    }

    public function test_guest_is_sent_to_login(): void
    {
        auth()->logout();

        $this->get('/inventory')->assertRedirect('/login');
    }

    // ---------- table ----------

    public function test_owner_sees_every_batch_with_its_status(): void
    {
        // Batches: [days until expiry, quantity on hand, reorder level]
        $serum = $this->makeProduct('Serum Inv', 120, [[200, 10, 2], [10, 5, 2]]); // OKAY + NEAR EXPIRY
        $lotion = $this->makeProduct('Lotion Inv', 80, [[300, 0, 2]]);              // OUT OF STOCK
        $vitamins = $this->makeProduct('Vitamins Inv', 90, [[300, 2, 5]]);          // LOW STOCK
        foreach ([$serum, $lotion, $vitamins] as $product) {
            $this->refreshStatuses($product);
        }

        $response = $this->get('/inventory')->assertOk();
        $rows = $response->viewData('rows');

        // One row per batch, earliest expiry first inside a product.
        $serumRows = $this->rowsOf($rows, $serum);
        $this->assertCount(2, $serumRows);
        $this->assertSame(['NEAR EXPIRY', 'OKAY'], $serumRows->pluck('status')->all());
        $this->assertSame(['OUT OF STOCK'], $this->rowsOf($rows, $lotion)->pluck('status')->all());
        $this->assertSame(['LOW STOCK'], $this->rowsOf($rows, $vitamins)->pluck('status')->all());

        // The page shows the batch numbers, the pills (OKAY shown as OK), price and supplier.
        $response->assertSee('Batch B0')
            ->assertSee('Batch B1')
            ->assertSee('NEAR EXPIRY')
            ->assertSee('OUT OF STOCK')
            ->assertSee('LOW STOCK')
            ->assertSee('<span class="jr-badge-ok jr-badge-table">OK</span>', false)
            ->assertDontSee('>OKAY<', false)
            ->assertSee('₱120.00')
            ->assertSee($serum->supplier->supplier_name);
    }

    public function test_expired_batch_shows_expired(): void
    {
        $old = $this->makeProduct('Old Cream Inv', 50, [[-3, 4, 1]]);
        $this->refreshStatuses($old);

        $response = $this->get('/inventory')->assertOk();

        $row = $this->rowsOf($response->viewData('rows'), $old)->first();
        $this->assertTrue($row['expired']);
        $response->assertSee('<span class="jr-inv-expired">Expired</span>', false)
            ->assertSee(Carbon::today()->subDays(3)->format('m/d/Y'));
    }

    public function test_status_comes_from_the_stored_value(): void
    {
        // Stored status is OKAY although the quantity is 0: the screen shows what is stored, it does not recalculate.
        $product = $this->makeProduct('Stored Inv', 60, [[300, 0, 2]]);

        $row = $this->rowsOf($this->get('/inventory')->viewData('rows'), $product)->first();

        $this->assertSame('OKAY', $row['status']);
    }

    // ---------- summary cards ----------

    public function test_summary_counts_and_first_item(): void
    {
        $expiry = Carbon::today()->addDays(13);
        $row = fn ($name, $qty, $reorder, $status) => [
            'product_name' => $name, 'quantity' => $qty, 'reorder_level' => $reorder,
            'status' => $status, 'expiry_date' => $expiry,
        ];
        $rows = collect([
            $row('Lotion', 0, 2, 'OUT OF STOCK'),
            $row('Makeup', 15, 2, 'OKAY'),
            $row('Serum', 10, 2, 'NEAR EXPIRY'),
            $row('Toner', 1, 3, 'LOW STOCK'),
            $row('Vitamins', 2, 5, 'LOW STOCK'),
        ]);

        $summary = app(InventoryService::class)->summary($rows);

        $this->assertSame(['count' => 2, 'first' => 'Toner · 1 left (reorder at 3)'], $summary['LOW STOCK']);
        $this->assertSame(['count' => 1, 'first' => 'Lotion · 0 left'], $summary['OUT OF STOCK']);
        $this->assertSame(['count' => 1, 'first' => 'Serum · expires '.$expiry->format('m/d/Y')], $summary['NEAR EXPIRY']);

        // No batch with that status: count 0 and "None".
        $empty = app(InventoryService::class)->summary(collect([$row('Makeup', 15, 2, 'OKAY')]));
        $this->assertSame(['count' => 0, 'first' => 'None'], $empty['LOW STOCK']);
    }

    // ---------- search ----------

    public function test_search_narrows_the_list(): void
    {
        $serum = $this->makeProduct('Serum Inv', 120, [[200, 10, 2]]);
        $lotion = $this->makeProduct('Lotion Inv', 80, [[300, 6, 2]]);
        ProductBatch::where('product_id', $lotion->product_id)->update(['batch_number' => 'LOT-QZX9']);

        // Returns which of the two products are in the list (the server sends only the matching rows).
        $matching = function (string $q) use ($serum, $lotion) {
            $rows = $this->get('/inventory?q='.urlencode($q))->assertOk()->viewData('rows');

            return [
                'serum' => $this->rowsOf($rows, $serum)->isNotEmpty(),
                'lotion' => $this->rowsOf($rows, $lotion)->isNotEmpty(),
            ];
        };

        $this->assertSame(['serum' => true, 'lotion' => false], $matching('serum inv'));                       // product name, case ignored
        $this->assertSame(['serum' => false, 'lotion' => true], $matching($lotion->product_number));           // product number
        $this->assertSame(['serum' => false, 'lotion' => true], $matching('lot-qzx9'));                        // batch number
        $this->assertSame(['serum' => true, 'lotion' => false], $matching($serum->supplier->supplier_name));   // supplier
        $this->assertSame(['serum' => true, 'lotion' => true], $matching(''));                                 // empty = all

        // Non-matching rows are not sent at all; the search text stays in the box.
        $this->get('/inventory?q=lot-qzx9')
            ->assertSee('value="lot-qzx9"', false)
            ->assertDontSee('Serum Inv');
    }

    public function test_search_with_no_match_shows_message(): void
    {
        $this->makeProduct('Serum Inv', 120, [[200, 10, 2]]);

        $response = $this->get('/inventory?q=zz-no-such-product-zz');

        $this->assertTrue($response->viewData('rows')->isEmpty());
        // The "No products found." row is sent visible (no hidden attribute).
        $this->assertMatchesRegularExpression('/<tr id="invNoRows"\s*>/', $response->getContent());
    }

    // ---------- read only ----------

    public function test_opening_the_page_writes_nothing(): void
    {
        $product = $this->makeProduct('Stored Inv', 60, [[300, 0, 2]]); // stored OKAY on purpose (see above)
        $before = [Inventory::count(), InventoryHistory::count(), AuditLog::count(), AlertNotification::count()];

        $this->get('/inventory')->assertOk();
        $this->get('/inventory?q=stored')->assertOk();

        $after = [Inventory::count(), InventoryHistory::count(), AuditLog::count(), AlertNotification::count()];
        $this->assertSame($before, $after);
        $this->assertSame('OKAY', $product->batches()->first()->inventory->stock_status); // not recalculated or saved
    }

    // ---------- fixes from full testing ----------

    // Item 20: Remove stock with reason "Other" needs a note of at least 5 characters, saved in the audit log.
    public function test_remove_stock_other_needs_a_note_that_goes_in_the_audit_log(): void
    {
        $serum = $this->makeProduct('Test Serum Note', 120, [[300, 10, 2]]);
        $row = $serum->batches()->first()->inventory;

        foreach (['', '   ', 'abc'] as $note) {
            $this->from(route('inventory.remove.edit', $row))
                ->put(route('inventory.remove.update', $row), ['quantity' => '1', 'reason' => 'Other', 'note' => $note])
                ->assertSessionHasErrors('note');
        }
        $this->assertSame(10, $row->fresh()->quantity_on_hand);

        $this->put(route('inventory.remove.update', $row), ['quantity' => '2', 'reason' => 'Other', 'note' => 'Spilled on the shelf'])
            ->assertSessionHasNoErrors()->assertRedirect(route('inventory.index'));
        $this->assertSame(8, $row->fresh()->quantity_on_hand);
        $this->assertSame('Removed 2 from B0 (10 to 8), reason: Other (Spilled on the shelf)',
            AuditLog::where('action_type', 'INVENTORY_UPDATE')->latest('audit_log_id')->value('details'));

        // Expired and Damaged do not need a note (and a note sent with them is not saved).
        $this->put(route('inventory.remove.update', $row), ['quantity' => '1', 'reason' => 'Damaged', 'note' => 'ignored text'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Removed 1 from B0 (8 to 7), reason: Damaged',
            AuditLog::where('action_type', 'INVENTORY_UPDATE')->latest('audit_log_id')->value('details'));

        $this->get(route('inventory.remove.edit', $row))->assertOk()
            ->assertSee('id="note"', false)->assertSee('Note (required for Other)');
    }

    // Item 22: product names are sorted A to Z with upper and lower case ignored.
    public function test_rows_are_sorted_by_name_ignoring_upper_and_lower_case(): void
    {
        $tag = 'Zq'.strtolower(\Illuminate\Support\Str::random(5));
        foreach (["{$tag} CETAPHIL", "{$tag} Centrum", "{$tag} CEROVE", "{$tag} aloe"] as $name) {
            $this->makeProduct($name, 100, [[300, 10, 2]]);
        }

        $names = app(InventoryService::class)->batchRows()
            ->filter(fn (array $row) => str_starts_with($row['product_name'], $tag))
            ->pluck('product_name')->values()->all();

        $this->assertSame(["{$tag} aloe", "{$tag} Centrum", "{$tag} CEROVE", "{$tag} CETAPHIL"], $names);
    }

    // Item 21: Add product's first batch also needs the B-YYYY-MM format.
    public function test_add_product_needs_the_batch_number_format(): void
    {
        $product = $this->makeProduct('Test Format Source', 100, [[300, 10, 2]]); // only for a category and supplier

        $this->post(route('products.store'), [
            'product_number' => 'TST-FMT-'.\Illuminate\Support\Str::random(4), 'product_name' => 'Test Format Product',
            'category_id' => $product->category_id, 'supplier_id' => $product->supplier_id,
            'cost_price' => '10', 'unit_price' => '20', 'batch_number' => 'LOT-1',
            'expiry_date' => Carbon::today()->addDays(100)->toDateString(), 'quantity' => '5', 'reorder_level' => '1',
        ])->assertSessionHasErrors(['batch_number' => 'Use the batch number format B-YYYY-MM, like B-2027-03.']);

        $this->assertFalse(Product::where('product_name', 'Test Format Product')->exists());
    }
}
