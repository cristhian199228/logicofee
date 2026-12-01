<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Plan de respaldos (hora de Perú). Lo ejecuta el servicio "planificador" de
 * compose.yaml. Además, respaldo-binlogs copia el binlog en tiempo real.
 *
 *   Completo     respaldo:base-de-datos  diario 11:00   volcado + SharePoint
 *   Incremental  respaldo:binlogs        cada 5 min     binlogs + SharePoint (RPO 5 min)
 *   Archivos     respaldo:archivos       diario 11:15   imágenes + SharePoint
 *   Verificación respaldo:verificar      diario 11:30   restauración de prueba
 *   Espejo       respaldo:sincronizar-archivos  cada 5 min  imágenes (RPO 5 min)
 */
Schedule::timezone('America/Lima')->group(function () {
    $bitacora = storage_path('logs/respaldos.log');

    Schedule::command('respaldo:base-de-datos')->dailyAt('11:00')->withoutOverlapping(60)->appendOutputTo($bitacora);
    Schedule::command('respaldo:binlogs')->everyFiveMinutes()->withoutOverlapping(10)->appendOutputTo($bitacora);
    Schedule::command('respaldo:archivos')->dailyAt('11:15')->withoutOverlapping(60)->appendOutputTo($bitacora);
    Schedule::command('respaldo:verificar')->dailyAt('11:30')->withoutOverlapping(60)->appendOutputTo($bitacora);
    Schedule::command('respaldo:sincronizar-archivos')->everyFiveMinutes()->withoutOverlapping(10)->appendOutputTo($bitacora);
});
