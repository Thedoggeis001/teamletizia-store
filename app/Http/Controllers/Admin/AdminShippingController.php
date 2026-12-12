<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShippingRate;
use App\Models\StoreSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tariffe di spedizione per zona (Italia, Europa, Resto del mondo)
 * e soglie di spedizione gratuita. Messaggi in italiano: li legge solo l'admin.
 */
class AdminShippingController extends Controller
{
    /** GET /api/admin/shipping */
    public function index(): JsonResponse
    {
        return $this->ok('Spedizioni caricate.', $this->zonesData());
    }

    /**
     * PUT /api/admin/shipping/{zone}
     * {
     *   "rates": [ { "max_weight_grams": 1000, "price": 6.5 }, ... ],
     *   "free_shipping_threshold": 50   (oppure null = mai gratuita)
     * }
     */
    public function updateZone(Request $request, string $zone): JsonResponse
    {
        if (! in_array($zone, ShippingRate::ZONES, true)) {
            abort(404);
        }

        $data = $request->validate([
            'rates' => ['present', 'array', 'max:30'],
            'rates.*.max_weight_grams' => ['required', 'integer', 'min:1', 'max:100000'],
            'rates.*.price' => ['required', 'numeric', 'min:0', 'max:10000'],
            'free_shipping_threshold' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ], [
            'rates.max' => 'Massimo 30 fasce per zona.',
            'rates.*.max_weight_grams.required' => 'Ogni fascia deve avere un peso massimo.',
            'rates.*.max_weight_grams.integer' => 'Il peso deve essere un numero intero di grammi.',
            'rates.*.max_weight_grams.min' => 'Il peso deve essere almeno 1 grammo.',
            'rates.*.max_weight_grams.max' => 'Il peso non può superare 100000 grammi (100 kg).',
            'rates.*.price.required' => 'Ogni fascia deve avere un prezzo.',
            'rates.*.price.numeric' => 'Il prezzo deve essere un numero.',
            'rates.*.price.min' => 'Il prezzo non può essere negativo.',
            'free_shipping_threshold.numeric' => 'La soglia deve essere un numero.',
            'free_shipping_threshold.min' => 'La soglia non può essere negativa.',
        ]);

        // Due fasce con lo stesso peso massimo non hanno senso
        $weights = array_map(fn ($rate) => (int) $rate['max_weight_grams'], $data['rates']);

        if (count($weights) !== count(array_unique($weights))) {
            throw ValidationException::withMessages([
                'rates' => 'Ci sono due fasce con lo stesso peso massimo.',
            ]);
        }

        DB::transaction(function () use ($zone, $data) {
            ShippingRate::where('zone', $zone)->delete();

            foreach ($data['rates'] as $rate) {
                ShippingRate::create([
                    'zone' => $zone,
                    'max_weight_grams' => (int) $rate['max_weight_grams'],
                    'price' => round((float) $rate['price'], 2),
                ]);
            }

            $threshold = $data['free_shipping_threshold'] ?? null;

            StoreSetting::setValue(
                StoreSetting::freeShippingKey($zone),
                ($threshold === null || (float) $threshold <= 0) ? null : (string) round((float) $threshold, 2)
            );
        });

        $label = config("store.shipping_zones.{$zone}", $zone);

        return $this->ok("Spedizioni \"{$label}\" salvate.", $this->zonesData());
    }

    private function zonesData(): array
    {
        $labels = config('store.shipping_zones', []);

        $zones = array_map(function (string $zone) use ($labels) {
            $rates = ShippingRate::where('zone', $zone)
                ->orderBy('max_weight_grams')
                ->get()
                ->map(fn (ShippingRate $rate) => [
                    'max_weight_grams' => $rate->max_weight_grams,
                    'price' => (float) $rate->price,
                ])
                ->values()
                ->all();

            return [
                'zone' => $zone,
                'label' => $labels[$zone] ?? $zone,
                'rates' => $rates,
                'free_shipping_threshold' => StoreSetting::freeShippingThreshold($zone),
            ];
        }, ShippingRate::ZONES);

        return [
            'zones' => $zones,
            'default_product_weight_grams' => (int) config('store.default_product_weight_grams', 500),
            'europe_countries' => array_values(config('store.europe_countries', [])),
            'blocked_countries' => config('countries.blocked', []),
        ];
    }

    private function ok(string $message, mixed $data): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'errors' => null,
            'data' => $data,
        ]);
    }
}