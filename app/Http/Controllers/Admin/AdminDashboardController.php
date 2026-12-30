<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\StoreSetting;
use Carbon\CarbonImmutable;

/**
 * Admin: numeri per la dashboard in una sola chiamata
 * (incasso 30 giorni, magazzino da controllare, key mancanti).
 */
class AdminDashboardController extends Controller
{
    private const TIMEZONE = 'Europe/Rome';
    private const LIST_LIMIT = 10;

    public function index()
    {
        return response()->json([
            'success' => true,
            'message' => 'Dashboard fetched.',
            'errors' => null,
            'data' => [
                'sales_last_30_days' => $this->salesLast30Days(),
                'stock' => $this->stock(),
                'missing_keys' => $this->missingKeys(),
            ],
        ]);
    }

    /** Ordini pagati e incasso degli ultimi 30 giorni (ora italiana, oggi compreso) */
    private function salesLast30Days(): array
    {
        $from = CarbonImmutable::now(self::TIMEZONE)
            ->startOfDay()
            ->subDays(29)
            ->setTimezone(config('app.timezone', 'UTC'));

        $row = Order::query()
            ->where('status', Order::STATUS_PAID)
            ->where('paid_at', '>=', $from)
            ->toBase()
            ->selectRaw('COUNT(*) AS orders_count')
            ->selectRaw('COALESCE(SUM(total_amount), 0) AS revenue')
            ->first();

        return [
            'orders' => (int) ($row->orders_count ?? 0),
            'revenue' => round((float) ($row->revenue ?? 0), 2),
        ];
    }

    /**
     * Magazzino dei prodotti fisici attivi: esauriti e sotto la soglia "Only X left".
     * Con varianti conta la quantità di ogni variante; quantità vuota = illimitata (non conta).
     */
    private function stock(): array
    {
        $threshold = StoreSetting::lowStockThreshold();
        $rows = [];

        $products = Product::query()
            ->where('type', 'physical')
            ->where('is_active', true)
            ->with('variants')
            ->orderBy('name')
            ->get();

        foreach ($products as $product) {
            if ($product->variants->isNotEmpty()) {
                foreach ($product->variants as $variant) {
                    if ($variant->stock_quantity === null) {
                        continue;
                    }

                    $rows[] = $this->stockRow($product, $variant->id, $variant->name, (int) $variant->stock_quantity);
                }
            } elseif ($product->stock_quantity !== null) {
                $rows[] = $this->stockRow($product, null, null, (int) $product->stock_quantity);
            }
        }

        $out = array_values(array_filter($rows, fn (array $row) => $row['stock'] <= 0));

        $low = $threshold === null
            ? []
            : array_values(array_filter($rows, fn (array $row) => $row['stock'] > 0 && $row['stock'] <= $threshold));

        usort($low, fn (array $a, array $b) => $a['stock'] <=> $b['stock']);

        return [
            'threshold' => $threshold,
            'out_of_stock_count' => count($out),
            'low_stock_count' => count($low),
            'out_of_stock' => array_slice($out, 0, self::LIST_LIMIT),
            'low_stock' => array_slice($low, 0, self::LIST_LIMIT),
        ];
    }

    private function stockRow(Product $product, ?int $variantId, ?string $variantName, int $stock): array
    {
        return [
            'product_id' => (int) $product->id,
            'product_name' => $product->name,
            'variant_id' => $variantId,
            'variant_name' => $variantName,
            'stock' => $stock,
        ];
    }

    /** Ordini pagati con key digitali ancora da assegnare */
    private function missingKeys(): array
    {
        $needed = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('orders.status', Order::STATUS_PAID)
            ->where('products.type', 'digital')
            ->toBase()
            ->select('order_items.order_id', 'order_items.product_id')
            ->selectRaw('SUM(order_items.quantity) AS needed')
            ->groupBy('order_items.order_id', 'order_items.product_id')
            ->get();

        if ($needed->isEmpty()) {
            return ['orders_count' => 0, 'keys_missing' => 0, 'orders' => []];
        }

        $assigned = ProductKey::query()
            ->whereIn('order_id', $needed->pluck('order_id')->unique()->values()->all())
            ->toBase()
            ->select('order_id', 'product_id')
            ->selectRaw('COUNT(*) AS assigned')
            ->groupBy('order_id', 'product_id')
            ->get()
            ->keyBy(fn ($row) => $row->order_id . ':' . $row->product_id);

        $missingByOrder = [];

        foreach ($needed as $row) {
            $key = $row->order_id . ':' . $row->product_id;
            $missing = (int) $row->needed - (int) ($assigned->get($key)->assigned ?? 0);

            if ($missing > 0) {
                $orderId = (int) $row->order_id;
                $missingByOrder[$orderId] = ($missingByOrder[$orderId] ?? 0) + $missing;
            }
        }

        // Dal più recente
        krsort($missingByOrder);

        $orders = [];

        foreach (array_slice($missingByOrder, 0, self::LIST_LIMIT, true) as $orderId => $missing) {
            $orders[] = ['order_id' => $orderId, 'missing' => $missing];
        }

        return [
            'orders_count' => count($missingByOrder),
            'keys_missing' => array_sum($missingByOrder),
            'orders' => $orders,
        ];
    }
}