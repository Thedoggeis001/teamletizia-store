<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderMailer;
use App\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

class StripeWebhookController extends Controller
{
    public function __construct(
        private OrderMailer $orderMailer,
        private RefundService $refunds,
    ) {
    }

    /**
     * POST /api/stripe/webhook
     * Riceve le notifiche di Stripe (firma verificata).
     */
    public function handle(Request $request): JsonResponse
    {
        $endpointSecret = config('services.stripe.webhook_secret');

        if (! $endpointSecret) {
            Log::error('STRIPE WEBHOOK: webhook secret not configured');

            return response()->json(['message' => 'Webhook not configured'], 500);
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
                $endpointSecret
            );
        } catch (UnexpectedValueException $e) {
            Log::warning('STRIPE WEBHOOK: invalid payload', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Invalid payload'], 400);
        } catch (SignatureVerificationException $e) {
            Log::warning('STRIPE WEBHOOK: invalid signature', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Invalid signature'], 400);
        }

        try {
            switch ($event->type) {
                case 'checkout.session.completed':
                case 'checkout.session.async_payment_succeeded':
                    $this->handlePaid($event);
                    break;

                case 'checkout.session.expired':
                    $this->handleExpired($event);
                    break;

                // Rimborsi (dall'admin o fatti dal pannello di Stripe)
                case 'refund.created':
                case 'refund.updated':
                case 'refund.failed':
                    $this->refunds->handleStripeRefund($event->data->object);
                    break;

                default:
                    Log::info('STRIPE WEBHOOK: event ignored', [
                        'type' => $event->type,
                        'event_id' => $event->id,
                    ]);
            }
        } catch (\Throwable $e) {
            // Errore tecnico (es. database): rispondiamo 500 così Stripe riprova più tardi
            Log::error('STRIPE WEBHOOK PROCESSING ERROR', [
                'type' => $event->type,
                'event_id' => $event->id,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            return response()->json(['message' => 'Processing error'], 500);
        }

        return response()->json(['received' => true]);
    }

    /**
     * Pagamento completato: l'ordine diventa pagato, riceve le key e partono le email.
     */
    private function handlePaid(Event $event): void
    {
        $session = $event->data->object;

        if (($session->payment_status ?? null) !== 'paid') {
            Log::info('STRIPE WEBHOOK: session completed but not paid yet', [
                'session_id' => $session->id,
                'payment_status' => $session->payment_status ?? null,
            ]);

            return;
        }

        $orderId = $session->metadata->order_id ?? $session->client_reference_id ?? null;

        $order = $orderId ? Order::find($orderId) : null;

        if (! $order) {
            $order = Order::where('stripe_session_id', $session->id)->first();
        }

        if (! $order) {
            // Pagamento senza ordine: non ha senso far riprovare Stripe, va controllato a mano
            Log::critical('STRIPE WEBHOOK: PAYMENT RECEIVED FOR UNKNOWN ORDER', [
                'session_id' => $session->id,
                'order_id' => $orderId,
                'amount_total' => $session->amount_total ?? null,
            ]);

            return;
        }

        $order->markAsPaid(
            (string) ($session->payment_intent ?? $session->id),
            (string) $session->id,
            isset($session->amount_total) ? (int) $session->amount_total : null
        );

        $order->refresh();

        Log::info('STRIPE WEBHOOK: order paid', [
            'order_id' => $order->id,
            'status' => $order->status,
            'total_amount' => $order->total_amount,
            'needs_attention' => $order->needs_attention,
        ]);

        // Email al cliente (e all'admin se serve). Ognuna parte una sola volta;
        // un errore di invio non annulla il pagamento.
        $this->orderMailer->sendPaidOrderEmails($order);
    }

    /**
     * Pagina di pagamento scaduta senza pagare: il carrello torna modificabile.
     */
    private function handleExpired(Event $event): void
    {
        $session = $event->data->object;

        $order = Order::where('stripe_session_id', $session->id)->first();

        if ($order && $order->status === Order::STATUS_AWAITING_PAYMENT) {
            $order->releaseToPending();

            Log::info('STRIPE WEBHOOK: session expired, cart released', [
                'order_id' => $order->id,
            ]);
        }
    }
}