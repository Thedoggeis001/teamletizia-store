<?php

namespace Tests\Feature;

use App\Mail\OrderShippedMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShipmentTest extends TestCase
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

    private function makeCart(): Order
    {
        return Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);
    }

    /** Ordine pagato con un prodotto fisico */
    private function paidPhysicalOrder(): Order
    {
        $product = Product::forceCreate([
            'name' => 'Poster',
            'description' => 'Test',
            'type' => 'physical',
            'base_price' => 20,
            'is_active' => true,
            'weight_grams' => 300,
        ]);

        $order = $this->makeCart();
        $order->addProduct($product, 2);
        $order = $this->withShippingAddress($order);
        $order->prepareForPayment();
        $order->refresh()->markAsPaid('pi_test_' . uniqid());

        return $order->fresh();
    }

    /** Ordine pagato con solo un prodotto digitale */
    private function paidDigitalOrder(): Order
    {
        $game = Product::forceCreate([
            'name' => 'Game',
            'description' => 'Test',
            'type' => 'digital',
            'base_price' => 20,
            'is_active' => true,
        ]);

        ProductKey::forceCreate(['product_id' => $game->id, 'key_value' => 'KEY-' . uniqid(), 'is_used' => false]);

        $order = $this->makeCart();
        $order->addProduct($game, 1);
        $order->prepareForPayment();
        $order->refresh()->markAsPaid('pi_test_' . uniqid());

        return $order->fresh();
    }

    private function shipData(array $overrides = []): array
    {
        return array_merge([
            'carrier' => 'Poste Italiane',
            'tracking_number' => 'RR123456789IT',
            'tracking_url' => 'https://www.poste.it/cerca/index.html#/risultati-spedizioni/RR123456789IT',
        ], $overrides);
    }

    /* =======================
     * ELENCO
     * ======================= */

    public function test_the_admin_list_shows_only_paid_orders_with_physical_products(): void
    {
        $physical = $this->paidPhysicalOrder();
        $digital = $this->paidDigitalOrder();
        $cart = $this->makeCart();

        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/admin/shipments')
            ->assertOk()
            ->assertJsonPath('counts.to_ship', 1)
            ->assertJsonPath('counts.shipped', 0);

        $ids = collect($response->json('data.data'))->pluck('id')->all();

        $this->assertContains($physical->id, $ids);
        $this->assertNotContains($digital->id, $ids);
        $this->assertNotContains($cart->id, $ids);
    }

    public function test_the_list_can_be_filtered_and_searched(): void
    {
        $first = $this->paidPhysicalOrder();
        $second = $this->paidPhysicalOrder();

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/shipments/{$first->id}/ship", $this->shipData())->assertOk();

        $shipped = collect($this->getJson('/api/admin/shipments?status=shipped')->json('data.data'))->pluck('id')->all();
        $this->assertSame([$first->id], $shipped);

        $toShip = collect($this->getJson('/api/admin/shipments')->json('data.data'))->pluck('id')->all();
        $this->assertSame([$second->id], $toShip);

        $found = collect($this->getJson("/api/admin/shipments?status=all&q={$second->id}")->json('data.data'))->pluck('id')->all();
        $this->assertContains($second->id, $found);
    }

    /* =======================
     * SPEDITO
     * ======================= */

    public function test_shipping_saves_the_tracking_and_emails_the_customer_once(): void
    {
        $order = $this->paidPhysicalOrder();

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/shipments/{$order->id}/ship", $this->shipData())
            ->assertOk()
            ->assertJsonPath('data.shipping_status', 'shipped')
            ->assertJsonPath('data.shipping_carrier', 'Poste Italiane')
            ->assertJsonPath('data.tracking_number', 'RR123456789IT');

        $this->assertNotNull($order->fresh()->shipped_at);
        Mail::assertSent(OrderShippedMail::class, 1);

        // Correggere il tracking non rimanda l'email
        $this->postJson("/api/admin/shipments/{$order->id}/ship", $this->shipData(['tracking_number' => 'RR999IT']))
            ->assertOk()
            ->assertJsonPath('data.tracking_number', 'RR999IT');

        Mail::assertSent(OrderShippedMail::class, 1);
    }

    public function test_shipping_without_notifying_sends_no_email(): void
    {
        $order = $this->paidPhysicalOrder();

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/shipments/{$order->id}/ship", $this->shipData(['notify' => false]))
            ->assertOk()
            ->assertJsonPath('data.shipping_status', 'shipped');

        Mail::assertNotSent(OrderShippedMail::class);
        $this->assertNull($order->fresh()->shipped_email_sent_at);
    }

    public function test_ship_validation(): void
    {
        $order = $this->paidPhysicalOrder();

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/shipments/{$order->id}/ship", ['tracking_number' => 'X'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['carrier']);

        $this->postJson("/api/admin/shipments/{$order->id}/ship", $this->shipData(['tracking_url' => 'javascript:alert(1)']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tracking_url']);

        $this->assertSame('to_ship', $order->fresh()->shipping_status);
    }

    public function test_carts_and_digital_orders_cannot_be_shipped(): void
    {
        $cart = $this->makeCart();
        $digital = $this->paidDigitalOrder();

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/shipments/{$cart->id}/ship", $this->shipData())->assertStatus(422);
        $this->postJson("/api/admin/shipments/{$digital->id}/ship", $this->shipData())->assertStatus(422);
        $this->getJson("/api/admin/shipments/{$digital->id}")->assertNotFound();

        Mail::assertNotSent(OrderShippedMail::class);
    }

    /* =======================
     * CONSEGNATO
     * ======================= */

    public function test_delivery_comes_after_shipping(): void
    {
        $order = $this->paidPhysicalOrder();

        Sanctum::actingAs($this->admin);

        // Non ancora spedito
        $this->postJson("/api/admin/shipments/{$order->id}/deliver")->assertStatus(422);

        $this->postJson("/api/admin/shipments/{$order->id}/ship", $this->shipData())->assertOk();

        $this->postJson("/api/admin/shipments/{$order->id}/deliver")
            ->assertOk()
            ->assertJsonPath('data.shipping_status', 'delivered');

        $this->assertNotNull($order->fresh()->delivered_at);

        // Dopo la consegna il tracking non si cambia più
        $this->postJson("/api/admin/shipments/{$order->id}/ship", $this->shipData())->assertStatus(422);
    }

    /* =======================
     * CLIENTE
     * ======================= */

    public function test_the_customer_sees_the_tracking_in_my_orders(): void
    {
        $order = $this->paidPhysicalOrder();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/admin/shipments/{$order->id}/ship", $this->shipData())->assertOk();

        Sanctum::actingAs($this->customer);

        $this->getJson("/api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('shipping_status', 'shipped')
            ->assertJsonPath('tracking_number', 'RR123456789IT');
    }

    public function test_the_shipped_email_contains_the_tracking(): void
    {
        $order = $this->paidPhysicalOrder();
        $order->forceFill([
            'shipping_carrier' => 'Poste Italiane',
            'tracking_number' => 'RR123456789IT',
            'tracking_url' => 'https://example.com/track/RR123456789IT',
            'shipping_status' => 'shipped',
        ])->save();

        $html = (new OrderShippedMail($order->fresh()))->render();

        $this->assertStringContainsString('RR123456789IT', $html);
        $this->assertStringContainsString('Poste Italiane', $html);
        $this->assertStringContainsString('Track your parcel', $html);
        $this->assertStringContainsString('Poster', $html);
    }

    public function test_only_admins_can_manage_shipments(): void
    {
        $order = $this->paidPhysicalOrder();

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/admin/shipments')->assertForbidden();
        $this->postJson("/api/admin/shipments/{$order->id}/ship", $this->shipData())->assertForbidden();

        $this->assertSame('to_ship', $order->fresh()->shipping_status);
    }
}