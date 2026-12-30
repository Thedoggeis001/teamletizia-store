<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class OrderController extends Controller
{
    use AuthorizesRequests;

    /** Campi solo per l'admin: non vanno mai mostrati al cliente */
    private const ADMIN_ONLY = [
        'admin_note',
        'attention_resolved_at',
    ];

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

        $orders->each->makeHidden(self::ADMIN_ONLY);

        return response()->json($orders);
    }

    /**
     * Dettaglio singolo ordine
     */
    public function show(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json(
            $order->load(['items.product', 'items.variant'])->makeHidden(self::ADMIN_ONLY)
        );
    }

    /**
     * Chiavi associate a un ordine (senza quelle ritirate dopo un rimborso totale)
     */
    public function keys(Order $order)
    {
        $this->authorize('view', $order);

        $keys = $order->productKeys()
            ->whereNull('revoked_at')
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