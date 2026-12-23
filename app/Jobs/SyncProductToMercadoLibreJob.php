<?php

namespace App\Jobs;

use App\Exceptions\MercadoLibreRateLimitException;
use App\Models\Product;
use App\Services\MercadoLibre\MercadoLibreErrorFormatter;
use App\Services\MercadoLibre\MercadoLibreProductPushService;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Job en segundo plano para empujar cambios del maestro web hacia Mercado Libre
 * con consolidación única por artículo/modo (debounce) y límite por minuto.
 */
class SyncProductToMercadoLibreJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $maxExceptions = 3;

    public int $timeout = 45;

    public int $uniqueFor = 120;

    public function __construct(
        public int $productId,
        public string $mode = MercadoLibreProductPushService::MODE_FULL,
        public bool $pauseAfterCreate = false,
    ) {}

    public function uniqueId(): string
    {
        return "ml-push-{$this->productId}-{$this->mode}";
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new RateLimited('mercadolibre-push')];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 45, 90];
    }

    public function handle(MercadoLibreProductPushService $pushService): void
    {
        $product = Product::query()->find($this->productId);
        if (! $product) {
            return;
        }

        try {
            if ($this->mode === MercadoLibreProductPushService::MODE_PUBLISH && empty($product->mercadolibre_id)) {
                $pushService->publishNewProduct($product, $this->pauseAfterCreate);

                return;
            }

            if (empty($product->mercadolibre_id)) {
                return;
            }

            $pushService->pushProduct($product, $this->mode);
        } catch (MercadoLibreRateLimitException $e) {
            Log::warning('[SyncProductToML] HTTP 429 detectado; reencolando sin contar fallo.', [
                'product_id' => $product->id,
                'retry_after' => $e->retryAfterSeconds,
            ]);
            $this->release($e->retryAfterSeconds);
        } catch (Throwable $e) {
            if (MercadoLibreErrorFormatter::isValidationError($e->getMessage())) {
                Log::warning('[SyncProductToML] Error de validación de Mercado Libre no reintentable; detalle guardado en el artículo.', [
                    'product_id' => $product->id,
                    'mode' => $this->mode,
                    'error' => MercadoLibreErrorFormatter::format($e->getMessage()),
                ]);

                return;
            }

            throw $e;
        }
    }
}
