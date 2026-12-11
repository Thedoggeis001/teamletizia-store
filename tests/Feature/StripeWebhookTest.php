<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    /** Chiave finta, valida solo dentro i test */
    private const SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.webhook_secret' => self::SECRET]);
    }

    /* =======================
     * DATI DI PROVA
     * ======================= */

    /** Ordine con 1 prodotto digitale da €20, pronto per il pagamento (come dopo il Checkout) */
    private function makeOrderAwaitingPayment(string $sessionId = 'cs_test_1'): Order
    {
        $user = User::create([
            'name' => 'Customer',
            'email' => 'customer' . uniqid() . '@example.com',
            'password' => Hash::make('password123'),
        ]);

        $product = Product::forceCreate([
            'name' => 'Digital game',
            'description' => 'Test',
            'type' => 'digital',
            'base_price' => 20,
            'is_active' => true,
        ]);

        for ($i = 1; $i <= 2; $i++) {
            ProductKey::forceCreate([
                'product_id' => $product->id,
                'key_value' => "WEBHOOK-KEY-{$i}-" . uniqid(),
                'is_used' => false,
            ]);
        }

        $order = Order::forceCreate([
            'user_id' => $user->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        $order->addProduct($product, 1);
        $order->prepareForPayment();
        $order->forceFill(['stripe_session_id' => $sessionId])->save();

        return $order->fresh();
    }

    /** Evento Stripe "checkout.session.*" in formato JSON */
    private function event(string $type, array $session): string
    {
        return json_encode([
            'id' => 'evt_' . uniqid(),
            'object' => 'event',
            'type' => $type,
            'data' => [
                'object' => array_merge([
                    'object' => 'checkout.session',
                ], $session),
            ],
        ]);
    }

    /** Invia l'evento al webhook con una firma calcolata come fa Stripe */
    private function sendWebhook(string $payload, ?string $secret = self::SECRET): TestResponse
    {
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

        return $this->call(
            'POST',
            '/api/stripe/webhook',
            [],
            [],
            [],
            [
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            $payload
        );
    }

    private function paidSession(Order $order, array $overrides = []): array
    {
        return array_merge([
            'id' => $order->stripe_session_id,
            'payment_status' => 'paid',
            'payment_intent' => 'pi_test_' . $order->id,
            'amount_total' => 2000,
            'client_reference_id' => (string) $order->id,
            'metadata' => ['order_id' => (string) $order->id],
        ], $overrides);
    }

    /* =======================
     * TEST
     * ======================= */

    public function test_an_event_with_a_fake_signature_is_rejected(): void
    {
        $order = $this->makeOrderAwaitingPayment();

        $payload = $this->event('checkout.session.completed', $this->paidSession($order));

        $this->sendWebhook($payload, 'whsec_wrong_secret')->assertStatus(400);

        $this->assertSame(Order::STATUS_AWAITING_PAYMENT, $order->fresh()->status);
        $this->assertSame(0, ProductKey::where('order_id', $order->id)->count());
    }

    public function test_a_completed_payment_marks_the_order_as_paid_and_assigns_the_key(): void
    {
        $order = $this->makeOrderAwaitingPayment();

        $payload = $this->event('checkout.session.completed', $this->paidSession($order));

        $this->sendWebhook($payload)->assertOk();

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertSame('pi_test_' . $order->id, $order->payment_reference);
        $this->assertNotNull($order->paid_at);
        $this->assertFalse($order->needs_attention);
        $this->assertSame(1, ProductKey::where('order_id', $order->id)->count());
    }

    public function test_the_same_event_sent_twice_does_not_assign_extra_keys(): void
    {
        $order = $this->makeOrderAwaitingPayment();

        $payload = $this->event('checkout.session.completed', $this->paidSession($order));

        $this->sendWebhook($payload)->assertOk();
        $this->sendWebhook($payload)->assertOk();

        $this->assertSame(1, ProductKey::where('order_id', $order->id)->count());
    }

    public function test_a_completed_session_that_is_not_paid_yet_changes_nothing(): void
    {
        $order = $this->makeOrderAwaitingPayment();

        $payload = $this->event(
            'checkout.session.completed',
            $this->paidSession($order, ['payment_status' => 'unpaid'])
        );

        $this->sendWebhook($payload)->assertOk();

        $this->assertSame(Order::STATUS_AWAITING_PAYMENT, $order->fresh()->status);
        $this->assertSame(0, ProductKey::where('order_id', $order->id)->count());
    }

    public function test_an_expired_session_unlocks_the_cart(): void
    {
        $order = $this->makeOrderAwaitingPayment();

        $payload = $this->event('checkout.session.expired', [
            'id' => $order->stripe_session_id,
            'payment_status' => 'unpaid',
        ]);

        $this->sendWebhook($payload)->assertOk();

        $order->refresh();
        $this->assertSame(Order::STATUS_PENDING, $order->status);
        $this->assertNull($order->stripe_session_id);
    }

    public function test_a_payment_for_an_unknown_order_does_not_crash(): void
    {
        $payload = $this->event('checkout.session.completed', [
            'id' => 'cs_test_unknown',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_test_unknown',
            'amount_total' => 2000,
            'metadata' => ['order_id' => '999999'],
        ]);

        // 200: Stripe non deve riprovare all'infinito, il caso va controllato a mano nei log
        $this->sendWebhook($payload)->assertOk();
    }
}