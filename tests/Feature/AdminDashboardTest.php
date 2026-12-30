<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\ProductVariant;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->customer = $this->makeUser();
        $this->admin = $this->makeUser(true);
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

    private function physical(string $name, ?int $stock, bool $active = true): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'description' => 'Test',
            'type' => 'physical',
            'base_price' => 20,
            'is_active' => $active,
            'weight_grams' => 300,
            'stock_quantity' => $stock,
        ]);
    }

    private function variant(Product $product, string $name, ?int $stock): ProductVariant
    {
        return ProductVariant::forceCreate([
            'product_id' => $product->id,
            'name' => $name,
            'stock_quantity' => $stock,
        ]);
    }

    private function digital(int $keys): Product
    {
        $product = Product::forceCreate([
            'name' => 'Game ' . uniqid(),
            'description' => 'Test',
            'type' => 'digital',
            'base_price' => 20,
            'is_active' => true,
        ]);

        for ($i = 0; $i < $keys; $i++) {
            ProductKey::forceCreate([
                'product_id' => $product->id,
                'key_value' => 'KEY-' . uniqid() . '-' . $i,
                'is_used' => false,
            ]);
        }

        return $product;
    }

    /** Ordine digitale pagato (markAsPaid assegna le key che trova) */
    private function paidDigitalOrder(Product $product, int $quantity): Order
    {
        $order = Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        $order->addProduct($product, $quantity);
        $order->markAsPaid('pi_test_' . uniqid());

        return $order->fresh();
    }

    private function getDashboard()
    {
        Sanctum::actingAs($this->admin);

        return $this->getJson('/api/admin/dashboard')->assertOk();
    }

    /* =======================
     * MAGAZZINO
     * ======================= */

    public function test_stock_lists_out_of_stock_and_low_stock_items(): void
    {
        StoreSetting::setValue(StoreSetting::LOW_STOCK_THRESHOLD, '3');

        $this->physical('Mug', 2);            // in esaurimento
        $this->physical('Poster', 0);         // esaurito
        $this->physical('Sticker', 10);       // ok
        $this->physical('Pin', null);         // illimitato
        $this->physical('Old shirt', 0, false); // disattivato: non conta

        $shirt = $this->physical('T-shirt', null);
        $this->variant($shirt, 'S', 1);       // in esaurimento
        $this->variant($shirt, 'M', 0);       // esaurito
        $this->variant($shirt, 'L', null);    // illimitato

        $this->digital(0);                    // i digitali non contano nel magazzino

        $stock = $this->getDashboard()->json('data.stock');

        $this->assertSame(3, $stock['threshold']);
        $this->assertSame(2, $stock['out_of_stock_count']);
        $this->assertSame(2, $stock['low_stock_count']);

        $out = collect($stock['out_of_stock'])->map(fn ($row) => $row['product_name'] . ($row['variant_name'] ? " {$row['variant_name']}" : ''))->sort()->values()->all();
        $this->assertSame(['Poster', 'T-shirt M'], $out);

        // In esaurimento: dal meno disponibile
        $this->assertSame('T-shirt', $stock['low_stock'][0]['product_name']);
        $this->assertSame('S', $stock['low_stock'][0]['variant_name']);
        $this->assertSame(1, $stock['low_stock'][0]['stock']);
        $this->assertSame('Mug', $stock['low_stock'][1]['product_name']);
    }

    public function test_without_a_threshold_only_out_of_stock_items_are_listed(): void
    {
        $this->physical('Mug', 1);
        $this->physical('Poster', 0);

        $stock = $this->getDashboard()->json('data.stock');

        $this->assertNull($stock['threshold']);
        $this->assertSame(0, $stock['low_stock_count']);
        $this->assertSame(1, $stock['out_of_stock_count']);
    }

    /* =======================
     * KEY MANCANTI E VENDITE
     * ======================= */

    public function test_missing_keys_and_sales_of_the_last_30_days(): void
    {
        $withoutKeys = $this->paidDigitalOrder($this->digital(0), 2); // 2 key mancanti, 40 €
        $this->paidDigitalOrder($this->digital(1), 1);                 // key assegnata, 20 €

        Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 100,
        ]);

        $data = $this->getDashboard()->json('data');

        $this->assertSame(1, $data['missing_keys']['orders_count']);
        $this->assertSame(2, $data['missing_keys']['keys_missing']);
        $this->assertSame($withoutKeys->id, $data['missing_keys']['orders'][0]['order_id']);
        $this->assertSame(2, $data['missing_keys']['orders'][0]['missing']);

        $this->assertSame(2, $data['sales_last_30_days']['orders']);
        $this->assertEquals(60, $data['sales_last_30_days']['revenue']);
    }

    public function test_an_empty_store_returns_zeros(): void
    {
        $data = $this->getDashboard()->json('data');

        $this->assertSame(0, $data['sales_last_30_days']['orders']);
        $this->assertSame(0, $data['stock']['out_of_stock_count']);
        $this->assertSame(0, $data['missing_keys']['orders_count']);
        $this->assertSame([], $data['missing_keys']['orders']);
    }

    public function test_only_admins_can_see_the_dashboard(): void
    {
        $this->getJson('/api/admin/dashboard')->assertUnauthorized();

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/admin/dashboard')->assertForbidden();
    }
}