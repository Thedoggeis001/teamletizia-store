<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductKey extends Model
{
    use HasFactory;

    protected $table = 'product_keys';

    protected $fillable = [
        'product_id',
        'order_id',
        'key_value',
        'is_used',
        'used_at',
        'revoked_at',
    ];

    protected $casts = [
        'is_used' => 'boolean',
        'used_at' => 'datetime',
        // Ritirata dopo un rimborso totale: il cliente non la vede più, non torna in vendita
        'revoked_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}