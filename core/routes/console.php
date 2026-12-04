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

// Transferencias no confirmadas dentro de su plazo (TRANSFERENCIA_VENCE_HORAS): pasan a "vencido".
Schedule::command('pagos:vencer-transferencias')
    ->hourly()
    ->withoutOverlapping(30);

// Créditos extra de Mine AI: vencen al terminar el período del plan, o cuando la suscripción se cancela o vence.
Schedule::command('mineai:vencer-extras')
    ->hourly()
    ->withoutOverlapping(30);

// Zona de Hielo: avisos (día 3 y día anterior) y eliminación de archivos al cumplir ZONA_HIELO_DIAS_RETENCION días.
// Corre después de suscripciones:vencer. Nunca borra datos comerciales.
Schedule::command('zonahielo:procesar')
    ->timezone('America/Argentina/Buenos_Aires')
    ->dailyAt('03:30')
    ->withoutOverlapping(120);
