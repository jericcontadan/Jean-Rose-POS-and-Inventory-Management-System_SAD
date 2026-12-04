<?php

namespace Tests\Feature;

use App\Services\SaleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosData;
use Tests\TestCase;

// Items 6, 16, 17, 18 from full testing: the POS cart without a page reload (public/js/pos-cart.js),
// order names on 2 lines, near-expiry price on the card, and the Senior / PWD total in the order panel.
// The script sends the same forms with the header X-Requested-With (what $request->ajax() checks),
// so these tests send that header too. Without it the old redirect still works (no JavaScript).
class PosCartAjaxTest extends TestCase
{
    use CreatesPosData;
    use DatabaseTransactions;

    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['pos.near_expiry_days' => 30, 'pos.near_expiry_discount_percent' => 10, 'pos.senior_pwd_discount_percent' => 20]);
        $this->actingAs($this->makeUser('CASHIER'));
    }

    private function cart(): array
    {
        return session('pos_cart', []);
    }

    public function test_add_answers_json_with_the_new_panel_card_and_totals(): void
    {
        $makeup = $this->makeProduct('Test Ajax Makeup', 150, [[300, 3, 1]]);

        $json = $this->post("/pos/cart/{$makeup->product_id}", [], self::AJAX)
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'message' => 'Test Ajax Makeup added to the order.',
                'product_id' => $makeup->product_id,
                'totals' => ['total' => '150.00', 'empty' => false],
            ])
            ->json();

        $this->assertSame([$makeup->product_id => 1], $this->cart());
        $this->assertStringContainsString('id="orderPanel"', $json['panel']);
        $this->assertStringContainsString('₱150.00', $json['panel']);
        $this->assertStringContainsString('data-product-id="'.$makeup->product_id.'"', $json['card']);
        $this->assertStringContainsString('data-cart', $json['card']);
        // Senior / PWD total for the payment box: 150 - 20% = 120.00.
        $this->assertSame(['120.00', '30.00'], [$json['totals']['senior_total'], $json['totals']['senior_discount']]);
    }

    public function test_plus_minus_remove_and_cancel_all_answer_json(): void
    {
        $makeup = $this->makeProduct('Test Ajax Makeup', 150, [[300, 5, 1]]);
        $this->post("/pos/cart/{$makeup->product_id}", [], self::AJAX)->assertOk();

        $this->post("/pos/cart/{$makeup->product_id}/increase", [], self::AJAX)
            ->assertOk()->assertJson(['ok' => true, 'totals' => ['total' => '300.00']]);
        $this->assertSame([$makeup->product_id => 2], $this->cart());

        $this->post("/pos/cart/{$makeup->product_id}/decrease", [], self::AJAX)
            ->assertOk()->assertJson(['ok' => true, 'totals' => ['total' => '150.00']]);

        $this->delete("/pos/cart/{$makeup->product_id}", [], self::AJAX)
            ->assertOk()->assertJson(['ok' => true, 'message' => 'Test Ajax Makeup removed from the order.', 'totals' => ['empty' => true]]);
        $this->assertSame([], $this->cart());

        $this->post("/pos/cart/{$makeup->product_id}", [], self::AJAX);
        $this->delete('/pos/cart', [], self::AJAX)
            ->assertOk()->assertJson(['ok' => true, 'message' => 'Order cancelled.', 'card' => null, 'totals' => ['total' => '0.00', 'empty' => true]]);
        $this->assertSame([], $this->cart());
    }

    public function test_refused_action_answers_422_and_leaves_the_cart_unchanged(): void
    {
        $vitamins = $this->makeProduct('Test Ajax Vitamins', 90, [[300, 2, 5]]);
        $lotion = $this->makeProduct('Test Ajax Lotion', 80, [[300, 0, 5]]);

        $this->post("/pos/cart/{$vitamins->product_id}", [], self::AJAX);
        $this->post("/pos/cart/{$vitamins->product_id}/increase", [], self::AJAX);

        $this->post("/pos/cart/{$vitamins->product_id}/increase", [], self::AJAX)
            ->assertStatus(422)
            ->assertExactJson(['ok' => false, 'message' => 'Only 2 Test Ajax Vitamins in stock.']);
        $this->post("/pos/cart/{$lotion->product_id}", [], self::AJAX)
            ->assertStatus(422)
            ->assertJson(['message' => 'Test Ajax Lotion is out of stock.']);

        $this->assertSame([$vitamins->product_id => 2], $this->cart());
    }

    public function test_without_javascript_the_forms_still_redirect_back(): void
    {
        $makeup = $this->makeProduct('Test Ajax Makeup', 150, [[300, 5, 1]]);

        $this->from('/pos?q=Ajax')->post("/pos/cart/{$makeup->product_id}")
            ->assertRedirect('/pos?q=Ajax')
            ->assertSessionHas('success', 'Test Ajax Makeup added to the order.');
        $this->assertSame([$makeup->product_id => 1], $this->cart());
    }

    public function test_pos_page_has_the_script_toasts_and_the_modals_outside_the_panel(): void
    {
        $makeup = $this->makeProduct('Test Ajax Makeup', 150, [[300, 5, 1]]);

        // Empty order: the payment box is on the page anyway (so the script can fill it later); Pay now is off.
        $html = $this->get('/pos')->assertOk()
            ->assertSee('js/pos-cart.js', false)
            ->assertSee('id="posToasts"', false)
            ->assertSee('id="paymentModal"', false)
            ->assertSee('id="cancelOrderModal"', false)
            ->getContent();

        // Both boxes come after the panel closes, so swapping the panel never removes them.
        $panelEnd = strpos($html, '</aside>');
        $this->assertGreaterThan($panelEnd, strpos($html, 'id="paymentModal"'));
        $this->assertGreaterThan($panelEnd, strpos($html, 'id="cancelOrderModal"'));

        // Every cart form is sent by the script.
        $this->post("/pos/cart/{$makeup->product_id}");
        $html = $this->get('/pos')->getContent();
        $this->assertSame(0, preg_match('/<form method="POST" action="[^"]*\/pos\/cart[^"]*"(?![^>]*data-cart)[^>]*>/', $html));
    }

    // Item 16: long names wrap to 2 lines (CSS), the full name stays in title.
    public function test_order_names_wrap_to_two_lines(): void
    {
        $name = 'Test GARNIER Micellar Cleansing Water All-in-1 Extra Long';
        $long = $this->makeProduct($name, 150, [[300, 5, 1]]);
        $this->post("/pos/cart/{$long->product_id}");

        $this->get('/pos')->assertSee('title="'.$name.'"', false);
        $css = file_get_contents(public_path('css/jeanrose.css'));
        $this->assertMatchesRegularExpression('/\.jr-order-name \{[^}]*-webkit-line-clamp: 2/', $css);
    }

    // Item 17: a near-expiry card shows the discounted price, with the normal price crossed out.
    public function test_near_expiry_card_shows_the_discounted_price(): void
    {
        $this->makeProduct('Test Near Serum', 120, [[10, 10, 5]]);  // expires in 10 days
        $this->makeProduct('Test Fresh Serum', 130, [[300, 10, 5]]);

        $this->get('/pos?q=Test')->assertOk()
            ->assertSee('₱108.00')
            ->assertSee('<s class="jr-product-price-old" aria-label="Normal price">₱120.00</s>', false)
            ->assertDontSee('aria-label="Normal price">₱130.00', false);
    }

    // Item 18: the order panel has a place for the Senior / PWD total, and the payment script updates it.
    public function test_senior_pwd_pick_also_updates_the_order_panel_total(): void
    {
        $makeup = $this->makeProduct('Test Ajax Makeup', 150, [[300, 5, 1]]);
        $this->post("/pos/cart/{$makeup->product_id}");

        $this->get('/pos')->assertOk()
            ->assertSee('id="orderTotal"', false)
            ->assertSee('id="orderSeniorNote" hidden', false)
            ->assertSee("document.getElementById('orderTotal')", false)
            ->assertSee('data-total-senior="120.00"', false);
    }

    // ---------- Senior / PWD replaces the near-expiry discount: the panel still adds up ----------

    // The panel's discount lines for one version: 'none' or 'senior' (the class the payment script switches).
    private function linesOf(string $html, string $version): array
    {
        preg_match_all('/<div class="jr-discount-line jr-when-'.$version.'"[^>]*>(.*?)<\/div>/s', $html, $m);

        return array_map(fn ($block) => trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<s(?=[\s>])/', ' ~<s', $block)))), $m[1]);
    }

    public function test_senior_pwd_replaces_the_near_expiry_line_and_the_panel_adds_up(): void
    {
        config(['pos.senior_pwd_category_ids' => []]); // every category gets Senior / PWD
        $serum = $this->makeProduct('Test Near Serum', 120, [[10, 10, 5]]);    // near expiry: −12.00 normally
        $makeup = $this->makeProduct('Test Fresh Makeup', 150, [[300, 10, 2]]);
        $this->post("/pos/cart/{$serum->product_id}");
        $this->post("/pos/cart/{$makeup->product_id}");
        $this->post("/pos/cart/{$makeup->product_id}/increase");
        $this->post("/pos/cart/{$makeup->product_id}/increase");

        $order = app(\App\Services\CartService::class)->summary();
        // No discount picked: 570.00 − 12.00 = 558.00.
        $this->assertSame([570.0, 12.0, 558.0], [$order['subtotal'], $order['discount_total'], $order['total']]);
        // Senior / PWD: 20% beats 10%, so the serum's near-expiry discount is replaced: 570.00 − 0 − 114.00 = 456.00.
        $this->assertSame([0.0, 114.0, 456.0], [$order['senior_near_total'], $order['senior_discount'], $order['senior_total']]);
        $this->assertTrue($order['discounts'][0]['replaced']);
        $this->assertSame(round($order['subtotal'] - $order['senior_near_total'] - $order['senior_discount'], 2), $order['senior_total']);

        $html = $this->get('/pos')->assertOk()->getContent();
        $this->assertSame(['Near-expiry discount (auto) Test Near Serum 10% −12.00'], $this->linesOf($html, 'none'));
        $this->assertSame([
            '~Near-expiry discount (auto) ~Test Near Serum 10% replaced by Senior/PWD ~−12.00', // crossed out, not counted
            'Senior / PWD discount (20%) −114.00',
        ], $this->linesOf($html, 'senior'));

        // Paying as Senior gives the same total as the panel shows.
        $sale = app(SaleService::class)->pay(auth()->user(), [$serum->product_id => 1, $makeup->product_id => 3], 500,
            ['type' => 'SENIOR', 'id_number' => 'SC-1234', 'customer_name' => 'Ana Cruz']);
        $this->assertSame('456.00', (string) $sale->total_amount);
    }

    public function test_near_expiry_is_kept_when_the_product_does_not_get_senior_pwd(): void
    {
        $serum = $this->makeProduct('Test Near Serum', 120, [[10, 10, 5]]);
        $makeup = $this->makeProduct('Test Fresh Makeup', 150, [[300, 10, 2]]);
        config(['pos.senior_pwd_category_ids' => [$makeup->category_id]]); // only the makeup's category qualifies
        $this->post("/pos/cart/{$serum->product_id}");
        $this->post("/pos/cart/{$makeup->product_id}");
        $this->post("/pos/cart/{$makeup->product_id}/increase");
        $this->post("/pos/cart/{$makeup->product_id}/increase");

        // Senior / PWD: the serum keeps its 12.00; the makeup gets 20% of 450.00 = 90.00. 570 − 12 − 90 = 468.
        $order = app(\App\Services\CartService::class)->summary();
        $this->assertSame([12.0, 90.0, 468.0], [$order['senior_near_total'], $order['senior_discount'], $order['senior_total']]);
        $this->assertFalse($order['discounts'][0]['replaced']);

        $html = $this->get('/pos')->getContent();
        $this->assertSame([
            'Near-expiry discount (auto) Test Near Serum 10% −12.00',
            'Senior / PWD discount (20%) −90.00',
        ], $this->linesOf($html, 'senior'));
    }

    public function test_payment_script_switches_the_panel_to_the_senior_version(): void
    {
        $this->post('/pos/cart/'.$this->makeProduct('Test Ajax Makeup', 150, [[300, 5, 1]])->product_id);

        $this->get('/pos')->assertSee("orderPanel.classList.toggle('is-senior', senior)", false);
        $css = file_get_contents(public_path('css/jeanrose.css'));
        $this->assertStringContainsString('.jr-order-panel:not(.is-senior) .jr-when-senior { display: none !important; }', $css);
        $this->assertStringContainsString('.jr-order-panel.is-senior .jr-when-none { display: none !important; }', $css);
    }

    // ---------- Senior / PWD: the near-expiry ROWS switch to full price too ----------

    // What the cashier sees in the order panel in one mode ('none' or 'senior'): the row amounts, the subtotal,
    // the discounts that are counted (crossed-out ones left out) and the total (the payment script shows
    // data-total or data-total-senior there).
    private function panelAs(string $html, string $mode): array
    {
        $other = $mode === 'none' ? 'senior' : 'none';
        $money = fn (string $text) => (float) str_replace([',', '₱', '−'], '', trim($text));

        // Leave out what the panel hides in this mode, and what is crossed out (not counted).
        $html = preg_replace('/<(span|small|div) class="[^"]*\bjr-when-'.$other.'\b[^"]*"[^>]*>.*?<\/\1>/s', '', $html);
        $html = preg_replace('/<s(?=[\s>]).*?<\/s>/s', '', $html);

        preg_match_all('/data-testid="line-amount">(.*?)<\/div>/s', $html, $rows);
        preg_match('/<span>Subtotal<\/span>\s*<span class="fw-bold">([^<]+)<\/span>/', $html, $subtotal);
        preg_match_all('/<div class="jr-discount-line[^"]*"[^>]*>.*?<span class="fw-bold">([^<]*)<\/span>/s', $html, $discounts);
        preg_match('/data-total'.($mode === 'senior' ? '-senior' : '').'="([0-9.]+)"/', $html, $total);

        return [
            'rows' => array_map(fn ($row) => $money(strip_tags($row)), $rows[1]),
            'subtotal' => $money($subtotal[1]),
            'discounts' => array_values(array_filter(array_map($money, $discounts[1]))),
            'total' => (float) $total[1],
            'senior_note' => substr_count($html, 'Senior/PWD applies'),
        ];
    }

    // Rows − (nothing) = Subtotal − the near-expiry discount counted; that − Senior/PWD = Total.
    private function assertPanelAddsUp(array $panel, float $seniorDiscount): void
    {
        $rows = round(array_sum($panel['rows']), 2);
        $this->assertSame($panel['total'], round($rows - $seniorDiscount, 2), 'Rows − Senior/PWD must equal the Total.');
        $this->assertSame($panel['total'], round($panel['subtotal'] - array_sum($panel['discounts']), 2), 'Subtotal − discounts shown must equal the Total.');
    }

    public function test_near_expiry_rows_switch_to_full_price_when_senior_pwd_is_picked(): void
    {
        config(['pos.senior_pwd_category_ids' => []]);
        $serum = $this->makeProduct('Test Near Serum', 120, [[10, 10, 5]]);   // near expiry: ₱108.00 normally
        $makeup = $this->makeProduct('Test Fresh Makeup', 150, [[300, 10, 2]]);
        $this->post("/pos/cart/{$serum->product_id}");
        $this->post("/pos/cart/{$makeup->product_id}");
        $this->post("/pos/cart/{$makeup->product_id}/increase");
        $this->post("/pos/cart/{$makeup->product_id}/increase");

        $line = app(\App\Services\CartService::class)->summary()['lines'][0];
        $this->assertSame([108.0, 120.0, true], [$line['line_total'], $line['senior_line_total'], $line['senior_applies']]);

        $html = $this->get('/pos')->assertOk()->getContent();

        // None: Serum ₱108.00, no note. 108 + 450 = 558 = 570 − 12.
        $none = $this->panelAs($html, 'none');
        $this->assertSame([[108.0, 450.0], 570.0, [12.0], 558.0, 0],
            [$none['rows'], $none['subtotal'], $none['discounts'], $none['total'], $none['senior_note']]);
        $this->assertPanelAddsUp($none, 0);

        // Senior / PWD: Serum ₱120.00 with "Senior/PWD applies". 120 + 450 = 570; 570 − 114 = 456.
        $senior = $this->panelAs($html, 'senior');
        $this->assertSame([[120.0, 450.0], 570.0, [114.0], 456.0, 1],
            [$senior['rows'], $senior['subtotal'], $senior['discounts'], $senior['total'], $senior['senior_note']]);
        $this->assertPanelAddsUp($senior, 114.0);

        // Back to None is the same page with .is-senior removed: the None version is still there, unchanged.
        $this->assertStringContainsString('<span class="jr-when-none">108.00</span>', $html);
        $this->assertStringContainsString('<span class="jr-when-senior">120.00</span>', $html);
    }

    public function test_rows_keep_the_near_expiry_price_when_senior_pwd_does_not_replace_it(): void
    {
        $serum = $this->makeProduct('Test Near Serum', 120, [[10, 10, 5]]);
        $makeup = $this->makeProduct('Test Fresh Makeup', 150, [[300, 10, 2]]);
        config(['pos.senior_pwd_category_ids' => [$makeup->category_id]]); // the serum's category does not qualify
        $this->post("/pos/cart/{$serum->product_id}");
        $this->post("/pos/cart/{$makeup->product_id}");
        $this->post("/pos/cart/{$makeup->product_id}/increase");
        $this->post("/pos/cart/{$makeup->product_id}/increase");

        $html = $this->get('/pos')->getContent();
        $senior = $this->panelAs($html, 'senior');
        // Serum stays ₱108.00 (no note); 108 + 450 = 558 = 570 − 12; 558 − 90 = 468.
        $this->assertSame([[108.0, 450.0], [12.0, 90.0], 468.0, 0],
            [$senior['rows'], $senior['discounts'], $senior['total'], $senior['senior_note']]);
        $this->assertPanelAddsUp($senior, 90.0);
        $this->assertPanelAddsUp($this->panelAs($html, 'none'), 0);
    }

    public function test_after_a_cart_change_without_reload_the_new_panel_has_both_versions(): void
    {
        config(['pos.senior_pwd_category_ids' => []]);
        $serum = $this->makeProduct('Test Near Serum', 120, [[10, 10, 5]]);
        $this->post("/pos/cart/{$serum->product_id}");

        // The JSON panel from + has the rows in both versions; the payment script re-applies the mode after the swap.
        $panel = $this->post("/pos/cart/{$serum->product_id}/increase", [], self::AJAX)->json('panel');
        $this->assertStringContainsString('<span class="jr-when-none">216.00</span>', $panel);
        $this->assertStringContainsString('<span class="jr-when-senior">240.00</span>', $panel);
        $this->assertStringContainsString('Senior/PWD applies', $panel);
    }
}
