<?php

namespace Tests\Feature;

use App\Mail\AdminOrderAttentionMail;
use App\Mail\OrderConfirmationMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class OrderEmailTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.webhook_secret' => self::SECRET,
            'store.admin_email' => 'admin@example.com',
        ]);
    }

    /* =======================
     * DATI DI PROVA
     * ======================= */

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Simone',
            'email' => 'customer' . uniqid() . '@example.com',
            'password' => Hash::make('password123'),
        ]);
    }

    private function makeProduct(string $type, string $name, float $price = 20): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'description' => 'Test',
            'type' => $type,
            'base_price' => $price,
            'is_active' => true,
        ]);
    }

    private function addKeys(Product $product, int $count): array
    {
        $values = [];

        for ($i = 1; $i <= $count; $i++) {
            $value = "MAIL-KEY-{$i}-" . strtoupper(uniqid());
            $values[] = $value;

            ProductKey::forceCreate([
                'product_id' => $product->id,
                'key_value' => $value,
                'is_used' => false,
            ]);
        }

        return $values;
    }

    /** Carrello con i prodotti indicati ([prodotto, quantità]), già pronto per il pagamento */
    private function makeOrderAwaitingPayment(array $lines): Order
    {
        $order = Order::forceCreate([
            'user_id' => $this->makeUser()->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        // Indirizzo di spedizione (spedizione a 0 € nei test)
        $order = $this->withShippingAddress($order);

        foreach ($lines as [$product, $quantity]) {
            $order->addProduct($product, $quantity);
        }

        $order->prepareForPayment();
        $order->forceFill(['stripe_session_id' => 'cs_test_' . $order->id])->save();

        return $order->fresh();
    }

    private function sendPaidWebhook(Order $order): TestResponse
    {
        $payload = json_encode([
            'id' => 'evt_' . uniqid(),
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'object' => 'checkout.session',
                    'id' => $order->stripe_session_id,
                    'payment_status' => 'paid',
                    'payment_intent' => 'pi_test_' . $order->id,
                    'amount_total' => (int) round((float) $order->total_amount * 100),
                    'metadata' => ['order_id' => (string) $order->id],
                ],
            ],
        ]);

        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", self::SECRET);

        return $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $payload);
    }

    /* =======================
     * INVIO
     * ======================= */

    public function test_the_customer_receives_one_confirmation_email_even_if_stripe_repeats_the_event(): void
    {
        Mail::fake();

        $product = $this->makeProduct('digital', 'Digital Game');
        $this->addKeys($product, 2);
        $order = $this->makeOrderAwaitingPayment([[$product, 1]]);

        $this->sendPaidWebhook($order)->assertOk();
        $this->sendPaidWebhook($order)->assertOk();

        Mail::assertSent(OrderConfirmationMail::class, 1);
        Mail::assertSent(OrderConfirmationMail::class, function (OrderConfirmationMail $mail) use ($order) {
            return $mail->hasTo($order->user->email) && $mail->order->id === $order->id;
        });

        $this->assertNotNull($order->fresh()->confirmation_email_sent_at);
        Mail::assertNotSent(AdminOrderAttentionMail::class);
    }

    public function test_the_admin_is_alerted_once_when_keys_are_missing(): void
    {
        Mail::fake();

        $product = $this->makeProduct('digital', 'Digital Game');
        $this->addKeys($product, 1);
        $order = $this->makeOrderAwaitingPayment([[$product, 1]]);

        // Un altro cliente prende l'ultima key mentre questo è su Stripe
        ProductKey::where('product_id', $product->id)->update(['is_used' => true, 'used_at' => now()]);

        $this->sendPaidWebhook($order)->assertOk();
        $this->sendPaidWebhook($order)->assertOk();

        Mail::assertSent(OrderConfirmationMail::class, 1);
        Mail::assertSent(AdminOrderAttentionMail::class, 1);
        Mail::assertSent(AdminOrderAttentionMail::class, fn ($mail) => $mail->hasTo('admin@example.com'));
    }

    public function test_an_email_failure_does_not_undo_the_payment(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('Resend is down'));

        $product = $this->makeProduct('physical', 'Poster');
        $order = $this->makeOrderAwaitingPayment([[$product, 1]]);

        $this->sendPaidWebhook($order)->assertOk();

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        // Non segnata come inviata: si potrà riprovare
        $this->assertNull($order->confirmation_email_sent_at);
    }

    /* =======================
     * CONTENUTO
     * ======================= */

    public function test_the_confirmation_email_lists_products_keys_and_shipping(): void
    {
        $digital = $this->makeProduct('digital', 'Digital Game', 20);
        $keys = $this->addKeys($digital, 1);
        $physical = $this->makeProduct('physical', 'Collector Poster', 15);

        $order = $this->makeOrderAwaitingPayment([[$digital, 1], [$physical, 2]]);
        $order->markAsPaid('pi_test', $order->stripe_session_id, 5000);

        $mail = new OrderConfirmationMail($order->fresh());

        $mail->assertHasSubject("Your Team Letizia order #{$order->id} is confirmed");
        $mail->assertSeeInHtml("#{$order->id}");
        $mail->assertSeeInHtml('Digital Game');
        $mail->assertSeeInHtml('Collector Poster');
        $mail->assertSeeInHtml('€50.00');
        $mail->assertSeeInHtml($keys[0]);
        $mail->assertSeeInHtml('when your order ships');
        $mail->assertSeeInHtml('View your order');
        $mail->assertSeeInHtml("/account/orders/{$order->id}");
    }

    public function test_the_confirmation_email_says_when_a_key_will_arrive_later(): void
    {
        $product = $this->makeProduct('digital', 'Digital Game');
        $this->addKeys($product, 2);
        $order = $this->makeOrderAwaitingPayment([[$product, 2]]);

        ProductKey::where('product_id', $product->id)->orderBy('id')->first()
            ->forceFill(['is_used' => true, 'used_at' => now()])->save();

        $order->markAsPaid('pi_test', $order->stripe_session_id, 4000);

        $mail = new OrderConfirmationMail($order->fresh());

        $mail->assertSeeInHtml('will arrive shortly');
        $mail->assertDontSeeInHtml('Missing keys'); // la nota interna non arriva mai al cliente
    }
}