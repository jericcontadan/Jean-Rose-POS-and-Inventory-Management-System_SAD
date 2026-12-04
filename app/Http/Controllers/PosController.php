<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Services\BatchPickerService;
use App\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

// Point of Sale screen (screen 3, FR-04 / FR-07). Cashier and owner.
// Thin controller: the cart rules live in CartService, FEFO and stock in BatchPickerService.
class PosController extends Controller
{
    public function __construct(
        private CartService $cart,
        private BatchPickerService $picker,
    ) {
    }

    // GET /pos?q=serum&category=1 : product cards + Order Details.
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer', 'exists:category,category_id'],
        ]);
        $search = trim($filters['q'] ?? '');
        $categoryId = $filters['category'] ?? null;

        // All products of the chosen category (query builder with bindings, never string-joined SQL).
        // The search does NOT remove cards from the page: cards that do not match are sent hidden,
        // so the search box can show them again as you type or clear it (no page reload).
        $products = Product::with('batches.inventory')
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId))
            ->orderBy('product_name')
            ->get();

        // What each card needs: the product, how many can be sold, one status badge, and if it matches the search.
        $cards = $products->map(fn (Product $product) => $this->card($product, $this->matchesSearch($product, $search)));

        return view('pos.index', [
            'categories' => Category::orderBy('category_name')->get(),
            'cards' => $cards,
            'order' => $this->cart->summary(),
            'search' => $search,
            'categoryId' => $categoryId,
            'discountText' => $this->discountText(),
            'payToken' => $this->cart->payToken(), // one-time token for the payment box (stops double taps)
        ]);
    }

    // POST /pos/cart/{product} : "Add to order".
    public function add(Request $request, Product $product): RedirectResponse|JsonResponse
    {
        return $this->run($request, fn () => $this->cart->add($product), "{$product->product_name} added to the order.", $product);
    }

    // POST /pos/cart/{product}/increase : "+" button.
    public function increase(Request $request, Product $product): RedirectResponse|JsonResponse
    {
        return $this->run($request, fn () => $this->cart->increase($product), null, $product);
    }

    // POST /pos/cart/{product}/decrease : "−" button.
    public function decrease(Request $request, Product $product): RedirectResponse|JsonResponse
    {
        return $this->run($request, fn () => $this->cart->decrease($product), null, $product);
    }

    // DELETE /pos/cart/{product} : "Remove" button.
    public function remove(Request $request, Product $product): RedirectResponse|JsonResponse
    {
        return $this->run($request, fn () => $this->cart->remove($product), "{$product->product_name} removed from the order.", $product);
    }

    // DELETE /pos/cart : "Cancel / Void" (after the confirm box). Only clears the unpaid order.
    public function clear(Request $request): RedirectResponse|JsonResponse
    {
        return $this->run($request, fn () => $this->cart->clear(), 'Order cancelled.');
    }

    // Same rule as the JavaScript in pos/index.blade.php: product name or product number
    // contains the search text, upper and lower case ignored. An empty search matches everything.
    private function matchesSearch(Product $product, string $search): bool
    {
        return $search === ''
            || Str::contains($product->product_name.' '.$product->product_number, $search, ignoreCase: true);
    }

    // One product card: the product, how many can be sold, one status badge, and if it matches the search.
    // nearPrice: on a NEAR EXPIRY card, the price of the next piece sold (the first FEFO batch is near expiry, so it gets
    // the near-expiry discount, the same rule as CartService::summary()). Null on every other card.
    private function card(Product $product, bool $matches): array
    {
        $status = $this->picker->productStatus($product);
        $percent = (float) config('pos.near_expiry_discount_percent');

        return [
            'product' => $product,
            'available' => $this->picker->available($product),
            'status' => $status,
            'matches' => $matches,
            'nearPrice' => $status === 'NEAR EXPIRY' && $percent > 0
                ? round((float) $product->unit_price * (1 - $percent / 100), 2)
                : null,
        ];
    }

    // "10%": the near-expiry discount shown on the cards.
    private function discountText(): string
    {
        return $this->cart->percentText((float) config('pos.near_expiry_discount_percent'));
    }

    /**
     * Do the cart action.
     *  - Normal form (no JavaScript): go back to the POS (keeping the search and category), with a message.
     *  - Sent by public/js/pos-cart.js (header X-Requested-With, $request->ajax()): answer with JSON, so the page
     *    does not reload. The script swaps in the new Order Details panel and the new card of that product,
     *    and shows the message as a small toast. A refused action (out of stock, too many) answers 422 with the
     *    message; the cart in the session was not changed, and the script leaves the page as it was.
     */
    private function run(Request $request, callable $action, ?string $success = null, ?Product $product = null): RedirectResponse|JsonResponse
    {
        try {
            $action();
        } catch (RuntimeException $e) {
            return $request->ajax()
                ? response()->json(['ok' => false, 'message' => $e->getMessage()], 422)
                : back(302, [], route('pos.index'))->with('error', $e->getMessage());
        }

        if ($request->ajax()) {
            return $this->cartJson($success, $product);
        }

        $back = back(302, [], route('pos.index'));

        return $success ? $back->with('success', $success) : $back;
    }

    // The JSON answer for pos-cart.js: the new Order Details panel, the new card of the product (its stock badge),
    // and the totals for the payment box. All worked out on the server (CartService::summary()), never in the browser.
    private function cartJson(?string $message, ?Product $product): JsonResponse
    {
        $order = $this->cart->summary();

        $card = null;
        if ($product) {
            $product = Product::with('batches.inventory')->find($product->product_id);
            // matches = true: the script keeps the card hidden or shown as the search box says.
            $card = view('pos._product-card', $this->card($product, true) + ['discountText' => $this->discountText()])->render();
        }

        return response()->json([
            'ok' => true,
            'message' => $message,
            'notices' => $order['notices'], // for example "Only 2 Serum left, quantity was lowered."
            'panel' => view('pos._order-panel', ['order' => $order])->render(),
            'product_id' => $product?->product_id,
            'card' => $card,
            'totals' => [
                'total' => number_format($order['total'], 2, '.', ''),
                'senior_total' => number_format($order['senior_total'], 2, '.', ''),
                'senior_discount' => number_format($order['senior_discount'], 2, '.', ''),
                'empty' => empty($order['lines']),
            ],
        ]);
    }
}
