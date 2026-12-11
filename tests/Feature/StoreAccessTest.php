<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StoreAccessTest extends TestCase
{
    use RefreshDatabase;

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
            // is_admin non è "fillable" (per sicurezza): va impostato a parte
            $user->forceFill(['is_admin' => true])->save();
        }

        return $user;
    }

    private function makeProduct(bool $active = true): Product
    {
        return Product::forceCreate([
            'name' => 'Physical product',
            'description' => 'Test',
            'type' => 'physical',
            'base_price' => 20,
            'is_active' => $active,
        ]);
    }

    private function makeOrder(User $user, string $status, ?Product $product = null): Order
    {
        $order = Order::forceCreate([
            'user_id' => $user->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        if ($product) {
            $order->addProduct($product, 1);
        }

        $order->forceFill([
            'status' => $status,
            'paid_at' => $status === Order::STATUS_PAID ? now() : null,
        ])->save();

        return $order->fresh();
    }

    private function assertDenied(int $status): void
    {
        $this->assertContains($status, [403, 404], "Expected 403 or 404, got {$status}.");
    }

    /* =======================
     * ORDINI DEL CLIENTE
     * ======================= */

    public function test_my_orders_shows_paid_orders_but_not_carts(): void
    {
        $user = $this->makeUser();
        $paid = $this->makeOrder($user, Order::STATUS_PAID);
        $this->makeOrder($user, Order::STATUS_PENDING);
        $this->makeOrder($user, Order::STATUS_AWAITING_PAYMENT);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/orders');

        $response->assertOk();
        $response->assertJsonCount(1);
        $response->assertJsonPath('0.id', $paid->id);
    }

    public function test_my_orders_does_not_show_other_customers_orders(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $this->makeOrder($other, Order::STATUS_PAID);

        Sanctum::actingAs($user);

        $this->getJson('/api/orders')->assertOk()->assertJsonCount(0);
    }

    public function test_a_customer_cannot_see_another_customers_order_or_keys(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $order = $this->makeOrder($other, Order::STATUS_PAID);

        Sanctum::actingAs($user);

        $this->assertDenied($this->getJson("/api/orders/{$order->id}")->status());
        $this->assertDenied($this->getJson("/api/orders/{$order->id}/keys")->status());
    }

    public function test_a_customer_cannot_use_another_customers_cart(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $product = $this->makeProduct();
        $cart = $this->makeOrder($other, Order::STATUS_PENDING);

        Sanctum::actingAs($user);

        $this->assertDenied($this->getJson("/api/cart/{$cart->id}")->status());

        $this->assertDenied($this->postJson("/api/cart/{$cart->id}/items", [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->status());

        $this->assertSame(0, $cart->items()->count());
    }

    public function test_store_routes_require_login(): void
    {
        $this->getJson('/api/orders')->assertUnauthorized();
        $this->postJson('/api/cart')->assertUnauthorized();
    }

    /* =======================
     * ADMIN: ELIMINA / DISATTIVA
     * ======================= */

    public function test_admin_cannot_delete_a_sold_product(): void
    {
        $admin = $this->makeUser(true);
        $customer = $this->makeUser();
        $product = $this->makeProduct();
        $this->makeOrder($customer, Order::STATUS_PAID, $product);

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/admin/products/{$product->id}")->assertStatus(409);

        $this->assertNotNull(Product::find($product->id));
    }

    public function test_admin_can_delete_a_product_that_was_never_sold(): void
    {
        $admin = $this->makeUser(true);
        $product = $this->makeProduct();

        Sanctum::actingAs($admin);

        $this->deleteJson("/api/admin/products/{$product->id}")->assertOk();

        $this->assertNull(Product::find($product->id));
    }

    public function test_a_deactivated_product_disappears_from_the_shop(): void
    {
        $admin = $this->makeUser(true);
        $product = $this->makeProduct();

        Sanctum::actingAs($admin);

        $this->putJson("/api/admin/products/{$product->id}", ['is_active' => false])->assertOk();

        $this->assertFalse((bool) $product->fresh()->is_active);
        $this->getJson("/api/products/{$product->id}")->assertNotFound();
    }
}