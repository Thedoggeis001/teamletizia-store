<?php

namespace App\Console\Commands;

use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Pulizia notturna dei carrelli. Gli ordini pagati non vengono MAI toccati.
 *
 * Uso:  php artisan store:close-abandoned-carts
 *       php artisan store:close-abandoned-carts --dry-run   (mostra senza cambiare niente)
 */
class CloseAbandonedCarts extends Command
{
    protected $signature = 'store:close-abandoned-carts
        {--days=30 : Days without changes after which a cart with products is closed}
        {--dry-run : Show what would change without changing anything}';

    protected $description = 'Close abandoned carts, delete empty ones and unlock payments left open';

    /** Le pagine Stripe scadono dopo 31 minuti: dopo 24 ore un pagamento "in corso" è bloccato */
    private const STUCK_PAYMENT_HOURS = 24;

    /** I carrelli vuoti più vecchi di così vengono cancellati */
    private const EMPTY_CART_HOURS = 24;

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('DRY RUN: nothing will be changed.');
        }

        // 1. Pagamenti rimasti aperti: il carrello torna modificabile
        $stuck = Order::where('status', Order::STATUS_AWAITING_PAYMENT)
            ->where('updated_at', '<', now()->subHours(self::STUCK_PAYMENT_HOURS))
            ->get();

        if (! $dryRun) {
            foreach ($stuck as $order) {
                $order->releaseToPending();
            }
        }

        // 2. Carrelli vuoti: cancellati
        $emptyCarts = Order::where('status', Order::STATUS_PENDING)
            ->where('updated_at', '<', now()->subHours(self::EMPTY_CART_HOURS))
            ->whereDoesntHave('items');

        $emptyCount = $dryRun ? $emptyCarts->count() : $emptyCarts->delete();

        // 3. Carrelli con prodotti fermi da troppo tempo: chiusi
        $abandonedCarts = Order::where('status', Order::STATUS_PENDING)
            ->where('updated_at', '<', now()->subDays($days))
            ->whereHas('items');

        $abandonedCount = $dryRun
            ? $abandonedCarts->count()
            : $abandonedCarts->update(['status' => Order::STATUS_CANCELLED]);

        $summary = [
            'stuck_payments_released' => $stuck->count(),
            'empty_carts_deleted' => $emptyCount,
            'abandoned_carts_closed' => $abandonedCount,
            'days' => $days,
            'dry_run' => $dryRun,
        ];

        $this->info("Payments unlocked: {$stuck->count()}");
        $this->info("Empty carts deleted: {$emptyCount}");
        $this->info("Abandoned carts closed (older than {$days} days): {$abandonedCount}");

        if (! $dryRun) {
            Log::info('STORE: abandoned carts cleanup', $summary);
        }

        return self::SUCCESS;
    }
}