<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rimborso di un ordine pagato con Stripe.
 */
class Refund extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';

    public const SOURCE_ADMIN = 'admin';
    public const SOURCE_STRIPE = 'stripe';

    protected $fillable = [
        'order_id',
        'stripe_refund_id',
        'amount',
        'reason',
        'status',
        'source',
        'created_by',
        'applied_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'applied_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}