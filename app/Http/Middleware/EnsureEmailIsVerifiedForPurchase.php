<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per pagare serve un'email confermata (così conferma d'ordine e key arrivano a un indirizzo vero).
 * Navigare e usare il carrello resta possibile anche senza.
 */
class EnsureEmailIsVerifiedForPurchase
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->email_verified_at === null) {
            return response()->json([
                'success' => false,
                'message' => 'Please confirm your email address before paying. Check your inbox or send a new link from your account.',
                'errors' => null,
                'code' => 'email_not_verified',
            ], 403);
        }

        return $next($request);
    }
}