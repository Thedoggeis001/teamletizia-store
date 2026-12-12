<?php

namespace Tests\Feature;

use App\Exceptions\StoreException;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductKey;
use App\Models\ShippingRate;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShippingTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->makeUser();

        // Tariffe di prova
        ShippingRate::create(['zone' => 'italy', 'max_weight_grams' => 1000, 'price' => 6]);
        ShippingRate::create(['zone' => 'italy', 'max_weight_grams' => 3000, 'price' => 9]);
        ShippingRate::create(['zone' => 'europe', 'max_weight_grams' => 3000, 'price' => 15]);
        ShippingRate::create(['zone' => 'world', 'max_weight_grams' => 3000, 'price' => 30]);
    }

    /* =======================
     * DATI DI PROVA
     * ======================= */

    private function makeUser(bool $admin = false): User
    {
        $user = User::create([
            'name' => $admin ? 'Admin' : 'Customer',
            'email' => ($admin ? 'admin' : 'customer') . uniqid() . '@example.com',
            'password' => Hash::make('password123'),
        ]);

        if ($admin) {
            $user->forceFill(['is_admin' => true])->save();
        }

        return $user;
    }

    private function makeProduct(string $type = 'physical', float $price = 20, ?int $weight = 400): Product
    {
        return Product::forceCreate([
            'name' => ucfirst($type) . ' product',
            'description' => 'Test',
            'type' => $type,
            'base_price' => $price,
            'is_active' => true,
            'weight_grams' => $type === 'physical' ? $weight : null,
        ]);
    }

    private function makeCart(array $lines, ?User $user = null): Order
    {
        $order = Order::forceCreate([
            'user_id' => ($user ?? $this->customer)->id,
            'status' => Order::STATUS_PENDING,
            'total_amount' => 0,
        ]);

        foreach ($lines as [$product, $quantity]) {
            $order->addProduct($product, $quantity);
        }

        return $order->fresh();
    }

    private function address(string $country = 'IT', string $city = 'Roma'): array
    {
        return [
            'name' => 'Mario Rossi',
            'line1' => 'Via Roma 1',
            'line2' => null,
            'postal_code' => '00100',
            'city' => $city,
            'country' => $country,
            'phone' => '+39 333 0000000',
        ];
    }

    /* =======================
     * ZONE E TARIFFE
     * ======================= */

    public function test_countries_are_mapped_to_the_right_zone(): void
    {
        $this->assertSame('italy', ShippingRate::zoneFor('IT'));
        $this->assertSame('italy', ShippingRate::zoneFor(' it '));
        $this->assertSame('europe', ShippingRate::zoneFor('DE'));
        $this->assertSame('europe', ShippingRate::zoneFor('FR'));
        $this->assertSame('world', ShippingRate::zoneFor('GB'));
        $this->assertSame('world', ShippingRate::zoneFor('CH'));
        $this->assertSame('world', ShippingRate::zoneFor('US'));
        $this->assertNull(ShippingRate::zoneFor('RU')); // bloccato
        $this->assertNull(ShippingRate::zoneFor('XX')); // non esiste
    }

    public function test_the_price_depends_on_weight_and_zone(): void
    {
        $product = $this->makeProduct('physical', 20, 400);
        $order = $this->makeCart([[$product, 2]]); // 800 g
        $order->setShippingAddress($this->address('IT'));

        $this->assertEquals(6.0, $order->fresh()->shippingQuote()['amount']);

        $order->fresh()->addProduct($product, 1); // 1200 g
        $this->assertEquals(9.0, $order->fresh()->shippingQuote()['amount']);

        $order->fresh()->setShippingAddress($this->address('DE'));
        $this->assertEquals(15.0, $order->fresh()->shippingQuote()['amount']);

        $order->fresh()->setShippingAddress($this->address('US'));
        $this->assertEquals(30.0, $order->fresh()->shippingQuote()['amount']);
    }

    public function test_a_parcel_heavier_than_every_bracket_cannot_be_shipped(): void
    {
        $heavy = $this->makeProduct('physical', 20, 2000);
        $order = $this->makeCart([[$heavy, 2]]); // 4000 g, la fascia più alta è 3000 g
        $order->setShippingAddress($this->address('IT'));

        $this->assertNull($order->fresh()->shippingQuote()['amount']);

        try {
            $order->fresh()->prepareForPayment();
            $this->fail('A parcel that is too heavy should not be payable.');
        } catch (StoreException $e) {
            $this->assertStringContainsString('not available', $e->getMessage());
        }
    }

    public function test_an_old_product_without_weight_in_the_database_counts_zero_grams(): void
    {
        // Dall'admin non è più possibile, ma se nel database mancasse il peso non si rompe nulla
        $product = $this->makeProduct('physical', 20, null);
        $order = $this->makeCart([[$product, 3]]);
        $order->setShippingAddress($this->address('IT'));

        $this->assertSame(0, $order->fresh()->totalWeightGrams());
        $this->assertEquals(6.0, $order->fresh()->shippingQuote()['amount']);
    }

    /* =======================
     * INDIRIZZO
     * ======================= */

    public function test_physical_products_need_an_address(): void
    {
        $order = $this->makeCart([[$this->makeProduct(), 1]]);

        try {
            $order->prepareForPayment();
            $this->fail('Physical products should need an address.');
        } catch (StoreException $e) {
            $this->assertStringContainsString('shipping address', $e->getMessage());
        }
    }

    public function test_blocked_or_unknown_countries_are_refused(): void
    {
        $order = $this->makeCart([[$this->makeProduct(), 1]]);

        foreach (['RU', 'XX'] as $country) {
            try {
                $order->setShippingAddress($this->address($country));
                $this->fail("{$country} should be refused.");
            } catch (StoreException $e) {
                $this->assertStringContainsString("don't ship", $e->getMessage());
            }
        }

        $this->assertNull($order->fresh()->shipping_country);
    }

    public function test_the_address_cannot_change_during_payment(): void
    {
        $order = $this->makeCart([[$this->makeProduct(), 1]]);
        $order->setShippingAddress($this->address('IT'));
        $order->fresh()->prepareForPayment();

        $this->expectException(StoreException::class);
        $order->fresh()->setShippingAddress($this->address('DE'));
    }

    /* =======================
     * TOTALE E PAGAMENTO
     * ======================= */

    public function test_digital_only_orders_need_no_address_and_no_shipping(): void
    {
        $game = $this->makeProduct('digital', 20);
        ProductKey::forceCreate(['product_id' => $game->id, 'key_value' => 'SHIP-KEY-' . uniqid(), 'is_used' => false]);

        $order = $this->makeCart([[$game, 1]]);
        $order->prepareForPayment();
        $order->refresh();

        $this->assertEquals(0.0, (float) $order->shipping_amount);
        $this->assertEquals(20.0, (float) $order->total_amount);

        $order->markAsPaid('pi_test_digital', null, 2000);
        $order->refresh();

        $this->assertNull($order->shipping_status);
        $this->assertFalse($order->needs_attention);
    }

    public function test_shipping_is_added_to_the_total_and_the_order_is_marked_to_ship(): void
    {
        $order = $this->makeCart([[$this->makeProduct('physical', 20, 400), 1]]);
        $order->setShippingAddress($this->address('IT'));

        $order->fresh()->prepareForPayment();
        $order->refresh();

        // 20 € + 6 € di spedizione
        $this->assertEquals(6.0, (float) $order->shipping_amount);
        $this->assertEquals(26.0, (float) $order->total_amount);
        $this->assertSame('italy', $order->shipping_zone);
        $this->assertSame(400, $order->shipping_weight_grams);

        $order->markAsPaid('pi_test_ship', null, 2600);
        $order->refresh();

        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertSame(Order::SHIPPING_TO_SHIP, $order->shipping_status);
        $this->assertFalse($order->needs_attention);
    }

    public function test_shipping_is_free_above_the_zone_threshold(): void
    {
        StoreSetting::setValue(StoreSetting::freeShippingKey('italy'), '50');

        $expensive = $this->makeProduct('physical', 30, 400);

        $big = $this->makeCart([[$expensive, 2]]); // 60 €
        $big->setShippingAddress($this->address('IT'));
        $quote = $big->fresh()->shippingQuote();

        $this->assertTrue($quote['is_free']);
        $this->assertEquals(0.0, $quote['amount']);

        $small = $this->makeCart([[$this->makeProduct('physical', 20, 400), 1]]); // 20 €
        $small->setShippingAddress($this->address('IT'));
        $quote = $small->fresh()->shippingQuote();

        $this->assertFalse($quote['is_free']);
        $this->assertEquals(6.0, $quote['amount']);
        $this->assertEquals(30.0, $quote['amount_to_free_shipping']);

        // La soglia è solo per l'Italia: in Germania si paga
        $big->fresh()->setShippingAddress($this->address('DE'));
        $this->assertEquals(15.0, $big->fresh()->shippingQuote()['amount']);
    }

    public function test_the_free_shipping_threshold_counts_the_discount(): void
    {
        StoreSetting::setValue(StoreSetting::freeShippingKey('italy'), '50');

        $product = $this->makeProduct('physical', 30, 400);

        $coupon = Coupon::forceCreate([
            'code' => 'MINUS20',
            'discount_type' => Coupon::TYPE_FIXED,
            'discount_value' => 20,
            'is_active' => true,
            'once_per_customer' => false,
        ]);
        $coupon->products()->sync([$product->id]);

        $order = $this->makeCart([[$product, 2]]); // 60 €
        $order->setShippingAddress($this->address('IT'));
        $order->fresh()->applyCoupon('MINUS20'); // 60 - 20 = 40 € < 50 €

        $quote = $order->fresh()->shippingQuote();

        $this->assertFalse($quote['is_free']);
        $this->assertEquals(10.0, $quote['amount_to_free_shipping']);
    }

    /* =======================
     * API DEL CARRELLO
     * ======================= */

    public function test_the_customer_can_save_an_address_and_get_a_quote(): void
    {
        $order = $this->makeCart([[$this->makeProduct('physical', 20, 400), 1]]);

        Sanctum::actingAs($this->customer);

        $response = $this->putJson("/api/cart/{$order->id}/shipping-address", $this->address('it', 'Napoli'))
            ->assertOk()
            ->assertJsonPath('data.address.city', 'Napoli')
            ->assertJsonPath('data.address.country', 'IT')
            ->assertJsonPath('data.quote.zone', 'italy');

        // In JSON 6.0 arriva come 6: si confronta il valore
        $this->assertEquals(6.0, $response->json('data.quote.amount'));

        $this->getJson("/api/cart/{$order->id}/shipping")
            ->assertOk()
            ->assertJsonPath('data.quote.requires_shipping', true)
            ->assertJsonPath('data.quote.weight_grams', 400);
    }

    public function test_address_validation_and_blocked_countries(): void
    {
        $order = $this->makeCart([[$this->makeProduct(), 1]]);

        Sanctum::actingAs($this->customer);

        $this->putJson("/api/cart/{$order->id}/shipping-address", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'line1', 'postal_code', 'city', 'country']);

        $this->putJson("/api/cart/{$order->id}/shipping-address", $this->address('RU'))
            ->assertStatus(422)
            ->assertJsonPath('message', "Sorry, we don't ship to this country.");
    }

    public function test_the_last_address_is_suggested(): void
    {
        Order::forceCreate([
            'user_id' => $this->customer->id,
            'status' => Order::STATUS_PAID,
            'total_amount' => 26,
            'paid_at' => now()->subDay(),
            'shipping_name' => 'Mario Rossi',
            'shipping_line1' => 'Via Torino 5',
            'shipping_postal_code' => '20100',
            'shipping_city' => 'Milano',
            'shipping_country' => 'IT',
        ]);

        $order = $this->makeCart([[$this->makeProduct(), 1]]);

        Sanctum::actingAs($this->customer);

        $this->getJson("/api/cart/{$order->id}/shipping")
            ->assertOk()
            ->assertJsonPath('data.address', null)
            ->assertJsonPath('data.suggested_address.city', 'Milano');
    }

    public function test_a_customer_cannot_see_or_change_someone_elses_shipping(): void
    {
        $order = $this->makeCart([[$this->makeProduct(), 1]]);

        Sanctum::actingAs($this->makeUser());

        $this->getJson("/api/cart/{$order->id}/shipping")->assertForbidden();
        $this->putJson("/api/cart/{$order->id}/shipping-address", $this->address())->assertForbidden();

        $this->assertNull($order->fresh()->shipping_country);
    }

    /* =======================
     * ADMIN: PESO DEI PRODOTTI
     * ======================= */

    public function test_admin_cannot_create_a_physical_product_without_weight(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        // Senza peso
        $this->postJson('/api/admin/products', [
            'name' => 'Poster',
            'type' => 'physical',
            'base_price' => 15,
        ])->assertStatus(422)->assertJsonValidationErrors(['weight_grams']);

        // Peso vuoto
        $this->postJson('/api/admin/products', [
            'name' => 'Poster',
            'type' => 'physical',
            'base_price' => 15,
            'weight_grams' => null,
        ])->assertStatus(422)->assertJsonValidationErrors(['weight_grams']);

        // Peso 0 o negativo
        foreach ([0, -1] as $weight) {
            $this->postJson('/api/admin/products', [
                'name' => 'Poster',
                'type' => 'physical',
                'base_price' => 15,
                'weight_grams' => $weight,
            ])->assertStatus(422)->assertJsonValidationErrors(['weight_grams']);
        }

        $this->assertSame(0, Product::count());
    }

    public function test_admin_creates_products_with_the_right_weight(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        // Fisico con peso
        $this->postJson('/api/admin/products', [
            'name' => 'Box',
            'type' => 'physical',
            'base_price' => 40,
            'weight_grams' => 1200,
        ])->assertCreated()->assertJsonPath('data.weight_grams', 1200);

        // Digitale: nessun peso, nemmeno se inviato
        $this->postJson('/api/admin/products', [
            'name' => 'Game',
            'type' => 'digital',
            'base_price' => 20,
            'weight_grams' => 300,
        ])->assertCreated()->assertJsonPath('data.weight_grams', null);

        // Digitale senza peso: va bene
        $this->postJson('/api/admin/products', [
            'name' => 'Game 2',
            'type' => 'digital',
            'base_price' => 20,
        ])->assertCreated();
    }

    public function test_admin_cannot_remove_the_weight_of_a_physical_product(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        $poster = $this->makeProduct('physical', 15, 300);

        // Cancellare il peso: rifiutato
        $this->putJson("/api/admin/products/{$poster->id}", ['weight_grams' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['weight_grams']);

        $this->assertSame(300, $poster->fresh()->weight_grams);

        // Disattiva/Riattiva (solo is_active): funziona
        $this->putJson("/api/admin/products/{$poster->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        // Cambiare il peso: funziona
        $this->putJson("/api/admin/products/{$poster->id}", ['weight_grams' => 450])
            ->assertOk()
            ->assertJsonPath('data.weight_grams', 450);
    }

    public function test_a_digital_product_turned_physical_needs_a_weight(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        $item = $this->makeProduct('digital', 20);

        $this->putJson("/api/admin/products/{$item->id}", ['type' => 'physical'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['weight_grams']);

        $this->assertSame('digital', $item->fresh()->type);

        $this->putJson("/api/admin/products/{$item->id}", ['type' => 'physical', 'weight_grams' => 250])
            ->assertOk()
            ->assertJsonPath('data.type', 'physical')
            ->assertJsonPath('data.weight_grams', 250);
    }
}