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
}