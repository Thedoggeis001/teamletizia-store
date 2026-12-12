<?php

namespace App\Services;

use App\Exceptions\StoreException;
use App\Models\Order;
use App\Models\ProductKey;
use Illuminate\Support\Facades\DB;

/**
 * Key digitali di un ordine pagato: riepilogo e assegnazione di quelle mancanti
 * (es. key finite al momento del pagamento e caricate dopo dall'admin).
 */
class KeyAssignmentService
{
    public function __construct(private OrderMailer $mailer)
    {
    }

    /**
     * Per ogni prodotto digitale dell'ordine: quante key servono, quante sono assegnate,
     * quante mancano e quante sono libere in magazzino adesso.
     *
     * @return array<int, array{product_id: int, product_name: string, needed: int, assigned: int, missing: int, available: int}>
     */
    public function summary(Order $order): array
    {
        $order->loadMissing('items.product');

        $groups = $order->items
            ->filter(fn ($item) => $item->product && $item->product->type === 'digital')
            ->groupBy('product_id');

        $rows = [];

        foreach ($groups as $productId => $group) {
            $needed = (int) $group->sum('quantity');

            $assigned = ProductKey::where('order_id', $order->id)
                ->where('product_id', $productId)
                ->count();

            $available = ProductKey::where('product_id', $productId)
                ->where('is_used', false)
                ->whereNull('order_id')
                ->count();

            $first = $group->first();

            $rows[] = [
                'product_id' => (int) $productId,
                'product_name' => $first->product_name ?: ($first->product?->name ?? "#{$productId}"),
                'needed' => $needed,
                'assigned' => $assigned,
                'missing' => max(0, $needed - $assigned),
                'available' => $available,
            ];
        }

        return $rows;
    }

    /**
     * Assegna le key mancanti prendendo quelle libere.
     * Se ne assegna almeno una, manda al cliente l'email "Your keys are ready".
     *
     * @return array{assigned: int, still_missing: int}
     */
    public function assignMissingKeys(Order $order): array
    {
        $newKeys = DB::transaction(function () use ($order) {
            Order::whereKey($order->id)->lockForUpdate()->first();
            $order->refresh();

            if ($order->status !== Order::STATUS_PAID) {
                throw new StoreException('Solo gli ordini pagati possono ricevere key.');
            }

            $assignedNow = [];

            foreach ($this->summary($order) as $row) {
                if ($row['missing'] <= 0) {
                    continue;
                }

                // SKIP LOCKED: se nello stesso momento un altro ordine prende key, ognuno prende key diverse
                $keys = ProductKey::where('product_id', $row['product_id'])
                    ->where('is_used', false)
                    ->whereNull('order_id')
                    ->orderBy('id')
                    ->limit($row['missing'])
                    ->lock('for update skip locked')
                    ->get();

                foreach ($keys as $key) {
                    $key->update([
                        'is_used' => true,
                        'used_at' => now(),
                        'order_id' => $order->id,
                    ]);

                    $assignedNow[] = [
                        'product_name' => $row['product_name'],
                        'key_value' => $key->key_value,
                    ];
                }
            }

            return $assignedNow;
        });

        $fresh = $order->fresh();
        $stillMissing = array_sum(array_column($this->summary($fresh), 'missing'));

        if (count($newKeys) > 0) {
            $this->mailer->sendKeysReady($fresh, $newKeys);
        }

        return [
            'assigned' => count($newKeys),
            'still_missing' => $stillMissing,
        ];
    }
}