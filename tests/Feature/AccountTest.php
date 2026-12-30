<?php

namespace Tests\Feature;

use App\Mail\AccountDeletedMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->customer = $this->makeUser('customer@example.com');
    }

    /* =======================
     * DATI DI PROVA
     * ======================= */

    private function makeUser(string $email): User
    {
        $user = User::create([
            'name' => 'Simone Test',
            'email' => $email,
            'password' => Hash::make('password123'),
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function product(string $type): Product
    {
        return Product::forceCreate([
            'name' => $type === 'digital' ? 'Game' : 'Poster',
            'description' => 'Test',
            'type' => $type,
            'base_price' => 20,
            'is_active' => true,
            'weight_grams' => $type === 'physical' ? 300 : null,
        ]);
    }

    private function order(User $user, string $status, array $extra = []): Order
    {
        return Order::forceCreate(array_merge([
            'user_id' => $user->id,
            'status' => $status,
            'total_amount' => 20,
            'paid_at' => $status === Order::STATUS_PAID ? now() : null,
        ], $extra));
    }

    private function item(Order $order, Product $product): void
    {
        OrderItem::forceCreate([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 20,
            'product_name' => $product->name,
        ]);
    }

    private function deliveredPhysicalOrder(User $user): Order
    {
        $order = $this->order($user, Order::STATUS_PAID, [
            'shipping_name' => 'Simone Test',
            'shipping_line1' => 'Via Roma 1',
            'shipping_postal_code' => '00100',
            'shipping_city' => 'Roma',
            'shipping_country' => 'IT',
            'shipping_phone' => '+39 333 0000000',
            'shipping_status' => 'delivered',
            'tracking_number' => 'TRACK123',
            'admin_note' => 'Secret internal note',
        ]);

        $this->item($order, $this->product('physical'));

        return $order;
    }

    private function paidDigitalOrderWithKey(User $user): Order
    {
        $product = $this->product('digital');
        $order = $this->order($user, Order::STATUS_PAID);
        $this->item($order, $product);

        ProductKey::forceCreate([
            'product_id' => $product->id,
            'order_id' => $order->id,
            'key_value' => 'KEY-ABC-123',
            'is_used' => true,
            'used_at' => now(),
        ]);

        return $order;
    }

    /* =======================
     * ESPORTAZIONE
     * ======================= */

    public function test_export_contains_account_orders_and_keys_but_no_internal_notes(): void
    {
        $physical = $this->deliveredPhysicalOrder($this->customer);
        $this->paidDigitalOrderWithKey($this->customer);
        $this->deliveredPhysicalOrder($this->makeUser('other@example.com'));

        Sanctum::actingAs($this->customer);

        $response = $this->getJson('/api/account/export')->assertOk();

        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));

        $this->assertSame('customer@example.com', $response->json('account.email'));
        $this->assertCount(2, $response->json('orders'));
        $this->assertSame($physical->id, $response->json('orders.0.id'));
        $this->assertSame('Via Roma 1', $response->json('orders.0.shipping_address.line1'));
        $this->assertSame('Poster', $response->json('orders.0.items.0.product_name'));
        $this->assertSame('KEY-ABC-123', $response->json('orders.1.keys.0.key_value'));

        $this->assertStringNotContainsString('Secret internal note', $response->getContent());
        $this->assertStringNotContainsString('other@example.com', $response->getContent());
    }

    /* =======================
     * CANCELLAZIONE
     * ======================= */

    public function test_deleting_needs_the_right_password(): void
    {
        Sanctum::actingAs($this->customer);

        $this->deleteJson('/api/account', ['password' => 'wrong-password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        $this->assertNotNull(User::find($this->customer->id));
    }

    public function test_deleting_keeps_orders_without_personal_data(): void
    {
        $userId = $this->customer->id;
        $this->customer->createToken('phone');

        $physical = $this->deliveredPhysicalOrder($this->customer);
        $digital = $this->paidDigitalOrderWithKey($this->customer);

        $cart = $this->order($this->customer, Order::STATUS_PENDING);
        $this->item($cart, $this->product('digital'));

        Sanctum::actingAs($this->customer);

        $this->deleteJson('/api/account', ['password' => 'password123'])
            ->assertOk()
            ->assertJsonPath('success', true);

        // Account e sessioni spariti
        $this->assertNull(User::find($userId));
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $userId)->count());

        // Il carrello è cancellato
        $this->assertNull(Order::find($cart->id));

        // Gli ordini pagati restano, senza dati personali
        $physical->refresh();
        $this->assertNull($physical->user_id);
        $this->assertNull($physical->shipping_name);
        $this->assertNull($physical->shipping_line1);
        $this->assertNull($physical->shipping_phone);
        $this->assertNull($physical->tracking_number);
        $this->assertNull($physical->admin_note);
        $this->assertSame('IT', $physical->shipping_country);
        $this->assertSame(Order::STATUS_PAID, $physical->status);

        $this->assertNull($digital->fresh()->user_id);
        $this->assertSame($digital->id, ProductKey::where('key_value', 'KEY-ABC-123')->value('order_id'));

        Mail::assertSent(AccountDeletedMail::class, 1);
    }

    public function test_deleting_is_refused_with_an_order_still_to_ship(): void
    {
        $order = $this->deliveredPhysicalOrder($this->customer);
        $order->forceFill(['shipping_status' => 'to_ship'])->save();

        Sanctum::actingAs($this->customer);

        $this->deleteJson('/api/account', ['password' => 'password123'])->assertStatus(422);

        $this->assertNotNull(User::find($this->customer->id));
        $this->assertSame('Via Roma 1', $order->fresh()->shipping_line1);
        Mail::assertNothingSent();
    }

    public function test_deleting_is_refused_while_a_payment_is_in_progress(): void
    {
        $this->order($this->customer, Order::STATUS_AWAITING_PAYMENT);

        Sanctum::actingAs($this->customer);

        $this->deleteJson('/api/account', ['password' => 'password123'])->assertStatus(422);

        $this->assertNotNull(User::find($this->customer->id));
    }

    public function test_export_and_delete_require_login(): void
    {
        $this->getJson('/api/account/export')->assertUnauthorized();
        $this->deleteJson('/api/account', ['password' => 'password123'])->assertUnauthorized();
    }
}