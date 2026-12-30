<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * La verifica email arriva ora: gli account creati prima
     * vengono considerati verificati, così non restano bloccati al pagamento.
     */
    public function up(): void
    {
        DB::table('users')
            ->whereNull('email_verified_at')
            ->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        // Niente da annullare: non sappiamo quali account erano verificati davvero
    }
};