<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class OrderController extends Controller
{
    use AuthorizesRequests;

    /**
     * "My orders": solo gli ordini PAGATI dell'utente loggato
     * (niente carrelli, pagamenti in corso o carrelli chiusi),
     * dal pagamento più recente al più vecchio.
     */
    public function index()
    {
        $orders = Order::where('user_id', auth()->id())
            ->where('status', Order::STATUS_PAID)
            ->with(['items.product', 'items.variant'])
            ->orderByRaw('COALESCE(paid_at, updated_at) DESC')
            ->get();

        return response()->json($orders);
    }

    /**
     * Dettaglio singolo ordine
     */
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json(
            $order->load(['items.product', 'items.variant'])
        );
    }

    /**
     * Chiavi associate a un ordine
     */
    public function keys(Order $order)
    {
        $this->authorize('view', $order);

        $keys = $order->productKeys()
            ->with('product:id,name')
            ->get([
                'id',
                'product_id',
                'order_id',
                'key_value',
                'is_used',
                'used_at',
                'created_at',
            ]);

        return response()->json($keys);
    }
}