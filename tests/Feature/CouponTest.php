<?php

namespace Tests\Feature;

use App\Exceptions\StoreException;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CouponTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private Product $poster;   // €20, scontato dai coupon dei test
    private Product $tshirt;   // €30, NON scontato

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->makeUser();
        $this->poster = $this->makeProduct('Poster', 20);
        $this->tshirt = $this->makeProduct('T-shirt', 30);
    }

    /* =======================
     * DATI DI PROVA
     * ======================= */

    private function makeUser(bool $admin = false): User
    {
        $user = User::create([
            'name' => $admin ? 'Admin' : 'Customer',
            'email' => ($admin ? 'admin' : 'customer') . uniqid() . '@example.com',
            'password' => Hash::make('password123'),
        ]);

        if ($admin) {
            $user->forceFill(['is_admin' => true])->save();
        }

        return $user;
    }

    private function makeProduct(string $name, float $price): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'description' => 'Test',
            'type' => 'physical',
            'base_price' => $price,
            'is_active' => true,
        ]);
    }

    private function makeCoupon(array $attributes = [], ?array $productIds = null): Coupon
    {
        $coupon = Coupon::forceCreate(array_merge([
            'code' => 'WINTER20',
            'discount_type' => Coupon::TYPE_PERCENT,
            'discount_value' => 20,
            'is_active' => true,
            'once_per_customer' => false,
        ], $attributes));

        $coupon->products()->sync($productIds ?? [$this->poster->id]);

        return $coupon;
    }

    /** Carrello con indirizzo di spedizione (spedizione a 0 € nei test) */
    private function makeCart(array $lines, ?User $user = null): Order
    {
        $order = Order::forceCreate([
            'user_id' => ($user ?? $this->customer)->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        $order = $this->withShippingAddress($order);

        foreach ($lines as [$product, $quantity]) {
            $order->addProduct($product, $quantity);
        }

        return $order->fresh();
    }

    private function assertCouponRefused(Order $order, string $code, string $expectedMessage): void
    {
        try {
            $order->applyCoupon($code);
            $this->fail('The coupon should have been refused.');
        } catch (StoreException $e) {
            $this->assertStringContainsString($expectedMessage, $e->getMessage());
        }

        $this->assertNull($order->fresh()->coupon_id);
    }

    /* =======================
     * CALCOLO DELLO SCONTO
     * ======================= */

    public function test_a_percent_coupon_discounts_only_the_chosen_products(): void
    {
        $this->makeCoupon(); // -20% solo sul poster
        $order = $this->makeCart([[$this->poster, 1], [$this->tshirt, 1]]);

        $order->applyCoupon('WINTER20');
        $this->assertEquals(4.00, (float) $order->fresh()->discount_amount);

        $order->fresh()->prepareForPayment();
        $order->refresh();

        // 20 + 30 = 50, sconto 20% di 20 = 4 → 46
        $this->assertEquals(4.00, (float) $order->discount_amount);
        $this->assertEquals(46.00, (float) $order->total_amount);
        $this->assertSame('WINTER20', $order->coupon_code);
    }

    public function test_a_fixed_coupon_applies_once_per_order(): void
    {
        $this->makeCoupon(['code' => 'FIVE', 'discount_type' => Coupon::TYPE_FIXED, 'discount_value' => 5]);
        $order = $this->makeCart([[$this->poster, 3]]);

        $order->applyCoupon('FIVE');

        // 3 poster: -5 € in totale, non -15 €
        $this->assertEquals(5.00, (float) $order->fresh()->discount_amount);
    }

    public function test_the_discount_never_exceeds_the_price_of_the_discounted_products(): void
    {
        $this->makeCoupon(['code' => 'BIG', 'discount_type' => Coupon::TYPE_FIXED, 'discount_value' => 50]);
        $order = $this->makeCart([[$this->poster, 1], [$this->tshirt, 1]]);

        $order->applyCoupon('BIG');

        // Il poster costa 20: lo sconto si ferma a 20, la t-shirt resta a prezzo pieno
        $this->assertEquals(20.00, (float) $order->fresh()->discount_amount);
    }

    public function test_codes_are_not_case_sensitive(): void
    {
        $this->makeCoupon();
        $order = $this->makeCart([[$this->poster, 1]]);

        $order->applyCoupon('  winter20 ');

        $this->assertSame('WINTER20', $order->fresh()->coupon_code);
    }

    /* =======================
     * CODICI RIFIUTATI
     * ======================= */

    public function test_unknown_or_inactive_codes_are_refused(): void
    {
        $this->makeCoupon(['is_active' => false]);
        $order = $this->makeCart([[$this->poster, 1]]);

        $this->assertCouponRefused($order, 'NOPE', 'not valid');
        $this->assertCouponRefused($order, 'WINTER20', 'not valid');
    }

    public function test_codes_outside_their_dates_are_refused(): void
    {
        $this->makeCoupon(['code' => 'FUTURE', 'starts_at' => now()->addDay()]);
        $this->makeCoupon(['code' => 'PAST', 'ends_at' => now()->subDay()]);
        $order = $this->makeCart([[$this->poster, 1]]);

        $this->assertCouponRefused($order, 'FUTURE', 'not active yet');
        $this->assertCouponRefused($order, 'PAST', 'expired');
    }

    public function test_codes_for_products_not_in_the_cart_are_refused(): void
    {
        $this->makeCoupon(); // vale solo per il poster
        $order = $this->makeCart([[$this->tshirt, 1]]);

        $this->assertCouponRefused($order, 'WINTER20', "doesn't apply to the products in your cart");
    }

    public function test_the_minimum_order_counts_the_whole_cart(): void
    {
        $this->makeCoupon(['min_order_amount' => 30]);

        $small = $this->makeCart([[$this->poster, 1]]); // 20 < 30
        $this->assertCouponRefused($small, 'WINTER20', 'minimum order of €30.00');

        $big = $this->makeCart([[$this->poster, 1], [$this->tshirt, 1]]); // 50 ≥ 30
        $big->applyCoupon('WINTER20');
        $this->assertSame('WINTER20', $big->fresh()->coupon_code);
    }

    public function test_a_once_per_customer_code_cannot_be_reused(): void
    {
        $coupon = $this->makeCoupon(['once_per_customer' => true]);

        // Ordine già pagato con questo coupon
        Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PAID,
            'total_amount' => 16,
            'coupon_id' => $coupon->id,
            'coupon_code' => 'WINTER20',
            'paid_at' => now(),
        ]);

        $order = $this->makeCart([[$this->poster, 1]]);
        $this->assertCouponRefused($order, 'WINTER20', 'already used');

        // Un altro cliente invece può usarlo
        $otherCart = $this->makeCart([[$this->poster, 1]], $this->makeUser());
        $otherCart->applyCoupon('WINTER20');
        $this->assertSame('WINTER20', $otherCart->fresh()->coupon_code);
    }

    /* =======================
     * CARRELLO CHE CAMBIA
     * ======================= */

    public function test_removing_the_discounted_product_removes_the_coupon(): void
    {
        $this->makeCoupon();
        $order = $this->makeCart([[$this->poster, 1], [$this->tshirt, 1]]);
        $order->applyCoupon('WINTER20');

        $posterItem = $order->items()->where('product_id', $this->poster->id)->first();
        $order->fresh()->removeProductByItemId($posterItem->id);

        $order->refresh();
        $this->assertNull($order->coupon_id);
        $this->assertEquals(0.0, (float) $order->discount_amount);
    }

    public function test_adding_more_discounted_products_updates_the_discount(): void
    {
        $this->makeCoupon();
        $order = $this->makeCart([[$this->poster, 1]]);
        $order->applyCoupon('WINTER20');

        $order->fresh()->addProduct($this->poster, 1);

        // 2 poster = 40, 20% = 8
        $this->assertEquals(8.00, (float) $order->fresh()->discount_amount);
    }

    public function test_a_coupon_that_expired_after_being_applied_is_removed_at_checkout(): void
    {
        $coupon = $this->makeCoupon();
        $order = $this->makeCart([[$this->poster, 1]]);
        $order->applyCoupon('WINTER20');

        $coupon->forceFill(['ends_at' => now()->subMinute()])->save();

        try {
            $order->fresh()->prepareForPayment();
            $this->fail('Checkout should stop when the coupon is no longer valid.');
        } catch (StoreException $e) {
            $this->assertStringContainsString('WINTER20 was removed', $e->getMessage());
        }

        $order->refresh();
        $this->assertSame(Order::STATUS_PENDING, $order->status);
        $this->assertNull($order->coupon_id); // la rimozione resta salvata
    }

    public function test_paying_the_discounted_total_raises_no_problem(): void
    {
        $this->makeCoupon();
        $order = $this->makeCart([[$this->poster, 1], [$this->tshirt, 1]]);
        $order->applyCoupon('WINTER20');
        $order->fresh()->prepareForPayment();

        // Stripe incassa 46,00 € (50 - 4)
        $order->fresh()->markAsPaid('pi_test_coupon', null, 4600);

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertFalse($order->needs_attention);
    }

    /* =======================
     * API DEL CARRELLO
     * ======================= */

    public function test_the_customer_can_apply_and_remove_a_code_from_the_cart(): void
    {
        $this->makeCoupon();
        $order = $this->makeCart([[$this->poster, 1]]);

        Sanctum::actingAs($this->customer);

        $this->postJson("/api/cart/{$order->id}/coupon", ['code' => 'winter20'])
            ->assertOk()
            ->assertJsonPath('data.coupon_code', 'WINTER20')
            ->assertJsonPath('data.discount_amount', '4.00');

        $this->deleteJson("/api/cart/{$order->id}/coupon")
            ->assertOk()
            ->assertJsonPath('data.coupon_code', null);
    }

    public function test_an_invalid_code_returns_a_clear_message(): void
    {
        $order = $this->makeCart([[$this->poster, 1]]);

        Sanctum::actingAs($this->customer);

        $this->postJson("/api/cart/{$order->id}/coupon", ['code' => 'NOPE'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This discount code is not valid.');
    }

    public function test_a_customer_cannot_apply_a_code_to_someone_elses_cart(): void
    {
        $this->makeCoupon();
        $order = $this->makeCart([[$this->poster, 1]]);

        Sanctum::actingAs($this->makeUser());

        $this->postJson("/api/cart/{$order->id}/coupon", ['code' => 'WINTER20'])->assertForbidden();
        $this->assertNull($order->fresh()->coupon_id);
    }

    /* =======================
     * API DELL'ADMIN
     * ======================= */

    public function test_admin_can_create_a_coupon(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        $this->postJson('/api/admin/coupons', [
            'code' => ' spring10 ',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'once_per_customer' => true,
            'product_ids' => [$this->poster->id],
        ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'SPRING10')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.product_ids', [$this->poster->id]);
    }

    public function test_admin_coupon_validation(): void
    {
        $this->makeCoupon();
        Sanctum::actingAs($this->makeUser(true));

        // Codice già esistente
        $this->postJson('/api/admin/coupons', [
            'code' => 'winter20',
            'discount_type' => 'fixed',
            'discount_value' => 5,
            'product_ids' => [$this->poster->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);

        // Percentuale oltre 100 e nessun prodotto
        $this->postJson('/api/admin/coupons', [
            'code' => 'TOOMUCH',
            'discount_type' => 'percent',
            'discount_value' => 150,
            'product_ids' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['discount_value', 'product_ids']);

        // Fine prima dell'inizio
        $this->postJson('/api/admin/coupons', [
            'code' => 'DATES',
            'discount_type' => 'fixed',
            'discount_value' => 5,
            'starts_at' => now()->addDays(5)->toIso8601String(),
            'ends_at' => now()->addDay()->toIso8601String(),
            'product_ids' => [$this->poster->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['ends_at']);
    }

    public function test_admin_can_turn_a_coupon_on_and_off_for_a_product(): void
    {
        $coupon = $this->makeCoupon(); // vale per il poster
        Sanctum::actingAs($this->makeUser(true));

        // Dalla pagina della t-shirt: aggiungila al coupon
        $this->putJson("/api/admin/products/{$this->tshirt->id}/coupons/{$coupon->id}", ['applies' => true])
            ->assertOk();

        $this->getJson("/api/admin/products/{$this->tshirt->id}/coupons")
            ->assertOk()
            ->assertJsonPath('data.0.applies', true);

        // Toglierla di nuovo
        $this->putJson("/api/admin/products/{$this->tshirt->id}/coupons/{$coupon->id}", ['applies' => false])
            ->assertOk();

        // Il poster è l'ultimo prodotto: non si può togliere
        $this->putJson("/api/admin/products/{$this->poster->id}/coupons/{$coupon->id}", ['applies' => false])
            ->assertStatus(422);

        $this->assertSame([$this->poster->id], $coupon->fresh()->productIds());
    }

    public function test_admin_cannot_delete_a_coupon_used_in_a_paid_order(): void
    {
        $used = $this->makeCoupon();
        $unused = $this->makeCoupon(['code' => 'UNUSED']);

        Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PAID,
            'total_amount' => 16,
            'coupon_id' => $used->id,
            'coupon_code' => 'WINTER20',
            'paid_at' => now(),
        ]);

        Sanctum::actingAs($this->makeUser(true));

        $this->deleteJson("/api/admin/coupons/{$used->id}")->assertStatus(409);
        $this->deleteJson("/api/admin/coupons/{$unused->id}")->assertOk();

        $this->assertNotNull(Coupon::find($used->id));
        $this->assertNull(Coupon::find($unused->id));
    }
}