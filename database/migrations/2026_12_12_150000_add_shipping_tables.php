<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Peso dei prodotti fisici in grammi (i digitali restano vuoti)
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('weight_grams')->nullable();
        });

        // Peso provvisorio per i prodotti fisici già esistenti
        DB::table('products')
            ->where('type', 'physical')
            ->whereNull('weight_grams')
            ->update(['weight_grams' => 500]);

        // Tariffe: per ogni zona (italy, europe, world), fasce di peso con il loro prezzo
        // Es. italy fino a 1000 g = 6 €, italy fino a 3000 g = 9 €
        Schema::create('shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->string('zone', 16);                     // italy | europe | world
            $table->unsignedInteger('max_weight_grams');    // fascia: fino a questo peso
            $table->decimal('price', 10, 2);
            $table->timestamps();

            $table->unique(['zone', 'max_weight_grams']);
        });

        // Impostazioni del negozio (es. soglie spedizione gratuita per zona)
        Schema::create('store_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        // Spedizione sull'ordine
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('shipping_amount', 10, 2)->default(0);
            $table->string('shipping_zone', 16)->nullable();
            $table->unsignedInteger('shipping_weight_grams')->nullable();
            $table->string('shipping_name', 120)->nullable();
            $table->string('shipping_line1', 200)->nullable();
            $table->string('shipping_line2', 200)->nullable();
            $table->string('shipping_postal_code', 20)->nullable();
            $table->string('shipping_city', 120)->nullable();
            $table->string('shipping_country', 2)->nullable();
            $table->string('shipping_phone', 40)->nullable();
            // null = niente da spedire; poi: to_ship, label_created, shipped, delivered (blocco 4c)
            $table->string('shipping_status', 32)->nullable();

            $table->index('shipping_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['shipping_status']);
            $table->dropColumn([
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
            ]);
        });

        Schema::dropIfExists('store_settings');
        Schema::dropIfExists('shipping_rates');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('weight_grams');
        });
    }
};