<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // LOGIN: 5 tentativi/min per email + IP
        RateLimiter::for('login', function (Request $request) {
            $email = (string) $request->input('email');

            return Limit::perMinute(5)->by(strtolower($email).'|'.$request->ip());
        });

        // CHECKOUT: 10 richieste/min per utente (o IP se guest)
        RateLimiter::for('checkout', function (Request $request) {
            $key = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute(10)->by('checkout|'.$key);
        });

        // API GENERALE: 60 richieste/min per utente (o IP)
        RateLimiter::for('api', function (Request $request) {
            $key = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute(60)->by('api|'.$key);
        });

        // EMAIL: finché non c'è un dominio, tutte le email del negozio vanno
        // a un solo indirizzo (STORE_MAIL_ALWAYS_TO). Al lancio basta svuotarlo.
        $alwaysTo = config('store.mail_always_to');

        if (is_string($alwaysTo) && $alwaysTo !== '') {
            Mail::alwaysTo($alwaysTo);
        }
    }
}