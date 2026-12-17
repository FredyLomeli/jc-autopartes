<?php

namespace App\Jobs;

use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\MercadoLibre\MercadoLibreOrdersSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sincroniza órdenes cerradas recientes de Mercado Libre para alimentar la analítica multicanal.
 */
class SyncMercadoLibreOrdersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public int $maxPages = 4,
        public int $limit = 50,
    ) {}

    public function handle(
        MercadoLibreOrdersSyncService $ordersSyncService,
        MercadoLibreOAuthService $oauthService,
    ): void {
        if (! $oauthService->getActiveToken()) {
            Log::info('[SyncMLOrdersJob] Sincronización omitida: sin token activo de Mercado Libre.');

            return;
        }

        try {
            $result = $ordersSyncService->syncRecentOrders(
                maxPages: $this->maxPages,
                limit: $this->limit,
                status: 'paid',
                dateFromIso: now()->subDays(90)->startOfDay()->toIso8601String(),
            );

            Log::info('[SyncMLOrdersJob] Órdenes de Mercado Libre sincronizadas.', $result);
        } catch (Throwable $e) {
            Log::error('[SyncMLOrdersJob] Error al sincronizar órdenes de ML.', [
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
