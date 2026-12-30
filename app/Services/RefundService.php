<?php

namespace App\Services;

use App\Exceptions\StoreException;
use App\Mail\OrderRefundedMail;
use App\Models\Order;
use App\Models\ProductKey;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Rimborsi degli ordini pagati con Stripe.
 * - totale: l'ordine diventa "full" e le key vengono ritirate (mai rimesse in vendita)
 * - parziale: l'ordine diventa "partial" e le key restano al cliente
 * Un rimborso viene contato sull'ordine una volta sola, anche se Stripe manda più eventi.
 */
class RefundService
{
    public function __construct(private StripeRefundClient $stripe)
    {
    }

    /** Quanto si può ancora rimborsare (tolti i rimborsi riusciti e quelli in corso) */
    public function refundable(Order $order): float
    {
        $taken = (float) Refund::where('order_id', $order->id)
            ->whereIn('status', [Refund::STATUS_PENDING, Refund::STATUS_SUCCEEDED])
            ->sum('amount');

        return round(max((float) $order->total_amount - $taken, 0), 2);
    }

    /**
     * Rimborso dall'admin. amount = null → tutto quello che resta.
     * Lancia StoreException (messaggio in italiano per l'admin) se non si può fare.
     */
    public function refund(Order $order, ?float $amount, ?string $reason, ?int $adminId): Refund
    {
        $refund = DB::transaction(function () use ($order, $amount, $reason, $adminId) {
            // Blocca l'ordine: due clic insieme non creano due rimborsi
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== Order::STATUS_PAID) {
                throw new StoreException('Si possono rimborsare solo gli ordini pagati.');
            }

            if (! str_starts_with((string) $locked->payment_reference, 'pi_')) {
                throw new StoreException('Questo ordine non è stato pagato con Stripe (ordine di prova vecchio): non si può rimborsare da qui.');
            }

            $available = $this->refundable($locked);

            if ($available <= 0) {
                throw new StoreException("L'ordine è già stato rimborsato completamente (o c'è un rimborso in corso).");
            }

            $value = $amount === null ? $available : round($amount, 2);

            if ($value <= 0) {
                throw new StoreException("L'importo del rimborso non è valido.");
            }

            if ($value > $available + 0.001) {
                throw new StoreException('Puoi rimborsare al massimo € ' . number_format($available, 2, ',', '.') . '.');
            }

            $cleanReason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

            return Refund::create([
                'order_id' => $locked->id,
                'amount' => $value,
                'reason' => $cleanReason,
                'status' => Refund::STATUS_PENDING,
                'source' => Refund::SOURCE_ADMIN,
                'created_by' => $adminId,
            ]);
        });

        try {
            $result = $this->stripe->create(
                (string) $order->payment_reference,
                (int) round((float) $refund->amount * 100),
                ['order_id' => (string) $order->id, 'refund_id' => (string) $refund->id],
                'refund-' . $refund->id
            );
        } catch (Throwable $e) {
            $refund->update(['status' => Refund::STATUS_FAILED]);

            Log::error('STRIPE REFUND FAILED', [
                'order_id' => $order->id,
                'refund_id' => $refund->id,
                'error' => $e->getMessage(),
            ]);

            throw new StoreException('Stripe non ha accettato il rimborso: ' . $e->getMessage());
        }

        $refund->update(['stripe_refund_id' => $result['id']]);

        return $this->applyStripeStatus($refund->fresh(), $result['status']);
    }

    /**
     * Webhook di Stripe: refund.created / refund.updated / refund.failed.
     * Trova il rimborso (o lo crea, se è stato fatto dal pannello di Stripe) e ne aggiorna lo stato.
     */
    public function handleStripeRefund(object $stripeRefund): void
    {
        $refund = null;
        $localId = $stripeRefund->metadata->refund_id ?? null;

        if ($localId) {
            $refund = Refund::find($localId);
        }

        if (! $refund && ! empty($stripeRefund->id)) {
            $refund = Refund::where('stripe_refund_id', $stripeRefund->id)->first();
        }

        if (! $refund) {
            // Rimborso fatto direttamente dal pannello di Stripe
            $paymentIntent = (string) ($stripeRefund->payment_intent ?? '');
            $order = $paymentIntent !== '' ? Order::where('payment_reference', $paymentIntent)->first() : null;

            if (! $order) {
                Log::warning('STRIPE REFUND FOR UNKNOWN ORDER', [
                    'stripe_refund_id' => $stripeRefund->id ?? null,
                    'payment_intent' => $paymentIntent,
                ]);

                return;
            }

            $refund = Refund::create([
                'order_id' => $order->id,
                'stripe_refund_id' => $stripeRefund->id,
                'amount' => round(((int) ($stripeRefund->amount ?? 0)) / 100, 2),
                'reason' => 'Rimborso fatto dal pannello di Stripe',
                'status' => Refund::STATUS_PENDING,
                'source' => Refund::SOURCE_STRIPE,
            ]);
        } elseif (! $refund->stripe_refund_id && ! empty($stripeRefund->id)) {
            $refund->update(['stripe_refund_id' => $stripeRefund->id]);
        }

        $this->applyStripeStatus($refund, (string) ($stripeRefund->status ?? ''));
    }

    /** Aggiorna il rimborso con lo stato di Stripe; se è riuscito lo conta sull'ordine (una volta sola) */
    public function applyStripeStatus(Refund $refund, string $stripeStatus): Refund
    {
        if (in_array($stripeStatus, ['failed', 'canceled'], true)) {
            if ($refund->applied_at === null) {
                $refund->update(['status' => Refund::STATUS_FAILED]);
            } else {
                Log::critical('STRIPE REFUND FAILED AFTER SUCCESS', ['refund_id' => $refund->id]);
            }

            return $refund->fresh();
        }

        if ($stripeStatus !== 'succeeded') {
            // pending / requires_action: aspettiamo il webhook
            return $refund->fresh();
        }

        $newlyApplied = DB::transaction(function () use ($refund) {
            $order = Order::whereKey($refund->order_id)->lockForUpdate()->first();
            $fresh = Refund::whereKey($refund->id)->lockForUpdate()->first();

            if (! $order || ! $fresh || $fresh->applied_at !== null) {
                return false;
            }

            $fresh->update([
                'status' => Refund::STATUS_SUCCEEDED,
                'applied_at' => now(),
            ]);

            $refunded = (float) Refund::where('order_id', $order->id)
                ->where('status', Refund::STATUS_SUCCEEDED)
                ->sum('amount');

            $isFull = $refunded >= (float) $order->total_amount - 0.005;

            $order->forceFill([
                'refunded_amount' => round($refunded, 2),
                'refund_status' => $isFull ? 'full' : 'partial',
                'refunded_at' => now(),
            ])->save();

            // Rimborso totale: key ritirate (il cliente non le vede più, non tornano in vendita)
            if ($isFull) {
                ProductKey::where('order_id', $order->id)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now()]);
            }

            return true;
        });

        if ($newlyApplied) {
            $this->sendEmail($refund->fresh());
        }

        return $refund->fresh();
    }

    private function sendEmail(Refund $refund): void
    {
        $order = Order::with('user')->find($refund->order_id);
        $email = $order?->user?->email;

        if (! $email) {
            return;
        }

        try {
            Mail::to($email)->send(new OrderRefundedMail($order, $refund));
        } catch (Throwable $e) {
            Log::error('REFUND EMAIL FAILED', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}