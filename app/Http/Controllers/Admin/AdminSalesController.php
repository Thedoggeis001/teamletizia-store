<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Carbon\CarbonImmutable;

/**
 * Admin: riepilogo vendite (solo ordini pagati).
 * Negozio dimostrativo: i dati sono pagamenti di prova di Stripe in modalità test.
 * Giorni e periodi sono calcolati sull'ora italiana.
 */
class AdminSalesController extends Controller
{
    private const TIMEZONE = 'Europe/Rome';
    private const DAILY_DAYS = 30;
    private const TOP_LIMIT = 5;

    public function index()
    {
        $todayStart = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        $starts = [
            'today' => $todayStart,
            'last_7_days' => $todayStart->subDays(6),
            'last_30_days' => $todayStart->subDays(self::DAILY_DAYS - 1),
            'all_time' => null,
        ];

        $periods = [];

        foreach ($starts as $key => $start) {
            $periods[$key] = $this->summary($this->toAppTime($start));
        }

        return response()->json([
            'success' => true,
            'message' => 'Sales fetched.',
            'errors' => null,
            'data' => [
                'currency' => 'EUR',
                'timezone' => self::TIMEZONE,
                'generated_at' => now()->toIso8601String(),
                'periods' => $periods,
                'daily' => $this->daily($todayStart),
                'top_products' => [
                    'last_30_days' => $this->topProducts($this->toAppTime($starts['last_30_days'])),
                    'all_time' => $this->topProducts(null),
                ],
                // Vecchi ordini del checkout simulato: pagati ma senza data di pagamento
                'orders_without_payment_date' => $this->paidOrders()->whereNull('paid_at')->count(),
            ],
        ]);
    }

    /** Ordini pagati */
    private function paidOrders()
    {
        return Order::query()->where('status', Order::STATUS_PAID);
    }

    /** Porta un orario italiano nel fuso del database, per confrontarlo con paid_at */
    private function toAppTime(?CarbonImmutable $moment): ?CarbonImmutable
    {
        return $moment?->setTimezone(config('app.timezone', 'UTC'));
    }

    /** Totali di un periodo (from = null: da sempre, compresi gli ordini senza data) */
    private function summary(?CarbonImmutable $from): array
    {
        $row = $this->paidOrders()
            ->when($from, fn ($query) => $query->where('paid_at', '>=', $from))
            ->toBase()
            ->selectRaw('COUNT(*) AS orders_count')
            ->selectRaw('COALESCE(SUM(total_amount), 0) AS revenue')
            ->selectRaw('COALESCE(SUM(discount_amount), 0) AS discounts')
            ->selectRaw('COALESCE(SUM(shipping_amount), 0) AS shipping')
            ->first();

        $orders = (int) ($row->orders_count ?? 0);
        $revenue = round((float) ($row->revenue ?? 0), 2);

        return [
            'orders' => $orders,
            'revenue' => $revenue,
            'average_order' => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
            'discounts' => round((float) ($row->discounts ?? 0), 2),
            'shipping' => round((float) ($row->shipping ?? 0), 2),
        ];
    }

    /** Incasso giorno per giorno negli ultimi 30 giorni (anche i giorni a zero) */
    private function daily(CarbonImmutable $todayStart): array
    {
        $firstDay = $todayStart->subDays(self::DAILY_DAYS - 1);
        $days = [];

        for ($i = 0; $i < self::DAILY_DAYS; $i++) {
            $date = $firstDay->addDays($i)->toDateString();
            $days[$date] = ['date' => $date, 'orders' => 0, 'revenue' => 0.0];
        }

        $orders = $this->paidOrders()
            ->where('paid_at', '>=', $this->toAppTime($firstDay))
            ->get(['id', 'paid_at', 'total_amount']);

        foreach ($orders as $order) {
            $date = CarbonImmutable::instance($order->paid_at)
                ->setTimezone(self::TIMEZONE)
                ->toDateString();

            if (! isset($days[$date])) {
                continue;
            }

            $days[$date]['orders']++;
            $days[$date]['revenue'] += (float) $order->total_amount;
        }

        return array_values(array_map(
            fn (array $day) => [...$day, 'revenue' => round($day['revenue'], 2)],
            $days
        ));
    }

    /**
     * Prodotti più venduti per numero di pezzi.
     * gross_revenue = prezzo x quantità, prima degli sconti e senza spedizione.
     */
    private function topProducts(?CarbonImmutable $from): array
    {
        $rows = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', Order::STATUS_PAID)
            ->when($from, fn ($query) => $query->where('orders.paid_at', '>=', $from))
            ->toBase()
            ->select('order_items.product_id')
            ->selectRaw('SUM(order_items.quantity) AS units_sold')
            ->selectRaw('COALESCE(SUM(order_items.quantity * order_items.unit_price), 0) AS gross_revenue')
            ->groupBy('order_items.product_id')
            ->orderByDesc('units_sold')
            ->orderByDesc('gross_revenue')
            ->orderBy('order_items.product_id')
            ->limit(self::TOP_LIMIT)
            ->get();

        $ids = $rows->pluck('product_id')->map(fn ($id) => (int) $id)->all();

        $products = Product::whereIn('id', $ids)->get(['id', 'name', 'type'])->keyBy('id');

        // Nome salvato sull'ordine, se il prodotto nel frattempo è stato cambiato
        $snapshotNames = OrderItem::whereIn('product_id', $ids)
            ->whereNotNull('product_name')
            ->orderBy('id')
            ->pluck('product_name', 'product_id');

        return $rows->map(function ($row) use ($products, $snapshotNames) {
            $id = (int) $row->product_id;
            $product = $products->get($id);

            return [
                'product_id' => $id,
                'name' => $product?->name ?? $snapshotNames->get($id) ?? "#{$id}",
                'type' => $product?->type,
                'units_sold' => (int) $row->units_sold,
                'gross_revenue' => round((float) $row->gross_revenue, 2),
            ];
        })->values()->all();
    }
}