<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\KeyAssignmentService;
use Illuminate\Http\Request;

/**
 * Admin: tutti gli ordini pagati, controllo degli ordini segnalati e key mancanti.
 */
class AdminOrderController extends Controller
{
    /** Elenco con filtro e ricerca (numero ordine, nome, email) */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'filter' => ['sometimes', 'in:all,attention,shipping,digital'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $filter = $validated['filter'] ?? 'all';
        $q = trim((string) ($validated['q'] ?? ''));

        $orders = $this->paidOrders()
            ->when($filter === 'attention', fn ($query) => $query->where('needs_attention', true))
            ->when($filter === 'shipping', fn ($query) => $query->whereNotNull('shipping_status'))
            ->when($filter === 'digital', fn ($query) => $query->whereNull('shipping_status'))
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
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Orders fetched.',
            'errors' => null,
            'data' => $orders,
            'counts' => [
                'all' => $this->paidOrders()->count(),
                'attention' => $this->paidOrders()->where('needs_attention', true)->count(),
                'shipping' => $this->paidOrders()->whereNotNull('shipping_status')->count(),
                'digital' => $this->paidOrders()->whereNull('shipping_status')->count(),
            ],
        ]);
    }

    /** Dettaglio completo, con key e riepilogo delle key mancanti */
    public function show(Order $order, KeyAssignmentService $keys)
    {
        $this->ensurePaid($order);

        return $this->detailResponse($order, $keys, 'Order fetched.');
    }

    /**
     * Controllo dell'admin: nota interna e "segna come controllato".
     * { "admin_note": "...", "resolved": true }
     */
    public function review(Request $request, Order $order, KeyAssignmentService $keys)
    {
        $this->ensurePaid($order);

        $validated = $request->validate([
            'admin_note' => ['nullable', 'string', 'max:2000'],
            'resolved' => ['sometimes', 'boolean'],
        ], [
            'admin_note.max' => 'La nota può avere al massimo 2000 caratteri.',
        ]);

        if (array_key_exists('admin_note', $validated)) {
            $note = trim((string) $validated['admin_note']);
            $order->forceFill(['admin_note' => $note === '' ? null : $note]);
        }

        if (array_key_exists('resolved', $validated)) {
            $order->forceFill(
                $validated['resolved']
                    ? ['needs_attention' => false, 'attention_resolved_at' => now()]
                    : ['needs_attention' => true, 'attention_resolved_at' => null]
            );
        }

        $order->save();

        return $this->detailResponse($order, $keys, 'Order updated.');
    }

    /** Assegna le key mancanti e avvisa il cliente */
    public function assignKeys(Order $order, KeyAssignmentService $keys)
    {
        $this->ensurePaid($order);

        $result = $keys->assignMissingKeys($order);

        $message = $result['assigned'] > 0
            ? "Assegnate {$result['assigned']} key."
            : 'Nessuna key libera da assegnare: caricane di nuove nella pagina del prodotto.';

        return $this->detailResponse($order, $keys, $message, $result);
    }

    /** Ordini pagati */
    private function paidOrders()
    {
        return Order::query()->where('status', Order::STATUS_PAID);
    }

    private function ensurePaid(Order $order): void
    {
        abort_unless($order->status === Order::STATUS_PAID, 404);
    }

    private function detailResponse(Order $order, KeyAssignmentService $keys, string $message, ?array $result = null)
    {
        $order = $order->fresh();

        $order->load([
            'items.product',
            'items.variant',
            'user:id,name,email',
            'productKeys' => fn ($query) => $query->orderBy('id'),
        ])->makeVisible('attention_note');

        return response()->json([
            'success' => true,
            'message' => $message,
            'errors' => null,
            'data' => $order,
            'keys' => $keys->summary($order),
            'result' => $result,
        ]);
    }
}