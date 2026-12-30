<?php

namespace App\Services;

use RuntimeException;
use Stripe\StripeClient;

/**
 * Chiede a Stripe di eseguire un rimborso.
 * È una classe a parte così nei test si sostituisce con una finta (nessuna chiamata vera).
 */
class StripeRefundClient
{
    /**
     * @param  array<string, string>  $metadata
     * @return array{id: string, status: string}
     */
    public function create(string $paymentIntent, int $amountCents, array $metadata, string $idempotencyKey): array
    {
        $secret = config('services.stripe.secret');

        if (! $secret) {
            throw new RuntimeException('Stripe non è configurato.');
        }

        $client = new StripeClient($secret);

        // La chiave di idempotenza evita doppi rimborsi se la stessa richiesta parte due volte
        $refund = $client->refunds->create([
            'payment_intent' => $paymentIntent,
            'amount' => $amountCents,
            'reason' => 'requested_by_customer',
            'metadata' => $metadata,
        ], [
            'idempotency_key' => $idempotencyKey,
        ]);

        return [
            'id' => (string) $refund->id,
            'status' => (string) $refund->status,
        ];
    }
}