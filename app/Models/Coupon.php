<?php

namespace App\Models;

use App\Exceptions\StoreException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Coupon sconto: vale solo per i prodotti scelti dall'admin,
 * in un periodo, con un minimo d'ordine e (se scelto) una volta per cliente.
 */
class Coupon extends Model
{
    public const TYPE_PERCENT = 'percent';
    public const TYPE_FIXED = 'fixed';

    protected $fillable = [
        'code',
        'description',
        'discount_type',
        'discount_value',
        'starts_at',
        'ends_at',
        'min_order_amount',
        'once_per_customer',
        'is_active',
    ];

    protected $casts = [
        'discount_value' => 'decimal:2',
        'min_order_amount' => 'decimal:2',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'once_per_customer' => 'boolean',
        'is_active' => 'boolean',
    ];

    /* =======================
     * RELAZIONI
     * ======================= */

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /* =======================
     * CODICE
     * ======================= */

    /** I codici sono sempre maiuscoli e senza spazi ai lati: "winter20 " = "WINTER20" */
    public static function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    public static function findByCode(string $code): ?self
    {
        $normalized = static::normalizeCode($code);

        return $normalized === '' ? null : static::where('code', $normalized)->first();
    }

    /** Il codice viene sempre salvato maiuscolo */
    public function setCodeAttribute(string $value): void
    {
        $this->attributes['code'] = static::normalizeCode($value);
    }

    /* =======================
     * STATO
     * ======================= */

    /** inactive | scheduled (non ancora iniziato) | expired | active */
    public function status(): string
    {
        if (! $this->is_active) {
            return 'inactive';
        }

        if ($this->starts_at && now()->lt($this->starts_at)) {
            return 'scheduled';
        }

        if ($this->ends_at && now()->gt($this->ends_at)) {
            return 'expired';
        }

        return 'active';
    }

    /** Quante volte è stato usato in ordini pagati */
    public function paidUsesCount(): int
    {
        return $this->orders()->where('status', Order::STATUS_PAID)->count();
    }

    /** Il cliente l'ha già usato in un altro ordine pagato? */
    public function wasUsedBy(int $userId, ?int $exceptOrderId = null): bool
    {
        return $this->orders()
            ->where('user_id', $userId)
            ->where('status', Order::STATUS_PAID)
            ->when($exceptOrderId, fn ($query) => $query->where('id', '!=', $exceptOrderId))
            ->exists();
    }

    /** ID dei prodotti su cui vale */
    public function productIds(): array
    {
        return $this->products()->pluck('products.id')->map(fn ($id) => (int) $id)->all();
    }

    /* =======================
     * REGOLE
     * ======================= */

    /**
     * Controlla se il coupon si può usare per questo carrello.
     * Se no, lancia StoreException con un messaggio chiaro per il cliente.
     *
     * @param float $cartSubtotal     totale di tutto il carrello (per il minimo d'ordine)
     * @param float $eligibleSubtotal totale dei soli prodotti scontati
     */
    public function assertUsableFor(Order $order, float $cartSubtotal, float $eligibleSubtotal): void
    {
        switch ($this->status()) {
            case 'inactive':
                throw new StoreException('This discount code is not valid.');
            case 'scheduled':
                throw new StoreException('This discount code is not active yet.');
            case 'expired':
                throw new StoreException('This discount code has expired.');
        }

        if ($eligibleSubtotal <= 0) {
            throw new StoreException("This discount code doesn't apply to the products in your cart.");
        }

        if ($this->min_order_amount !== null && $cartSubtotal < (float) $this->min_order_amount) {
            throw new StoreException(
                'This discount code requires a minimum order of €' . number_format((float) $this->min_order_amount, 2) . '.'
            );
        }

        if ($this->once_per_customer && $order->user_id && $this->wasUsedBy((int) $order->user_id, $order->id)) {
            throw new StoreException('You have already used this discount code.');
        }
    }

    /**
     * Sconto in euro sui soli prodotti scontati.
     * Percentuale: sul loro totale. Fisso: una volta per ordine.
     * Mai più del prezzo dei prodotti scontati.
     */
    public function discountFor(float $eligibleSubtotal): float
    {
        if ($eligibleSubtotal <= 0) {
            return 0.0;
        }

        $value = max(0.0, (float) $this->discount_value);

        $discount = $this->discount_type === self::TYPE_PERCENT
            ? $eligibleSubtotal * (min($value, 100.0) / 100)
            : $value;

        return round(min($discount, $eligibleSubtotal), 2);
    }
}