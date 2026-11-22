<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Vence las suscripciones pasadas de fecha (más la gracia) y congela los servidores de quien se queda sin plan.
// Lo ejecuta el servicio `scheduler` de docker-compose (php artisan schedule:work).
Schedule::command('suscripciones:vencer')
    ->timezone('America/Argentina/Buenos_Aires')
    ->dailyAt('03:00')
    ->withoutOverlapping(60);
