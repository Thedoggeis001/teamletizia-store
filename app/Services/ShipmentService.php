<?php

namespace App\Services;

use App\Exceptions\StoreException;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Spedizione degli ordini: UNICO punto in cui un ordine diventa "spedito" o "consegnato".
 * Oggi lo usa l'admin a mano; in futuro potrà usarlo anche un servizio come Sendcloud.
 */
class ShipmentService
{
    public const TO_SHIP = 'to_ship';
    public const SHIPPED = 'shipped';
    public const DELIVERED = 'delivered';

    public function __construct(private OrderMailer $mailer)
    {
    }

    /**
     * Segna l'ordine come spedito (o corregge il tracking di un ordine già spedito).
     * L'email al cliente parte solo la prima volta, e solo se $notifyCustomer è true.
     */
    public function markAsShipped(
        Order $order,
        string $carrier,
        ?string $trackingNumber = null,
        ?string $trackingUrl = null,
        bool $notifyCustomer = true
    ): Order {
        $carrier = $this->clean($carrier);

        if ($carrier === null) {
            throw new StoreException('Indica il corriere.');
        }

        $trackingNumber = $this->clean($trackingNumber);
        $trackingUrl = $this->clean($trackingUrl);

        $firstTime = DB::transaction(function () use ($order, $carrier, $trackingNumber, $trackingUrl) {
            Order::whereKey($order->id)->lockForUpdate()->first();
            $order->refresh();

            $this->ensureShippable($order);

            if ($order->shipping_status === self::DELIVERED) {
                throw new StoreException("L'ordine è già stato consegnato.");
            }

            $first = $order->shipping_status !== self::SHIPPED;

            $order->forceFill([
                'shipping_carrier' => $carrier,
                'tracking_number' => $trackingNumber,
                'tracking_url' => $trackingUrl,
                'shipping_status' => self::SHIPPED,
            ]);

            if ($first) {
                $order->forceFill(['shipped_at' => now()]);
            }

            $order->save();

            return $first;
        });

        if ($firstTime && $notifyCustomer) {
            $this->mailer->sendShipped($order->fresh());
        }

        return $order->fresh();
    }

    /** Segna l'ordine come consegnato (solo dopo "spedito") */
    public function markAsDelivered(Order $order): Order
    {
        DB::transaction(function () use ($order) {
            Order::whereKey($order->id)->lockForUpdate()->first();
            $order->refresh();

            $this->ensureShippable($order);

            if ($order->shipping_status === self::DELIVERED) {
                return;
            }

            if ($order->shipping_status !== self::SHIPPED) {
                throw new StoreException("Prima segna l'ordine come spedito.");
            }

            $order->forceFill([
                'shipping_status' => self::DELIVERED,
                'delivered_at' => now(),
            ])->save();
        });

        return $order->fresh();
    }

    private function ensureShippable(Order $order): void
    {
        if ($order->status !== Order::STATUS_PAID) {
            throw new StoreException('Solo gli ordini pagati si possono spedire.');
        }

        if ($order->shipping_status === null) {
            throw new StoreException('Questo ordine non contiene prodotti da spedire.');
        }
    }

    private function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}