<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Email al cliente dopo il pagamento: riepilogo di TUTTI i prodotti,
 * key per i digitali, spedizione e indirizzo per i fisici.
 */
class OrderConfirmationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Your Team Letizia order #{$this->order->id} is confirmed",
        );
    }

    public function content(): Content
    {
        $order = $this->order->loadMissing(['items.product', 'items.variant', 'productKeys', 'user']);

        $lines = $this->buildLines($order);
        $hasPhysical = $lines->contains(fn (array $line) => ! $line['digital']);

        return new Content(
            markdown: 'mail.orders.confirmation',
            with: [
                'order' => $order,
                'customerName' => $order->user?->name,
                'lines' => $lines,
                'hasDigital' => $lines->contains(fn (array $line) => $line['digital']),
                'hasPhysical' => $hasPhysical,
                'discount' => (float) ($order->discount_amount ?? 0),
                'shipping' => (float) ($order->shipping_amount ?? 0),
                'total' => (float) $order->total_amount,
                'paidAt' => $order->paid_at?->timezone('Europe/Rome')->format('j M Y, H:i'),
                'addressLines' => $hasPhysical ? $this->addressLines($order) : [],
                'orderUrl' => config('store.site_url') . '/account/orders/' . $order->id,
            ],
        );
    }

    /**
     * Una riga per prodotto dell'ordine, con le sue key (se digitale).
     */
    private function buildLines(Order $order): Collection
    {
        // Key dell'ordine divise per prodotto: ogni riga prende le sue
        $keyPool = $order->productKeys
            ->sortBy('id')
            ->groupBy('product_id')
            ->map(fn (Collection $keys) => $keys->pluck('key_value')->values()->all())
            ->all();

        return $order->items->sortBy('id')->values()->map(function ($item) use (&$keyPool) {
            $isDigital = $item->product?->type === 'digital';
            $quantity = (int) $item->quantity;

            $keys = [];
            if ($isDigital) {
                $available = $keyPool[$item->product_id] ?? [];
                $keys = array_splice($available, 0, $quantity);
                $keyPool[$item->product_id] = $available;
            }

            $name = $this->clean($item->product_name ?: ($item->product?->name ?? 'Product'));
            $variant = $item->variant_name ?: $item->variant?->name;

            return [
                'label' => $variant ? $name . ' - ' . $this->clean($variant) : $name,
                'quantity' => $quantity,
                'total' => round((float) $item->unit_price * $quantity, 2),
                'digital' => $isDigital,
                'keys' => $keys,
                'missingKeys' => $isDigital ? max(0, $quantity - count($keys)) : 0,
            ];
        });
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