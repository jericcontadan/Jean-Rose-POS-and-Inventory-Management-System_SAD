<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\InventoryHistory;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\UserAccount;
use App\Services\BatchPickerService;
use App\Services\SaleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\CreatesPosData;
use Tests\TestCase;

// Item 1: "Add batch" on Inventory adds a new batch to the SAME product (batch number, expiry date, quantity),
// with a RESTOCK history row and an audit row. The POS keeps ONE card per product and sells the earliest-expiring
// batch first (FEFO). A batch added by mistake can still be deleted until something else happens to it.
class AddBatchTest extends TestCase
{
    use CreatesPosData;
    use DatabaseTransactions;

    private UserAccount $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pos.near_expiry_days' => 30, 'pos.near_expiry_discount_percent' => 10]);
        $this->owner = $this->makeUser('OWNER');
        $this->actingAs($this->owner);
    }

    private function form(array $changes = []): array
    {
        return array_merge([
            'back' => 'inventory',
            'batch_number' => 'B-2027-08',
            'expiry_date' => Carbon::today()->addDays(250)->toDateString(),
            'quantity' => '12',
            'reorder_level' => '3',
        ], $changes);
    }

    private function newBatch(Product $product): ProductBatch
    {
        return ProductBatch::where('product_id', $product->product_id)->where('batch_number', 'B-2027-08')->firstOrFail();
    }

    public function test_inventory_row_has_an_add_batch_button_that_opens_the_page(): void
    {
        $serum = $this->makeProduct('Test Serum AB', 120, [[100, 5, 4]]);

        $this->get(route('inventory.index', ['q' => 'Test Serum AB']))->assertOk()
            ->assertSee('href="'.route('products.batches.create', $serum).'"', false)
            ->assertSee('Add batch');

        $this->get(route('products.batches.create', $serum))->assertOk()
            ->assertSee('Add batch')
            ->assertSee('Test Serum AB ('.$serum->product_number.')')
            ->assertSee('name="back" value="inventory"', false)
            ->assertSee('Format: B-YYYY-MM')
            ->assertSee('value="4"', false); // reorder level copied from the product's latest batch
    }

    public function test_add_batch_saves_batch_stock_restock_history_and_audit_and_goes_back_to_inventory(): void
    {
        $serum = $this->makeProduct('Test Serum AB', 120, [[100, 5, 2]]);

        $this->post(route('products.batches.store', $serum), $this->form())
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHas('success', 'Batch B-2027-08 (12 pcs) was added to Test Serum AB.');

        $batch = $this->newBatch($serum);
        $this->assertSame($serum->product_id, $batch->product_id); // the SAME product, no new product
        $this->assertSame(1, Product::where('product_name', 'Test Serum AB')->count());
        $this->assertSame(12, $batch->inventory->quantity_on_hand);
        $this->assertSame(3, $batch->inventory->reorder_level);
        $this->assertSame('OKAY', $batch->inventory->stock_status);

        $history = InventoryHistory::where('batch_id', $batch->batch_id)->sole();
        $this->assertSame('RESTOCK', $history->transaction_type);
        $this->assertSame(12, $history->quantity_change);

        $audit = AuditLog::where('user_id', $this->owner->user_id)->latest('audit_log_id')->first();
        $this->assertSame('INVENTORY_UPDATE', $audit->action_type);
        $this->assertSame("Added batch B-2027-08 to Test Serum AB {$serum->product_number}, qty 12", $audit->details);
    }

    public function test_wrong_batch_number_format_is_refused_and_nothing_is_saved(): void
    {
        $serum = $this->makeProduct('Test Serum AB', 120, [[100, 5, 2]]);
        $batches = ProductBatch::count();

        foreach (['B-NEW-02', 'B-2027-13', 'b-2027-08', 'B-27-08', 'B-2027-8'] as $wrong) {
            $this->from(route('products.batches.create', $serum))
                ->post(route('products.batches.store', $serum), $this->form(['batch_number' => $wrong]))
                ->assertRedirect(route('products.batches.create', $serum))
                ->assertSessionHasErrorsIn('batch', ['batch_number' => 'Use the batch number format B-YYYY-MM, like B-2027-03.']);
        }

        $this->assertSame($batches, ProductBatch::count());
    }

    public function test_pos_shows_one_card_and_sells_the_earliest_expiring_batch_first(): void
    {
        $serum = $this->makeProduct('Test Serum AB', 120, [[200, 5, 2]]);
        $this->post(route('products.batches.store', $serum), $this->form([
            'expiry_date' => Carbon::today()->addDays(60)->toDateString(), // expires BEFORE the first batch
        ]))->assertSessionHasNoErrors();

        // One card for the product, with both batches' pieces available.
        $cashier = $this->makeUser('CASHIER');
        $html = $this->actingAs($cashier)->get(route('pos.index', ['q' => 'Test Serum AB']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'title="Test Serum AB"'));
        $this->assertSame(17, app(BatchPickerService::class)->available($serum->fresh('batches.inventory')));

        // A sale of 13 takes the 12 pieces of the new (earlier expiring) batch first, then 1 from the old batch.
        $sale = app(SaleService::class)->pay($cashier, [$serum->product_id => 13], 10000);
        $parts = $sale->items()->with('batch')->get()->map(fn ($item) => [$item->batch->batch_number, $item->quantity])->all();
        $this->assertSame([['B-2027-08', 12], ['B0', 1]], $parts);
    }

    public function test_a_new_batch_can_be_deleted_until_it_is_used(): void
    {
        $serum = $this->makeProduct('Test Serum AB', 120, [[200, 5, 2]]);
        $this->post(route('products.batches.store', $serum), $this->form());
        $batch = $this->newBatch($serum);

        // Only its first RESTOCK row: delete is allowed, and that history row goes with it.
        $this->delete(route('inventory.destroy', $batch->inventory))
            ->assertSessionHas('success');
        $this->assertNull(ProductBatch::find($batch->batch_id));
        $this->assertSame(0, InventoryHistory::where('batch_id', $batch->batch_id)->count());

        // Added again, then sold from: now it has sales, so the trash refuses it.
        $this->post(route('products.batches.store', $serum), $this->form([
            'expiry_date' => Carbon::today()->addDays(60)->toDateString(),
        ]));
        $batch = $this->newBatch($serum);
        app(SaleService::class)->pay($this->makeUser('CASHIER'), [$serum->product_id => 1], 1000);

        $this->delete(route('inventory.destroy', $batch->inventory))
            ->assertSessionHas('error', 'This batch has sales or history and cannot be deleted.');
        $this->assertNotNull(ProductBatch::find($batch->batch_id));
    }

    public function test_cashier_cannot_open_or_post_add_batch(): void
    {
        $serum = $this->makeProduct('Test Serum AB', 120, [[200, 5, 2]]);
        $this->actingAs($this->makeUser('CASHIER'));

        $this->get(route('products.batches.create', $serum))->assertForbidden();
        $this->post(route('products.batches.store', $serum), $this->form())->assertForbidden();
        $this->assertSame(1, ProductBatch::where('product_id', $serum->product_id)->count());
    }
}
