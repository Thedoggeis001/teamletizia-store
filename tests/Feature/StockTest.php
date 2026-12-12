<?php

namespace Tests\Feature;

use App\Exceptions\StoreException;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->makeUser();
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

    private function makePhysical(?int $stock = null, float $price = 20): Product
    {
        return Product::forceCreate([
            'name' => 'Poster',
            'description' => 'Test',
            'type' => 'physical',
            'base_price' => $price,
            'is_active' => true,
            'weight_grams' => 200,
            'stock_quantity' => $stock,
        ]);
    }

    private function makeVariant(Product $product, string $name, ?int $stock): ProductVariant
    {
        return ProductVariant::forceCreate([
            'product_id' => $product->id,
            'name' => $name,
            'price' => null,
            'additional_cost' => null,
            'stock_quantity' => $stock,
        ]);
    }

    private function makeCart(?User $user = null): Order
    {
        return Order::forceCreate([
            'user_id' => ($user ?? $this->customer)->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);
    }

    /** Prepara il pagamento e simula il webhook di Stripe */
    private function pay(Order $order): Order
    {
        $order = $this->withShippingAddress($order);
        $order->prepareForPayment();
        $order->refresh()->markAsPaid('pi_test_' . uniqid());

        return $order->fresh();
    }

    /* =======================
     * CARRELLO
     * ======================= */

    public function test_unlimited_stock_has_no_limit(): void
    {
        $product = $this->makePhysical(null);
        $order = $this->makeCart();

        $order->addProduct($product, Order::MAX_QUANTITY_PER_ITEM);

        $this->assertSame(Order::MAX_QUANTITY_PER_ITEM, (int) $order->items()->first()->quantity);
    }

    public function test_you_cannot_add_more_than_the_stock(): void
    {
        $product = $this->makePhysical(2);
        $order = $this->makeCart();

        $order->addProduct($product, 2);

        try {
            $order->fresh()->addProduct($product, 1);
            $this->fail('Adding more than the stock should be refused.');
        } catch (StoreException $e) {
            $this->assertStringContainsString('Only 2 left', $e->getMessage());
        }

        $this->assertSame(2, (int) $order->items()->first()->quantity);
    }

    public function test_out_of_stock_products_cannot_be_added(): void
    {
        $product = $this->makePhysical(0);

        $this->expectException(StoreException::class);
        $this->expectExceptionMessage('out of stock');

        $this->makeCart()->addProduct($product, 1);
    }

    public function test_each_variant_has_its_own_stock(): void
    {
        $product = $this->makePhysical(null);
        $small = $this->makeVariant($product, 'S', 1);
        $medium = $this->makeVariant($product, 'M', 5);

        $order = $this->makeCart();
        $order->addProduct($product, 1, $small->id);
        $order->fresh()->addProduct($product, 3, $medium->id);

        try {
            $order->fresh()->addProduct($product, 1, $small->id);
            $this->fail('The S variant has only 1 piece.');
        } catch (StoreException $e) {
            $this->assertStringContainsString('Poster (S)', $e->getMessage());
        }

        $this->assertSame(2, $order->items()->count());
    }

    public function test_a_physical_product_with_variants_needs_a_variant(): void
    {
        $product = $this->makePhysical(null);
        $this->makeVariant($product, 'S', 3);

        $this->expectException(StoreException::class);
        $this->expectExceptionMessage('choose a variant');

        $this->makeCart()->addProduct($product, 1);
    }

    /* =======================
     * PAGAMENTO
     * ======================= */

    public function test_payment_is_refused_if_the_stock_ran_out_after_adding(): void
    {
        $product = $this->makePhysical(3);
        $order = $this->makeCart();
        $order->addProduct($product, 2);

        // Nel frattempo l'admin abbassa la quantità
        $product->forceFill(['stock_quantity' => 1])->save();

        $order = $this->withShippingAddress($order);

        try {
            $order->prepareForPayment();
            $this->fail('Payment should be refused.');
        } catch (StoreException $e) {
            $this->assertStringContainsString('Only 1 left', $e->getMessage());
        }

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
    }

    public function test_stock_goes_down_only_when_the_order_is_paid(): void
    {
        $product = $this->makePhysical(5);
        $sized = $this->makePhysical(null);
        $large = $this->makeVariant($sized, 'L', 4);

        $order = $this->makeCart();
        $order->addProduct($product, 2);
        $order->fresh()->addProduct($sized, 1, $large->id);

        // Nel carrello non cambia niente
        $this->assertSame(5, $product->fresh()->stock_quantity);
        $this->assertSame(4, $large->fresh()->stock_quantity);

        $order = $this->pay($order);

        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertFalse($order->needs_attention);
        $this->assertSame(3, $product->fresh()->stock_quantity);
        $this->assertSame(3, $large->fresh()->stock_quantity);
    }

    public function test_a_repeated_payment_event_does_not_deduct_twice(): void
    {
        $product = $this->makePhysical(5);
        $order = $this->makeCart();
        $order->addProduct($product, 2);

        $order = $this->pay($order);
        $order->markAsPaid('pi_test_again');

        $this->assertSame(3, $product->fresh()->stock_quantity);
    }

    public function test_paying_the_last_piece_twice_flags_the_second_order(): void
    {
        $product = $this->makePhysical(1);

        $first = $this->makeCart();
        $first->addProduct($product, 1);

        $second = $this->makeCart($this->makeUser());
        $second->addProduct($product, 1);

        // Entrambi avviano il pagamento quando c'è ancora 1 pezzo
        $first = $this->withShippingAddress($first);
        $second = $this->withShippingAddress($second);
        $first->prepareForPayment();
        $second->prepareForPayment();

        $first->refresh()->markAsPaid('pi_first');
        $second->refresh()->markAsPaid('pi_second');

        $first->refresh();
        $second->refresh();

        $this->assertFalse($first->needs_attention);
        $this->assertSame(Order::STATUS_PAID, $second->status);
        $this->assertTrue($second->needs_attention);
        $this->assertStringContainsString('Not enough stock', (string) $second->attention_note);
        $this->assertSame(0, $product->fresh()->stock_quantity);
    }

    /* =======================
     * NEGOZIO
     * ======================= */

    public function test_the_shop_shows_low_stock_and_out_of_stock(): void
    {
        StoreSetting::setValue(StoreSetting::LOW_STOCK_THRESHOLD, '3');

        $product = $this->makePhysical(null);
        $this->makeVariant($product, 'A', 2);
        $this->makeVariant($product, 'B', 0);
        $this->makeVariant($product, 'C', 10);
        $this->makeVariant($product, 'D', null);

        $this->getJson("/api/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.is_sold_out', false)
            ->assertJsonPath('data.variants.0.stock_status', 'low_stock')
            ->assertJsonPath('data.variants.0.stock_left', 2)
            ->assertJsonPath('data.variants.1.stock_status', 'out_of_stock')
            ->assertJsonPath('data.variants.2.stock_status', 'in_stock')
            ->assertJsonPath('data.variants.2.stock_left', null)
            ->assertJsonPath('data.variants.3.stock_status', 'in_stock');

        // Senza soglia "Only X left" non si mostra mai
        StoreSetting::setValue(StoreSetting::LOW_STOCK_THRESHOLD, '');

        $this->getJson("/api/products/{$product->id}")
            ->assertJsonPath('data.variants.0.stock_status', 'in_stock')
            ->assertJsonPath('data.variants.0.stock_left', null);
    }

    public function test_the_shop_list_marks_sold_out_products(): void
    {
        $soldOut = $this->makePhysical(0);
        $available = $this->makePhysical(4);

        $allVariantsOut = $this->makePhysical(null);
        $this->makeVariant($allVariantsOut, 'S', 0);
        $this->makeVariant($allVariantsOut, 'M', 0);

        $products = collect($this->getJson('/api/products')->assertOk()->json('data.data'))->keyBy('id');

        $this->assertTrue($products[$soldOut->id]['is_sold_out']);
        $this->assertFalse($products[$available->id]['is_sold_out']);
        $this->assertTrue($products[$allVariantsOut->id]['is_sold_out']);
    }

    /* =======================
     * ADMIN
     * ======================= */

    public function test_admin_sets_the_stock_of_products_and_variants(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        $id = $this->postJson('/api/admin/products', [
            'name' => 'Mug',
            'type' => 'physical',
            'base_price' => 12,
            'weight_grams' => 350,
            'stock_quantity' => 7,
        ])->assertCreated()->assertJsonPath('data.stock_quantity', 7)->json('data.id');

        // Vuoto = illimitato
        $this->putJson("/api/admin/products/{$id}", ['stock_quantity' => null])
            ->assertOk()
            ->assertJsonPath('data.stock_quantity', null);

        // Negativo: non valido
        $this->putJson("/api/admin/products/{$id}", ['stock_quantity' => -1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['stock_quantity']);

        // I digitali non hanno magazzino
        $this->postJson('/api/admin/products', [
            'name' => 'Game',
            'type' => 'digital',
            'base_price' => 20,
            'stock_quantity' => 5,
        ])->assertCreated()->assertJsonPath('data.stock_quantity', null);

        // Varianti
        $variantId = $this->postJson("/api/admin/products/{$id}/variants", [
            'name' => 'Large',
            'stock_quantity' => 3,
        ])->assertCreated()->assertJsonPath('data.stock_quantity', 3)->json('data.id');

        $this->putJson("/api/admin/variants/{$variantId}", ['stock_quantity' => 0])
            ->assertOk()
            ->assertJsonPath('data.stock_quantity', 0);
    }

    public function test_admin_sets_the_low_stock_threshold(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        $this->getJson('/api/admin/settings')
            ->assertOk()
            ->assertJsonPath('data.low_stock_threshold', null);

        $this->putJson('/api/admin/settings', ['low_stock_threshold' => 5])
            ->assertOk()
            ->assertJsonPath('data.low_stock_threshold', 5);

        $this->putJson('/api/admin/settings', ['low_stock_threshold' => null])
            ->assertOk()
            ->assertJsonPath('data.low_stock_threshold', null);

        $this->putJson('/api/admin/settings', ['low_stock_threshold' => -1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['low_stock_threshold']);
    }

    public function test_only_admins_can_change_the_settings(): void
    {
        Sanctum::actingAs($this->customer);

        $this->getJson('/api/admin/settings')->assertForbidden();
        $this->putJson('/api/admin/settings', ['low_stock_threshold' => 5])->assertForbidden();
    }
}