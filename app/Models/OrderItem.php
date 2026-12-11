<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'product_id',
        'product_variant_id',
        'quantity',
        'unit_price',    // fissato al momento del pagamento
        'product_name',  // nome del prodotto al momento del pagamento
        'variant_name',  // nome della variante al momento del pagamento
    ];

    protected $casts = [
        'quantity' => 'int',
        'unit_price' => 'decimal:2',
    ];

    /**
     * Ogni modifica a una riga aggiorna anche la data dell'ordine:
     * così un carrello usato di recente non sembra abbandonato.
     */
    protected $touches = ['order'];

    /* =======================
     * RELAZIONI
     * ======================= */

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}