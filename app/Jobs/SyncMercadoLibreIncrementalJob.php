<?php

namespace App\Jobs;

use App\Exceptions\MercadoLibreRateLimitException;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncMercadoLibreIncrementalJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Número de intentos en caso de falla transitoria de red o rate limit.
     */
    public int $tries = 5;

    /**
     * Número máximo de excepciones reales permitidas (los release() por 429 no consumen este límite).
     */
    public int $maxExceptions = 3;

    /**
     * Tiempo límite de ejecución por lote (60 segundos máximo).
     */
    public int $timeout = 60;

    /**
     * @param  array<int, string>  $remainingStatuses
     */
    public function __construct(
        public int $limit = 50,
        public ?string $scrollId = null,
        public int $offset = 0,
        public string $status = 'active',
        public bool $autoContinue = false,
        public bool $fixture = false,
        public array $remainingStatuses = [],
        public bool $resetReport = true,
        public bool $isStatusTransition = false,
        public ?string $runStartedAt = null,
    ) {}

    public function handle(
        MercadoLibreCatalogSyncService $syncService,
        MercadoLibreOAuthService $oauthService,
    ): void {
        // En modo real, validar que exista un token activo de Mercado Libre
        if (! $this->fixture && ! $oauthService->getActiveToken()) {
            Log::warning('[SyncMercadoLibreJob] Tarea en segundo plano abortada: No hay token activo de Mercado Libre.');

            return;
        }

        if (! $this->fixture && $this->scrollId === null && $this->offset === 0 && $this->status === 'active') {
            $activeSync = Cache::get(MercadoLibreCatalogSyncService::FULL_SYNC_ACTIVE_CACHE_KEY);
            if (is_array($activeSync) && ($activeSync['source'] ?? '') === 'manual') {
                Log::info('[SyncMercadoLibreJob] Omitido porque hay una sincronización manual de respaldo en curso.');

                return;
            }
        }

        $effectiveRunStartedAt = $this->runStartedAt ?? now()->toIso8601String();

        if (! $this->fixture) {
            Cache::put(
                MercadoLibreCatalogSyncService::FULL_SYNC_ACTIVE_CACHE_KEY,
                ['source' => 'job', 'status' => $this->status, 'updated_at' => now()->toIso8601String()],
                now()->addMinutes(15)
            );
        }

        try {
            $result = $syncService->syncBatch([
                'limit' => $this->limit,
                'scroll_id' => $this->scrollId,
                'offset' => $this->offset,
                'status' => $this->status,
                'fixture' => $this->fixture,
                'mode' => 'segundo_plano_queue',
                'reset_report' => $this->resetReport,
                'is_status_transition' => $this->isStatusTransition,
            ]);

            Log::info("[SyncMercadoLibreJob] Lote procesado con éxito: {$result['processed_count']} piezas ({$result['created_count']} nuevas, {$result['updated_count']} actualizadas).");

            // Si autoContinue está activo y hay más piezas en el estatus actual, encadenar el siguiente lote
            if ($this->autoContinue && $result['has_more'] && ! empty($result['next_scroll_id'])) {
                self::dispatch(
                    limit: $this->limit,
                    scrollId: $result['next_scroll_id'],
                    offset: $result['next_offset'],
                    status: $this->status,
                    autoContinue: true,
                    fixture: $this->fixture,
                    remainingStatuses: $this->remainingStatuses,
                    resetReport: false,
                    isStatusTransition: false,
                    runStartedAt: $effectiveRunStartedAt,
                );
            } elseif ($this->autoContinue && ! empty($this->remainingStatuses)) {
                $nextStatus = $this->remainingStatuses[0];
                $restStatuses = array_values(array_slice($this->remainingStatuses, 1));

                self::dispatch(
                    limit: $this->limit,
                    scrollId: null,
                    offset: 0,
                    status: $nextStatus,
                    autoContinue: true,
                    fixture: $this->fixture,
                    remainingStatuses: $restStatuses,
                    resetReport: false,
                    isStatusTransition: true,
                    runStartedAt: $effectiveRunStartedAt,
                );
            } elseif (! $this->fixture) {
                if ($this->autoContinue) {
                    try {
                        $syncService->reconcileMissingPublishedListings($effectiveRunStartedAt);
                    } catch (Throwable $reconcileError) {
                        Log::warning('[SyncMercadoLibreJob] Error no fatal en conciliación de publicaciones ausentes.', [
                            'error' => $reconcileError->getMessage(),
                        ]);
                    }
                }
                Cache::forget(MercadoLibreCatalogSyncService::FULL_SYNC_ACTIVE_CACHE_KEY);
            }
        } catch (MercadoLibreRateLimitException $e) {
            Log::warning('[SyncMercadoLibreJob] HTTP 429 detectado; pausando y reencolando lote sin marcar fallo.', [
                'retry_after' => $e->retryAfterSeconds,
                'status' => $this->status,
                'offset' => $this->offset,
            ]);
            $this->release($e->retryAfterSeconds);

            return;
        } catch (Throwable $e) {
            if (! $this->fixture) {
                Cache::forget(MercadoLibreCatalogSyncService::FULL_SYNC_ACTIVE_CACHE_KEY);
            }
            Log::error("[SyncMercadoLibreJob] Error durante la sincronización en segundo plano: {$e->getMessage()}");
            throw $e;
        }
    }
}
