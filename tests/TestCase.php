<?php

namespace Tests;

use App\Models\Order;
use App\Models\ShippingRate;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Dà al carrello di prova un indirizzo di spedizione e si assicura che
     * la sua zona abbia una tariffa (di default 0 €, così i totali non cambiano).
     */
    protected function withShippingAddress(Order $order, string $country = 'IT', float $price = 0): Order
    {
        $zone = ShippingRate::zoneFor($country) ?? ShippingRate::ZONE_ITALY;

        ShippingRate::firstOrCreate(
            ['zone' => $zone, 'max_weight_grams' => 100000],
            ['price' => $price]
        );

        $order->forceFill([
            'shipping_name' => 'Mario Rossi',
            'shipping_line1' => 'Via Roma 1',
            'shipping_line2' => null,
            'shipping_postal_code' => '00100',
            'shipping_city' => 'Roma',
            'shipping_country' => strtoupper($country),
            'shipping_phone' => '+39 333 0000000',
        ])->save();

        return $order->fresh();
    }
}