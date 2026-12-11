<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Ogni notte alle 3:30 (ora italiana): pulizia dei carrelli abbandonati
Schedule::command('store:close-abandoned-carts')
    ->dailyAt('03:30')
    ->timezone('Europe/Rome');