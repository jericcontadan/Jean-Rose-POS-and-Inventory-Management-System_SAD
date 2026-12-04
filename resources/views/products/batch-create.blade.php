{{--
    Add batch, OWNER only. Opened from the "Add batch" button on an Inventory row, or from the
    "Add a new batch instead" link of an expired batch (Update stock page).
    A new delivery of the SAME product with its own batch number (B-YYYY-MM), expiry date and quantity.
    Saving writes the batch, its stock, a RESTOCK row in inventory history and an audit row (InventoryService::addBatch).
    Same card look as Update stock (docs/design/06-stock-price-product-import.png).
--}}
@extends('layouts.app')

@section('title', 'Add batch')

@section('content')
    <div class="jr-form-page">
        <form method="POST" action="{{ route('products.batches.store', $product) }}" class="card jr-edit-card jr-product-form" novalidate>
            @csrf
            {{-- After saving, go back to Inventory. --}}
            <input type="hidden" name="back" value="inventory">

            <h1 class="jr-edit-title">Add batch</h1>

            <div class="jr-edit-field">
                <span class="jr-edit-label">Product</span>
                <div class="jr-readonly-box">{{ $product->product_name }} ({{ $product->product_number }})</div>
            </div>

            {{-- The batches the product already has, so the owner can pick a new batch number. --}}
            <div class="jr-batch-list">
                <span class="jr-edit-label">Current batches</span>
                @forelse ($batches as $batch)
                    <div class="jr-batch-list-row">
                        <span class="fw-bold">{{ $batch->batch_number }}</span>
                        <span>expires {{ $batch->expiry_date->format('m/d/Y') }}</span>
                        <span class="text-end">{{ $batch->inventory?->quantity_on_hand ?? 0 }} pcs</span>
                    </div>
                @empty
                    <div class="jr-batch-list-row">No batches yet.</div>
                @endforelse
            </div>

            <div class="jr-batch-section">
                @include('products._batch-fields', ['bag' => 'batch', 'reorderDefault' => $reorderDefault])
            </div>

            <p class="jr-form-note">Saved as a RESTOCK in inventory history. To add pieces to a batch you already have, use Update stock.</p>

            <div class="jr-edit-buttons">
                <a href="{{ route('inventory.index') }}" class="btn btn-outline-primary jr-edit-cancel">Cancel</a>
                <button type="submit" class="btn btn-primary jr-edit-save">Add batch</button>
            </div>
        </form>
    </div>
@endsection
