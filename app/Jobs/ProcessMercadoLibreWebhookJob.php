<?php

namespace App\Jobs;

use App\Contracts\MarketplaceClient;
use App\Exceptions\MercadoLibreNotFoundException;
use App\Exceptions\MercadoLibreRateLimitException;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\MercadoLibre\MercadoLibreOrdersSyncService;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Procesa notificaciones webhook de Mercado Libre (`items`, `orders_v2`) en segundo plano.
 */
class ProcessMercadoLibreWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 45;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(20);
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 45, 120, 300];
    }

    public function __construct(
        public string $topic,
        public string $resource,
        public ?string $userId = null,
    ) {}

    public function handle(
        MarketplaceClient $client,
        MercadoLibreOAuthService $oauthService,
        MercadoLibreCatalogSyncService $catalogSyncService,
        MercadoLibreOrdersSyncService $ordersSyncService,
    ): void {
        $activeToken = $oauthService->getActiveToken();
        if (! $activeToken) {
            Log::warning('[MLWebhookJob] Notificación omitida: sin token activo de Mercado Libre.', [
                'topic' => $this->topic,
                'resource' => $this->resource,
            ]);

            return;
        }

        if ($this->userId !== null && $this->userId !== '' && (string) $activeToken->user_id !== '' && (string) $activeToken->user_id !== $this->userId) {
            Log::info('[MLWebhookJob] Notificación ignorada: corresponde a otro vendedor.', [
                'payload_user_id' => $this->userId,
                'active_user_id' => $activeToken->user_id,
            ]);

            return;
        }

        $topic = strtolower(trim($this->topic));
        $resourceId = self::extractValidResourceId($topic, $this->resource);

        if ($resourceId === null) {
            Log::warning('[MLWebhookJob] Recurso con formato inválido en notificación.', [
                'topic' => $topic,
                'resource' => $this->resource,
            ]);

            return;
        }

        try {
            if ($topic === 'items') {
                $catalogSyncService->syncSingleItem($resourceId);

                return;
            }

            if (in_array($topic, ['orders_v2', 'orders'], true)) {
                $orderPayload = $client->fetchOrder($resourceId);
                $ordersSyncService->upsertFromOrderPayload($orderPayload);

                foreach ((array) ($orderPayload['order_items'] ?? []) as $orderItem) {
                    $itemId = (string) ($orderItem['item']['id'] ?? '');
                    if ($itemId !== '') {
                        $catalogSyncService->syncSingleItem($itemId);
                    }
                }

                return;
            }

            Log::info('[MLWebhookJob] Tópico recibido sin acción requerida.', [
                'topic' => $topic,
                'resource' => $this->resource,
            ]);
        } catch (MercadoLibreNotFoundException $e) {
            Log::info('[MLWebhookJob] Recurso inexistente o eliminado en Mercado Libre (HTTP 404); notificación cerrada sin reintentos.', [
                'topic' => $topic,
                'resource' => $this->resource,
                'detail' => $e->getMessage(),
            ]);

            return;
        } catch (MercadoLibreRateLimitException $e) {
            Log::warning('[MLWebhookJob] Límite de peticiones (HTTP 429) al procesar webhook; reencolando.', [
                'topic' => $topic,
                'resource' => $this->resource,
                'retry_after' => $e->retryAfterSeconds,
            ]);
            $this->release($e->retryAfterSeconds);

            return;
        } catch (ConnectionException $e) {
            $logMethod = $this->attempts() < $this->tries ? 'warning' : 'error';
            Log::{$logMethod}('[MLWebhookJob] Error de red al procesar webhook de Mercado Libre.', [
                'topic' => $topic,
                'resource' => $this->resource,
                'attempt' => $this->attempts(),
                'max_tries' => $this->tries,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        } catch (Throwable $e) {
            Log::error('[MLWebhookJob] Error al procesar webhook de Mercado Libre.', [
                'topic' => $topic,
                'resource' => $this->resource,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public static function extractValidResourceId(string $topic, string $resource): ?string
    {
        $normalizedTopic = strtolower(trim($topic));
        $clean = trim(explode('?', $resource)[0], '/');
        if ($clean === '') {
            return null;
        }

        if ($normalizedTopic === 'items') {
            return preg_match('/^(?:items\/)?(ML[A-Z]\d+)$/i', $clean, $matches) === 1
                ? strtoupper($matches[1])
                : null;
        }

        if (in_array($normalizedTopic, ['orders_v2', 'orders'], true)) {
            return preg_match('/^(?:orders\/)?(\d+)$/', $clean, $matches) === 1
                ? $matches[1]
                : null;
        }

        return null;
    }
}
