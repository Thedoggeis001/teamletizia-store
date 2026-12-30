<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ogni rimborso (dall'admin o dal pannello di Stripe)
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('stripe_refund_id')->nullable()->unique();
            $table->decimal('amount', 10, 2);
            $table->string('reason', 255)->nullable();
            // pending | succeeded | failed
            $table->string('status', 20)->default('pending');
            // admin | stripe
            $table->string('source', 20)->default('admin');
            $table->unsignedBigInteger('created_by')->nullable();
            // quando il rimborso è stato contato sull'ordine (una volta sola)
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
        });

        // Riepilogo sull'ordine: lo stato resta "paid", qui si vede se e quanto è stato rimborsato
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('refunded_amount', 10, 2)->default(0);
            // null = nessun rimborso | partial | full
            $table->string('refund_status', 16)->nullable()->index();
            $table->timestamp('refunded_at')->nullable();
        });

        // Key ritirate dopo un rimborso totale: il cliente non le vede più, non tornano in vendita
        Schema::table('product_keys', function (Blueprint $table) {
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_keys', function (Blueprint $table) {
            $table->dropColumn('revoked_at');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['refund_status']);
            $table->dropColumn(['refunded_amount', 'refund_status', 'refunded_at']);
        });

        Schema::dropIfExists('refunds');
    }
};