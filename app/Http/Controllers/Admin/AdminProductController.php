<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminProductController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'q' => ['sometimes', 'string', 'max:200'],
            'type' => ['sometimes', 'in:digital,physical'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 20);
        $q = $validated['q'] ?? null;
        $type = $validated['type'] ?? null;
        $isActive = $validated['is_active'] ?? null;

        $products = Product::query()
            ->with(['variants' => fn ($query) => $query->orderBy('id')])
            ->when($type, fn ($query) => $query->where('type', $type))
            ->when($isActive !== null, fn ($query) => $query->where('is_active', (bool) $isActive))
            ->when($q, function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('description', 'like', "%{$q}%");
                });
            })
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Admin products fetched.',
            'errors' => null,
            'data' => $products,
        ]);
    }

    public function show(Product $product)
    {
        $product->load(['variants' => fn ($query) => $query->orderBy('id')]);

        return response()->json([
            'success' => true,
            'message' => 'Admin product fetched.',
            'errors' => null,
            'data' => $product,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['required', 'in:digital,physical'],
            'base_price' => ['required', 'numeric', 'min:0'],
            'image_url' => ['nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            // Obbligatorio solo per i prodotti fisici
            'weight_grams' => ['required_if:type,physical', 'nullable', 'integer', 'min:1', 'max:100000'],
            // Quantità in magazzino (vuota = illimitata), solo per i fisici
            'stock_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], $this->messages());

        $isPhysical = $validated['type'] === 'physical';

        $product = Product::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'type' => $validated['type'],
            'base_price' => $validated['base_price'],
            'image_url' => $validated['image_url'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            // I digitali non hanno né peso né magazzino (usano le key)
            'weight_grams' => $isPhysical ? (int) $validated['weight_grams'] : null,
            'stock_quantity' => $isPhysical && isset($validated['stock_quantity']) ? (int) $validated['stock_quantity'] : null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Product created.',
            'errors' => null,
            'data' => $product->fresh(),
        ], 201);
    }

    /**
     * Modifica il prodotto. Serve anche per Disattiva/Riattiva:
     * basta inviare { "is_active": false } oppure { "is_active": true }.
     */
    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['sometimes', 'in:digital,physical'],
            'base_price' => ['sometimes', 'numeric', 'min:0'],
            'image_url' => ['nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            'weight_grams' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'stock_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], $this->messages());

        // Il peso si controlla quando la richiesta cambia peso o tipo
        // (il modulo "Modifica" li invia sempre). Disattiva/Riattiva invia
        // solo is_active e funziona sempre.
        $checksWeight = $request->has('weight_grams') || $request->has('type');

        $product->fill($validated);

        if ($product->type === 'digital') {
            // I digitali non hanno né peso né magazzino
            $product->weight_grams = null;
            $product->stock_quantity = null;
        } elseif ($checksWeight && ($product->weight_grams === null || $product->weight_grams < 1)) {
            // Fisico senza peso: non si salva
            throw ValidationException::withMessages([
                'weight_grams' => [$this->messages()['weight_grams.required_if']],
            ]);
        }

        $product->save();

        return response()->json([
            'success' => true,
            'message' => 'Product updated.',
            'errors' => null,
            'data' => $product->fresh(),
        ]);
    }

    /**
     * Elimina il prodotto solo se non è mai stato venduto e non è in nessun carrello.
     * Altrimenti risponde 409 e chiede di usare "Disattiva".
     */
    public function destroy(Product $product)
    {
        $paidCount = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.product_id', $product->id)
            ->whereNotIn('orders.status', [Order::STATUS_PENDING, Order::STATUS_AWAITING_PAYMENT])
            ->distinct()
            ->count('orders.id');

        if ($paidCount > 0) {
            return $this->cannotDelete(
                "Prodotto già venduto in {$paidCount} ordini: non si può eliminare. Usa \"Disattiva\" per toglierlo dallo shop."
            );
        }

        $cartCount = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.product_id', $product->id)
            ->whereIn('orders.status', [Order::STATUS_PENDING, Order::STATUS_AWAITING_PAYMENT])
            ->distinct()
            ->count('orders.id');

        if ($cartCount > 0) {
            return $this->cannotDelete(
                "Prodotto presente in {$cartCount} carrelli di clienti: non si può eliminare. Usa \"Disattiva\" per toglierlo dallo shop."
            );
        }

        try {
            DB::transaction(function () use ($product) {
                $product->delete();
            });
        } catch (QueryException $e) {
            // Se il database blocca comunque la cancellazione
            // (per esempio key o altri dati collegati), niente errore 500.
            report($e);

            return $this->cannotDelete(
                'Il prodotto ha dati collegati e non si può eliminare. Usa "Disattiva" per toglierlo dallo shop.'
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Product deleted.',
            'errors' => null,
            'data' => null,
        ]);
    }

    private function messages(): array
    {
        return [
            'weight_grams.required_if' => 'Il peso è obbligatorio per i prodotti fisici.',
            'weight_grams.integer' => 'Il peso deve essere un numero intero di grammi.',
            'weight_grams.min' => 'Il peso deve essere almeno 1 grammo.',
            'weight_grams.max' => 'Il peso non può superare 100000 grammi (100 kg).',
            'stock_quantity.integer' => 'La quantità deve essere un numero intero.',
            'stock_quantity.min' => 'La quantità non può essere negativa.',
            'stock_quantity.max' => 'La quantità non può superare 1000000.',
        ];
    }

    private function cannotDelete(string $message)
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => null,
            'data' => null,
        ], 409);
    }
}