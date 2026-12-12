<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spedizione del carrello: indirizzo e preventivo del costo.
 * Messaggi in inglese per il cliente.
 */
class CartShippingController extends Controller
{
    use AuthorizesRequests;

    /** GET /api/cart/{order}/shipping */
    public function show(Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        return $this->summary($order);
    }

    /** PUT /api/cart/{order}/shipping-address */
    public function update(Request $request, Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'line1' => ['required', 'string', 'max:200'],
            'line2' => ['nullable', 'string', 'max:200'],
            'postal_code' => ['required', 'string', 'max:20'],
            'city' => ['required', 'string', 'max:120'],
            'country' => ['required', 'string', 'size:2'],
            'phone' => ['nullable', 'string', 'max:40'],
        ], [], [
            'name' => 'full name',
            'line1' => 'address',
            'line2' => 'address line 2',
            'postal_code' => 'postal code',
        ]);

        $order->setShippingAddress($data);

        return $this->summary($order->fresh(), 'Shipping address saved.');
    }

    private function summary(Order $order, ?string $message = null): JsonResponse
    {
        $hasAddress = $order->hasShippingAddress();

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'address' => $hasAddress ? $order->shippingAddress() : null,
                // Nessun indirizzo ancora: proponi quello dell'ultimo ordine pagato
                'suggested_address' => $hasAddress ? null : $this->lastAddressOf($order),
                'quote' => $order->shippingQuote(),
            ],
        ]);
    }

    private function lastAddressOf(Order $order): ?array
    {
        $last = Order::where('user_id', $order->user_id)
            ->where('status', Order::STATUS_PAID)
            ->whereNotNull('shipping_country')
            ->whereNotNull('shipping_line1')
            ->orderByDesc('paid_at')
            ->first();

        return $last ? $last->shippingAddress() : null;
    }
}