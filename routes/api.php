<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CartCouponController;
use App\Http\Controllers\CartShippingController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\StripeController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Middleware\EnsureEmailIsVerifiedForPurchase;

// Admin controllers
use App\Http\Controllers\Admin\AdminCouponController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminOrderController;
use App\Http\Controllers\Admin\AdminProductController;
use App\Http\Controllers\Admin\AdminProductVariantController;
use App\Http\Controllers\Admin\AdminProductKeyController;
use App\Http\Controllers\Admin\AdminSalesController;
use App\Http\Controllers\Admin\AdminShipmentController;
use App\Http\Controllers\Admin\AdminShippingController;
use App\Http\Controllers\Admin\AdminStoreSettingsController;

/*
|--------------------------------------------------------------------------
| Public routes
|--------------------------------------------------------------------------
*/

// Test API
Route::get('/ping', function () {
    return response()->json(['ok' => true]);
});

// Auth
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Password dimenticata (max 5 richieste al minuto)
Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:5,1');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:5,1');

// Conferma dell'email dal link (anche senza essere connessi)
Route::post('/email/verify', [EmailVerificationController::class, 'verify'])->middleware('throttle:10,1');

// Products
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{product}', [ProductController::class, 'show']);

// Stripe webhook
Route::post('/stripe/webhook', [StripeWebhookController::class, 'handle']);

/*
|--------------------------------------------------------------------------
| Protected routes (auth:sanctum + throttle:api)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Auth e account
    |--------------------------------------------------------------------------
    */
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Nuovo invio dell'email di conferma (max 3 ogni 10 minuti)
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:3,10');

    // GDPR: scarica i miei dati / cancella il mio account (max 5 al minuto)
    Route::get('/account/export', [AccountController::class, 'export'])->middleware('throttle:5,1');
    Route::delete('/account', [AccountController::class, 'destroy'])->middleware('throttle:5,1');

    /*
    |--------------------------------------------------------------------------
    | Cart (pending order)
    |--------------------------------------------------------------------------
    */
    Route::post('/cart', [CartController::class, 'create']);
    Route::get('/cart/{order}', [CartController::class, 'show']);
    Route::post('/cart/{order}/items', [CartController::class, 'addItem']);
    Route::delete('/cart/{order}/items/{itemId}', [CartController::class, 'removeItem']);

    // Codice sconto (max 10 tentativi al minuto, contro chi prova codici a caso)
    Route::post('/cart/{order}/coupon', [CartCouponController::class, 'store'])
        ->middleware('throttle:10,1');
    Route::delete('/cart/{order}/coupon', [CartCouponController::class, 'destroy']);

    // Spedizione: preventivo e indirizzo
    Route::get('/cart/{order}/shipping', [CartShippingController::class, 'show']);
    Route::put('/cart/{order}/shipping-address', [CartShippingController::class, 'update']);

    // Stripe checkout session (limite: 10 al minuto per utente; serve l'email confermata)
    Route::post('/stripe/checkout/{order}', [StripeController::class, 'createCheckoutSession'])
        ->middleware(['throttle:checkout', EnsureEmailIsVerifiedForPurchase::class]);
    Route::post('/stripe/checkout/{order}/cancel', [StripeController::class, 'cancelCheckoutSession']);

    /*
    |--------------------------------------------------------------------------
    | Orders
    |--------------------------------------------------------------------------
    */
    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::get('/orders/{order}/keys', [OrderController::class, 'keys']);

    /*
    |--------------------------------------------------------------------------
    | Admin routes
    |--------------------------------------------------------------------------
    */
    Route::middleware('admin')
        ->prefix('admin')
        ->group(function () {

            // Dashboard: incasso 30 giorni, magazzino, key mancanti
            Route::get('/dashboard', [AdminDashboardController::class, 'index']);

            // Products
            Route::get('/products', [AdminProductController::class, 'index']);
            Route::post('/products', [AdminProductController::class, 'store']);
            Route::get('/products/{product}', [AdminProductController::class, 'show']);
            Route::put('/products/{product}', [AdminProductController::class, 'update']);
            Route::delete('/products/{product}', [AdminProductController::class, 'destroy']);

            // Variants
            Route::post('/products/{product}/variants', [AdminProductVariantController::class, 'store']);
            Route::put('/variants/{variant}', [AdminProductVariantController::class, 'update']);
            Route::delete('/variants/{variant}', [AdminProductVariantController::class, 'destroy']);

            // Product keys
            Route::get('/products/{product}/keys', [AdminProductKeyController::class, 'index']);
            Route::post('/products/{product}/keys', [AdminProductKeyController::class, 'store']);
            Route::post('/products/{product}/keys/import', [AdminProductKeyController::class, 'import']);
            Route::delete('/keys/{key}', [AdminProductKeyController::class, 'destroy']);

            // Coupons
            Route::get('/coupons', [AdminCouponController::class, 'index']);
            Route::post('/coupons', [AdminCouponController::class, 'store']);
            Route::get('/coupons/{coupon}', [AdminCouponController::class, 'show']);
            Route::put('/coupons/{coupon}', [AdminCouponController::class, 'update']);
            Route::delete('/coupons/{coupon}', [AdminCouponController::class, 'destroy']);

            // Coupon dalla pagina del prodotto
            Route::get('/products/{product}/coupons', [AdminCouponController::class, 'productCoupons']);
            Route::put('/products/{product}/coupons/{coupon}', [AdminCouponController::class, 'setProductCoupon']);

            // Spedizioni: tariffe per zona e soglie di spedizione gratuita
            Route::get('/shipping', [AdminShippingController::class, 'index']);
            Route::put('/shipping/{zone}', [AdminShippingController::class, 'updateZone'])
                ->where('zone', 'italy|europe|world');

            // Ordini: elenco, dettaglio, controllo, key mancanti e rimborsi
            Route::get('/orders', [AdminOrderController::class, 'index']);
            Route::get('/orders/{order}', [AdminOrderController::class, 'show']);
            Route::post('/orders/{order}/review', [AdminOrderController::class, 'review']);
            Route::post('/orders/{order}/assign-keys', [AdminOrderController::class, 'assignKeys']);
            Route::post('/orders/{order}/refund', [AdminOrderController::class, 'refund'])->middleware('throttle:10,1');

            // Riepilogo vendite (solo ordini pagati)
            Route::get('/sales', [AdminSalesController::class, 'index']);

            // Ordini da spedire: elenco, dettaglio, spedito, consegnato
            Route::get('/shipments', [AdminShipmentController::class, 'index']);
            Route::get('/shipments/{order}', [AdminShipmentController::class, 'show']);
            Route::post('/shipments/{order}/ship', [AdminShipmentController::class, 'ship']);
            Route::post('/shipments/{order}/deliver', [AdminShipmentController::class, 'deliver']);

            // Impostazioni del negozio (soglia "Only X left")
            Route::get('/settings', [AdminStoreSettingsController::class, 'show']);
            Route::put('/settings', [AdminStoreSettingsController::class, 'update']);
        });
});