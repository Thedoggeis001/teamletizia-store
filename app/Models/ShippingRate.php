<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fascia di peso con il suo prezzo, per una zona (Italia, Europa, Resto del mondo).
 * Il costo di un pacco è il prezzo della fascia più piccola che contiene il suo peso.
 */
class ShippingRate extends Model
{
    public const ZONE_ITALY = 'italy';
    public const ZONE_EUROPE = 'europe';
    public const ZONE_WORLD = 'world';

    public const ZONES = [self::ZONE_ITALY, self::ZONE_EUROPE, self::ZONE_WORLD];

    protected $fillable = [
        'zone',
        'max_weight_grams',
        'price',
    ];

    protected $casts = [
        'max_weight_grams' => 'int',
        'price' => 'decimal:2',
    ];

    /** Il paese si può usare come indirizzo di spedizione? */
    public static function isAllowedCountry(string $countryCode): bool
    {
        $code = strtoupper(trim($countryCode));

        return in_array($code, config('countries.all', []), true)
            && ! in_array($code, config('countries.blocked', []), true);
    }

    /** Zona di un paese: italy, europe (UE) o world. null = paese non spedibile */
    public static function zoneFor(string $countryCode): ?string
    {
        $code = strtoupper(trim($countryCode));

        if (! static::isAllowedCountry($code)) {
            return null;
        }

        if ($code === 'IT') {
            return self::ZONE_ITALY;
        }

        if (array_key_exists($code, config('store.europe_countries', []))) {
            return self::ZONE_EUROPE;
        }

        return self::ZONE_WORLD;
    }

    /**
     * Prezzo per spedire questo peso in questa zona.
     * null = zona senza tariffe, oppure pacco più pesante della fascia più alta.
     */
    public static function priceForZone(string $zone, int $weightGrams): ?float
    {
        $rate = static::where('zone', $zone)
            ->where('max_weight_grams', '>=', max(0, $weightGrams))
            ->orderBy('max_weight_grams')
            ->first();

        return $rate ? (float) $rate->price : null;
    }

    /** Prezzo per spedire questo peso in questo paese (null = non spedibile) */
    public static function priceFor(string $countryCode, int $weightGrams): ?float
    {
        $zone = static::zoneFor($countryCode);

        return $zone ? static::priceForZone($zone, $weightGrams) : null;
    }
}