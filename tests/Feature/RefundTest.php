<?php

namespace Tests\Feature;

use App\Mail\OrderRefundedMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\Refund;
use App\Models\User;
use App\Services\StripeRefundClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_test_secret';

    private User $customer;
    private User $admin;
    private FakeStripeRefundClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);

        // Stripe finto: nessuna chiamata vera
        $this->stripe = new FakeStripeRefundClient();
        $this->app->instance(StripeRefundClient::class, $this->stripe);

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

        $user->forceFill(['email_verified_at' => now(), 'is_admin' => $admin])->save();

        return $user;
    }

    /** Ordine pagato con Stripe: 2 key di un gioco da 20 € = 40 € */
    private function paidOrder(): Order
    {
        $product = Product::forceCreate([
            'name' => 'Game',
            'description' => 'Test',
            'type' => 'digital',
            'base_price' => 20,
            'is_active' => true,
        ]);

        for ($i = 0; $i < 2; $i++) {
            ProductKey::forceCreate([
                'product_id' => $product->id,
                'key_value' => 'KEY-' . uniqid() . '-' . $i,
                'is_used' => false,
            ]);
        }

        $order = Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        $order->addProduct($product, 2);
        $order->prepareForPayment();
        $order->refresh()->markAsPaid('pi_test_' . uniqid());

        return $order->fresh();
    }

    private function refund(Order $order, array $body): TestResponse
    {
        Sanctum::actingAs($this->admin);

        return $this->postJson("/api/admin/orders/{$order->id}/refund", $body);
    }

    private function sendRefundWebhook(string $type, array $refund): TestResponse
    {
        $payload = json_encode([
            'id' => 'evt_' . uniqid(),
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => array_merge(['object' => 'refund'], $refund)],
        ]);

        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", self::WEBHOOK_SECRET);

        return $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload);
    }

    private function customerKeys(Order $order): array
    {
        Sanctum::actingAs($this->customer);

        return $this->getJson("/api/orders/{$order->id}/keys")->assertOk()->json();
    }

    /* =======================
     * RIMBORSO TOTALE E PARZIALE
     * ======================= */

    public function test_a_full_refund_revokes_the_keys_and_emails_the_customer(): void
    {
        $order = $this->paidOrder();
        $this->assertEquals(40, (float) $order->total_amount);

        $this->refund($order, ['type' => 'full', 'reason' => 'Changed mind'])
            ->assertOk()
            ->assertJsonPath('refundable', 0);

        $order->refresh();
        $this->assertSame('full', $order->refund_status);
        $this->assertEquals(40, (float) $order->refunded_amount);
        $this->assertSame(Order::STATUS_PAID, $order->status);

        $this->assertSame(4000, $this->stripe->calls[0]['amountCents']);
        $this->assertSame($order->payment_reference, $this->stripe->calls[0]['paymentIntent']);
        $this->assertStringStartsWith('refund-', $this->stripe->calls[0]['idempotencyKey']);

        $this->assertSame(0, ProductKey::where('order_id', $order->id)->whereNull('revoked_at')->count());
        $this->assertSame([], $this->customerKeys($order));

        Mail::assertSent(OrderRefundedMail::class, 1);
    }

    public function test_a_partial_refund_keeps_the_keys(): void
    {
        $order = $this->paidOrder();

        $this->refund($order, ['type' => 'partial', 'amount' => 10])
            ->assertOk()
            ->assertJsonPath('refundable', 30);

        $order->refresh();
        $this->assertSame('partial', $order->refund_status);
        $this->assertEquals(10, (float) $order->refunded_amount);
        $this->assertCount(2, $this->customerKeys($order));
    }

    public function test_partial_refunds_cannot_exceed_the_amount_paid(): void
    {
        $order = $this->paidOrder();

        $this->refund($order, ['type' => 'partial', 'amount' => 10])->assertOk();
        $this->refund($order, ['type' => 'partial', 'amount' => 35])->assertStatus(422);
        $this->refund($order, ['type' => 'partial', 'amount' => 30])->assertOk();

        $order->refresh();
        $this->assertSame('full', $order->refund_status);
        $this->assertEquals(40, (float) $order->refunded_amount);
        $this->assertCount(2, $this->stripe->calls);
    }

    public function test_an_order_cannot_be_refunded_twice(): void
    {
        $order = $this->paidOrder();

        $this->refund($order, ['type' => 'full'])->assertOk();
        $this->refund($order, ['type' => 'full'])->assertStatus(422);

        $this->assertCount(1, $this->stripe->calls);
        Mail::assertSent(OrderRefundedMail::class, 1);
    }

    /* =======================
     * ERRORI E WEBHOOK
     * ======================= */

    public function test_a_stripe_error_marks_the_refund_as_failed(): void
    {
        $order = $this->paidOrder();
        $this->stripe->fail = true;

        $this->refund($order, ['type' => 'full'])->assertStatus(422);

        $this->assertSame(Refund::STATUS_FAILED, Refund::where('order_id', $order->id)->value('status'));
        $this->assertNull($order->fresh()->refund_status);
        Mail::assertNothingSent();

        // Sistemato il problema, il rimborso si può rifare
        $this->stripe->fail = false;
        $this->refund($order, ['type' => 'full'])->assertOk();
        $this->assertSame('full', $order->fresh()->refund_status);
    }

    public function test_a_pending_refund_is_completed_by_the_webhook_only_once(): void
    {
        $order = $this->paidOrder();
        $this->stripe->status = 'pending';

        $this->refund($order, ['type' => 'full'])->assertOk();
        $this->assertNull($order->fresh()->refund_status);

        $refund = Refund::where('order_id', $order->id)->firstOrFail();

        $event = [
            'id' => $refund->stripe_refund_id,
            'amount' => 4000,
            'status' => 'succeeded',
            'payment_intent' => $order->payment_reference,
            'metadata' => ['refund_id' => (string) $refund->id, 'order_id' => (string) $order->id],
        ];

        $this->sendRefundWebhook('refund.updated', $event)->assertOk();
        $this->sendRefundWebhook('refund.updated', $event)->assertOk();

        $order->refresh();
        $this->assertSame('full', $order->refund_status);
        $this->assertEquals(40, (float) $order->refunded_amount);
        Mail::assertSent(OrderRefundedMail::class, 1);
    }

    public function test_a_refund_made_in_the_stripe_dashboard_is_recorded(): void
    {
        $order = $this->paidOrder();

        $this->sendRefundWebhook('refund.created', [
            'id' => 're_dashboard_1',
            'amount' => 1000,
            'status' => 'succeeded',
            'payment_intent' => $order->payment_reference,
            'metadata' => [],
        ])->assertOk();

        $refund = Refund::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(Refund::SOURCE_STRIPE, $refund->source);
        $this->assertEquals(10, (float) $refund->amount);
        $this->assertSame('partial', $order->fresh()->refund_status);
        $this->assertCount(0, $this->stripe->calls);
    }

    public function test_old_test_orders_without_stripe_cannot_be_refunded(): void
    {
        $order = $this->paidOrder();
        $order->forceFill(['payment_reference' => 'TEST-123'])->save();

        $this->refund($order, ['type' => 'full'])->assertStatus(422);
        $this->assertCount(0, $this->stripe->calls);
    }

    public function test_refund_validation_and_admin_only(): void
    {
        $order = $this->paidOrder();

        $this->refund($order, ['type' => 'partial'])->assertStatus(422)->assertJsonValidationErrors(['amount']);
        $this->refund($order, ['type' => 'something'])->assertStatus(422)->assertJsonValidationErrors(['type']);

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/admin/orders/{$order->id}/refund", ['type' => 'full'])->assertForbidden();

        $this->assertCount(0, $this->stripe->calls);
    }

    public function test_the_admin_list_can_show_refunded_orders(): void
    {
        $refunded = $this->paidOrder();
        $this->paidOrder();

        $this->refund($refunded, ['type' => 'partial', 'amount' => 5])->assertOk();

        $this->getJson('/api/admin/orders?filter=refunded')
            ->assertOk()
            ->assertJsonPath('counts.refunded', 1)
            ->assertJsonPath('data.data.0.id', $refunded->id);
    }
}

/** Stripe finto per i test: registra le richieste, non chiama niente */
class FakeStripeRefundClient extends StripeRefundClient
{
    public array $calls = [];
    public string $status = 'succeeded';
    public bool $fail = false;

    public function create(string $paymentIntent, int $amountCents, array $metadata, string $idempotencyKey): array
    {
        if ($this->fail) {
            throw new RuntimeException('Refund declined');
        }

        $this->calls[] = compact('paymentIntent', 'amountCents', 'metadata', 'idempotencyKey');

        return ['id' => 're_test_' . count($this->calls) . '_' . uniqid(), 'status' => $this->status];
    }
}