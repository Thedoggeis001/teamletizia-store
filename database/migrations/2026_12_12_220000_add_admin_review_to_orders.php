<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Controllo degli ordini da parte dell'admin:
     * nota interna (mai visibile al cliente) e data in cui l'avviso è stato risolto.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->text('admin_note')->nullable();
            $table->timestamp('attention_resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['admin_note', 'attention_resolved_at']);
        });
    }
};