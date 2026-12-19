<?php

use App\Jobs\SyncMercadoLibreIncrementalJob;
use App\Jobs\SyncMercadoLibreOrdersJob;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreSyncEventService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(static function () {
    Cache::put(
        MercadoLibreCatalogSyncService::WORKER_HEARTBEAT_CACHE_KEY,
        now()->toIso8601String(),
        now()->addMinutes(5)
    );
})
    ->name('mercadolibre-scheduler-heartbeat')
    ->everyMinute();

/*
|--------------------------------------------------------------------------
| Tareas Programadas para Hosting Compartido (DirectAdmin / cPanel)
|--------------------------------------------------------------------------
| Estas tareas se ejecutan mediante un único Cron Job en DirectAdmin:
| * * * * * cd /home/usuario/domains/tudominio.com && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
*/

// 1. Procesamiento continuo de tareas encoladas (sin requerir daemon permanente)
Schedule::command('queue:work --stop-when-empty --max-time=50')
    ->everyMinute()
    ->withoutOverlapping();

// 2. Conciliación completa diaria con Mercado Libre (02:00 AM hora México, antes del respaldo de las 03:00 AM)
Schedule::job(new SyncMercadoLibreIncrementalJob(
    limit: 50,
    status: 'active',
    autoContinue: true,
    remainingStatuses: ['paused'],
))
    ->dailyAt('02:00')
    ->timezone('America/Mexico_City')
    ->withoutOverlapping();

Schedule::job(new SyncMercadoLibreOrdersJob(maxPages: 4, limit: 50))
    ->hourlyAt(7)
    ->withoutOverlapping();

Schedule::call(static function () {
    app(MercadoLibreSyncEventService::class)->pruneOld(90);
})
    ->name('mercadolibre-prune-sync-events')
    ->dailyAt('03:30')
    ->timezone('America/Mexico_City');
