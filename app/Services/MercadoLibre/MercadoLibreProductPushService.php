<?php

namespace App\Services\MercadoLibre;

use App\Contracts\MarketplaceClient;
use App\Models\Product;
use App\Services\PriceService;
use App\Services\StockService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sincroniza cambios realizados en la tienda web (plataforma maestra)
 * hacia las publicaciones vinculadas en Mercado Libre (`PUT /items/{id}`).
 */
class MercadoLibreProductPushService
{
    public const MODE_STOCK = 'stock';

    public const MODE_DIMENSIONS = 'dimensions';

    public const MODE_FULL = 'full';

    public function __construct(
        private readonly MarketplaceClient $client,
        private readonly MercadoLibreOAuthService $oauthService,
        private readonly StockService $stockService,
        private readonly PriceService $priceService,
    ) {}

    /**
     * Empuja datos locales hacia Mercado Libre para un artículo vinculado.
     *
     * @return array{status: string, message: string, payload?: array<string, mixed>}
     */
    public function pushProduct(Product $product, string $mode = self::MODE_FULL): array
    {
        if (empty($product->mercadolibre_id)) {
            return [
                'status' => 'skipped',
                'message' => 'El artículo no tiene un ID de Mercado Libre vinculado.',
            ];
        }

        if (! $this->oauthService->getActiveToken()) {
            Log::info('[PushWebToML] Sincronización omitida: sin token activo de Mercado Libre.', [
                'product_id' => $product->id,
                'mode' => $mode,
            ]);

            return [
                'status' => 'skipped',
                'message' => 'Sin cuenta de Mercado Libre conectada.',
            ];
        }

        $externalId = trim((string) $product->mercadolibre_id);

        try {
            $remote = $this->client->fetchListing($externalId);
            $remoteStatus = strtolower((string) ($remote['status'] ?? 'active'));

            if ($remoteStatus === 'closed') {
                $msg = 'Publicación finalizada en Mercado Libre; no admite cambios directos.';
                $this->recordPushOutcome($product, 'error', $msg);

                return [
                    'status' => 'error',
                    'message' => $msg,
                ];
            }

            $warnings = [];
            $payload = $this->buildUpdatePayload($product, $remote, $mode);

            if (empty($payload)) {
                $this->recordPushOutcome($product, 'synced', null);

                return [
                    'status' => 'synced',
                    'message' => 'La publicación ya se encuentra actualizada en Mercado Libre.',
                ];
            }

            try {
                $this->client->updateListing($externalId, $payload);
            } catch (Throwable $e) {
                // Si Mercado Libre rechaza el cambio por título bloqueado (ej. artículo con ventas/ofertas),
                // reintentar enviando el resto de campos (precio, existencias y medidas) sin el título.
                if (array_key_exists('title', $payload)) {
                    unset($payload['title']);
                    $warnings[] = 'Mercado Libre bloqueó la edición del título (publicación con historial/restricción), pero se actualizaron precio, existencias y medidas.';
                    if (! empty($payload)) {
                        $this->client->updateListing($externalId, $payload);
                    }
                } else {
                    throw $e;
                }
            }

            if ($mode === self::MODE_FULL && ! empty(trim((string) $product->description))) {
                try {
                    $this->client->updateListingDescription($externalId, strip_tags((string) $product->description));
                } catch (Throwable $descError) {
                    $warnings[] = 'No se pudo actualizar la descripción en ML: ' . $descError->getMessage();
                }
            }

            $outcomeStatus = empty($warnings) ? 'synced' : 'partial';
            $outcomeNote = empty($warnings) ? null : implode(' ', $warnings);

            $this->recordPushOutcome($product, $outcomeStatus, $outcomeNote);

            Log::info('[PushWebToML] Artículo sincronizado hacia Mercado Libre.', [
                'product_id' => $product->id,
                'mercadolibre_id' => $externalId,
                'mode' => $mode,
                'status' => $outcomeStatus,
            ]);

            return [
                'status' => $outcomeStatus,
                'message' => $outcomeNote ?? 'Sincronizado correctamente en Mercado Libre.',
                'payload' => $payload,
            ];
        } catch (Throwable $e) {
            $this->recordPushOutcome($product, 'error', $e->getMessage());

            Log::error('[PushWebToML] Error al sincronizar artículo hacia Mercado Libre.', [
                'product_id' => $product->id,
                'mercadolibre_id' => $externalId,
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Construye la carga útil exacta según el modo solicitado y estado remoto.
     *
     * @param  array<string, mixed>  $remote
     * @return array<string, mixed>
     */
    private function buildUpdatePayload(Product $product, array $remote, string $mode): array
    {
        $remoteStatus = strtolower((string) ($remote['status'] ?? 'active'));
        $remoteStock = (int) ($remote['available_quantity'] ?? 0);
        $targetStock = $this->stockService->getAvailableStock($product);

        if ($mode === self::MODE_STOCK) {
            $desiredStatus = $targetStock > 0 ? 'active' : 'paused';
            if ($remoteStock === $targetStock && $remoteStatus === $desiredStatus) {
                return [];
            }

            $payload = ['available_quantity' => $targetStock];
            if ($remoteStatus !== $desiredStatus && in_array($remoteStatus, ['active', 'paused'], true)) {
                $payload['status'] = $desiredStatus;
            }

            return $payload;
        }

        if ($mode === self::MODE_DIMENSIONS) {
            $dimAttrs = $this->filterChangedAttributes($this->buildPackageAttributes($product), $remote);

            return empty($dimAttrs) ? [] : ['attributes' => $dimAttrs];
        }

        // Modo completo (Web como maestro: stock, estado, precio ML, medidas/peso, SKU/OEM y título si aplica)
        $desiredStatus = ($product->status === 'published' && $targetStock > 0) ? 'active' : 'paused';
        $desiredStock = ($desiredStatus === 'paused' && $targetStock === 0) ? 0 : $targetStock;
        $payload = [];

        if ($remoteStock !== $desiredStock) {
            $payload['available_quantity'] = $desiredStock;
        }

        if ($remoteStatus !== $desiredStatus && in_array($remoteStatus, ['active', 'paused'], true)) {
            $payload['status'] = $desiredStatus;
        }

        $targetMlPrice = $this->resolveTargetMercadoLibrePrice($product);
        $remotePrice = round((float) ($remote['price'] ?? 0.0), 2);
        if ($targetMlPrice > 0 && abs($remotePrice - $targetMlPrice) >= 0.01) {
            $payload['price'] = $targetMlPrice;
        }

        $attributes = $this->filterChangedAttributes(
            array_merge(
                $this->buildPackageAttributes($product),
                $this->buildTechnicalAttributes($product),
            ),
            $remote
        );

        if (! empty($attributes)) {
            $payload['attributes'] = $attributes;
        }

        $soldQty = (int) ($remote['sold_quantity'] ?? 0);
        $localTitle = trim((string) $product->title);
        $remoteTitle = trim((string) ($remote['title'] ?? ''));

        if ($soldQty === 0 && $localTitle !== '' && $localTitle !== $remoteTitle) {
            $payload['title'] = mb_substr($localTitle, 0, 60);
        }

        return $payload;
    }

    /**
     * Filtra atributos cuyos valores ya coinciden exactamente con los publicados en Mercado Libre.
     *
     * @param  array<int, array{id: string, value_name: string}>  $desiredAttributes
     * @param  array<string, mixed>  $remote
     * @return array<int, array{id: string, value_name: string}>
     */
    private function filterChangedAttributes(array $desiredAttributes, array $remote): array
    {
        $remoteById = [];
        foreach ((array) ($remote['attributes'] ?? []) as $attr) {
            if (! is_array($attr) || empty($attr['id'])) {
                continue;
            }
            $remoteById[strtoupper((string) $attr['id'])] = mb_strtolower(trim((string) ($attr['value_name'] ?? '')));
        }

        return array_values(array_filter($desiredAttributes, static function (array $attr) use ($remoteById): bool {
            $id = strtoupper($attr['id']);
            if (! array_key_exists($id, $remoteById)) {
                return true;
            }

            return $remoteById[$id] !== mb_strtolower(trim($attr['value_name']));
        }));
    }

    /**
     * Atributos oficiales de paquete de Mercado Envíos (`SELLER_PACKAGE_*`).
     *
     * @return array<int, array{id: string, value_name: string}>
     */
    private function buildPackageAttributes(Product $product): array
    {
        $attrs = [];

        if ($product->weight_kg !== null && (float) $product->weight_kg > 0) {
            $grams = max(1, (int) round((float) $product->weight_kg * 1000));
            $attrs[] = [
                'id' => 'SELLER_PACKAGE_WEIGHT',
                'value_name' => "{$grams} g",
            ];
        }

        $dimensionMap = [
            'SELLER_PACKAGE_HEIGHT' => $product->height_cm,
            'SELLER_PACKAGE_WIDTH' => $product->width_cm,
            'SELLER_PACKAGE_LENGTH' => $product->length_cm,
        ];

        foreach ($dimensionMap as $attrId => $val) {
            if ($val !== null && (float) $val > 0) {
                $cm = round((float) $val, 1);
                $formattedCm = fmod($cm, 1.0) === 0.0 ? (string) (int) $cm : (string) $cm;
                $attrs[] = [
                    'id' => $attrId,
                    'value_name' => "{$formattedCm} cm",
                ];
            }
        }

        return $attrs;
    }

    /**
     * Atributos técnicos editables de pieza (`PART_NUMBER`, `SELLER_SKU`, `OEM_NUMBER`).
     *
     * @return array<int, array{id: string, value_name: string}>
     */
    private function buildTechnicalAttributes(Product $product): array
    {
        $attrs = [];

        if (! empty(trim((string) $product->part_number))) {
            $attrs[] = [
                'id' => 'PART_NUMBER',
                'value_name' => trim((string) $product->part_number),
            ];
        }

        if (! empty(trim((string) $product->sku))) {
            $attrs[] = [
                'id' => 'SELLER_SKU',
                'value_name' => trim((string) $product->sku),
            ];
        }

        if (! empty(trim((string) $product->oem_number))) {
            $attrs[] = [
                'id' => 'OEM_NUMBER',
                'value_name' => trim((string) $product->oem_number),
            ];
        }

        return $attrs;
    }

    private function resolveTargetMercadoLibrePrice(Product $product): float
    {
        if ($product->mercadolibre_price !== null && (float) $product->mercadolibre_price > 0) {
            return round((float) $product->mercadolibre_price, 2);
        }

        $webPrice = $this->priceService->getUnitPrice($product);
        if ($webPrice <= 0) {
            return 0.0;
        }

        return $this->priceService->calculateMercadoLibrePriceFromWeb($webPrice);
    }

    private function recordPushOutcome(Product $product, string $status, ?string $error): void
    {
        try {
            $product->update([
                'mercadolibre_sync_status' => $status,
                'mercadolibre_sync_error' => $error,
                'mercadolibre_pushed_at' => now(),
            ]);
        } catch (Throwable) {
            // Silencioso en pruebas sin columna o modelo desconectado
        }
    }
}
