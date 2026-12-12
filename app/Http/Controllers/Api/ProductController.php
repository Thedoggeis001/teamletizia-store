<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    /**
     * GET /api/products
     * Elenco pubblico (solo prodotti attivi)
     * - paginazione: ?page= & ?per_page=
     * - ricerca: ?q=
     * - filtro: ?type=digital|physical
     * - ordine: ?sort=name|base_price|created_at & ?dir=asc|desc
     * - include varianti, magazzino e "esaurito"
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'q' => ['sometimes', 'string', 'max:200'],
            'type' => ['sometimes', 'in:digital,physical'],
            'sort' => ['sometimes', 'in:name,base_price,created_at'],
            'dir' => ['sometimes', 'in:asc,desc'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 12);
        $q = $validated['q'] ?? null;
        $type = $validated['type'] ?? null;

        $sort = $validated['sort'] ?? 'created_at';
        $dir = $validated['dir'] ?? 'desc';

        // whitelist anti SQL injection
        $sortMap = [
            'name' => 'name',
            'base_price' => 'base_price',
            'created_at' => 'created_at',
        ];
        $sortColumn = $sortMap[$sort] ?? 'created_at';

        $products = Product::query()
            ->where('is_active', true)
            ->with(['variants' => fn ($query) => $query->orderBy('id')])
            ->withExists([
                'keys as has_keys' => fn ($query) => $query->where('is_used', false)->whereNull('order_id'),
            ])
            ->when($type, fn ($query) => $query->where('type', $type))
            ->when($q, function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('description', 'like', "%{$q}%");
                });
            })
            ->orderBy($sortColumn, $dir)
            ->paginate($perPage)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Products fetched.',
            'errors' => null,
            'data' => ProductResource::collection($products)->response()->getData(true),
        ]);
    }

    /**
     * GET /api/products/{product}
     * Dettaglio pubblico
     * - 404 se non attivo
     * - include varianti con il loro magazzino
     * - include has_keys per i prodotti digitali
     */
    public function show(Product $product)
    {
        abort_unless($product->is_active, 404);

        $product->load([
            'variants' => fn ($query) => $query->orderBy('id'),
        ]);

        $hasKeys = false;

        // Key libere: non usate e non assegnate a un ordine
        if ($product->type === 'digital') {
            $hasKeys = $product->keys()
                ->where('is_used', false)
                ->whereNull('order_id')
                ->exists();
        }

        // Valore letto da ProductResource e da Product::isSoldOut()
        $product->has_keys = $hasKeys;

        return response()->json([
            'success' => true,
            'message' => 'Product fetched.',
            'errors' => null,
            'data' => (new ProductResource($product))->resolve(),
        ]);
    }
}