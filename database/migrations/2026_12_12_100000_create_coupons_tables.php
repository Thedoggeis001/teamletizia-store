<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();                 // es. WINTER20 (sempre maiuscolo)
            $table->string('description', 255)->nullable();       // nota interna per l'admin
            $table->string('discount_type', 16);                  // percent | fixed
            $table->decimal('discount_value', 10, 2);             // 20 = 20% oppure 20 €
            $table->timestamp('starts_at')->nullable();           // da quando vale (vuoto = subito)
            $table->timestamp('ends_at')->nullable();             // fino a quando vale (vuoto = sempre)
            $table->decimal('min_order_amount', 10, 2)->nullable(); // minimo del carrello (vuoto = nessuno)
            $table->boolean('once_per_customer')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Su quali prodotti vale ogni coupon
        Schema::create('coupon_product', function (Blueprint $table) {
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->primary(['coupon_id', 'product_id']);
        });

        // Quale coupon è stato usato in un ordine
        // (se il coupon viene cancellato, l'ordine conserva comunque codice e sconto)
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->constrained()->nullOnDelete();
            $table->index(['coupon_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['coupon_id', 'user_id']);
            $table->dropConstrainedForeignId('coupon_id');
        });

        Schema::dropIfExists('coupon_product');
        Schema::dropIfExists('coupons');
    }
};