<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminSalesTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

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

    private function makeProduct(string $name): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'description' => 'Test',
            'type' => 'physical',
            'base_price' => 10,
            'is_active' => true,
            'weight_grams' => 300,
        ]);
    }

    private function paidOrder(float $total, $paidAt, array $extra = []): Order
    {
        return Order::forceCreate(array_merge([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PAID,
            'total_amount' => $total,
            'paid_at' => $paidAt,
            'discount_amount' => 0,
            'shipping_amount' => 0,
        ], $extra));
    }

    private function addItem(Order $order, Product $product, int $quantity, float $unitPrice): void
    {
        OrderItem::forceCreate([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'product_name' => $product->name,
        ]);
    }

    /**
     * Oggi 30 € (sconto 2, spedizione 5), 3 giorni fa 20 €, 20 giorni fa 10 €,
     * 60 giorni fa 40 €, vecchio ordine senza data 15 €; carrello e pagamento fallito non contano.
     */
    private function seedSales(): void
    {
        $poster = $this->makeProduct('Poster');
        $game = $this->makeProduct('Game');

        $today = $this->paidOrder(30, now(), ['discount_amount' => 2, 'shipping_amount' => 5]);
        $this->addItem($today, $poster, 2, 10);
        $this->addItem($today, $game, 1, 7);

        $threeDaysAgo = $this->paidOrder(20, now()->subDays(3));
        $this->addItem($threeDaysAgo, $poster, 2, 10);

        $twentyDaysAgo = $this->paidOrder(10, now()->subDays(20));
        $this->addItem($twentyDaysAgo, $game, 1, 10);

        $sixtyDaysAgo = $this->paidOrder(40, now()->subDays(60));
        $this->addItem($sixtyDaysAgo, $game, 4, 10);

        $withoutDate = $this->paidOrder(15, null);
        $this->addItem($withoutDate, $poster, 1, 15);

        $cart = Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 100,
        ]);
        $this->addItem($cart, $poster, 9, 10);

        Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_FAILED,
            'total_amount' => 100,
        ]);
    }

    private function getSales()
    {
        Sanctum::actingAs($this->admin);

        return $this->getJson('/api/admin/sales')->assertOk();
    }

    /* =======================
     * TOTALI PER PERIODO
     * ======================= */

    public function test_periods_count_only_paid_orders(): void
    {
        $this->seedSales();

        $data = $this->getSales()->json('data');

        $this->assertSame(1, $data['periods']['today']['orders']);
        $this->assertEquals(30, $data['periods']['today']['revenue']);
        $this->assertEquals(2, $data['periods']['today']['discounts']);
        $this->assertEquals(5, $data['periods']['today']['shipping']);

        $this->assertSame(2, $data['periods']['last_7_days']['orders']);
        $this->assertEquals(50, $data['periods']['last_7_days']['revenue']);

        $this->assertSame(3, $data['periods']['last_30_days']['orders']);
        $this->assertEquals(60, $data['periods']['last_30_days']['revenue']);
        $this->assertEquals(20, $data['periods']['last_30_days']['average_order']);

        // Il totale comprende anche il vecchio ordine senza data di pagamento
        $this->assertSame(5, $data['periods']['all_time']['orders']);
        $this->assertEquals(115, $data['periods']['all_time']['revenue']);
        $this->assertEquals(23, $data['periods']['all_time']['average_order']);

        $this->assertSame(1, $data['orders_without_payment_date']);
    }

    public function test_daily_chart_has_thirty_days_ending_today(): void
    {
        $this->seedSales();

        $daily = $this->getSales()->json('data.daily');

        $this->assertCount(30, $daily);

        $last = end($daily);
        $this->assertSame(now('Europe/Rome')->toDateString(), $last['date']);
        $this->assertSame(1, $last['orders']);
        $this->assertEquals(30, $last['revenue']);

        $this->assertEquals(60, collect($daily)->sum('revenue'));
    }

    /* =======================
     * PRODOTTI PIÙ VENDUTI
     * ======================= */

    public function test_top_products_are_ranked_by_units_sold(): void
    {
        $this->seedSales();

        $top = $this->getSales()->json('data.top_products');

        // Ultimi 30 giorni: Poster 4 pezzi (40 €), Game 2 pezzi (17 €)
        $this->assertSame('Poster', $top['last_30_days'][0]['name']);
        $this->assertSame(4, $top['last_30_days'][0]['units_sold']);
        $this->assertEquals(40, $top['last_30_days'][0]['gross_revenue']);
        $this->assertSame('Game', $top['last_30_days'][1]['name']);
        $this->assertSame(2, $top['last_30_days'][1]['units_sold']);

        // Da sempre: Game 6 pezzi (57 €), Poster 5 pezzi (55 €); il carrello non conta
        $this->assertSame('Game', $top['all_time'][0]['name']);
        $this->assertSame(6, $top['all_time'][0]['units_sold']);
        $this->assertEquals(57, $top['all_time'][0]['gross_revenue']);
        $this->assertSame('Poster', $top['all_time'][1]['name']);
        $this->assertSame(5, $top['all_time'][1]['units_sold']);
    }

    /* =======================
     * NEGOZIO VUOTO E ACCESSI
     * ======================= */

    public function test_an_empty_store_returns_zeros(): void
    {
        $data = $this->getSales()->json('data');

        $this->assertSame(0, $data['periods']['all_time']['orders']);
        $this->assertEquals(0, $data['periods']['all_time']['revenue']);
        $this->assertEquals(0, $data['periods']['all_time']['average_order']);
        $this->assertCount(30, $data['daily']);
        $this->assertSame([], $data['top_products']['all_time']);
    }

    public function test_only_admins_can_see_sales(): void
    {
        $this->getJson('/api/admin/sales')->assertUnauthorized();

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/admin/sales')->assertForbidden();
    }
}