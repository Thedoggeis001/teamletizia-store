<?php

namespace App\Models;

use App\Exceptions\StoreException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Order extends Model
{
    /* =======================
     * STATI
     * ======================= */

    public const STATUS_PENDING = 'pending';                    // carrello modificabile
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';  // sessione Stripe aperta, carrello bloccato
    public const STATUS_PAID = 'paid';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    /** Importo minimo accettato da Stripe (euro) */
    public const STRIPE_MIN_AMOUNT = 0.50;

    /** Quantità massima per singola riga del carrello */
    public const MAX_QUANTITY_PER_ITEM = 10;

    protected $fillable = [
        'user_id',
        'total_amount',
        'status',
        'payment_reference',
        'stripe_session_id',
        'paid_at',
        'needs_attention',
        'attention_note',
        'coupon_code',
        'discount_type',
        'discount_value',
        'discount_amount',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'needs_attention' => 'boolean',
    ];

    /** Note interne: non vanno mai mostrate al cliente */
    protected $hidden = [
        'attention_note',
    ];

    /* =======================
     * RELAZIONI
     * ======================= */

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function productKeys(): HasMany
    {
        return $this->hasMany(ProductKey::class);
    }

    /* =======================
     * CARRELLO (NO PREZZI)
     * ======================= */

    public function addProduct(Product $product, int $quantity = 1, ?int $variantId = null): void
    {
        $this->ensurePending();
        $this->ensureValidQuantity($quantity);
        $this->validateProductForCart($product, $variantId);

        DB::transaction(function () use ($product, $quantity, $variantId) {
            $item = $this->items()
                ->where('product_id', $product->id)
                ->where('product_variant_id', $variantId)
                ->lockForUpdate()
                ->first();

            if ($item) {
                $newQuantity = $item->quantity + $quantity;
                $this->ensureValidQuantity($newQuantity);

                $item->update([
                    'quantity' => $newQuantity,
                ]);
            } else {
                $this->items()->create([
                    'product_id' => $product->id,
                    'product_variant_id' => $variantId,
                    'quantity' => $quantity,
                ]);
            }

            $this->normalizeItems();
        });
    }

    public function changeQuantity(Product $product, int $quantity, ?int $variantId = null): void
    {
        $this->ensurePending();
        $this->ensureValidQuantity($quantity);

        DB::transaction(function () use ($product, $quantity, $variantId) {
            $item = $this->items()
                ->where('product_id', $product->id)
                ->where('product_variant_id', $variantId)
                ->lockForUpdate()
                ->first();

            if (! $item) {
                throw new StoreException('This product is not in your cart.');
            }

            $item->update([
                'quantity' => $quantity,
            ]);

            $this->normalizeItems();
        });
    }

    public function removeProduct(Product $product, ?int $variantId = null): void
    {
        $this->ensurePending();

        DB::transaction(function () use ($product, $variantId) {
            $item = $this->items()
                ->where('product_id', $product->id)
                ->where('product_variant_id', $variantId)
                ->lockForUpdate()
                ->first();

            if (! $item) {
                throw new StoreException('This product is not in your cart.');
            }

            $item->delete();

            $this->normalizeItems();
        });
    }

    public function removeProductByItemId(int $itemId): void
    {
        $this->ensurePending();

        DB::transaction(function () use ($itemId) {
            $item = $this->items()
                ->where('id', $itemId)
                ->lockForUpdate()
                ->first();

            if (! $item) {
                throw new StoreException('Cart item not found.');
            }

            $item->delete();

            $this->normalizeItems();
        });
    }

    /* =======================
     * NORMALIZZAZIONE
     * ======================= */

    protected function normalizeItems(): void
    {
        $items = $this->items()->get();

        $groups = $items->groupBy(fn ($i) =>
            $i->product_id . ':' . ($i->product_variant_id ?? 'null')
        );

        foreach ($groups as $group) {
            if ($group->count() <= 1) {
                continue;
            }

            $main = $group->first();

            $main->update([
                'quantity' => $group->sum('quantity'),
            ]);

            $group->slice(1)->each->delete();
        }
    }

    /* =======================
     * VALIDAZIONI
     * ======================= */

    protected function ensurePending(): void
    {
        if ($this->status === self::STATUS_AWAITING_PAYMENT) {
            throw new StoreException('A payment is in progress for this cart. Cancel it before changing the cart.');
        }

        if ($this->status !== self::STATUS_PENDING) {
            throw new StoreException('This order can no longer be changed.');
        }
    }

    protected function ensureValidQuantity(int $quantity): void
    {
        if ($quantity < 1) {
            throw new StoreException('Invalid quantity.');
        }

        if ($quantity > self::MAX_QUANTITY_PER_ITEM) {
            throw new StoreException('You can buy at most ' . self::MAX_QUANTITY_PER_ITEM . ' units of the same item.');
        }
    }

    protected function validateProductForCart(Product $product, ?int $variantId): void
    {
        $product->refresh();

        if (! $product->is_active) {
            throw new StoreException('This product is not available.');
        }

        if (! in_array($product->type, ['digital', 'physical'], true)) {
            throw new StoreException('Invalid product type.');
        }

        if ($variantId !== null) {
            $variant = ProductVariant::where('id', $variantId)
                ->where('product_id', $product->id)
                ->first();

            if (! $variant) {
                throw new StoreException('Invalid variant.');
            }
        }
    }

    /* =======================
     * PAGAMENTO: PREPARAZIONE
     * Chiamato PRIMA di creare la sessione Stripe.
     * Fissa prezzi e nomi, calcola il totale, controlla le key e blocca il carrello.
     * ======================= */

    public function prepareForPayment(): void
    {
        DB::transaction(function () {
            // Blocca la riga dell'ordine finché la transazione non finisce
            static::whereKey($this->id)->lockForUpdate()->first();
            $this->refresh();

            if ($this->status !== self::STATUS_PENDING) {
                throw new StoreException('This order can no longer be changed.');
            }

            $this->load(['items.product', 'items.variant']);

            if ($this->items->isEmpty()) {
                throw new StoreException('Your cart is empty.');
            }

            foreach ($this->items as $item) {
                if (! $item->product || ! $item->product->is_active) {
                    throw new StoreException('A product in your cart is no longer available. Remove it and try again.');
                }
            }

            $this->ensureKeysAvailable();
            $this->snapshotPrices();
            $this->recalculateTotal();
            $this->refresh();

            if ((float) $this->total_amount < self::STRIPE_MIN_AMOUNT) {
                throw new StoreException('The minimum order amount is €0.50.');
            }

            $this->update([
                'status' => self::STATUS_AWAITING_PAYMENT,
            ]);
        });
    }

    /**
     * Riporta l'ordine a carrello modificabile (pagamento annullato o scaduto).
     */
    public function releaseToPending(): void
    {
        DB::transaction(function () {
            static::whereKey($this->id)->lockForUpdate()->first();
            $this->refresh();

            if ($this->status !== self::STATUS_AWAITING_PAYMENT) {
                return;
            }

            // I prezzi verranno ricalcolati al prossimo tentativo di pagamento
            $this->items()->update(['unit_price' => null]);

            $this->update([
                'status' => self::STATUS_PENDING,
                'stripe_session_id' => null,
            ]);
        });
    }

    /* =======================
     * PAGAMENTO: CONFERMA (chiamato dal webhook Stripe)
     * Non lancia mai eccezioni per problemi "di business": il cliente ha già pagato,
     * quindi l'ordine diventa SEMPRE pagato. Se qualcosa non torna, viene segnalato
     * con needs_attention + attention_note da controllare nell'admin.
     * ======================= */

    public function markAsPaid(string $paymentReference, ?string $sessionId = null, ?int $amountPaidCents = null): void
    {
        DB::transaction(function () use ($paymentReference, $sessionId, $amountPaidCents) {
            static::whereKey($this->id)->lockForUpdate()->first();
            $this->refresh();

            // Già elaborato (Stripe può inviare lo stesso evento più volte)
            if ($this->status === self::STATUS_PAID) {
                return;
            }

            $problems = [];

            if ($this->status !== self::STATUS_AWAITING_PAYMENT) {
                $problems[] = "Payment received while order was in status '{$this->status}'.";

                // Prezzi e nomi non erano stati fissati: li fissiamo ora
                $this->load(['items.product', 'items.variant']);
                $this->snapshotPrices();
                $this->recalculateTotal();
                $this->refresh();
            }

            if ($sessionId !== null && $this->stripe_session_id !== null && $this->stripe_session_id !== $sessionId) {
                $problems[] = "Stripe session mismatch: expected {$this->stripe_session_id}, received {$sessionId}.";
            }

            if ($amountPaidCents !== null) {
                $expectedCents = (int) round(((float) $this->total_amount) * 100);

                if ($amountPaidCents !== $expectedCents) {
                    $problems[] = "Amount paid ({$amountPaidCents} cents) differs from order total ({$expectedCents} cents).";
                }
            }

            $this->update([
                'status' => self::STATUS_PAID,
                'payment_reference' => $paymentReference,
                'paid_at' => now(),
                'stripe_session_id' => $this->stripe_session_id ?? $sessionId,
            ]);

            $problems = array_merge($problems, $this->assignProductKeys());

            if (! empty($problems)) {
                $this->update([
                    'needs_attention' => true,
                    'attention_note' => implode("\n", $problems),
                ]);

                Log::critical('PAID ORDER NEEDS ATTENTION', [
                    'order_id' => $this->id,
                    'problems' => $problems,
                ]);
            }
        });
    }

    /* =======================
     * PREZZI E TOTALI
     * ======================= */

    protected function unitPriceFor(OrderItem $item): float
    {
        $price = (float) $item->product->base_price;

        if ($item->variant) {
            if ($item->variant->price !== null) {
                $price = (float) $item->variant->price;
            } elseif ($item->variant->additional_cost !== null) {
                $price += (float) $item->variant->additional_cost;
            }
        }

        return round($price, 2);
    }

    /**
     * Fissa sulla riga dell'ordine prezzo e nomi attuali di prodotto e variante,
     * così l'ordine resta corretto anche se in futuro il prodotto viene modificato.
     */
    protected function snapshotPrices(): void
    {
        $this->loadMissing(['items.product', 'items.variant']);

        foreach ($this->items as $item) {
            $item->update([
                'unit_price' => $this->unitPriceFor($item),
                'product_name' => $item->product?->name ?? $item->product_name,
                'variant_name' => $item->variant?->name ?? $item->variant_name,
            ]);
        }
    }

    protected function recalculateTotal(): void
    {
        $subtotal = (float) ($this->items()
            ->selectRaw('SUM(quantity * unit_price) as subtotal')
            ->value('subtotal') ?? 0);

        $discount = $this->calculateDiscount($subtotal);

        $this->update([
            'discount_amount' => $discount,
            'total_amount' => max(round($subtotal - $discount, 2), 0),
        ]);
    }

    protected function calculateDiscount(float $subtotal): float
    {
        if (! $this->discount_type || ! $this->discount_value) {
            return 0;
        }

        $value = (float) $this->discount_value;

        return $this->discount_type === 'percent'
            ? round($subtotal * ($value / 100), 2)
            : min($value, $subtotal);
    }

    /* =======================
     * PRODUCT KEYS
     * ======================= */

    /** Quante key servono per ogni prodotto digitale del carrello: [product_id => quantità] */
    protected function digitalQuantitiesByProduct(): Collection
    {
        $this->loadMissing('items.product');

        return $this->items
            ->filter(fn ($item) => $item->product && $item->product->type === 'digital')
            ->groupBy('product_id')
            ->map(fn ($group) => (int) $group->sum('quantity'));
    }

    protected function ensureKeysAvailable(): void
    {
        foreach ($this->digitalQuantitiesByProduct() as $productId => $quantity) {
            $available = ProductKey::where('product_id', $productId)
                ->where('is_used', false)
                ->whereNull('order_id')
                ->count();

            if ($available < $quantity) {
                $name = $this->items->firstWhere('product_id', $productId)?->product?->name ?? "#{$productId}";

                throw new StoreException(
                    $available === 0
                        ? "\"{$name}\" is sold out."
                        : "Only {$available} copies of \"{$name}\" are available."
                );
            }
        }
    }

    /**
     * Assegna le key all'ordine. Restituisce l'elenco dei problemi (vuoto se tutto ok).
     * SKIP LOCKED: se due acquisti avvengono insieme, ognuno prende key diverse senza bloccarsi.
     */
    protected function assignProductKeys(): array
    {
        $problems = [];

        foreach ($this->digitalQuantitiesByProduct() as $productId => $quantity) {
            $alreadyAssigned = ProductKey::where('order_id', $this->id)
                ->where('product_id', $productId)
                ->count();

            $missing = $quantity - $alreadyAssigned;

            if ($missing <= 0) {
                continue;
            }

            $keys = ProductKey::where('product_id', $productId)
                ->where('is_used', false)
                ->whereNull('order_id')
                ->orderBy('id')
                ->limit($missing)
                ->lock('for update skip locked')
                ->get();

            foreach ($keys as $key) {
                $key->update([
                    'is_used' => true,
                    'used_at' => now(),
                    'order_id' => $this->id,
                ]);
            }

            if ($keys->count() < $missing) {
                $problems[] = "Missing keys for product #{$productId}: needed {$missing}, assigned {$keys->count()}.";
            }
        }

        return $problems;
    }
}