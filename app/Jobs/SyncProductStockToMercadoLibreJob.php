<?php

namespace App\Jobs;

use App\Contracts\MarketplaceClient;
use App\Models\Product;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\MercadoLibre\MercadoLibreSyncEventService;
use App\Services\StockService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sincroniza hacia Mercado Libre el cambio de existencia generado en la tienda web
 * (ventas acreditadas, apartados contra entrega, cancelaciones, reembolsos o ajustes de almacén).
 */
class SyncProductStockToMercadoLibreJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public int $productId,
    ) {}

    public function handle(
        MarketplaceClient $client,
        MercadoLibreOAuthService $oauthService,
        StockService $stockService,
    ): void {
        if (! $oauthService->getActiveToken()) {
            Log::info('[SyncStockWebToML] Sincronización omitida: sin token activo de Mercado Libre.', [
                'product_id' => $this->productId,
            ]);

            return;
        }

        $product = Product::query()->find($this->productId);
        if (! $product || empty($product->mercadolibre_id)) {
            return;
        }

        $externalId = trim((string) $product->mercadolibre_id);
        $targetStock = $stockService->getAvailableStock($product);

        try {
            $remoteListing = $client->fetchListing($externalId);
            $remoteStock = (int) ($remoteListing['available_quantity'] ?? 0);
            $remoteStatus = strtolower((string) ($remoteListing['status'] ?? 'active'));

            if ($remoteStatus === 'closed') {
                Log::warning('[SyncStockWebToML] Publicación cerrada en ML; no se actualiza existencia.', [
                    'product_id' => $product->id,
                    'mercadolibre_id' => $externalId,
                ]);
                app(MercadoLibreSyncEventService::class)->record(
                    $product->id,
                    $externalId,
                    MercadoLibreSyncEventService::DIRECTION_WEB_TO_ML,
                    'checkout',
                    'closed',
                    'No se actualizó stock en ML porque la publicación está finalizada (closed).'
                );

                return;
            }

            // Evita ecos y bucles infinitos si Mercado Libre ya tiene la misma existencia y estado coherente
            // (al pausar, ML puede conservar available_quantity > 0 internamente).
            if (($targetStock > 0 && $remoteStatus === 'active' && $remoteStock === $targetStock)
                || ($targetStock <= 0 && $remoteStatus === 'paused')) {
                return;
            }

            $targetStatus = null;
            if ($targetStock > 0 && $remoteStatus === 'paused') {
                $targetStatus = 'active';
            } elseif ($targetStock <= 0 && $remoteStatus === 'active') {
                $targetStatus = 'paused';
            }

            $client->updateAvailableStock($externalId, $targetStock, $targetStatus);

            if ($targetStatus === 'active' && $product->status === 'draft' && $product->mercadolibre_sync_status !== 'closed') {
                $product->update(['status' => 'published']);
            }

            $effectiveStatus = $targetStatus ?? $remoteStatus;
            app(MercadoLibreSyncEventService::class)->record(
                $product->id,
                $externalId,
                MercadoLibreSyncEventService::DIRECTION_WEB_TO_ML,
                'checkout',
                'stock_sync',
                "Existencias enviadas a ML: {$targetStock} u. (estado {$effectiveStatus})."
            );

            Log::info('[SyncStockWebToML] Existencia sincronizada hacia Mercado Libre.', [
                'product_id' => $product->id,
                'mercadolibre_id' => $externalId,
                'available_quantity' => $targetStock,
                'status' => $effectiveStatus,
            ]);
        } catch (Throwable $e) {
            app(MercadoLibreSyncEventService::class)->record(
                $product->id,
                $externalId,
                MercadoLibreSyncEventService::DIRECTION_WEB_TO_ML,
                'checkout',
                'error',
                'Error al actualizar stock en ML: ' . $e->getMessage()
            );

            Log::error('[SyncStockWebToML] Error al actualizar existencia en Mercado Libre.', [
                'product_id' => $product->id,
                'mercadolibre_id' => $externalId,
                'target_stock' => $targetStock,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
