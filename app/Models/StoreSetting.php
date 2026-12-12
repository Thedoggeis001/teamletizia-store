<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Impostazioni del negozio modificabili dall'admin (chiave -> valore).
 */
class StoreSetting extends Model
{
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'key',
        'value',
    ];

    public static function getValue(string $key, ?string $default = null): ?string
    {
        $value = static::whereKey($key)->value('value');

        return $value === null ? $default : (string) $value;
    }

    public static function setValue(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /** Chiave della soglia di spedizione gratuita di una zona */
    public static function freeShippingKey(string $zone): string
    {
        return "free_shipping_threshold_{$zone}";
    }

    /** Soglia per la spedizione gratuita nella zona, in euro (null = mai gratuita) */
    public static function freeShippingThreshold(string $zone): ?float
    {
        $value = static::getValue(static::freeShippingKey($zone));

        if ($value === null || trim($value) === '' || ! is_numeric($value)) {
            return null;
        }

        $amount = (float) $value;

        return $amount > 0 ? $amount : null;
    }
}