<?php

namespace App\Services;

use App\Exceptions\BatchInUseException;
use App\Exceptions\StockRuleException;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryHistory;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SaleItem;
use App\Models\Supplier;
use App\Models\UserAccount;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

// The ONLY place that changes inventory.quantity_on_hand (docs/08-architecture.md, rule 2),
// so stock_status, inventory_history and alert_notification always stay in step with the stock.
// Sale and void: call it inside the caller's DB::transaction() with the inventory row already locked (lockForUpdate).
// Restock, remove stock and price change (screen 10): restock(), removeStock() and changePrice() open their own DB::transaction().
// Add or Edit Product (screen 12) and Add batch: addProduct(), editProduct(), addBatch() and deleteBatch() do the same.
class InventoryService
{
    // image_path of a product without its own picture (the file is in public/images).
    public const PLACEHOLDER = 'images/placeholder.png';

    public function __construct(
        private StockStatusService $status,
        private AlertService $alerts,
        private AuditService $audit,
    ) {
    }

    /**
     * Update stock (screen 10, OWNER only, docs/04-business-rules.md "Restock and price change").
     * Adds $quantity pieces to ONE batch. Everything runs in ONE DB::transaction(): if any step throws,
     * nothing is saved. Returns the inventory row with its new quantity and status.
     */
    public function restock(UserAccount $owner, Inventory $inventory, int $quantity): Inventory
    {
        if ($quantity <= 0) {
            throw new RuntimeException("Cannot restock {$quantity} pieces.");
        }

        return DB::transaction(function () use ($owner, $inventory, $quantity) {
            // 1. Read the stock row and its batch again and LOCK them, so a sale or another restock
            //    at the same moment waits here and never works with an old quantity.
            $inventory = Inventory::whereKey($inventory->inventory_id)->lockForUpdate()->firstOrFail();
            $batch = ProductBatch::whereKey($inventory->batch_id)->lockForUpdate()->firstOrFail();
            $inventory->setRelation('batch', $batch); // the status rule needs the batch's expiry date
            $before = (int) $inventory->quantity_on_hand;

            // An expired batch is never sold, so adding pieces to it makes no sense: add a new batch instead.
            if ($this->status->isExpired($batch->expiry_date)) {
                throw new StockRuleException('This batch has expired. Add a new batch instead.');
            }

            // 2. The batch also keeps how many pieces it has received in total.
            $batch->quantity_in_batch += $quantity;
            $batch->save();

            // 3. Add the stock, refresh its status, write history (RESTOCK, positive) and sync alerts.
            $this->move($inventory, $quantity, 'RESTOCK', $owner);

            // 4. Audit row, for example "Restock B-VITA-01 +20 (2 to 22)".
            $this->audit->log(
                $owner,
                'INVENTORY_UPDATE',
                'INVENTORY',
                $batch->batch_number,
                "Restock {$batch->batch_number} +{$quantity} ({$before} to {$inventory->quantity_on_hand})",
            );

            return $inventory;
        });
    }

    // Reasons the owner can choose on the Remove stock page.
    public const REMOVE_REASONS = ['Expired', 'Damaged', 'Other'];

    /**
     * Remove stock (OWNER only): take $quantity pieces out of ONE batch, for example expired or damaged pieces.
     * One DB::transaction(): the stock goes down, history gets an ADJUSTMENT row (negative) and audit_log an
     * INVENTORY_UPDATE row with the reason. quantity_in_batch is not changed (it counts pieces received).
     */
    public function removeStock(UserAccount $owner, Inventory $inventory, int $quantity, string $reason, ?string $note = null): Inventory
    {
        if ($quantity <= 0) {
            throw new RuntimeException("Cannot remove {$quantity} pieces.");
        }

        // "Other" comes with the owner's note: "Other (spilled while cleaning)".
        if (filled($note)) {
            $reason .= " ({$note})";
        }

        return DB::transaction(function () use ($owner, $inventory, $quantity, $reason) {
            // 1. Read the stock row and its batch again and LOCK them (a sale at the same moment waits).
            $inventory = Inventory::whereKey($inventory->inventory_id)->lockForUpdate()->firstOrFail();
            $batch = ProductBatch::whereKey($inventory->batch_id)->lockForUpdate()->firstOrFail();
            $inventory->setRelation('batch', $batch); // the status rule needs the batch's expiry date
            $before = (int) $inventory->quantity_on_hand;

            // 2. Never below zero.
            if ($quantity > $before) {
                throw new StockRuleException("Only {$before} pieces are in this batch. You cannot remove {$quantity}.");
            }

            // 3. Lower the stock, refresh its status, write history (ADJUSTMENT, negative) and sync alerts.
            $this->move($inventory, -$quantity, 'ADJUSTMENT', $owner);

            // 4. Audit row, for example "Removed 5 from B-VITA-01 (10 to 5), reason: Expired".
            $this->audit->log(
                $owner,
                'INVENTORY_UPDATE',
                'INVENTORY',
                $batch->batch_number,
                // Cut at 255 characters (the details column); a long note is shortened with "...".
                Str::limit("Removed {$quantity} from {$batch->batch_number} ({$before} to {$inventory->quantity_on_hand}), reason: {$reason}", 252),
            );

            return $inventory;
        });
    }

    /**
     * Update price (screen 10, OWNER only). Changes product.unit_price ONLY: sale_item rows keep the price
     * they were sold at. Returns false (and saves nothing) when the new price is the same as the old one.
     * $newPrice is the validated text from the form, like "125" or "125.50".
     */
    public function changePrice(UserAccount $owner, Product $product, string $newPrice): bool
    {
        return DB::transaction(function () use ($owner, $product, $newPrice) {
            // 1. Read the product again and LOCK it (two owners saving at once run one after the other).
            $product = Product::whereKey($product->product_id)->lockForUpdate()->firstOrFail();

            // 2. Compare in centavos (whole numbers), so 120 and 120.00 count as the same price.
            $oldCents = (int) round((float) $product->unit_price * 100);
            $newCents = (int) round((float) $newPrice * 100);

            if ($oldCents === $newCents) {
                return false; // unchanged: no update, no audit row
            }

            $old = number_format($oldCents / 100, 2, '.', '');
            $new = number_format($newCents / 100, 2, '.', '');

            // 3. Save the new price on the product only.
            $product->unit_price = $new;
            $product->save();

            // 4. Audit row with the old and new price, for example "Price Serum: 120.00 to 125.00".
            $this->logProduct($owner, $product, $this->priceText($product, $old, $new));

            return true;
        });
    }

    // ===================== Add or Edit Product (screen 12, OWNER only) =====================

    /**
     * Add product: the product, its first batch and that batch's stock row, in ONE DB::transaction().
     * $data is the validated ProductRequest. No inventory_history row: a new product is not a restock.
     */
    public function addProduct(UserAccount $owner, array $data, ?UploadedFile $image): Product
    {
        // The image file is saved BEFORE the transaction (files are not part of a database transaction).
        $imagePath = $image ? $this->storeImage($image) : self::PLACEHOLDER;

        try {
            return DB::transaction(function () use ($owner, $data, $imagePath) {
                // 1. The product.
                $product = Product::create([
                    'product_number' => $data['product_number'],
                    'product_name' => $data['product_name'],
                    'category_id' => $data['category_id'],
                    'supplier_id' => $data['supplier_id'],
                    'cost_price' => $data['cost_price'],
                    'unit_price' => $data['unit_price'],
                    'image_path' => $imagePath,
                ]);

                // 2-4. The first batch, its stock row with the right status, and its alert (if any).
                $batch = $this->createBatchWithStock($product, $data);

                // 5. Audit row, for example "Added product Toner P-0007, batch B-TONER-01, qty 10".
                $this->logProduct($owner, $product,
                    "Added product {$product->product_name} {$product->product_number}, batch {$batch->batch_number}, qty {$batch->quantity_in_batch}");

                return $product;
            });
        } catch (Throwable $e) {
            $this->deleteImage($imagePath); // nothing was saved, so the new file is not needed either
            throw $e;
        }
    }

    /**
     * Edit product: the product fields only (batches are not changed here).
     * A price change writes the same audit row as Update price; any other change writes "Edited product ...".
     * Returns false (and saves nothing) when nothing changed.
     */
    public function editProduct(UserAccount $owner, Product $product, array $data, ?UploadedFile $image): bool
    {
        $newImage = $image ? $this->storeImage($image) : null;

        try {
            $oldImage = DB::transaction(function () use ($owner, $product, $data, $newImage) {
                // 1. Read the product again and LOCK it (two owners saving at once run one after the other).
                $product = Product::whereKey($product->product_id)->lockForUpdate()->firstOrFail();
                $oldImage = $product->image_path;
                $oldPrice = number_format((float) $product->unit_price, 2, '.', '');
                $old = $product->only(['product_number', 'product_name', 'category_id', 'supplier_id', 'cost_price']);

                // 2. Put the new values on the model. Money is saved with 2 decimals, ids as numbers.
                $product->fill([
                    'product_number' => $data['product_number'],
                    'product_name' => $data['product_name'],
                    'category_id' => (int) $data['category_id'],
                    'supplier_id' => (int) $data['supplier_id'],
                    'cost_price' => number_format((float) $data['cost_price'], 2, '.', ''),
                    'unit_price' => number_format((float) $data['unit_price'], 2, '.', ''),
                ]);
                if ($newImage) {
                    $product->image_path = $newImage;
                }

                // 3. Which fields really changed? (Eloquent compares old and new values for us.)
                $priceChanged = $product->isDirty('unit_price');
                $otherChanges = $this->changeTexts($product, $old); // like ["name Serum -> Rose Serum"]

                if (! $priceChanged && $otherChanges === []) {
                    return null; // unchanged: no update, no audit row
                }

                // 4. Save the product (one UPDATE with only the changed columns).
                $product->save();

                // 5. Audit rows: the price like Update price, the rest as "Edited product ...".
                if ($priceChanged) {
                    $this->logProduct($owner, $product, $this->priceText($product, $oldPrice, $product->unit_price));
                }
                if ($otherChanges !== []) {
                    $this->logProduct($owner, $product,
                        "Edited product {$product->product_name} {$product->product_number}: ".implode(', ', $otherChanges));
                }

                return $oldImage; // saved: hand back the old picture path (image_path is never empty)
            });
        } catch (Throwable $e) {
            $this->deleteImage($newImage);
            throw $e;
        }

        // The old uploaded picture was replaced: remove its file (only AFTER the save worked).
        if ($newImage && $oldImage !== null) {
            $this->deleteImage($oldImage);
        }

        return $oldImage !== null;
    }

    /**
     * Add new batch (the "Add batch" button on Inventory, and the Edit product page): a new delivery of the SAME
     * product with its own batch number and expiry date. In ONE DB::transaction(): the batch, its stock row,
     * a RESTOCK row in inventory history (the pieces that came in), the status, alerts and one audit row.
     */
    public function addBatch(UserAccount $owner, Product $product, array $data): ProductBatch
    {
        return DB::transaction(function () use ($owner, $product, $data) {
            // 1. Lock the product, so it cannot be deleted while its new batch is being saved.
            $product = Product::whereKey($product->product_id)->lockForUpdate()->firstOrFail();

            // 2-4. Batch, stock row, RESTOCK history row, status and alert (if any).
            $batch = $this->createBatchWithStock($product, $data, $owner);

            // 5. Audit row, for example "Added batch B-TONER-02 to Toner P-0007, qty 20".
            $this->logProduct($owner, $product,
                "Added batch {$batch->batch_number} to {$product->product_name} {$product->product_number}, qty {$batch->quantity_in_batch}");

            return $batch;
        });
    }

    /**
     * Trash on an Inventory row: delete ONE batch, only if it was never sold and has no stock movements.
     * Also deletes the product when this was its last batch. Throws BatchInUseException when refused.
     * Returns the audit text (also used as the success message).
     */
    public function deleteBatch(UserAccount $owner, Inventory $inventory): string
    {
        $removedImage = null;

        $text = DB::transaction(function () use ($owner, $inventory, &$removedImage) {
            // 1. Lock the stock row and its batch, then check that nothing points to the batch.
            $inventory = Inventory::whereKey($inventory->inventory_id)->lockForUpdate()->firstOrFail();
            $batch = ProductBatch::whereKey($inventory->batch_id)->lockForUpdate()->firstOrFail();
            $product = Product::whereKey($batch->product_id)->lockForUpdate()->firstOrFail();

            // A batch added by mistake with "Add batch" has ONE history row: its first RESTOCK. It may still be
            // deleted while nothing else happened to it (never sold, never restocked, stock untouched).
            $history = InventoryHistory::where('batch_id', $batch->batch_id)->get();
            $onlyFirstRestock = $history->count() === 1
                && $history->first()->transaction_type === 'RESTOCK'
                && (int) $history->first()->quantity_change === (int) $batch->quantity_in_batch
                && (int) $inventory->quantity_on_hand === (int) $batch->quantity_in_batch;

            $used = SaleItem::where('batch_id', $batch->batch_id)->exists()
                || ($history->isNotEmpty() && ! $onlyFirstRestock);
            if ($used) {
                throw new BatchInUseException('This batch has sales or history and cannot be deleted.');
            }

            $text = "Deleted batch {$batch->batch_number} of {$product->product_name} {$product->product_number} (qty {$inventory->quantity_on_hand})";

            // 2-4. Child rows first (foreign keys): its first RESTOCK row (if any), alerts, the stock row, the batch.
            InventoryHistory::where('batch_id', $batch->batch_id)->delete();
            $this->alerts->deleteForBatch($batch->batch_id);
            $inventory->delete();
            $batch->delete();

            // 5. No batches left: the product goes too.
            if (! ProductBatch::where('product_id', $product->product_id)->exists()) {
                $removedImage = $product->image_path;
                $product->delete();
                $text .= '; product removed';
            }

            // 6. Audit row.
            $this->logProduct($owner, $product, $text);

            return $text;
        });

        // The product is gone: remove its uploaded picture (only AFTER the delete worked).
        $this->deleteImage($removedImage);

        return $text;
    }

    // Steps 2-4 of Add product and Add new batch: insert the batch and its stock row, work out the status, sync alerts.
    // $restockBy (Add new batch only): the pieces come in as a RESTOCK row in inventory history, written by move().
    // Add product's first batch has no history row (a new product is not a restock, docs/04-business-rules.md).
    private function createBatchWithStock(Product $product, array $data, ?UserAccount $restockBy = null): ProductBatch
    {
        $batch = ProductBatch::create([
            'product_id' => $product->product_id,
            'batch_number' => $data['batch_number'],
            'expiry_date' => $data['expiry_date'],
            'quantity_in_batch' => (int) $data['quantity'],
            'date_received' => now()->toDateString(),
        ]);

        $inventory = Inventory::create([
            'batch_id' => $batch->batch_id,
            'quantity_on_hand' => $restockBy ? 0 : (int) $data['quantity'], // Add new batch: move() adds the pieces
            'reorder_level' => (int) $data['reorder_level'],
        ]);
        $inventory->setRelation('batch', $batch); // the status rule needs the expiry date

        if ($restockBy) {
            // Stock 0 -> quantity, status, RESTOCK history row (positive) and alerts, like every other stock change.
            $this->move($inventory, (int) $data['quantity'], 'RESTOCK', $restockBy);
        } else {
            $this->status->refresh($inventory);
            $this->alerts->sync($inventory);
        }

        return $batch;
    }

    // One text per changed field (not the price), old value -> new value, like "name Serum -> Rose Serum".
    // Category and supplier are shown by name; the picture only as "image changed" (a file path means nothing to a person).
    private function changeTexts(Product $product, array $old): array
    {
        $labels = [
            'product_name' => 'name', 'product_number' => 'product number', 'category_id' => 'category',
            'supplier_id' => 'supplier', 'cost_price' => 'cost price',
        ];

        $texts = [];
        foreach ($labels as $field => $label) {
            if (! $product->isDirty($field)) {
                continue;
            }

            $before = $old[$field];
            $after = $product->{$field};
            if ($field === 'category_id') {
                $before = Category::find($before)?->category_name;
                $after = Category::find($after)?->category_name;
            } elseif ($field === 'supplier_id') {
                $before = Supplier::find($before)?->supplier_name;
                $after = Supplier::find($after)?->supplier_name;
            }

            $texts[] = "{$label} {$before} -> {$after}";
        }

        if ($product->isDirty('image_path')) {
            $texts[] = 'image changed';
        }

        return $texts;
    }

    // Same text for Update price and for a price change on Edit product: "Price Serum: 120.00 to 125.00".
    private function priceText(Product $product, string $old, string $new): string
    {
        return "Price {$product->product_name}: {$old} to {$new}";
    }

    // One INVENTORY_UPDATE audit row about a product. The reference is the product number
    // (60 characters max, transaction_reference holds 50) and details holds 255 characters.
    private function logProduct(UserAccount $owner, Product $product, string $details): void
    {
        $this->audit->log(
            $owner,
            'INVENTORY_UPDATE',
            'INVENTORY',
            Str::limit($product->product_number, 50, ''),
            Str::limit($details, 255, ''),
        );
    }

    // Save an uploaded picture in storage/app/public/products. The path saved in image_path is
    // "storage/products/<name>.jpg", which the browser opens through the public/storage link (storage:link).
    private function storeImage(UploadedFile $image): string
    {
        return 'storage/'.$image->store('products', 'public');
    }

    // Remove an uploaded picture file. Only our own uploads: never the placeholder or other files.
    private function deleteImage(?string $path): void
    {
        if ($path && Str::startsWith($path, 'storage/products/')) {
            Storage::disk('public')->delete(Str::after($path, 'storage/'));
        }
    }

    // Pay Now, step 5 (docs/04-business-rules.md): take $quantity pieces out of one batch.
    public function removeForSale(Inventory $inventory, int $quantity, UserAccount $user): void
    {
        if ($quantity <= 0 || $quantity > $inventory->quantity_on_hand) {
            throw new RuntimeException("Cannot remove {$quantity} pieces from inventory row {$inventory->inventory_id}.");
        }

        $this->move($inventory, -$quantity, 'SALE', $user);
    }

    // Void a Sale (docs/04-business-rules.md): put $quantity pieces back into the SAME batch they were sold from.
    public function returnForVoid(Inventory $inventory, int $quantity, UserAccount $user): void
    {
        if ($quantity <= 0) {
            throw new RuntimeException("Cannot return {$quantity} pieces to inventory row {$inventory->inventory_id}.");
        }

        $this->move($inventory, $quantity, 'VOID', $user);
    }

    // The three steps of every stock change. $change is negative for a sale, positive for a void or restock.
    private function move(Inventory $inventory, int $change, string $type, UserAccount $user): void
    {
        // 1. Change the stock and refresh its status (one UPDATE of the inventory row).
        $inventory->quantity_on_hand += $change;
        $this->status->refresh($inventory);

        // 2. Write the movement (SALE: negative, VOID and RESTOCK: positive).
        InventoryHistory::create([
            'inventory_id' => $inventory->inventory_id,
            'batch_id' => $inventory->batch_id,
            'user_id' => $user->user_id,
            'quantity_change' => $change,
            'transaction_type' => $type,
            'transaction_datetime' => now(),
        ]);

        // 3. Open or close alerts for this batch to match the new status.
        $this->alerts->sync($inventory);
    }

    /**
     * Inventory screen (screen 9): one row per batch, because stock and expiry are kept per batch.
     * READ ONLY: nothing is saved here. The status is the value stored in inventory.stock_status.
     * Sorted by product name, then earliest expiry first.
     */
    public function batchRows(): Collection
    {
        return Inventory::with('batch.product.supplier')
            ->get()
            ->map(fn (Inventory $inventory) => [
                'inventory_id' => $inventory->inventory_id,
                'product_id' => $inventory->batch->product->product_id,
                'product_name' => $inventory->batch->product->product_name,
                'product_number' => $inventory->batch->product->product_number,
                'batch_number' => $inventory->batch->batch_number,
                'unit_price' => (float) $inventory->batch->product->unit_price,
                'quantity' => (int) $inventory->quantity_on_hand,
                'reorder_level' => (int) $inventory->reorder_level,
                'supplier' => $inventory->batch->product->supplier?->supplier_name,
                'status' => $inventory->stock_status,
                'expiry_date' => $inventory->batch->expiry_date,
                'expired' => $this->status->isExpired($inventory->batch->expiry_date),
            ])
            // Product name A to Z, upper and lower case ignored (Centrum next to CEROVE and CETAPHIL), then earliest expiry.
            ->sortBy([
                fn ($a, $b) => strnatcasecmp($a['product_name'], $b['product_name']),
                fn ($a, $b) => $a['expiry_date'] <=> $b['expiry_date'],
            ])
            ->values();
    }

    /**
     * The summary cards: how many batches are EXPIRED, LOW STOCK, OUT OF STOCK and NEAR EXPIRY,
     * plus the first one of each (in the table order) as a short example line.
     */
    public function summary(Collection $rows): array
    {
        $cards = [];

        foreach ([StockStatusService::EXPIRED, StockStatusService::LOW, StockStatusService::OUT, StockStatusService::NEAR] as $status) {
            $matching = $rows->where('status', $status);
            $first = $matching->first();

            $cards[$status] = [
                'count' => $matching->count(),
                'first' => $first ? $this->summaryLine($status, $first) : 'None',
            ];
        }

        return $cards;
    }

    // Example line under the count, like the mockup: "Vitamins · 2 left (reorder at 5)".
    private function summaryLine(string $status, array $row): string
    {
        return match ($status) {
            StockStatusService::LOW => "{$row['product_name']} · {$row['quantity']} left (reorder at {$row['reorder_level']})",
            StockStatusService::OUT => "{$row['product_name']} · 0 left",
            StockStatusService::EXPIRED => "{$row['product_name']} · expired {$row['expiry_date']->format('m/d/Y')}",
            default => "{$row['product_name']} · expires {$row['expiry_date']->format('m/d/Y')}",
        };
    }

    // ---------- Reading only ----------

    // Dashboard Insights: look at the last 30 days; "Reorder soon" = stock lasts fewer than 7 days.
    public const INSIGHT_DAYS = 30;
    public const REORDER_BELOW_DAYS = 7;

    /**
     * Dashboard "Insights" (owner only, read only). Uses the last INSIGHT_DAYS days including today.
     *  - Sold: quantity of SOLD items in PAID sales (voided items and cancelled sales never count).
     *  - Stock: quantity of the batches that are not expired (expired stock cannot be sold).
     *  - Reorder soon: days left = stock / (sold / INSIGHT_DAYS) is under REORDER_BELOW_DAYS. Out of stock is skipped
     *    (it is already in the alerts). Fewest days first.
     *  - Slow movers: in stock, but nothing sold in the window. Most stock first.
     *  - has_sales is false when nothing at all was sold in the window: the Dashboard then shows
     *    "Not enough sales yet to estimate" instead of the lists.
     * Only SELECTs: nothing is saved.
     */
    public function insights(CarbonInterface $today): array
    {
        $from = $today->copy()->subDays(self::INSIGHT_DAYS - 1)->startOfDay();
        $to = $today->copy()->endOfDay();

        // Pieces sold per product in the window: product_id => quantity.
        $sold = DB::table('sale_item')
            ->join('sale', 'sale.sale_id', '=', 'sale_item.sale_id')
            ->join('product_batch', 'product_batch.batch_id', '=', 'sale_item.batch_id')
            ->where('sale.sale_status', 'PAID')
            ->where('sale_item.item_status', 'SOLD')
            ->whereBetween('sale.sale_datetime', [$from, $to])
            ->groupBy('product_batch.product_id')
            ->selectRaw('product_batch.product_id, SUM(sale_item.quantity) AS sold')
            ->pluck('sold', 'product_id')
            ->map(fn ($quantity) => (int) $quantity);

        if ($sold->sum() === 0) {
            return ['has_sales' => false, 'reorder' => collect(), 'slow' => collect()];
        }

        // Stock per product, only batches that are not expired (expiry date today or later), only products with stock.
        $stock = DB::table('inventory')
            ->join('product_batch', 'product_batch.batch_id', '=', 'inventory.batch_id')
            ->join('product', 'product.product_id', '=', 'product_batch.product_id')
            ->where('product_batch.expiry_date', '>=', $today->toDateString())
            ->groupBy('product.product_id', 'product.product_name', 'product.product_number')
            // low_stock = 1 when one of these batches has the stored status LOW STOCK (the same as its Low stock alert).
            ->selectRaw(
                'product.product_id, product.product_name, product.product_number, SUM(inventory.quantity_on_hand) AS stock, '
                .'MAX(inventory.stock_status = ?) AS low_stock',
                [StockStatusService::LOW],
            )
            ->havingRaw('SUM(inventory.quantity_on_hand) > 0')
            ->get();

        $reorder = collect();
        $slow = collect();

        foreach ($stock as $product) {
            $line = [
                'product_id' => (int) $product->product_id,
                'product_name' => $product->product_name,
                'product_number' => $product->product_number,
                'stock' => (int) $product->stock,
                'low_stock' => (bool) $product->low_stock, // the Dashboard shows a small "Low stock" tag
            ];
            $soldQuantity = $sold->get($product->product_id, 0);

            if ($soldQuantity === 0) {
                $slow->push($line + [
                    'days_left' => null,
                    'text' => "{$line['product_name']}: {$line['stock']} in stock, no sales in ".self::INSIGHT_DAYS.' days',
                ]);

                continue;
            }

            // Average pieces sold per day, then how many days the stock lasts at that speed.
            $daysLeft = $line['stock'] / ($soldQuantity / self::INSIGHT_DAYS);
            if ($daysLeft < self::REORDER_BELOW_DAYS) {
                $reorder->push($line + ['days_left' => $daysLeft, 'text' => $this->daysLeftText($line, $daysLeft)]);
            }
        }

        return [
            'has_sales' => true,
            'reorder' => $reorder->sortBy('days_left')->values(),
            'slow' => $slow->sortBy([['stock', 'desc'], fn ($a, $b) => strnatcasecmp($a['product_name'], $b['product_name'])])->values(),
        ];
    }

    // "Vitamins: about 3 days left (2 in stock)". Days are rounded down; under one day says so.
    private function daysLeftText(array $line, float $daysLeft): string
    {
        $days = (int) floor($daysLeft);
        $left = $days < 1 ? 'less than 1 day left' : 'about '.$days.' '.Str::plural('day', $days).' left';

        return "{$line['product_name']}: {$left} ({$line['stock']} in stock)";
    }

    // Inventory list PDF: every stock row with its batch, product and category,
    // sorted by product name, then the batch that expires first. Only SELECTs, never changes stock.
    public function rowsForReport(): Collection
    {
        return Inventory::with('batch.product.category', 'batch.product.supplier')
            ->join('product_batch', 'product_batch.batch_id', '=', 'inventory.batch_id')
            ->join('product', 'product.product_id', '=', 'product_batch.product_id')
            ->orderBy('product.product_name')
            ->orderBy('product_batch.expiry_date')
            ->orderBy('inventory.inventory_id')
            ->select('inventory.*')
            ->get();
    }

    // Inventory search (the Inventory screen and the Inventory list PDF use the same rule):
    // true when one of the fields (product name, product number, batch number, supplier) contains
    // the search text, case ignored. An empty search matches every row.
    public function matchesSearch(string $search, array $fields): bool
    {
        $search = trim($search);

        return $search === '' || Str::contains(implode(' ', array_filter($fields)), $search, ignoreCase: true);
    }
}
