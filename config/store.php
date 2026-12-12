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

    /*
    |--------------------------------------------------------------------------
    | Spedizioni
    |--------------------------------------------------------------------------
    |
    | Tre zone: Italia, Europa (gli altri paesi dell'Unione Europea) e Resto del mondo.
    | Ogni zona ha le sue fasce di peso, impostate dall'admin.
    | I paesi ammessi sono in config/countries.php.
    |
    | Il peso dei prodotti fisici è obbligatorio (minimo 1 g).
    | Questo valore serve solo per sicurezza, se nel database
    | ci fosse un prodotto vecchio senza peso.
    |
    */

    'default_product_weight_grams' => 0,

    'shipping_zones' => [
        'italy' => 'Italia',
        'europe' => 'Europa (UE)',
        'world' => 'Resto del mondo',
    ],

    // Unione Europea senza l'Italia (codice ISO => nome in inglese)
    'europe_countries' => [
        'AT' => 'Austria',
        'BE' => 'Belgium',
        'BG' => 'Bulgaria',
        'HR' => 'Croatia',
        'CY' => 'Cyprus',
        'CZ' => 'Czechia',
        'DK' => 'Denmark',
        'EE' => 'Estonia',
        'FI' => 'Finland',
        'FR' => 'France',
        'DE' => 'Germany',
        'GR' => 'Greece',
        'HU' => 'Hungary',
        'IE' => 'Ireland',
        'LV' => 'Latvia',
        'LT' => 'Lithuania',
        'LU' => 'Luxembourg',
        'MT' => 'Malta',
        'NL' => 'Netherlands',
        'PL' => 'Poland',
        'PT' => 'Portugal',
        'RO' => 'Romania',
        'SK' => 'Slovakia',
        'SI' => 'Slovenia',
        'ES' => 'Spain',
        'SE' => 'Sweden',
    ],

];