<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\ShippingRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Coupon;
use Stripe\Stripe;

class StripeController extends Controller
{
    /** Validità della pagina di pagamento Stripe, in minuti (Stripe richiede almeno 30) */
    private const SESSION_MINUTES = 31;

    /**
     * POST /api/stripe/checkout/{order}
     * Crea (o riusa) la sessione di pagamento Stripe per il carrello.
     */
    public function createCheckoutSession(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if ((int) $order->user_id !== (int) $user->id) {
            return $this->fail('Forbidden.', 403);
        }

        $stripeSecret = config('services.stripe.secret');
        $successUrl = rtrim((string) config('services.stripe.success_url'), '/');
        $cancelUrl = rtrim((string) config('services.stripe.cancel_url'), '/');

        if (! $stripeSecret || ! $successUrl || ! $cancelUrl) {
            Log::error('STRIPE CONFIG MISSING', [
                'secret' => (bool) $stripeSecret,
                'success_url' => (bool) $successUrl,
                'cancel_url' => (bool) $cancelUrl,
            ]);

            return $this->fail('Payments are temporarily unavailable.', 500);
        }

        Stripe::setApiKey($stripeSecret);

        // 1) C'è già una sessione aperta per questo ordine? La riusiamo (niente doppi pagamenti).
        if ($order->status === Order::STATUS_AWAITING_PAYMENT && $order->stripe_session_id) {
            try {
                $existing = Session::retrieve($order->stripe_session_id);

                if ($existing->status === 'open') {
                    return $this->sessionResponse($existing);
                }

                if ($existing->status === 'complete') {
                    return $this->fail('Payment already completed. Your order will be confirmed in a moment.', 409);
                }
            } catch (\Throwable $e) {
                Log::warning('STRIPE SESSION RETRIEVE FAILED', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Sessione scaduta o non trovata: il carrello torna modificabile e ne creiamo una nuova
            $order->releaseToPending();
            $order->refresh();
        }

        if ($order->status !== Order::STATUS_PENDING) {
            return $this->fail('This order can no longer be paid.', 422);
        }

        // 2) Fissa prezzi, spedizione e totale, controlla le key, blocca il carrello.
        //    In caso di problemi (es. esaurito, indirizzo mancante) lancia StoreException -> 422.
        $order->prepareForPayment();
        $order->refresh()->load(['items.product', 'items.variant']);

        $lineItems = $order->items->map(function ($item) {
            $productName = $item->product_name ?: ($item->product?->name ?? 'Product');
            $variantName = $item->variant_name ?: $item->variant?->name;

            return [
                'price_data' => [
                    'currency' => 'eur',
                    'product_data' => [
                        'name' => $variantName ? "{$productName} - {$variantName}" : $productName,
                    ],
                    'unit_amount' => (int) round(((float) $item->unit_price) * 100),
                ],
                'quantity' => (int) $item->quantity,
            ];
        })->values()->all();

        // Spedizione: una riga in più (se è gratuita non serve)
        $shippingCents = (int) round(((float) $order->shipping_amount) * 100);

        if ($shippingCents > 0) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => 'eur',
                    'product_data' => [
                        'name' => $this->shippingLabel($order),
                    ],
                    'unit_amount' => $shippingCents,
                ],
                'quantity' => 1,
            ];
        }

        $metadata = [
            'order_id' => (string) $order->id,
            'user_id' => (string) $user->id,
        ];

        $params = [
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'line_items' => $lineItems,
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            'client_reference_id' => (string) $order->id,
            'customer_email' => $user->email,
            'expires_at' => now()->addMinutes(self::SESSION_MINUTES)->timestamp,
            'success_url' => $successUrl . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
        ];

        try {
            // Sconto (coupon): lo passiamo a Stripe come buono monouso di importo fisso.
            // Non supera mai il prezzo dei prodotti, quindi il totale torna sempre.
            $discountCents = (int) round(((float) $order->discount_amount) * 100);

            if ($discountCents > 0) {
                $coupon = Coupon::create([
                    'amount_off' => $discountCents,
                    'currency' => 'eur',
                    'duration' => 'once',
                    'max_redemptions' => 1,
                    'name' => substr($order->coupon_code ?: "Discount order #{$order->id}", 0, 40),
                ]);

                $params['discounts'] = [['coupon' => $coupon->id]];
            }

            $session = Session::create($params);
        } catch (\Throwable $e) {
            Log::error('STRIPE SESSION CREATE FAILED', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            // Il pagamento non è partito: il carrello torna modificabile
            $order->releaseToPending();

            return $this->fail('Could not start the payment. Please try again.', 502);
        }

        $order->update(['stripe_session_id' => $session->id]);

        return $this->sessionResponse($session);
    }

    /**
     * POST /api/stripe/checkout/{order}/cancel
     * Il cliente ha annullato: chiude la sessione Stripe e rende di nuovo modificabile il carrello.
     */
    public function cancelCheckoutSession(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        if ((int) $order->user_id !== (int) $user->id) {
            return $this->fail('Forbidden.', 403);
        }

        if ($order->status !== Order::STATUS_AWAITING_PAYMENT) {
            return response()->json([
                'success' => true,
                'data' => ['status' => $order->status],
            ]);
        }

        $stripeSecret = config('services.stripe.secret');

        if ($stripeSecret && $order->stripe_session_id) {
            try {
                Stripe::setApiKey($stripeSecret);
                $session = Session::retrieve($order->stripe_session_id);

                if ($session->status === 'complete') {
                    return $this->fail('Payment already completed. Your order will be confirmed in a moment.', 409);
                }

                if ($session->status === 'open') {
                    $session->expire();
                }
            } catch (\Throwable $e) {
                Log::warning('STRIPE SESSION EXPIRE FAILED', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $order->releaseToPending();

        return response()->json([
            'success' => true,
            'data' => ['status' => Order::STATUS_PENDING],
        ]);
    }

    /** Nome della riga di spedizione su Stripe (in inglese, la vede il cliente) */
    private function shippingLabel(Order $order): string
    {
        return match ($order->shipping_zone) {
            ShippingRate::ZONE_ITALY => 'Shipping - Italy',
            ShippingRate::ZONE_EUROPE => 'Shipping - Europe',
            default => 'Shipping - Worldwide',
        };
    }

    private function sessionResponse(Session $session): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'id' => $session->id,
                'url' => $session->url,
            ],
        ]);
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => null,
            'data' => null,
        ], $status);
    }
}