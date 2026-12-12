<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email al cliente quando l'ordine viene spedito: articoli, corriere, tracking e indirizzo.
 */
class OrderShippedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Your Team Letizia order #{$this->order->id} has shipped",
        );
    }

    public function content(): Content
    {
        $order = $this->order->loadMissing(['items.product', 'items.variant', 'user']);

        // Solo gli articoli fisici: sono quelli nel pacco
        $lines = $order->items
            ->sortBy('id')
            ->filter(fn ($item) => $item->product?->type === 'physical')
            ->values()
            ->map(function ($item) {
                $name = $this->clean($item->product_name ?: ($item->product?->name ?? 'Product'));
                $variant = $item->variant_name ?: $item->variant?->name;

                return [
                    'label' => $variant ? $name . ' - ' . $this->clean($variant) : $name,
                    'quantity' => (int) $item->quantity,
                ];
            });

        $trackingUrl = $order->tracking_url;

        // Solo link http/https nel pulsante
        if (! is_string($trackingUrl) || ! preg_match('#^https?://#i', $trackingUrl)) {
            $trackingUrl = null;
        }

        return new Content(
            markdown: 'mail.orders.shipped',
            with: [
                'order' => $order,
                'customerName' => $order->user?->name,
                'lines' => $lines,
                'carrier' => $order->shipping_carrier,
                'trackingNumber' => $order->tracking_number,
                'trackingUrl' => $trackingUrl,
                'addressLines' => $this->addressLines($order),
                'orderUrl' => config('store.site_url') . '/account/orders/' . $order->id,
            ],
        );
    }

    /** Indirizzo di spedizione, una riga per elemento */
    private function addressLines(Order $order): array
    {
        if (! $order->hasShippingAddress()) {
            return [];
        }

        return array_values(array_filter([
            $order->shipping_name,
            $order->shipping_line1,
            $order->shipping_line2,
            trim($order->shipping_postal_code . ' ' . $order->shipping_city),
            $this->countryName((string) $order->shipping_country),
        ]));
    }

    /** Nome del paese in inglese (se PHP lo sa), altrimenti il codice */
    private function countryName(string $code): string
    {
        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-' . $code, 'en');

            if (is_string($name) && $name !== '' && $name !== $code) {
                return $name;
            }
        }

        return $code;
    }

    /** Toglie i caratteri che romperebbero la tabella dell'email */
    private function clean(string $text): string
    {
        return trim(str_replace(['|', "\n", "\r"], ' ', $text));
    }
}