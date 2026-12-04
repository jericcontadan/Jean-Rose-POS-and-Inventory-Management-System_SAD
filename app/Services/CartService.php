<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use RuntimeException;

// The current unpaid order, kept in the server session as [product_id => quantity].
// Prices, discounts and totals are NEVER taken from the browser: summary() works them out
// from the database every time, using FEFO batches (BatchPickerService) and the near-expiry rule (StockStatusService).
// Nothing here changes stock. Stock only goes down when the order is paid (SaleService::pay()).
class CartService
{
    private const KEY = 'pos_cart';
    private const TOKEN_KEY = 'pos_pay_token';
    private const LAST_PAYMENT_KEY = 'pos_last_payment';

    public function __construct(
        private BatchPickerService $picker,
        private StockStatusService $status,
        private DiscountService $discounts,
    ) {
    }

    // [product_id => quantity]
    public function items(): array
    {
        return Session::get(self::KEY, []);
    }

    // "Add to order": put 1 piece in the cart, or 1 more if it is already there.
    public function add(Product $product): void
    {
        $this->increase($product);
    }

    // "+" button: one more piece, but never more than the sellable stock.
    public function increase(Product $product): void
    {
        $product->loadMissing('batches.inventory');
        $available = $this->picker->available($product);
        $current = $this->items()[$product->product_id] ?? 0;

        if ($available <= 0) {
            // Same rule order as the card badge: EXPIRED (pieces left, but past expiry) before OUT OF STOCK.
            if ($this->picker->productStatus($product) === StockStatusService::EXPIRED) {
                throw new RuntimeException('This product has expired and cannot be sold.');
            }
            throw new RuntimeException("{$product->product_name} is out of stock.");
        }

        if ($current + 1 > $available) {
            throw new RuntimeException("Only {$available} {$product->product_name} in stock.");
        }

        $this->save($product->product_id, $current + 1);
    }

    // "−" button: one less piece. At 1 the line is removed.
    public function decrease(Product $product): void
    {
        $current = $this->items()[$product->product_id] ?? 0;
        $this->save($product->product_id, $current - 1);
    }

    // "Remove" button: take the whole line out.
    public function remove(Product $product): void
    {
        $this->save($product->product_id, 0);
    }

    // "Cancel / Void" button: empty the unpaid order. Nothing was saved yet, so nothing else changes.
    public function clear(): void
    {
        Session::forget(self::KEY);
    }

    /**
     * Price the whole order from the database.
     *
     * Each cart line is split over FEFO batches. For each batch part (docs/04-business-rules.md, Pay Now step 2):
     *   discount_percent = NEAR_EXPIRY_DISCOUNT_PERCENT if that batch is near expiry, else 0
     *   line_amount      = quantity * unit_price * (1 - discount_percent / 100), rounded to 2 decimals
     * subtotal = sum(quantity * unit_price), total = sum(line_amount).
     * senior_total / senior_discount: what the total and the Senior/PWD discount WOULD be if the cashier chooses
     * Senior Citizen or PWD in the payment box (same rule as SaleService::pay(); shown only, never trusted on pay).
     * senior_near_total: the near-expiry discount still given with Senior/PWD (the higher discount wins, never both,
     * so a near-expiry discount that is REPLACED by Senior/PWD is not in it). Each discounts[] row has 'kept_amount'
     * (its part of senior_near_total) and 'replaced' (true when Senior/PWD takes its place).
     * Each line also has 'senior_line_total' (the row amount when Senior/PWD is picked: full price where Senior/PWD
     * replaces the near-expiry discount) and 'senior_applies' (true when it does).
     * So in both cases the order panel adds up:
     *   None:       sum(line_total)        = subtotal - discount_total                        = total
     *   Senior/PWD: sum(senior_line_total) = subtotal - senior_near_total;  that - senior_discount = senior_total
     */
    public function summary(): array
    {
        $cart = $this->items();
        $products = Product::with('batches.inventory')->whereIn('product_id', array_keys($cart))->get()->keyBy('product_id');

        $lines = [];
        $discounts = [];
        $notices = [];
        $subtotal = 0.0;
        $total = 0.0;
        $seniorLines = 0.0;
        $seniorDiscount = 0.0;

        foreach ($cart as $productId => $quantity) {
            $product = $products->get($productId);
            $available = $product ? $this->picker->available($product) : 0;

            // Stock may have changed since the item was added: fix the cart and tell the cashier.
            if ($available <= 0) {
                $this->save($productId, 0);
                $notices[] = ($product?->product_name ?? 'A product').' is no longer in stock and was removed.';
                continue;
            }
            if ($quantity > $available) {
                $quantity = $available;
                $this->save($productId, $quantity);
                $notices[] = "Only {$available} {$product->product_name} left, quantity was lowered.";
            }

            $unitPrice = (float) $product->unit_price;
            $lineTotal = 0.0;
            $lineSeniorTotal = 0.0; // this product's line amount if Senior/PWD is picked (before the Senior/PWD amount)
            $nearQuantity = 0;
            $percent = 0.0;
            $qualifies = $this->discounts->qualifies($product);

            foreach ($this->picker->pick($product, $quantity) as $part) {
                $partPercent = $this->status->discountPercentFor($part['batch']->expiry_date);
                $lineTotal += round($part['quantity'] * $unitPrice * (1 - $partPercent / 100), 2);

                // The same part priced as a Senior/PWD sale (higher discount wins, never both).
                $seniorPrice = $this->discounts->pricePart($part['quantity'], $unitPrice, $partPercent, $qualifies);
                $seniorLines += $seniorPrice['line_amount'];
                $lineSeniorTotal += $seniorPrice['line_amount'];
                $seniorDiscount += $seniorPrice['senior_amount'];

                if ($partPercent > 0) {
                    $nearQuantity += $part['quantity'];
                    $percent = $partPercent;
                }
            }

            $lineSubtotal = round($quantity * $unitPrice, 2);
            $lineTotal = round($lineTotal, 2);
            $lineSeniorTotal = round($lineSeniorTotal, 2);

            if ($nearQuantity > 0) {
                $amount = round($lineSubtotal - $lineTotal, 2);
                $kept = round($lineSubtotal - $lineSeniorTotal, 2); // near-expiry amount still given with Senior/PWD

                $discounts[] = [
                    'label' => $product->product_name.' '.$this->percentText($percent)
                        .($nearQuantity < $quantity ? " ({$nearQuantity} of {$quantity})" : ''),
                    'amount' => $amount,
                    'kept_amount' => $kept,
                    'replaced' => $kept < $amount,
                ];
            }

            $lines[] = [
                'product' => $product,
                'quantity' => $quantity,
                'available' => $available,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'senior_line_total' => $lineSeniorTotal,
                'senior_applies' => $lineSeniorTotal > $lineTotal, // Senior/PWD replaces this row's near-expiry discount
                'near_expiry' => $nearQuantity > 0,
                'discount_text' => $this->percentText($percent),
            ];

            $subtotal += $lineSubtotal;
            $total += $lineTotal;
        }

        return [
            'lines' => $lines,
            'discounts' => $discounts,
            'notices' => $notices,
            'item_count' => array_sum(array_column($lines, 'quantity')),
            'subtotal' => round($subtotal, 2),
            'discount_total' => round($subtotal - $total, 2),
            'total' => round($total, 2),
            'senior_discount' => round($seniorDiscount, 2),
            'senior_near_total' => round($subtotal - round($seniorLines, 2), 2),
            'senior_percent_text' => $this->percentText($this->discounts->rate()),
            'senior_total' => round(round($seniorLines, 2) - round($seniorDiscount, 2), 2),
        ];
    }

    // 10.0 -> "10%", 7.5 -> "7.5%"
    public function percentText(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.').'%';
    }

    // ---------- Pay token (stops a double tap from saving two sales) ----------
    // Each payment form carries a one-time random token. After a sale is saved the token is "used":
    // sending it again shows the same receipt instead of paying a second time.

    // The token for the next payment (made once, kept until a payment uses it).
    public function payToken(): string
    {
        if (! Session::has(self::TOKEN_KEY)) {
            Session::put(self::TOKEN_KEY, Str::random(40));
        }

        return Session::get(self::TOKEN_KEY);
    }

    // True when $token is the one the current payment form was given.
    public function isCurrentToken(string $token): bool
    {
        return hash_equals((string) Session::get(self::TOKEN_KEY, ''), $token);
    }

    // The sale already saved with this token, or null if the token was never used.
    public function usedTokenSaleId(string $token): ?int
    {
        $last = Session::get(self::LAST_PAYMENT_KEY);

        return $last && hash_equals($last['token'], $token) ? $last['sale_id'] : null;
    }

    // After a sale is saved: empty the cart, mark the token as used, and make a new token for the next order.
    public function finishPayment(string $token, int $saleId): void
    {
        $this->clear();
        Session::put(self::LAST_PAYMENT_KEY, ['token' => $token, 'sale_id' => $saleId]);
        Session::put(self::TOKEN_KEY, Str::random(40));
    }

    // Store a quantity; 0 or less removes the line.
    private function save(int $productId, int $quantity): void
    {
        $cart = $this->items();

        if ($quantity > 0) {
            $cart[$productId] = $quantity;
        } else {
            unset($cart[$productId]);
        }

        Session::put(self::KEY, $cart);
    }
}
