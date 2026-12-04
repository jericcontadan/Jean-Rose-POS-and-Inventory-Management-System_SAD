{{--
    Order Details panel. Needs $order from CartService::summary():
    lines, discounts, item_count, subtotal, total. The browser never sends prices; it only presses buttons.
    The forms have data-cart: public/js/pos-cart.js sends them with fetch (no page reload) and swaps in a new copy of
    this panel from the server (PosController::cartJson). Without JavaScript they are normal forms.
    The payment box and the "Cancel this order?" box are NOT in here (see pos/index.blade.php), so swapping
    this panel never closes or breaks them.
--}}
<aside class="jr-order-panel" aria-labelledby="orderTitle" id="orderPanel">
    <div class="d-flex justify-content-between align-items-center">
        <h2 id="orderTitle" class="jr-order-title">Order Details</h2>
        <span class="jr-chip">{{ $order['item_count'] }} {{ $order['item_count'] === 1 ? 'item' : 'items' }}</span>
    </div>

    @if (empty($order['lines']))
        <p class="jr-empty mb-0">No items yet. Tap "Add to order" on a product.</p>
    @else
        {{-- Only this list scrolls, so Subtotal, Total and Pay now always stay on screen. --}}
        <div class="jr-order-lines">
            @foreach ($order['lines'] as $line)
                @php($name = $line['product']->product_name)
                {{-- One compact row: name (up to 2 lines, full name on hover) | − x2 + | amount | × --}}
                {{-- senior_applies: when Senior/PWD is picked (.is-senior on the panel), this row switches to its full price
                     with a small "Senior/PWD applies" note, because Senior/PWD replaces its near-expiry discount. --}}
                <div class="jr-order-line">
                    {{-- Near-expiry items get a small pink dot; the discount itself is listed under Subtotal. --}}
                    <div class="jr-order-name-cell">
                        @if ($line['near_expiry'])
                            <span class="jr-order-near {{ $line['senior_applies'] ? 'jr-when-none' : '' }}"
                                  title="Near-expiry discount −{{ $line['discount_text'] }}" aria-label="Near-expiry discount"></span>
                        @endif
                        <span class="jr-order-name-box">
                            <span class="jr-order-name" title="{{ $name }}">{{ $name }}</span>
                            @if ($line['senior_applies'])
                                <small class="jr-order-senior-applies jr-when-senior">Senior/PWD applies</small>
                            @endif
                        </span>
                    </div>

                    <div class="jr-order-qty">
                        <form method="POST" action="{{ route('pos.cart.decrease', $line['product']) }}" data-cart>
                            @csrf
                            <button type="submit" class="jr-qty-btn" aria-label="Decrease {{ $name }} quantity">−</button>
                        </form>
                        <span class="jr-qty" aria-label="Quantity">x{{ $line['quantity'] }}</span>
                        <form method="POST" action="{{ route('pos.cart.increase', $line['product']) }}" data-cart>
                            @csrf
                            {{-- Disabled when the line already uses all sellable stock (the server checks too). --}}
                            <button type="submit" class="jr-qty-btn" aria-label="Increase {{ $name }} quantity"
                                    @disabled($line['quantity'] >= $line['available'])>+</button>
                        </form>
                    </div>

                    <div class="jr-order-amount" data-testid="line-amount">
                        @if ($line['senior_applies'])
                            <span class="jr-when-none">{{ number_format($line['line_total'], 2) }}</span>
                            <span class="jr-when-senior">{{ number_format($line['senior_line_total'], 2) }}</span>
                        @else
                            {{ number_format($line['line_total'], 2) }}
                        @endif
                    </div>

                    <form method="POST" action="{{ route('pos.cart.remove', $line['product']) }}" data-cart>
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="jr-remove-btn" aria-label="Remove {{ $name }}">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"
                                 stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"></path></svg>
                        </button>
                    </form>
                </div>
            @endforeach
        </div>
    @endif

    <div class="jr-order-sums">
        <div class="d-flex justify-content-between">
            <span>Subtotal</span>
            <span class="fw-bold">{{ number_format($order['subtotal'], 2) }}</span>
        </div>
        {{--
            The rows above and the discount lines come in two versions, both worked out on the server (CartService::summary()):
              jr-when-none   : no Senior/PWD picked. Subtotal − near-expiry = Total.
              jr-when-senior : Senior Citizen or PWD picked in the payment box (its script adds .is-senior to this panel).
                               The higher discount wins, never both: a near-expiry discount replaced by Senior/PWD is
                               crossed out ("replaced by Senior/PWD") and not counted. Subtotal − near-expiry still
                               given − Senior/PWD = Total.
            Shown only when there is a real discount, so it never reads "−0.00".
        --}}
        @if (! empty($order['discounts']) && $order['discount_total'] > 0)
            <div class="jr-discount-line jr-when-none">
                <span>
                    Near-expiry discount (auto)
                    @foreach ($order['discounts'] as $discount)
                        <br><small>{{ $discount['label'] }}</small>
                    @endforeach
                </span>
                <span class="fw-bold">−{{ number_format($order['discount_total'], 2) }}</span>
            </div>

            <div class="jr-discount-line jr-when-senior" data-testid="near-with-senior">
                <span>
                    @if ($order['senior_near_total'] > 0)
                        Near-expiry discount (auto)
                    @else
                        <s>Near-expiry discount (auto)</s>
                    @endif
                    @foreach ($order['discounts'] as $discount)
                        @if ($discount['replaced'])
                            <br><small><s>{{ $discount['label'] }}</s> replaced by Senior/PWD</small>
                        @else
                            <br><small>{{ $discount['label'] }}</small>
                        @endif
                    @endforeach
                </span>
                @if ($order['senior_near_total'] > 0)
                    <span class="fw-bold">−{{ number_format($order['senior_near_total'], 2) }}</span>
                @else
                    <span class="fw-bold"><s aria-label="Not counted">−{{ number_format($order['discount_total'], 2) }}</s></span>
                @endif
            </div>
        @endif
        @if ($order['senior_discount'] > 0)
            <div class="jr-discount-line jr-when-senior" data-testid="senior-line">
                <span>Senior / PWD discount ({{ $order['senior_percent_text'] }})</span>
                <span class="fw-bold">−{{ number_format($order['senior_discount'], 2) }}</span>
            </div>
        @endif
    </div>

    <div class="jr-total-box d-flex justify-content-between align-items-center">
        <span class="jr-total-label">
            Total Amount
            {{-- Shown by the payment box script when Senior Citizen or PWD is picked (the total then includes it). --}}
            <small class="jr-order-senior-note" id="orderSeniorNote" hidden>incl. Senior / PWD discount</small>
        </span>
        <span class="jr-total-amount" data-testid="order-total" id="orderTotal">₱{{ number_format($order['total'], 2) }}</span>
    </div>

    <div class="d-flex gap-3">
        <button type="button" class="btn jr-btn-void" data-bs-toggle="modal" data-bs-target="#cancelOrderModal"
                @disabled(empty($order['lines']))>Cancel / Void</button>

        {{-- Opens the payment box (pos/_payment-modal). Nothing is saved until "Confirm payment". --}}
        <button type="button" class="btn btn-primary jr-btn-pay" data-bs-toggle="modal" data-bs-target="#paymentModal"
                @disabled(empty($order['lines']))>Pay now</button>
    </div>
</aside>
