{{-- One table row per batch that matches the search (the server leaves out the others).
     Live search swaps this part (id + data-live-region, public/js/live-search.js). --}}
<div class="jr-inv-table-wrap jr-live-region" id="invResults" data-live-region>
    <table class="table jr-inv-table">
        <thead>
            <tr>
                <th scope="col">List of products</th>
                <th scope="col" class="text-end">Price</th>
                <th scope="col" class="text-end">Stocks</th>
                <th scope="col">Supplier</th>
                <th scope="col">Status</th>
                <th scope="col">Expiration date</th>
                <th scope="col">Actions</th>
            </tr>
        </thead>
        <tbody id="invRows">
            @forelse ($rows as $row)
                <tr>
                    <td>
                        <span class="jr-inv-name">{{ $row['product_name'] }}</span>
                        <span class="jr-inv-batch">Batch {{ $row['batch_number'] }}</span>
                    </td>
                    <td class="jr-money">₱{{ number_format($row['unit_price'], 2) }}</td>
                    <td class="text-end">{{ $row['quantity'] }}</td>
                    <td>{{ $row['supplier'] ?? '—' }}</td>
                    <td>@include('inventory._pill', ['status' => $row['status'], 'extra' => 'jr-badge-table'])</td>
                    <td class="text-nowrap">
                        {{ $row['expiry_date']->format('m/d/Y') }}
                        @if ($row['expired'])
                            <span class="jr-inv-expired">Expired</span>
                        @endif
                    </td>
                    <td>
                        {{-- Update stock (this batch), Add batch, Update price and Edit (this product) open their own page.
                             The trash deletes this batch after a confirm; the server refuses it if the batch
                             has sales or history (InventoryService::deleteBatch). --}}
                        <div class="jr-inv-actions">
                            <a href="{{ route('inventory.stock.edit', $row['inventory_id']) }}"
                               class="btn jr-btn-row {{ in_array($row['status'], ['LOW STOCK', 'OUT OF STOCK']) ? 'btn-primary' : 'btn-outline-primary' }}">Update stock</a>
                            {{-- Remove stock: take out expired or damaged pieces (ADJUSTMENT). Highlighted on EXPIRED rows. --}}
                            @if ($row['quantity'] > 0)
                                <a href="{{ route('inventory.remove.edit', $row['inventory_id']) }}"
                                   class="btn jr-btn-row {{ $row['status'] === 'EXPIRED' ? 'btn-primary' : 'btn-outline-primary' }}">Remove stock</a>
                            @else
                                {{-- Nothing to remove: an empty slot the size of Remove stock, so Update price,
                                     Edit and the trash stay in the same place in every row. --}}
                                <span class="btn btn-outline-primary jr-btn-row jr-btn-slot" aria-hidden="true">Remove stock</span>
                            @endif
                            {{-- Add batch: a new delivery of this product with its own expiry date. Highlighted on EXPIRED rows
                                 (an expired batch cannot be restocked: add a new batch instead). --}}
                            <a href="{{ route('products.batches.create', $row['product_id']) }}"
                               class="btn jr-btn-row {{ $row['expired'] ? 'btn-primary' : 'btn-outline-primary' }}">Add batch</a>
                            <a href="{{ route('products.price.edit', $row['product_id']) }}" class="btn btn-outline-primary jr-btn-row">Update price</a>
                            <a href="{{ route('products.edit', $row['product_id']) }}" class="btn btn-outline-primary jr-btn-row">Edit</a>
                            <form method="POST" action="{{ route('inventory.destroy', $row['inventory_id']) }}" class="m-0"
                                  data-confirm="Delete batch {{ $row['batch_number'] }} of {{ $row['product_name'] }}? This cannot be undone.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn jr-btn-trash" aria-label="Delete {{ $row['product_name'] }} batch {{ $row['batch_number'] }}">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"></path>
                                    </svg>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
            @empty
                {{-- Empty state: no batch matches the search --}}
                <tr id="invNoRows">
                    <td colspan="7" class="jr-empty">No products found.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
