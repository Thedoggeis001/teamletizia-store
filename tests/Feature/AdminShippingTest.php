<?php

namespace Tests\Feature;

use App\Models\ShippingRate;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminShippingTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_admin_sees_the_three_zones(): void
    {
        ShippingRate::create(['zone' => 'italy', 'max_weight_grams' => 1000, 'price' => 6]);

        Sanctum::actingAs($this->makeUser(true));

        $response = $this->getJson('/api/admin/shipping')->assertOk();

        $this->assertSame(['italy', 'europe', 'world'], array_column($response->json('data.zones'), 'zone'));
        $this->assertSame(1000, $response->json('data.zones.0.rates.0.max_weight_grams'));
        $this->assertEquals(6.0, $response->json('data.zones.0.rates.0.price'));
        $this->assertSame([], $response->json('data.zones.1.rates'));
    }

    public function test_admin_can_replace_the_rates_and_threshold_of_a_zone(): void
    {
        ShippingRate::create(['zone' => 'italy', 'max_weight_grams' => 500, 'price' => 4]);
        ShippingRate::create(['zone' => 'europe', 'max_weight_grams' => 2000, 'price' => 12]);

        Sanctum::actingAs($this->makeUser(true));

        $this->putJson('/api/admin/shipping/italy', [
            'rates' => [
                ['max_weight_grams' => 3000, 'price' => 9],
                ['max_weight_grams' => 1000, 'price' => 6.5],
            ],
            'free_shipping_threshold' => 50,
        ])->assertOk();

        // Le vecchie fasce dell'Italia sono sostituite, l'Europa non viene toccata
        $this->assertSame([1000, 3000], ShippingRate::where('zone', 'italy')->orderBy('max_weight_grams')->pluck('max_weight_grams')->all());
        $this->assertSame(1, ShippingRate::where('zone', 'europe')->count());
        $this->assertEquals(6.5, ShippingRate::priceForZone('italy', 800));
        $this->assertEquals(50.0, StoreSetting::freeShippingThreshold('italy'));

        // Soglia vuota = mai gratuita
        $this->putJson('/api/admin/shipping/italy', [
            'rates' => [['max_weight_grams' => 1000, 'price' => 6]],
            'free_shipping_threshold' => null,
        ])->assertOk();

        $this->assertNull(StoreSetting::freeShippingThreshold('italy'));
    }

    public function test_a_zone_can_be_emptied(): void
    {
        ShippingRate::create(['zone' => 'world', 'max_weight_grams' => 1000, 'price' => 30]);

        Sanctum::actingAs($this->makeUser(true));

        // Nessuna fascia = in quella zona non si spedisce
        $this->putJson('/api/admin/shipping/world', ['rates' => []])->assertOk();

        $this->assertSame(0, ShippingRate::where('zone', 'world')->count());
        $this->assertNull(ShippingRate::priceFor('US', 500));
    }

    public function test_shipping_settings_validation(): void
    {
        Sanctum::actingAs($this->makeUser(true));

        // Due fasce con lo stesso peso
        $this->putJson('/api/admin/shipping/italy', [
            'rates' => [
                ['max_weight_grams' => 1000, 'price' => 6],
                ['max_weight_grams' => 1000, 'price' => 8],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['rates']);

        // Prezzo negativo e peso mancante
        $this->putJson('/api/admin/shipping/italy', [
            'rates' => [
                ['max_weight_grams' => 1000, 'price' => -1],
                ['price' => 5],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['rates.0.price', 'rates.1.max_weight_grams']);

        // Zona inesistente
        $this->putJson('/api/admin/shipping/mars', ['rates' => []])->assertNotFound();

        $this->assertSame(0, ShippingRate::count());
    }

    public function test_only_admins_can_manage_shipping(): void
    {
        $this->getJson('/api/admin/shipping')->assertUnauthorized();

        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/admin/shipping')->assertForbidden();
        $this->putJson('/api/admin/shipping/italy', ['rates' => []])->assertForbidden();
    }
}