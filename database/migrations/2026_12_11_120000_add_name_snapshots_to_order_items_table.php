<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('product_name', 255)->nullable()->after('product_variant_id');
            $table->string('variant_name', 255)->nullable()->after('product_name');
        });

        // Riempie i nomi per gli ordini già esistenti, usando i nomi attuali
        DB::statement('
            UPDATE order_items
            SET product_name = (
                SELECT products.name FROM products WHERE products.id = order_items.product_id
            )
            WHERE product_name IS NULL
        ');

        DB::statement('
            UPDATE order_items
            SET variant_name = (
                SELECT product_variants.name FROM product_variants
                WHERE product_variants.id = order_items.product_variant_id
            )
            WHERE variant_name IS NULL
              AND product_variant_id IS NOT NULL
        ');
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['product_name', 'variant_name']);
        });
    }
};