<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasFactory;

    /**
     * Mass-assignable attributes
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'description',
        'base_price',
        'type',
        'image_url',
        'is_active',
        'weight_grams',
        'stock_quantity',
    ];

    /**
     * Attribute casting
     *
     * @var array<string, string>
     */
    protected $casts = [
        'base_price' => 'decimal:2',
        'is_active' => 'boolean',
        'weight_grams' => 'int',
        'stock_quantity' => 'int',
    ];

    /**
     * Product variants (physical or digital editions)
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id');
    }

    /**
     * Digital product keys
     */
    public function keys(): HasMany
    {
        return $this->hasMany(ProductKey::class, 'product_id');
    }

    /**
     * Peso per la spedizione in grammi.
     * Dall'admin il peso è obbligatorio; se nel database mancasse, conta 0.
     */
    public function shippingWeightGrams(): int
    {
        return max(0, (int) ($this->weight_grams ?? config('store.default_product_weight_grams', 0)));
    }

    /**
     * Stato del magazzino da mostrare nel negozio.
     * null = quantità illimitata. "left" è indicato solo sotto la soglia "Only X left".
     *
     * @return array{status: string, left: int|null}
     */
    public static function stockInfo(?int $stock): array
    {
        if ($stock === null) {
            return ['status' => 'in_stock', 'left' => null];
        }

        if ($stock <= 0) {
            return ['status' => 'out_of_stock', 'left' => 0];
        }

        $threshold = StoreSetting::lowStockThreshold();

        if ($threshold !== null && $stock <= $threshold) {
            return ['status' => 'low_stock', 'left' => $stock];
        }

        return ['status' => 'in_stock', 'left' => null];
    }

    /**
     * Esaurito?
     * - digitale: nessuna key libera (se l'informazione è stata caricata)
     * - fisico con varianti: tutte le varianti esaurite
     * - fisico senza varianti: quantità del prodotto a 0
     */
    public function isSoldOut(): bool
    {
        if ($this->type === 'digital') {
            $attributes = $this->getAttributes();

            return array_key_exists('has_keys', $attributes) ? ! (bool) $attributes['has_keys'] : false;
        }

        if ($this->relationLoaded('variants') && $this->variants->isNotEmpty()) {
            return $this->variants->every(
                fn ($variant) => $variant->stock_quantity !== null && (int) $variant->stock_quantity <= 0
            );
        }

        return $this->stock_quantity !== null && (int) $this->stock_quantity <= 0;
    }
}