<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AbandonedCartsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::create([
            'name' => 'Customer',
            'email' => 'customer@example.com',
            'password' => Hash::make('password123'),
        ]);

        $this->product = Product::forceCreate([
            'name' => 'Poster',
            'description' => 'Test',
            'type' => 'physical',
            'base_price' => 20,
            'is_active' => true,
        ]);
    }

    /** Ordine con lo stato e l'età indicati (con o senza prodotti) */
    private function makeOrder(string $status, $lastChange, bool $withItems = true): Order
    {
        $order = Order::forceCreate([
            'user_id' => $this->user->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        if ($withItems) {
            $order->addProduct($this->product, 1);
        }

        DB::table('orders')->where('id', $order->id)->update([
            'status' => $status,
            'paid_at' => $status === Order::STATUS_PAID ? $lastChange : null,
            'updated_at' => $lastChange,
        ]);

        return $order->fresh();
    }

    private function runCleanup(): void
    {
        $this->artisan('store:close-abandoned-carts')->assertSuccessful();
    }

    public function test_carts_with_products_untouched_for_30_days_are_closed(): void
    {
        $old = $this->makeOrder(Order::STATUS_PENDING, now()->subDays(31));
        $recent = $this->makeOrder(Order::STATUS_PENDING, now()->subDays(5));

        $this->runCleanup();

        $this->assertSame(Order::STATUS_CANCELLED, $old->fresh()->status);
        $this->assertSame(Order::STATUS_PENDING, $recent->fresh()->status);
    }

    public function test_old_empty_carts_are_deleted(): void
    {
        $oldEmpty = $this->makeOrder(Order::STATUS_PENDING, now()->subDays(2), false);
        $newEmpty = $this->makeOrder(Order::STATUS_PENDING, now()->subMinutes(10), false);

        $this->runCleanup();

        $this->assertNull(Order::find($oldEmpty->id));
        $this->assertNotNull(Order::find($newEmpty->id));
    }

    public function test_payments_stuck_for_a_day_are_unlocked(): void
    {
        $stuck = $this->makeOrder(Order::STATUS_AWAITING_PAYMENT, now()->subDays(2));
        $inProgress = $this->makeOrder(Order::STATUS_AWAITING_PAYMENT, now()->subMinutes(10));

        $this->runCleanup();

        $this->assertSame(Order::STATUS_PENDING, $stuck->fresh()->status);
        $this->assertSame(Order::STATUS_AWAITING_PAYMENT, $inProgress->fresh()->status);
    }

    public function test_paid_orders_are_never_touched(): void
    {
        $paid = $this->makeOrder(Order::STATUS_PAID, now()->subYear());

        $this->runCleanup();

        $this->assertSame(Order::STATUS_PAID, $paid->fresh()->status);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $old = $this->makeOrder(Order::STATUS_PENDING, now()->subDays(31));

        $this->artisan('store:close-abandoned-carts --dry-run')->assertSuccessful();

        $this->assertSame(Order::STATUS_PENDING, $old->fresh()->status);
    }

    public function test_adding_a_product_keeps_the_cart_alive(): void
    {
        $cart = $this->makeOrder(Order::STATUS_PENDING, now()->subDays(31));

        $cart->addProduct($this->product, 1);

        $this->runCleanup();

        $this->assertSame(Order::STATUS_PENDING, $cart->fresh()->status);
    }

    public function test_closed_carts_do_not_appear_in_my_orders(): void
    {
        $paid = $this->makeOrder(Order::STATUS_PAID, now()->subDay());
        $this->makeOrder(Order::STATUS_CANCELLED, now()->subDay());

        Sanctum::actingAs($this->user);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $paid->id);
    }
}