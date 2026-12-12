<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gestione coupon dall'admin (messaggi in italiano: li legge solo l'admin).
 */
class AdminCouponController extends Controller
{
    /** GET /api/admin/coupons */
    public function index(): JsonResponse
    {
        $coupons = Coupon::with('products')
            ->withCount(['orders as paid_uses' => fn ($query) => $query->where('status', Order::STATUS_PAID)])
            ->orderByDesc('id')
            ->get();

        return $this->ok('Coupon caricati.', $coupons->map(fn (Coupon $coupon) => $this->present($coupon))->values());
    }

    /** GET /api/admin/coupons/{coupon} */
    public function show(Coupon $coupon): JsonResponse
    {
        return $this->ok('Coupon caricato.', $this->present($coupon));
    }

    /** POST /api/admin/coupons */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $coupon = DB::transaction(function () use ($data) {
            $coupon = Coupon::create(Arr::except($data, ['product_ids']));
            $coupon->products()->sync($data['product_ids']);

            return $coupon;
        });

        return $this->ok('Coupon creato.', $this->present($coupon->fresh()), 201);
    }

    /** PUT /api/admin/coupons/{coupon}  (si possono mandare anche solo alcuni campi, es. is_active) */
    public function update(Request $request, Coupon $coupon): JsonResponse
    {
        $data = $this->validated($request, $coupon);

        DB::transaction(function () use ($coupon, $data) {
            $coupon->fill(Arr::except($data, ['product_ids']));
            $coupon->save();

            if (array_key_exists('product_ids', $data)) {
                $coupon->products()->sync($data['product_ids']);
            }
        });

        return $this->ok('Coupon aggiornato.', $this->present($coupon->fresh()));
    }

    /** DELETE /api/admin/coupons/{coupon}  (solo se mai usato in un ordine pagato) */
    public function destroy(Coupon $coupon): JsonResponse
    {
        $uses = $coupon->paidUsesCount();

        if ($uses > 0) {
            return response()->json([
                'success' => false,
                'message' => "Coupon già usato in {$uses} ordini pagati: non si può eliminare. Disattivalo.",
                'errors' => null,
                'data' => null,
            ], 409);
        }

        $coupon->delete();

        return $this->ok('Coupon eliminato.', null);
    }

    /** GET /api/admin/products/{product}/coupons  — tutti i coupon, con "applies" per questo prodotto */
    public function productCoupons(Product $product): JsonResponse
    {
        $coupons = Coupon::with('products')
            ->withCount(['orders as paid_uses' => fn ($query) => $query->where('status', Order::STATUS_PAID)])
            ->orderByDesc('id')
            ->get();

        $data = $coupons->map(function (Coupon $coupon) use ($product) {
            return $this->present($coupon) + [
                'applies' => $coupon->products->contains('id', $product->id),
            ];
        })->values();

        return $this->ok('Coupon del prodotto caricati.', $data);
    }

    /** PUT /api/admin/products/{product}/coupons/{coupon}  { "applies": true|false } */
    public function setProductCoupon(Request $request, Product $product, Coupon $coupon): JsonResponse
    {
        $validated = $request->validate([
            'applies' => ['required', 'boolean'],
        ]);

        if ($validated['applies']) {
            $coupon->products()->syncWithoutDetaching([$product->id]);
        } else {
            $others = $coupon->products()->where('products.id', '!=', $product->id)->count();

            if ($others === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Il coupon deve valere per almeno un prodotto. Per fermarlo, disattivalo.',
                    'errors' => null,
                    'data' => null,
                ], 422);
            }

            $coupon->products()->detach($product->id);
        }

        return $this->ok(
            $validated['applies'] ? 'Prodotto aggiunto al coupon.' : 'Prodotto tolto dal coupon.',
            $this->present($coupon->fresh()) + ['applies' => (bool) $validated['applies']]
        );
    }

    /* =======================
     * SUPPORTO
     * ======================= */

    private function validated(Request $request, ?Coupon $coupon = null): array
    {
        if ($request->has('code')) {
            $request->merge(['code' => Coupon::normalizeCode((string) $request->input('code'))]);
        }

        // In creazione i campi principali sono obbligatori, in modifica si può mandare solo ciò che cambia
        $required = $coupon ? 'sometimes' : 'required';

        $type = $request->input('discount_type', $coupon?->discount_type);
        $maxValue = $type === Coupon::TYPE_PERCENT ? 'max:100' : 'max:100000';

        $data = $request->validate([
            'code' => [$required, 'string', 'max:50', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('coupons', 'code')->ignore($coupon?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'discount_type' => [$required, Rule::in([Coupon::TYPE_PERCENT, Coupon::TYPE_FIXED])],
            'discount_value' => [$required, 'numeric', 'min:0.01', $maxValue],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0'],
            'once_per_customer' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'product_ids' => [$required, 'array', 'min:1'],
            'product_ids.*' => ['integer', 'distinct', Rule::exists('products', 'id')],
        ], [
            'code.required' => 'Inserisci un codice.',
            'code.regex' => 'Il codice può contenere solo lettere, numeri, - e _ (senza spazi).',
            'code.unique' => 'Esiste già un coupon con questo codice.',
            'discount_type.required' => 'Scegli percentuale o importo fisso.',
            'discount_value.required' => 'Inserisci il valore dello sconto.',
            'discount_value.min' => 'Lo sconto deve essere maggiore di zero.',
            'discount_value.max' => $type === Coupon::TYPE_PERCENT
                ? 'La percentuale non può superare 100.'
                : 'Importo troppo alto.',
            'product_ids.required' => 'Scegli almeno un prodotto.',
            'product_ids.min' => 'Scegli almeno un prodotto.',
            'product_ids.*.exists' => 'Uno dei prodotti scelti non esiste più.',
            'starts_at.date' => 'Data di inizio non valida.',
            'ends_at.date' => 'Data di fine non valida.',
        ]);

        // La fine non può essere prima dell'inizio (anche confrontando con i valori già salvati)
        $startsAt = array_key_exists('starts_at', $data) ? $data['starts_at'] : $coupon?->starts_at;
        $endsAt = array_key_exists('ends_at', $data) ? $data['ends_at'] : $coupon?->ends_at;

        if ($startsAt && $endsAt && Carbon::parse($endsAt)->lt(Carbon::parse($startsAt))) {
            throw ValidationException::withMessages([
                'ends_at' => 'La data di fine deve essere dopo la data di inizio.',
            ]);
        }

        return $data;
    }

    private function present(Coupon $coupon): array
    {
        $coupon->loadMissing('products');

        return [
            'id' => $coupon->id,
            'code' => $coupon->code,
            'description' => $coupon->description,
            'discount_type' => $coupon->discount_type,
            'discount_value' => (float) $coupon->discount_value,
            'starts_at' => $coupon->starts_at?->toIso8601String(),
            'ends_at' => $coupon->ends_at?->toIso8601String(),
            'min_order_amount' => $coupon->min_order_amount !== null ? (float) $coupon->min_order_amount : null,
            'once_per_customer' => (bool) $coupon->once_per_customer,
            'is_active' => (bool) $coupon->is_active,
            'status' => $coupon->status(),
            'paid_uses' => (int) ($coupon->paid_uses ?? $coupon->paidUsesCount()),
            'products' => $coupon->products
                ->map(fn (Product $product) => ['id' => $product->id, 'name' => $product->name])
                ->values(),
            'product_ids' => $coupon->products->pluck('id')->map(fn ($id) => (int) $id)->values(),
            'created_at' => $coupon->created_at?->toIso8601String(),
            'updated_at' => $coupon->updated_at?->toIso8601String(),
        ];
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'errors' => null,
            'data' => $data,
        ], $status);
    }
}