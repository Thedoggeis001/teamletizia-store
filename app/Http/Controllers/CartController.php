<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;

class CartController extends Controller
{
    use AuthorizesRequests;

    /**
     * Crea un nuovo carrello (Order pending)
     */
    public function create()
    {
        $order = Order::create([
            'user_id'      => auth()->id(),
            'total_amount' => 0,
            'status'       => 'pending',
        ]);

        return response()->json($order, 201);
    }

    /**
     * Mostra il carrello
     */
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json(
            $order->load('items.product', 'items.variant')
        );
    }

    /**
     * Aggiunge un prodotto al carrello
     */
    public function addItem(Request $request, Order $order)
    {
        $this->authorize('update', $order);

        $data = $request->validate([
            'product_id' => ['required', 'exists:products,id'],
            'variant_id' => ['nullable', 'exists:product_variants,id'],
            'quantity'   => ['required', 'integer', 'min:1'],
        ]);

        $product = Product::findOrFail($data['product_id']);

        $variantId = null;

        if (!empty($data['variant_id'])) {
            $variant = ProductVariant::findOrFail($data['variant_id']);

            if ((int) $variant->product_id !== (int) $product->id) {
                throw ValidationException::withMessages([
                    'variant_id' => ['La variante selezionata non appartiene a questo prodotto.'],
                ]);
            }

            $variantId = (int) $variant->id;
        }

        $order->addProduct(
            $product,
            (int) $data['quantity'],
            $variantId
        );

        return response()->json(
            $order->fresh()->load('items.product', 'items.variant')
        );
    }

    /**
     * Rimuove una riga dal carrello
     */
    public function removeItem(Order $order, int $itemId)
    {
        $this->authorize('update', $order);

        $order->removeProductByItemId($itemId);

        return response()->json(
            $order->fresh()->load('items.product', 'items.variant')
        );
    }
}