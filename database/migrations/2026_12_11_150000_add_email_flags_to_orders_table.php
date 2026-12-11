<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Quando è partita l'email di conferma al cliente (null = non ancora)
            $table->timestamp('confirmation_email_sent_at')->nullable();
            // Quando è partito l'avviso all'admin per un ordine con problemi
            $table->timestamp('attention_email_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['confirmation_email_sent_at', 'attention_email_sent_at']);
        });
    }
};