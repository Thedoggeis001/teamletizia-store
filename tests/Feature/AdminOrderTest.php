<?php

namespace Tests\Feature;

use App\Mail\KeysReadyMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminOrderTest extends TestCase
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

    private function makeDigital(int $keys = 0): Product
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
        $order->addProduct($product, 1);
        $order = $this->withShippingAddress($order);
        $order->prepareForPayment();
        $order->refresh()->markAsPaid('pi_test_' . uniqid());

        return $order->fresh();
    }

    private function paidDigitalOrder(): Order
    {
        $order = $this->makeCart();
        $order->addProduct($this->makeDigital(1), 1);
        $order->prepareForPayment();
        $order->refresh()->markAsPaid('pi_test_' . uniqid());

        return $order->fresh();
    }

    /** Ordine pagato senza key disponibili: risulta "da controllare" con 1 key mancante */
    private function paidOrderWithMissingKey(): Order
    {
        $order = $this->makeCart();
        $order->addProduct($this->makeDigital(0), 1);
        $order->markAsPaid('pi_test_' . uniqid());

        return $order->fresh();
    }

    /* =======================
     * ELENCO
     * ======================= */

    public function test_the_list_shows_only_paid_orders_with_counts(): void
    {
        $physical = $this->paidPhysicalOrder();
        $digital = $this->paidDigitalOrder();
        $missing = $this->paidOrderWithMissingKey();
        $cart = $this->makeCart();

        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/admin/orders')
            ->assertOk()
            ->assertJsonPath('counts.all', 3)
            ->assertJsonPath('counts.attention', 1)
            ->assertJsonPath('counts.shipping', 1)
            ->assertJsonPath('counts.digital', 2);

        $ids = collect($response->json('data.data'))->pluck('id')->all();

        $this->assertContains($physical->id, $ids);
        $this->assertContains($digital->id, $ids);
        $this->assertContains($missing->id, $ids);
        $this->assertNotContains($cart->id, $ids);
    }

    public function test_the_list_can_be_filtered_and_searched(): void
    {
        $this->paidPhysicalOrder();
        $digital = $this->paidDigitalOrder();
        $missing = $this->paidOrderWithMissingKey();

        Sanctum::actingAs($this->admin);

        $attention = collect($this->getJson('/api/admin/orders?filter=attention')->json('data.data'))->pluck('id')->all();
        $this->assertSame([$missing->id], $attention);

        $found = collect($this->getJson("/api/admin/orders?q={$digital->id}")->json('data.data'))->pluck('id')->all();
        $this->assertContains($digital->id, $found);
    }

    /* =======================
     * DETTAGLIO E CONTROLLO
     * ======================= */

    public function test_the_detail_shows_the_attention_note_and_missing_keys(): void
    {
        $order = $this->paidOrderWithMissingKey();

        Sanctum::actingAs($this->admin);

        $response = $this->getJson("/api/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.needs_attention', true)
            ->assertJsonPath('keys.0.needed', 1)
            ->assertJsonPath('keys.0.assigned', 0)
            ->assertJsonPath('keys.0.missing', 1);

        $this->assertNotEmpty($response->json('data.attention_note'));
    }

    public function test_carts_are_not_shown_as_orders(): void
    {
        $cart = $this->makeCart();

        Sanctum::actingAs($this->admin);

        $this->getJson("/api/admin/orders/{$cart->id}")->assertNotFound();
    }

    public function test_the_admin_can_mark_an_order_as_checked_with_a_private_note(): void
    {
        $order = $this->paidOrderWithMissingKey();

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/orders/{$order->id}/review", [
            'admin_note' => 'Scritto al cliente, key in arrivo.',
            'resolved' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.needs_attention', false)
            ->assertJsonPath('data.admin_note', 'Scritto al cliente, key in arrivo.');

        $this->assertNotNull($order->fresh()->attention_resolved_at);

        // Il cliente non vede mai la nota interna
        Sanctum::actingAs($this->customer);

        $customerView = $this->getJson("/api/orders/{$order->id}")->assertOk()->json();
        $this->assertArrayNotHasKey('admin_note', $customerView);
        $this->assertArrayNotHasKey('attention_note', $customerView);

        $list = $this->getJson('/api/orders')->assertOk()->json();
        $this->assertArrayNotHasKey('admin_note', $list[0]);
    }

    /* =======================
     * KEY MANCANTI
     * ======================= */

    public function test_missing_keys_can_be_assigned_and_the_customer_is_emailed(): void
    {
        $order = $this->paidOrderWithMissingKey();
        $productId = $order->items()->first()->product_id;

        // L'admin carica una nuova key
        ProductKey::forceCreate(['product_id' => $productId, 'key_value' => 'NEW-KEY-123', 'is_used' => false]);

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/orders/{$order->id}/assign-keys")
            ->assertOk()
            ->assertJsonPath('result.assigned', 1)
            ->assertJsonPath('result.still_missing', 0)
            ->assertJsonPath('keys.0.missing', 0);

        $this->assertSame($order->id, ProductKey::where('key_value', 'NEW-KEY-123')->value('order_id'));
        Mail::assertSent(KeysReadyMail::class, 1);

        // Una seconda volta non assegna niente e non manda altre email
        $this->postJson("/api/admin/orders/{$order->id}/assign-keys")
            ->assertOk()
            ->assertJsonPath('result.assigned', 0);

        Mail::assertSent(KeysReadyMail::class, 1);
    }

    public function test_assigning_without_free_keys_changes_nothing(): void
    {
        $order = $this->paidOrderWithMissingKey();

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/orders/{$order->id}/assign-keys")
            ->assertOk()
            ->assertJsonPath('result.assigned', 0)
            ->assertJsonPath('result.still_missing', 1);

        Mail::assertNotSent(KeysReadyMail::class);
    }

    public function test_the_keys_ready_email_contains_the_new_keys(): void
    {
        $order = $this->paidOrderWithMissingKey();

        $html = (new KeysReadyMail($order, [
            ['product_name' => 'Imperium Europae', 'key_value' => 'ABCD-EFGH-1234'],
        ]))->render();

        $this->assertStringContainsString('ABCD-EFGH-1234', $html);
        $this->assertStringContainsString('Imperium Europae', $html);
        $this->assertStringContainsString("#{$order->id}", $html);
    }

    public function test_only_admins_can_see_and_manage_orders(): void
    {
        $order = $this->paidOrderWithMissingKey();

        Sanctum::actingAs($this->customer);

        $this->getJson('/api/admin/orders')->assertForbidden();
        $this->getJson("/api/admin/orders/{$order->id}")->assertForbidden();
        $this->postJson("/api/admin/orders/{$order->id}/review", ['resolved' => true])->assertForbidden();
        $this->postJson("/api/admin/orders/{$order->id}/assign-keys")->assertForbidden();

        $this->assertTrue($order->fresh()->needs_attention);
    }
}