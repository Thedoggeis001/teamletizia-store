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

    /** Stato della spedizione dopo il pagamento */
    public const SHIPPING_TO_SHIP = 'to_ship';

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
        'coupon_id',
        'coupon_code',
        'discount_type',
        'discount_value',
        'discount_amount',
        'shipping_amount',
        'shipping_zone',
        'shipping_weight_grams',
        'shipping_name',
        'shipping_line1',
        'shipping_line2',
        'shipping_postal_code',
        'shipping_city',
        'shipping_country',
        'shipping_phone',
        'shipping_status',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'shipping_weight_grams' => 'int',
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

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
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

            $newQuantity = $item ? $item->quantity + $quantity : $quantity;

            $this->ensureValidQuantity($newQuantity);
            $this->ensureStockFor($product, $variantId, $newQuantity);

            if ($item) {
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
            $this->refreshCouponPreview();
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

            $this->ensureStockFor($product, $variantId, $quantity);

            $item->update([
                'quantity' => $quantity,
            ]);

            $this->normalizeItems();
            $this->refreshCouponPreview();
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
            $this->refreshCouponPreview();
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
            $this->refreshCouponPreview();
        });
    }

    /* =======================
     * COUPON
     * ======================= */

    /**
     * Applica un codice sconto al carrello.
     * Lancia StoreException con un messaggio per il cliente se il codice non è valido.
     */
    public function applyCoupon(string $code): Coupon
    {
        $this->ensurePending();

        $coupon = Coupon::findByCode($code);

        if (! $coupon) {
            throw new StoreException('This discount code is not valid.');
        }

        DB::transaction(function () use ($coupon) {
            static::whereKey($this->id)->lockForUpdate()->first();
            $this->refresh();
            $this->ensurePending();

            if (! $this->items()->exists()) {
                throw new StoreException('Add products to your cart before using a discount code.');
            }

            [$cartSubtotal, $eligibleSubtotal] = $this->subtotals($coupon);

            $coupon->assertUsableFor($this, $cartSubtotal, $eligibleSubtotal);

            $this->update([
                'coupon_id' => $coupon->id,
                'coupon_code' => $coupon->code,
                'discount_type' => $coupon->discount_type,
                'discount_value' => $coupon->discount_value,
                'discount_amount' => $coupon->discountFor($eligibleSubtotal),
            ]);
        });

        return $coupon;
    }

    /** Toglie il codice sconto dal carrello */
    public function removeCoupon(): void
    {
        $this->ensurePending();
        $this->clearCoupon();
    }

    protected function clearCoupon(): void
    {
        $this->update([
            'coupon_id' => null,
            'coupon_code' => null,
            'discount_type' => null,
            'discount_value' => null,
            'discount_amount' => 0,
        ]);
    }

    protected function currentCoupon(): ?Coupon
    {
        return $this->coupon_id ? Coupon::find($this->coupon_id) : null;
    }

    /**
     * Dopo ogni modifica al carrello: ricalcola lo sconto mostrato.
     * Se il coupon non vale più (es. tolto il prodotto scontato), viene rimosso.
     */
    protected function refreshCouponPreview(): void
    {
        if (! $this->coupon_id) {
            return;
        }

        $coupon = $this->currentCoupon();

        if (! $coupon) {
            $this->clearCoupon();

            return;
        }

        [$cartSubtotal, $eligibleSubtotal] = $this->subtotals($coupon);

        try {
            $coupon->assertUsableFor($this, $cartSubtotal, $eligibleSubtotal);

            $this->update(['discount_amount' => $coupon->discountFor($eligibleSubtotal)]);
        } catch (StoreException) {
            $this->clearCoupon();
        }
    }

    /**
     * Prima del pagamento: il coupon vale ancora? Se no, viene tolto
     * (la rimozione resta salvata) e il cliente riceve un messaggio chiaro.
     */
    protected function revalidateCouponBeforePayment(): void
    {
        if (! $this->coupon_id && ! $this->coupon_code) {
            return;
        }

        $code = (string) $this->coupon_code;
        $coupon = $this->currentCoupon();

        try {
            if (! $coupon) {
                throw new StoreException('This discount code is no longer available.');
            }

            [$cartSubtotal, $eligibleSubtotal] = $this->subtotals($coupon);

            $coupon->assertUsableFor($this, $cartSubtotal, $eligibleSubtotal);
        } catch (StoreException $e) {
            $this->clearCoupon();

            throw new StoreException(
                "Your discount code {$code} was removed: {$e->getMessage()} Please check your cart and try again."
            );
        }
    }

    /* =======================
     * SPEDIZIONE
     * ======================= */

    /** Nel carrello c'è almeno un prodotto fisico? */
    public function requiresShipping(): bool
    {
        $this->loadMissing('items.product');

        return $this->items->contains(fn ($item) => $item->product && $item->product->type === 'physical');
    }

    /** Peso totale dei prodotti fisici, in grammi */
    public function totalWeightGrams(): int
    {
        $this->loadMissing('items.product');

        return (int) $this->items
            ->filter(fn ($item) => $item->product && $item->product->type === 'physical')
            ->sum(fn ($item) => $item->product->shippingWeightGrams() * (int) $item->quantity);
    }

    public function hasShippingAddress(): bool
    {
        return filled($this->shipping_name)
            && filled($this->shipping_line1)
            && filled($this->shipping_postal_code)
            && filled($this->shipping_city)
            && filled($this->shipping_country);
    }

    /** Indirizzo di spedizione in formato semplice (per il sito e le email) */
    public function shippingAddress(): array
    {
        return [
            'name' => $this->shipping_name,
            'line1' => $this->shipping_line1,
            'line2' => $this->shipping_line2,
            'postal_code' => $this->shipping_postal_code,
            'city' => $this->shipping_city,
            'country' => $this->shipping_country,
            'phone' => $this->shipping_phone,
        ];
    }

    /**
     * Salva l'indirizzo di spedizione del carrello.
     * Chiavi: name, line1, line2, postal_code, city, country, phone.
     */
    public function setShippingAddress(array $address): void
    {
        $this->ensurePending();

        $country = strtoupper(trim((string) ($address['country'] ?? '')));

        if (! ShippingRate::isAllowedCountry($country)) {
            throw new StoreException("Sorry, we don't ship to this country.");
        }

        $clean = fn ($value) => ($value === null || trim((string) $value) === '') ? null : trim((string) $value);

        $this->update([
            'shipping_name' => $clean($address['name'] ?? null),
            'shipping_line1' => $clean($address['line1'] ?? null),
            'shipping_line2' => $clean($address['line2'] ?? null),
            'shipping_postal_code' => $clean($address['postal_code'] ?? null),
            'shipping_city' => $clean($address['city'] ?? null),
            'shipping_country' => $country,
            'shipping_phone' => $clean($address['phone'] ?? null),
        ]);
    }

    /**
     * Preventivo di spedizione del carrello (non salva niente).
     * "cost" = prezzo pieno della fascia; "amount" = quanto paga davvero il cliente
     * (0 se gratuita, null se non si può spedire).
     */
    public function shippingQuote(): array
    {
        $this->load(['items.product', 'items.variant']);

        $requires = $this->requiresShipping();
        $weight = $requires ? $this->totalWeightGrams() : 0;
        $zone = ($requires && $this->shipping_country) ? ShippingRate::zoneFor($this->shipping_country) : null;
        $cost = $zone ? ShippingRate::priceForZone($zone, $weight) : null;
        $threshold = $zone ? StoreSetting::freeShippingThreshold($zone) : null;

        // La soglia si confronta con il totale dei prodotti DOPO lo sconto
        $coupon = $this->currentCoupon();
        [$subtotal, $eligibleSubtotal] = $this->subtotals($coupon);
        $discount = $coupon ? $coupon->discountFor($eligibleSubtotal) : 0.0;
        $productsTotal = max(round($subtotal - $discount, 2), 0);

        $isFree = $cost !== null && $threshold !== null && $productsTotal >= $threshold;

        return [
            'requires_shipping' => $requires,
            'country' => $this->shipping_country,
            'zone' => $zone,
            'weight_grams' => $weight,
            'cost' => $cost,
            'amount' => ! $requires ? 0.0 : ($cost === null ? null : ($isFree ? 0.0 : $cost)),
            'is_free' => $isFree,
            'free_shipping_threshold' => $threshold,
            'amount_to_free_shipping' => ($threshold !== null && $cost !== null && ! $isFree)
                ? round(max($threshold - $productsTotal, 0), 2)
                : null,
        ];
    }

    /**
     * Al pagamento: controlla l'indirizzo e fissa il costo di spedizione sull'ordine.
     * Lancia StoreException con un messaggio per il cliente se non si può spedire.
     */
    protected function applyShipping(): void
    {
        if (! $this->requiresShipping()) {
            $this->update([
                'shipping_amount' => 0,
                'shipping_zone' => null,
                'shipping_weight_grams' => null,
            ]);

            return;
        }

        if (! $this->hasShippingAddress()) {
            throw new StoreException('Please add your shipping address before paying.');
        }

        $quote = $this->shippingQuote();

        if ($quote['zone'] === null) {
            throw new StoreException("Sorry, we don't ship to this country.");
        }

        if ($quote['amount'] === null) {
            throw new StoreException(
                'Shipping to this country is not available for this order yet. Please contact us.'
            );
        }

        $this->update([
            'shipping_amount' => $quote['amount'],
            'shipping_zone' => $quote['zone'],
            'shipping_weight_grams' => $quote['weight_grams'],
        ]);
    }

    /* =======================
     * MAGAZZINO
     * Quantità per variante (o sul prodotto se non ha varianti); null = illimitata.
     * Si controlla nel carrello e prima del pagamento; si scala solo a pagamento ricevuto.
     * ======================= */

    /** Pezzi disponibili per prodotto/variante (null = illimitati, o prodotto digitale) */
    protected function availableStock(Product $product, ?int $variantId): ?int
    {
        if ($product->type !== 'physical') {
            return null;
        }

        $stock = $variantId !== null
            ? ProductVariant::whereKey($variantId)->value('stock_quantity')
            : Product::whereKey($product->id)->value('stock_quantity');

        return $stock === null ? null : (int) $stock;
    }

    /** Nome da mostrare al cliente: "Prodotto (Variante)" */
    protected function stockItemName(Product $product, ?int $variantId): string
    {
        $variantName = $variantId !== null ? ProductVariant::whereKey($variantId)->value('name') : null;

        return $variantName ? "{$product->name} ({$variantName})" : $product->name;
    }

    /** Lancia un errore se non ci sono abbastanza pezzi per la quantità richiesta */
    protected function ensureStockFor(Product $product, ?int $variantId, int $quantity): void
    {
        $available = $this->availableStock($product, $variantId);

        if ($available === null) {
            return;
        }

        $name = $this->stockItemName($product, $variantId);

        if ($available <= 0) {
            throw new StoreException("Sorry, \"{$name}\" is out of stock.");
        }

        if ($quantity > $available) {
            throw new StoreException("Only {$available} left in stock for \"{$name}\".");
        }
    }

    /** Prodotti fisici del carrello raggruppati per prodotto + variante */
    protected function physicalLines(): Collection
    {
        $this->loadMissing(['items.product', 'items.variant']);

        return $this->items
            ->filter(fn ($item) => $item->product && $item->product->type === 'physical')
            ->groupBy(fn ($item) => $item->product_id . ':' . ($item->product_variant_id ?? 'none'));
    }

    /** Prima del pagamento: c'è ancora abbastanza magazzino per tutto il carrello? */
    protected function ensureStockAvailable(): void
    {
        foreach ($this->physicalLines() as $group) {
            $first = $group->first();

            $this->ensureStockFor(
                $first->product,
                $first->product_variant_id !== null ? (int) $first->product_variant_id : null,
                (int) $group->sum('quantity')
            );
        }
    }

    /**
     * A pagamento ricevuto: scala il magazzino. Restituisce i problemi (vuoto se tutto ok).
     * Se due clienti hanno pagato l'ultimo pezzo, il secondo ordine viene segnalato.
     */
    protected function deductStock(): array
    {
        $problems = [];

        foreach ($this->physicalLines() as $group) {
            $first = $group->first();
            $quantity = (int) $group->sum('quantity');

            $row = $first->product_variant_id !== null
                ? ProductVariant::whereKey($first->product_variant_id)->lockForUpdate()->first()
                : Product::whereKey($first->product_id)->lockForUpdate()->first();

            if (! $row || $row->stock_quantity === null) {
                continue;
            }

            $stock = (int) $row->stock_quantity;
            $label = $first->product_name ?: ($first->product?->name ?? "#{$first->product_id}");

            if ($first->variant_name) {
                $label .= " ({$first->variant_name})";
            }

            if ($stock < $quantity) {
                $problems[] = "Not enough stock for {$label}: needed {$quantity}, available {$stock}.";
                $row->forceFill(['stock_quantity' => 0])->save();
            } else {
                $row->forceFill(['stock_quantity' => $stock - $quantity])->save();
            }
        }

        return $problems;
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
        } elseif ($product->type === 'physical' && $product->variants()->exists()) {
            // Prodotto fisico con varianti (es. taglie): la variante è obbligatoria
            throw new StoreException('Please choose a variant.');
        }
    }

    /* =======================
     * PAGAMENTO: PREPARAZIONE
     * Chiamato PRIMA di creare la sessione Stripe.
     * Ricontrolla coupon, key e magazzino, fissa prezzi e nomi,
     * calcola spedizione e totale e blocca il carrello.
     * ======================= */

    public function prepareForPayment(): void
    {
        $this->refresh();

        if ($this->status === self::STATUS_PENDING) {
            // Fuori dalla transazione: se il coupon viene tolto, la rimozione resta salvata
            $this->revalidateCouponBeforePayment();
        }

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
            $this->ensureStockAvailable();
            $this->snapshotPrices();
            $this->applyShipping();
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

            // Coupon "una volta per cliente" usato in due pagamenti contemporanei
            $coupon = $this->currentCoupon();

            if ($coupon && $coupon->once_per_customer && $this->user_id && $coupon->wasUsedBy((int) $this->user_id, $this->id)) {
                $problems[] = "Coupon {$this->coupon_code} was already used by this customer in another paid order.";
            }

            $requiresShipping = $this->requiresShipping();

            if ($requiresShipping && ! $this->hasShippingAddress()) {
                $problems[] = 'Physical products paid without a shipping address.';
            }

            $this->update([
                'status' => self::STATUS_PAID,
                'payment_reference' => $paymentReference,
                'paid_at' => now(),
                'stripe_session_id' => $this->stripe_session_id ?? $sessionId,
                'shipping_status' => $requiresShipping ? self::SHIPPING_TO_SHIP : null,
            ]);

            $problems = array_merge($problems, $this->assignProductKeys());
            $problems = array_merge($problems, $this->deductStock());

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
     * Totale del carrello e totale dei soli prodotti scontati dal coupon.
     * Usa i prezzi fissati se ci sono, altrimenti i prezzi attuali.
     *
     * @return array{0: float, 1: float} [totale carrello, totale prodotti scontati]
     */
    protected function subtotals(?Coupon $coupon): array
    {
        $this->load(['items.product', 'items.variant']);

        $eligibleIds = $coupon ? $coupon->productIds() : [];

        $cartSubtotal = 0.0;
        $eligibleSubtotal = 0.0;

        foreach ($this->items as $item) {
            if (! $item->product) {
                continue;
            }

            $price = $item->unit_price !== null ? (float) $item->unit_price : $this->unitPriceFor($item);
            $line = $price * (int) $item->quantity;

            $cartSubtotal += $line;

            if (in_array((int) $item->product_id, $eligibleIds, true)) {
                $eligibleSubtotal += $line;
            }
        }

        return [round($cartSubtotal, 2), round($eligibleSubtotal, 2)];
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

    /** Totale finale: prodotti - sconto del coupon + spedizione già fissata */
    protected function recalculateTotal(): void
    {
        $coupon = $this->currentCoupon();

        [$subtotal, $eligibleSubtotal] = $this->subtotals($coupon);

        $discount = $coupon ? $coupon->discountFor($eligibleSubtotal) : 0.0;
        $shipping = (float) ($this->shipping_amount ?? 0);

        $this->update([
            'discount_amount' => $discount,
            'total_amount' => round(max($subtotal - $discount, 0) + $shipping, 2),
        ]);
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