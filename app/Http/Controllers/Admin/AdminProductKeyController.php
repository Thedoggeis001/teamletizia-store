<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductKey;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminProductKeyController extends Controller
{
    /** Lunghezza massima di una key (uguale alla colonna del database) */
    private const MAX_KEY_LENGTH = 255;

    /**
     * GET /api/admin/products/{product}/keys
     * Elenco paginato + statistiche su TUTTE le key del prodotto.
     */
    public function index(Product $product)
    {
        $keys = $product->keys()
            ->orderByDesc('id')
            ->paginate(50);

        $total = $product->keys()->count();
        $available = $product->keys()
            ->where('is_used', false)
            ->whereNull('order_id')
            ->count();

        return response()->json([
            'success' => true,
            'message' => 'Keys fetched.',
            'errors' => null,
            'data' => $keys,
            'stats' => [
                'total' => $total,
                'available' => $available,
                'used' => $total - $available,
            ],
        ]);
    }

    /**
     * POST /api/admin/products/{product}/keys
     * Aggiunge una key singola.
     */
    public function store(Request $request, Product $product)
    {
        $request->merge([
            'key_value' => trim((string) $request->input('key_value')),
        ]);

        $validated = $request->validate([
            'key_value' => [
                'required',
                'string',
                'max:' . self::MAX_KEY_LENGTH,
                Rule::unique('product_keys', 'key_value'),
            ],
        ], [
            'key_value.unique' => 'Questa key esiste già.',
            'key_value.max' => 'La key può avere al massimo ' . self::MAX_KEY_LENGTH . ' caratteri.',
        ]);

        $key = $product->keys()->create([
            'key_value' => $validated['key_value'],
            'is_used' => false,
            'used_at' => null,
            'order_id' => null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Key created.',
            'errors' => null,
            'data' => $key,
        ], 201);
    }

    /**
     * POST /api/admin/products/{product}/keys/import
     * body: { "keys": ["AAA", "BBB", ...] }
     * Le key già presenti (in qualsiasi prodotto) vengono saltate, non fanno fallire l'import.
     */
    public function import(Request $request, Product $product)
    {
        $validated = $request->validate([
            'keys' => ['required', 'array', 'min:1', 'max:5000'],
            'keys.*' => ['required', 'string', 'max:' . self::MAX_KEY_LENGTH],
        ], [
            'keys.*.max' => 'Ogni key può avere al massimo ' . self::MAX_KEY_LENGTH . ' caratteri.',
        ]);

        $cleaned = collect($validated['keys'])
            ->map(fn ($k) => trim((string) $k))
            ->filter()
            ->values();

        $unique = $cleaned->unique()->values();
        $duplicatesInList = $cleaned->count() - $unique->count();

        // Key già presenti nel database
        $existing = ProductKey::whereIn('key_value', $unique->all())
            ->pluck('key_value')
            ->all();

        $toInsert = $unique->diff($existing)->values();

        $now = now();
        $inserted = 0;

        foreach ($toInsert->chunk(1000) as $chunk) {
            $rows = $chunk->map(fn ($k) => [
                'product_id' => $product->id,
                'order_id' => null,
                'key_value' => $k,
                'is_used' => false,
                'used_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all();

            // insertOrIgnore: se nel frattempo qualcuno ha inserito la stessa key, la salta senza errori
            $inserted += ProductKey::insertOrIgnore($rows);
        }

        return response()->json([
            'success' => true,
            'message' => 'Keys imported.',
            'errors' => null,
            'data' => [
                'requested' => count($validated['keys']),
                'inserted' => $inserted,
                'skipped_existing' => count($existing) + ($toInsert->count() - $inserted),
                'skipped_duplicates_in_list' => $duplicatesInList,
            ],
        ], 201);
    }

    public function destroy(ProductKey $key)
    {
        // sicurezza: non cancellare se già usata/assegnata
        if ($key->is_used || $key->order_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Questa key è già stata usata o assegnata a un ordine: non può essere eliminata.',
                'errors' => null,
                'data' => null,
            ], 409);
        }

        $key->delete();

        return response()->json([
            'success' => true,
            'message' => 'Key deleted.',
            'errors' => null,
            'data' => null,
        ]);
    }
}
