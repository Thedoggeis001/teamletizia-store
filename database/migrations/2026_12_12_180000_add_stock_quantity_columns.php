<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Magazzino: quantità disponibile (null = illimitata).
     * - products.stock_quantity: per i prodotti fisici SENZA varianti
     * - product_variants.stock_quantity: per ogni variante
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('stock_quantity')->nullable();
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->unsignedInteger('stock_quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('stock_quantity');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('stock_quantity');
        });
    }
};