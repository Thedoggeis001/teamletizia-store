<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email al cliente quando l'admin assegna key che mancavano al momento del pagamento.
 */
class KeysReadyMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array{product_name: string, key_value: string}>  $keys  solo le key nuove
     */
    public function __construct(public Order $order, public array $keys)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Your keys for Team Letizia order #{$this->order->id} are ready",
        );
    }

    public function content(): Content
    {
        $order = $this->order->loadMissing('user');

        // Key raggruppate per prodotto
        $groups = [];

        foreach ($this->keys as $key) {
            $groups[$key['product_name']][] = $key['key_value'];
        }

        return new Content(
            markdown: 'mail.orders.keys-ready',
            with: [
                'order' => $order,
                'customerName' => $order->user?->name,
                'groups' => $groups,
                'orderUrl' => config('store.site_url') . '/account/orders/' . $order->id,
            ],
        );
    }
}