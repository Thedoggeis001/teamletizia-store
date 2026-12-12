<?php

namespace App\Services;

use App\Mail\AdminOrderAttentionMail;
use App\Mail\KeysReadyMail;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderShippedMail;
use App\Models\Order;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Invia le email legate a un ordine.
 * Conferma, avviso admin ed email "spedito" partono UNA SOLA VOLTA.
 * Un errore di invio non blocca mai l'operazione: viene solo registrato nei log.
 */
class OrderMailer
{
    /** Da chiamare dopo che l'ordine è stato segnato come pagato */
    public function sendPaidOrderEmails(Order $order): void
    {
        $order->refresh();

        if ($order->status !== Order::STATUS_PAID) {
            return;
        }

        $this->sendConfirmation($order);

        if ($order->needs_attention) {
            $this->sendAttentionAlert($order);
        }
    }

    public function sendConfirmation(Order $order): bool
    {
        $email = $order->user?->email;

        if (! $email) {
            Log::warning('ORDER CONFIRMATION EMAIL: customer email missing', ['order_id' => $order->id]);

            return false;
        }

        return $this->sendOnce(
            $order,
            'confirmation_email_sent_at',
            fn () => Mail::to($email)->send(new OrderConfirmationMail($order->fresh())),
            'ORDER CONFIRMATION EMAIL FAILED'
        );
    }

    public function sendAttentionAlert(Order $order): bool
    {
        $adminEmail = config('store.admin_email');

        if (! is_string($adminEmail) || $adminEmail === '') {
            Log::warning('ORDER ATTENTION EMAIL: STORE_ADMIN_EMAIL not configured', ['order_id' => $order->id]);

            return false;
        }

        return $this->sendOnce(
            $order,
            'attention_email_sent_at',
            fn () => Mail::to($adminEmail)->send(new AdminOrderAttentionMail($order->fresh())),
            'ORDER ATTENTION EMAIL FAILED'
        );
    }

    /** Email "Your order has shipped" con il tracking */
    public function sendShipped(Order $order): bool
    {
        $email = $order->user?->email;

        if (! $email) {
            Log::warning('ORDER SHIPPED EMAIL: customer email missing', ['order_id' => $order->id]);

            return false;
        }

        return $this->sendOnce(
            $order,
            'shipped_email_sent_at',
            fn () => Mail::to($email)->send(new OrderShippedMail($order->fresh())),
            'ORDER SHIPPED EMAIL FAILED'
        );
    }

    /**
     * Email "Your keys are ready" con le key appena assegnate dall'admin.
     * Parte a ogni assegnazione, ma contiene solo le key nuove.
     *
     * @param  array<int, array{product_name: string, key_value: string}>  $keys
     */
    public function sendKeysReady(Order $order, array $keys): bool
    {
        $email = $order->user?->email;

        if (! $email || count($keys) === 0) {
            if (! $email) {
                Log::warning('KEYS READY EMAIL: customer email missing', ['order_id' => $order->id]);
            }

            return false;
        }

        try {
            Mail::to($email)->send(new KeysReadyMail($order, $keys));

            return true;
        } catch (Throwable $e) {
            Log::error('KEYS READY EMAIL FAILED', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Segna l'email come inviata PRIMA di inviarla: se arrivano due richieste insieme,
     * solo una "vince" e invia. Se l'invio fallisce, il segno viene tolto.
     */
    private function sendOnce(Order $order, string $column, callable $send, string $errorLog): bool
    {
        $claimed = Order::whereKey($order->id)
            ->whereNull($column)
            ->update([$column => now()]);

        if ($claimed === 0) {
            return false; // già inviata
        }

        try {
            $send();

            return true;
        } catch (Throwable $e) {
            Order::whereKey($order->id)->update([$column => null]);

            Log::error($errorLog, [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}