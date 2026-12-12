<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Codice sconto nel carrello del cliente.
 * Gli errori (codice scaduto, minimo non raggiunto, ecc.) arrivano come 422
 * con un messaggio in inglese per il cliente (StoreException).
 */
class CartCouponController extends Controller
{
    use AuthorizesRequests;

    /** POST /api/cart/{order}/coupon  { "code": "WINTER20" } */
    public function store(Request $request, Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        $validated = $request->validate(
            ['code' => ['required', 'string', 'max:50']],
            ['code.required' => 'Enter a discount code.']
        );

        $coupon = $order->applyCoupon($validated['code']);

        return $this->cartResponse($order, "Discount code {$coupon->code} applied.");
    }

    /** DELETE /api/cart/{order}/coupon */
    public function destroy(Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        $order->removeCoupon();

        return $this->cartResponse($order, 'Discount code removed.');
    }

    private function cartResponse(Order $order, string $message): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $order->fresh()->load(['items.product', 'items.variant']),
        ]);
    }
}