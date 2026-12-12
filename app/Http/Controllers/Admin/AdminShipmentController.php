<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\ShipmentService;
use Illuminate\Http\Request;

/**
 * Admin: ordini da spedire, spediti e consegnati.
 */
class AdminShipmentController extends Controller
{
    /** Elenco con filtro per stato e ricerca (numero ordine, nome, email) */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'in:to_ship,shipped,delivered,all'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $status = $validated['status'] ?? ShipmentService::TO_SHIP;
        $q = trim((string) ($validated['q'] ?? ''));

        $orders = $this->shippableOrders()
            ->when($status !== 'all', fn ($query) => $query->where('shipping_status', $status))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    if (ctype_digit($q)) {
                        $sub->orWhere('id', (int) $q);
                    }

                    $sub->orWhere('shipping_name', 'like', "%{$q}%")
                        ->orWhereHas('user', function ($user) use ($q) {
                            $user->where('email', 'like', "%{$q}%")
                                ->orWhere('name', 'like', "%{$q}%");
                        });
                });
            })
            ->with(['items.product', 'items.variant', 'user:id,name,email'])
            // Da spedire: prima i più vecchi; negli altri elenchi prima i più recenti
            ->orderBy('paid_at', $status === ShipmentService::TO_SHIP ? 'asc' : 'desc')
            ->paginate(20)
            ->withQueryString();

        $counts = $this->shippableOrders()
            ->selectRaw('shipping_status, count(*) as total')
            ->groupBy('shipping_status')
            ->pluck('total', 'shipping_status');

        return response()->json([
            'success' => true,
            'message' => 'Shipments fetched.',
            'errors' => null,
            'data' => $orders,
            'counts' => [
                ShipmentService::TO_SHIP => (int) ($counts[ShipmentService::TO_SHIP] ?? 0),
                ShipmentService::SHIPPED => (int) ($counts[ShipmentService::SHIPPED] ?? 0),
                ShipmentService::DELIVERED => (int) ($counts[ShipmentService::DELIVERED] ?? 0),
            ],
        ]);
    }

    /** Dettaglio di un ordine da spedire (con le note interne) */
    public function show(Order $order)
    {
        $this->ensureShippable($order);

        $order->load(['items.product', 'items.variant', 'user:id,name,email'])
            ->makeVisible('attention_note');

        return $this->orderResponse($order, 'Shipment fetched.');
    }

    /** Segna come spedito (o corregge il tracking) */
    public function ship(Request $request, Order $order, ShipmentService $shipments)
    {
        $validated = $request->validate([
            'carrier' => ['required', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'tracking_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'notify' => ['sometimes', 'boolean'],
        ], [
            'carrier.required' => 'Indica il corriere.',
            'carrier.max' => 'Il nome del corriere è troppo lungo.',
            'tracking_number.max' => 'Il numero di tracking è troppo lungo.',
            'tracking_url.url' => 'Il link di tracking deve iniziare con http:// o https://.',
            'tracking_url.max' => 'Il link di tracking è troppo lungo.',
        ]);

        $order = $shipments->markAsShipped(
            $order,
            $validated['carrier'],
            $validated['tracking_number'] ?? null,
            $validated['tracking_url'] ?? null,
            (bool) ($validated['notify'] ?? true)
        );

        $order->load(['items.product', 'items.variant', 'user:id,name,email'])
            ->makeVisible('attention_note');

        return $this->orderResponse($order, 'Order marked as shipped.');
    }

    /** Segna come consegnato */
    public function deliver(Order $order, ShipmentService $shipments)
    {
        $order = $shipments->markAsDelivered($order);

        $order->load(['items.product', 'items.variant', 'user:id,name,email'])
            ->makeVisible('attention_note');

        return $this->orderResponse($order, 'Order marked as delivered.');
    }

    /** Ordini pagati che contengono prodotti fisici */
    private function shippableOrders()
    {
        return Order::query()
            ->where('status', Order::STATUS_PAID)
            ->whereNotNull('shipping_status');
    }

    private function ensureShippable(Order $order): void
    {
        abort_if($order->status !== Order::STATUS_PAID || $order->shipping_status === null, 404);
    }

    private function orderResponse(Order $order, string $message)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'errors' => null,
            'data' => $order,
        ]);
    }
}