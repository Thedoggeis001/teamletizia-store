<?php

namespace Tests\Feature;

use App\Exceptions\StoreException;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OrderPaymentTest extends TestCase
{
    use RefreshDatabase;

    /* =======================
     * DATI DI PROVA
     * ======================= */

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Customer',
            'email' => 'customer' . uniqid() . '@example.com',
            'password' => Hash::make('password123'),
        ]);
    }

    /** Carrello vuoto con indirizzo di spedizione (spedizione a 0 € nei test) */
    private function makeCart(?User $user = null): Order
    {
        $order = Order::forceCreate([
            'user_id' => ($user ?? $this->makeUser())->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        return $this->withShippingAddress($order);
    }

    private function makeProduct(string $type = 'digital', float $price = 20, bool $active = true): Product
    {
        return Product::forceCreate([
            'name' => ucfirst($type) . ' product',
            'description' => 'Test product',
            'type' => $type,
            'base_price' => $price,
            'is_active' => $active,
        ]);
    }

    private function addKeys(Product $product, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            ProductKey::forceCreate([
                'product_id' => $product->id,
                'key_value' => "KEY-{$product->id}-{$i}-" . uniqid(),
                'is_used' => false,
            ]);
        }
    }

    private function assignedKeysCount(Order $order): int
    {
        return ProductKey::where('order_id', $order->id)->count();
    }

    /* =======================
     * PREPARAZIONE AL PAGAMENTO
     * ======================= */

    public function test_prepare_for_payment_fixes_prices_names_and_locks_the_cart(): void
    {
        $product = $this->makeProduct('physical', 20);

        $variant = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'name' => 'Deluxe',
            'price' => null,
            'additional_cost' => 5,
        ]);

        $order = $this->makeCart();
        $order->addProduct($product, 2, $variant->id);

        $order->prepareForPayment();
        $order->refresh();

        $this->assertSame(Order::STATUS_AWAITING_PAYMENT, $order->status);
        $this->assertEquals(50.00, (float) $order->total_amount);

        $item = $order->items()->first();
        $this->assertEquals(25.00, (float) $item->unit_price);
        $this->assertSame('Physical product', $item->product_name);
        $this->assertSame('Deluxe', $item->variant_name);
    }

    public function test_prepare_for_payment_refuses_a_sold_out_digital_product(): void
    {
        $product = $this->makeProduct('digital', 20);
        $order = $this->makeCart();
        $order->addProduct($product, 1);

        try {
            $order->prepareForPayment();
            $this->fail('A sold out product should not be payable.');
        } catch (StoreException $e) {
            $this->assertStringContainsString('sold out', $e->getMessage());
        }

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
    }

    public function test_prepare_for_payment_refuses_a_product_deactivated_after_adding_it(): void
    {
        $product = $this->makeProduct('physical', 20);
        $order = $this->makeCart();
        $order->addProduct($product, 1);

        $product->forceFill(['is_active' => false])->save();

        $this->expectException(StoreException::class);
        $order->prepareForPayment();
    }

    public function test_an_inactive_product_cannot_be_added_to_the_cart(): void
    {
        $product = $this->makeProduct('physical', 20, false);
        $order = $this->makeCart();

        $this->expectException(StoreException::class);
        $order->addProduct($product, 1);
    }

    public function test_orders_below_the_stripe_minimum_are_refused(): void
    {
        $product = $this->makeProduct('physical', 0);
        $order = $this->makeCart();
        $order->addProduct($product, 1);

        $this->expectException(StoreException::class);
        $order->prepareForPayment();
    }

    /* =======================
     * CARRELLO BLOCCATO E SBLOCCO
     * ======================= */

    public function test_the_cart_cannot_be_changed_while_a_payment_is_in_progress(): void
    {
        $product = $this->makeProduct('physical', 20);
        $order = $this->makeCart();
        $order->addProduct($product, 1);
        $order->prepareForPayment();

        try {
            $order->fresh()->addProduct($product, 1);
            $this->fail('The cart should be locked during payment.');
        } catch (StoreException $e) {
            $this->assertStringContainsString('payment is in progress', $e->getMessage());
        }

        $this->assertSame(1, (int) $order->items()->sum('quantity'));
    }

    public function test_release_to_pending_unlocks_the_cart(): void
    {
        $product = $this->makeProduct('physical', 20);
        $order = $this->makeCart();
        $order->addProduct($product, 1);
        $order->prepareForPayment();

        $order->fresh()->releaseToPending();
        $order->refresh();

        $this->assertSame(Order::STATUS_PENDING, $order->status);
        $this->assertNull($order->stripe_session_id);
        $this->assertNull($order->items()->first()->unit_price);

        // Di nuovo modificabile
        $order->addProduct($product, 1);
        $this->assertSame(2, (int) $order->items()->sum('quantity'));
    }

    /* =======================
     * PAGAMENTO CONFERMATO (webhook)
     * ======================= */

    public function test_mark_as_paid_assigns_keys_only_once(): void
    {
        $product = $this->makeProduct('digital', 20);
        $this->addKeys($product, 3);

        $order = $this->makeCart();
        $order->addProduct($product, 2);
        $order->prepareForPayment();

        $order->fresh()->markAsPaid('pi_test_123', 'cs_test_123', 4000);
        $order->refresh();

        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('pi_test_123', $order->payment_reference);
        $this->assertFalse($order->needs_attention);
        $this->assertSame(2, $this->assignedKeysCount($order));

        // Stripe può inviare lo stesso evento due volte: niente key in più
        $order->markAsPaid('pi_test_123', 'cs_test_123', 4000);

        $this->assertSame(2, $this->assignedKeysCount($order));
        $this->assertSame(1, ProductKey::where('product_id', $product->id)->where('is_used', false)->count());
    }

    public function test_mark_as_paid_with_missing_keys_flags_the_order(): void
    {
        $product = $this->makeProduct('digital', 20);
        $this->addKeys($product, 2);

        $order = $this->makeCart();
        $order->addProduct($product, 2);
        $order->prepareForPayment();

        // Un altro acquisto prende una key mentre il cliente è su Stripe
        ProductKey::where('product_id', $product->id)->first()->forceFill([
            'is_used' => true,
            'used_at' => now(),
        ])->save();

        $order->fresh()->markAsPaid('pi_test_456', 'cs_test_456', 4000);
        $order->refresh();

        // Il cliente ha pagato: l'ordine è comunque pagato, ma da controllare
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertTrue($order->needs_attention);
        $this->assertStringContainsString('Missing keys', $order->attention_note);
        $this->assertSame(1, $this->assignedKeysCount($order));
    }

    public function test_mark_as_paid_with_a_different_amount_flags_the_order(): void
    {
        $product = $this->makeProduct('physical', 20);

        $order = $this->makeCart();
        $order->addProduct($product, 1);
        $order->prepareForPayment();

        $order->fresh()->markAsPaid('pi_test_789', 'cs_test_789', 100);
        $order->refresh();

        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertTrue($order->needs_attention);
        $this->assertStringContainsString('differs from order total', $order->attention_note);
    }

    public function test_attention_note_is_never_sent_to_the_customer(): void
    {
        $order = $this->makeCart();
        $order->forceFill(['attention_note' => 'Internal note'])->save();

        $this->assertArrayNotHasKey('attention_note', $order->fresh()->toArray());
    }
}