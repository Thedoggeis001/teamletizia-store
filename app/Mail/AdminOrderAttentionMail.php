<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Avviso all'amministratore: ordine pagato ma con un problema
 * (key mancanti, importo diverso, ecc.). In italiano: lo legge solo l'admin.
 */
class AdminOrderAttentionMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "[Team Letizia] Ordine #{$this->order->id} pagato con problemi",
        );
    }

    public function content(): Content
    {
        $order = $this->order->loadMissing('user');

        return new Content(
            markdown: 'mail.admin.order-attention',
            with: [
                'order' => $order,
                'note' => (string) ($order->attention_note ?: 'Nessun dettaglio disponibile.'),
                'customerEmail' => $order->user?->email ?? '-',
                'total' => (float) $order->total_amount,
                'paidAt' => $order->paid_at?->timezone('Europe/Rome')->format('d/m/Y H:i') ?? '-',
                'paymentReference' => $order->payment_reference ?? '-',
            ],
        );
    }
}