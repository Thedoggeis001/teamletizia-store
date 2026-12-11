<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Email del negozio
    |--------------------------------------------------------------------------
    |
    | mail_always_to: se impostato, TUTTE le email del negozio vengono inviate
    | a questo indirizzo invece che al cliente. Serve finché non c'è un dominio
    | (Resend permette di inviare solo al proprio indirizzo). Al lancio: vuoto.
    |
    | admin_email: dove arrivano gli avvisi per l'amministratore
    | (es. ordini pagati con problemi).
    |
    */

    'mail_always_to' => env('STORE_MAIL_ALWAYS_TO'),

    'admin_email' => env('STORE_ADMIN_EMAIL'),

    /*
    | Indirizzo del sito, usato nei link delle email (es. "View your order").
    */

    'site_url' => rtrim((string) env('STORE_SITE_URL', 'https://teamletizia-next.vercel.app'), '/'),

];