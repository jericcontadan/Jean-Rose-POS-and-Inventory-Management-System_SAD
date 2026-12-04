{{-- Confirm box for Cancel / Void (tap to open, no hover). It only clears this unpaid order.
     data-cart: sent with fetch by public/js/pos-cart.js (no page reload); a normal form without JavaScript. --}}
<div class="modal fade" id="cancelOrderModal" tabindex="-1" aria-labelledby="cancelOrderTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content jr-modal">
            <div class="modal-header border-0">
                <h2 class="modal-title fs-4" id="cancelOrderTitle">Cancel this order?</h2>
            </div>
            <div class="modal-body">
                All items will be removed from the order. Nothing has been paid or saved yet.
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-outline-primary" data-bs-dismiss="modal">Keep order</button>
                <form method="POST" action="{{ route('pos.cart.clear') }}" class="m-0" data-cart>
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-danger">Yes, cancel order</button>
                </form>
            </div>
        </div>
    </div>
</div>
