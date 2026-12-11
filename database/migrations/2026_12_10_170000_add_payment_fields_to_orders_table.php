<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Su Postgres l'enum di Laravel è un testo con un controllo (CHECK) sui valori ammessi.
        // Lo togliamo per poter usare i nuovi stati (es. awaiting_payment).
        // Solo su Postgres: SQLite (usato dai test automatici) non conosce questo comando.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->string('status', 32)->default('pending')->change();
            $table->string('stripe_session_id')->nullable()->unique();
            $table->timestamp('paid_at')->nullable();
            $table->boolean('needs_attention')->default(false);
            $table->text('attention_note')->nullable();
            $table->index('status');
        });

        // Il prezzo della variante diventa facoltativo (si può usare solo il costo aggiuntivo)
        Schema::table('product_variants', function (Blueprint $table) {
            $table->decimal('price', 10, 2)->nullable()->change();
        });

        // Indice per trovare velocemente le key libere di un prodotto
        Schema::table('product_keys', function (Blueprint $table) {
            $table->index(['product_id', 'is_used']);
        });
    }

    public function down(): void
    {
        Schema::table('product_keys', function (Blueprint $table) {
            $table->dropIndex(['product_id', 'is_used']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropUnique(['stripe_session_id']);
            $table->dropColumn(['stripe_session_id', 'paid_at', 'needs_attention', 'attention_note']);
        });
    }
};