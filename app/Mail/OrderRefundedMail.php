<?php

namespace App\Mail;

use App\Models\Order;
use App\Models\ProductKey;
use App\Models\Refund;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email al cliente quando un rimborso è riuscito.
 */
class OrderRefundedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order, public Refund $refund)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Your refund for Team Letizia order #{$this->order->id}",
        );
    }

    public function content(): Content
    {
        $order = $this->order->fresh(['user']) ?? $this->order;

        return new Content(
            markdown: 'mail.orders.refunded',
            with: [
                'order' => $order,
                'customerName' => $order->user?->name,
                'amount' => number_format((float) $this->refund->amount, 2),
                'totalRefunded' => number_format((float) $order->refunded_amount, 2),
                'orderTotal' => number_format((float) $order->total_amount, 2),
                'isFull' => $order->refund_status === 'full',
                'keysRevoked' => ProductKey::where('order_id', $order->id)->whereNotNull('revoked_at')->exists(),
                'orderUrl' => config('store.site_url') . '/account/orders/' . $order->id,
            ],
        );
    }
}