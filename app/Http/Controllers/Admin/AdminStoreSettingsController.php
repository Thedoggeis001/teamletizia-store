<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StoreSetting;
use Illuminate\Http\Request;

/**
 * Impostazioni generali del negozio (per ora: soglia "Only X left").
 */
class AdminStoreSettingsController extends Controller
{
    public function show()
    {
        return $this->response('Store settings fetched.');
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            // Vuoto o 0 = non mostrare mai "Only X left"
            'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ], [
            'low_stock_threshold.integer' => 'La soglia deve essere un numero intero.',
            'low_stock_threshold.min' => 'La soglia non può essere negativa.',
            'low_stock_threshold.max' => 'La soglia non può superare 1000.',
        ]);

        $threshold = $validated['low_stock_threshold'] ?? null;

        StoreSetting::setValue(
            StoreSetting::LOW_STOCK_THRESHOLD,
            $threshold ? (string) (int) $threshold : ''
        );

        return $this->response('Store settings saved.');
    }

    private function response(string $message)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'errors' => null,
            'data' => [
                'low_stock_threshold' => StoreSetting::lowStockThreshold(),
            ],
        ]);
    }
}