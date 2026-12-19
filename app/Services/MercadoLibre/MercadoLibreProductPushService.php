<?php

namespace App\Services\MercadoLibre;

use App\Contracts\MarketplaceClient;
use App\Exceptions\MercadoLibreNotFoundException;
use App\Exceptions\MercadoLibreRateLimitException;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Services\CompanySettingService;
use App\Services\PriceService;
use App\Services\StockService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

    public const MODE_PUBLISH = 'publish';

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
                $this->recordSyncEvent($product->id, $externalId, $mode, 'closed', $msg);

                return [
                    'status' => 'error',
                    'message' => $msg,
                ];
            }

            $warnings = [];
            $payload = $this->buildUpdatePayload($product, $remote, $mode, $warnings);

            if (empty($payload)) {
                $outcomeStatus = empty($warnings) ? 'synced' : 'partial';
                $outcomeNote = empty($warnings) ? null : implode(' ', $warnings);
                $this->recordPushOutcome($product, $outcomeStatus, $outcomeNote);

                return [
                    'status' => $outcomeStatus,
                    'message' => $outcomeNote ?? 'La publicación ya se encuentra actualizada en Mercado Libre.',
                ];
            }

            $this->sendUpdateWithFallbacks($externalId, $payload, $warnings);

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

            $eventType = match ($mode) {
                self::MODE_DIMENSIONS => 'dimensions_sync',
                self::MODE_STOCK => 'stock_sync',
                default => 'updated',
            };
            $eventSummary = $outcomeNote ?? match ($mode) {
                self::MODE_DIMENSIONS => "Medidas y peso enviados a ML ({$product->weight_kg} kg, {$product->length_cm}x{$product->width_cm}x{$product->height_cm} cm).",
                self::MODE_STOCK => 'Existencias sincronizadas con Mercado Libre.',
                default => 'Ficha actualizada en Mercado Libre (campos: ' . implode(', ', array_keys($payload)) . ').',
            };
            $this->recordSyncEvent($product->id, $externalId, $mode, $eventType, $eventSummary);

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
            $this->recordSyncEvent($product->id, $externalId, $mode, 'error', $e->getMessage());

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
     * Crea una nueva publicación en Mercado Libre desde un artículo web sin `mercadolibre_id`.
     *
     * @return array{status: string, message: string, mercadolibre_id?: string, permalink?: ?string}
     */
    public function publishNewProduct(Product $product, bool $pauseAfterCreate = false): array
    {
        if (! empty($product->mercadolibre_id)) {
            return $this->pushProduct($product, self::MODE_FULL);
        }

        if (! $this->oauthService->getActiveToken()) {
            $msg = 'No hay una cuenta de Mercado Libre vinculada en Ajustes.';
            $this->recordPushOutcome($product, 'error', $msg);

            return [
                'status' => 'error',
                'message' => $msg,
            ];
        }

        $title = mb_substr(trim((string) $product->title), 0, 60);
        if ($title === '') {
            $msg = 'El artículo requiere título para publicarse en Mercado Libre.';
            $this->recordPushOutcome($product, 'error', $msg);

            return ['status' => 'error', 'message' => $msg];
        }

        $categoryId = strtoupper(trim((string) $product->mercadolibre_category_id));
        if ($categoryId === '') {
            $msg = 'Selecciona la categoría hoja de Mercado Libre (ej. MLM100676) antes de publicar.';
            $this->recordPushOutcome($product, 'error', $msg);

            return ['status' => 'error', 'message' => $msg];
        }

        $targetPrice = $this->resolveTargetMercadoLibrePrice($product);
        if ($targetPrice <= 0) {
            $msg = 'El precio para Mercado Libre debe ser mayor a $0.00 MXN.';
            $this->recordPushOutcome($product, 'error', $msg);

            return ['status' => 'error', 'message' => $msg];
        }

        $warnings = [];
        $resolvedPictures = $this->resolveDesiredPictures($product, [], $warnings);
        if ($resolvedPictures === null || empty($resolvedPictures['pictures'])) {
            $msg = ! empty($warnings)
                ? implode(' ', $warnings)
                : 'Agrega al menos una fotografía real (no placeholder) para publicar en Mercado Libre.';
            $this->recordPushOutcome($product, 'error', $msg);

            return ['status' => 'error', 'message' => $msg];
        }

        $publishConfig = app(CompanySettingService::class)->getMercadoLibrePublishConfig();
        $listingType = trim((string) ($product->mercadolibre_listing_type ?: $publishConfig['default_listing_type']));
        if (! in_array($listingType, [CompanySettingService::ML_LISTING_TYPE_CLASSIC, CompanySettingService::ML_LISTING_TYPE_PREMIUM], true)) {
            $listingType = CompanySettingService::ML_LISTING_TYPE_CLASSIC;
        }

        $targetStock = $this->stockService->getAvailableStock($product);
        $shouldPause = $pauseAfterCreate || $product->status !== 'published' || $targetStock <= 0;

        $autoDefaults = $this->resolveCategoryAutoDefaultAttributes($categoryId);

        $payload = [
            'category_id' => $categoryId,
            'price' => $targetPrice,
            'currency_id' => 'MXN',
            'available_quantity' => max(1, $targetStock),
            'buying_mode' => 'buy_it_now',
            'condition' => 'used',
            'listing_type_id' => $listingType,
            'sale_terms' => [
                ['id' => 'WARRANTY_TYPE', 'value_name' => 'Garantía del vendedor'],
                ['id' => 'WARRANTY_TIME', 'value_name' => "{$product->warrantyDays()} días"],
            ],
            'shipping' => [
                'mode' => 'me2',
                'local_pick_up' => false,
            ],
            'pictures' => $resolvedPictures['pictures'],
            'attributes' => $this->buildCreateAttributes($product, $autoDefaults),
        ];

        $isUserProduct = $this->isUserProductSeller();
        if ($isUserProduct) {
            $payload['family_name'] = $title;
        } else {
            $payload['title'] = $title;
        }

        try {
            $created = $this->createListingWithUserProductFallback($payload, $title);
        } catch (MercadoLibreRateLimitException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->recordPushOutcome($product, 'error', $e->getMessage());
            $this->recordSyncEvent($product->id, null, self::MODE_PUBLISH, 'error', 'Error al crear en ML: ' . $e->getMessage());

            Log::error('[PublishWebToML] Error al crear publicación en Mercado Libre.', [
                'product_id' => $product->id,
                'category_id' => $categoryId,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => 'error',
                'message' => $e->getMessage(),
            ];
        }

        $newMlId = trim((string) ($created['id'] ?? ''));
        if ($newMlId === '') {
            $msg = 'Mercado Libre no devolvió el ID de la nueva publicación.';
            $this->recordPushOutcome($product, 'error', $msg);

            return ['status' => 'error', 'message' => $msg];
        }

        $permalink = ! empty($created['permalink']) ? trim((string) $created['permalink']) : null;

        $product->update([
            'mercadolibre_id' => $newMlId,
            'mercadolibre_permalink' => $permalink,
            'mercadolibre_listing_type' => $listingType,
        ]);

        if ($shouldPause) {
            try {
                $this->client->updateAvailableStock($newMlId, max(0, $targetStock), 'paused');
            } catch (MercadoLibreRateLimitException $e) {
                throw $e;
            } catch (Throwable $e) {
                $warnings[] = 'Se creó la publicación, pero no pudo pausarse automáticamente: ' . $e->getMessage();
            }
        }

        $plainDesc = trim(strip_tags((string) $product->description));
        if ($plainDesc !== '') {
            try {
                $this->client->createListingDescription($newMlId, $plainDesc);
            } catch (Throwable $e) {
                $warnings[] = 'Se creó la publicación, pero no se pudo guardar la descripción: ' . $e->getMessage();
            }
        }

        $outcomeStatus = empty($warnings) ? 'synced' : 'partial';
        $outcomeNote = empty($warnings) ? null : implode(' ', $warnings);
        $this->recordPushOutcome($product, $outcomeStatus, $outcomeNote);

        $defaultSuccessMsg = $shouldPause
            ? "Publicado en Mercado Libre en estado pausado ({$newMlId})."
            : "Publicado en Mercado Libre correctamente ({$newMlId}).";

        $this->recordSyncEvent($product->id, $newMlId, self::MODE_PUBLISH, 'created', $outcomeNote ?? $defaultSuccessMsg);

        return [
            'status' => $outcomeStatus,
            'message' => $outcomeNote ?? $defaultSuccessMsg,
            'mercadolibre_id' => $newMlId,
            'permalink' => $permalink,
        ];
    }

    /**
     * Detecta si la cuenta ML vinculada opera bajo el modelo User Products (`user_product_seller`).
     */
    private function isUserProductSeller(): bool
    {
        $token = $this->oauthService->getActiveToken();
        $sellerKey = trim((string) ($token?->user_id ?? 'default'));
        $cacheKey = "ml_user_product_seller_{$sellerKey}";

        if (Cache::has($cacheKey)) {
            return (bool) Cache::get($cacheKey);
        }

        try {
            $profile = $this->client->getUserProfile('me');
            $tags = array_map('strval', (array) ($profile['tags'] ?? []));
            $isUp = in_array('user_product_seller', $tags, true);
            Cache::put($cacheKey, $isUp, now()->addMinutes(60));

            return $isUp;
        } catch (MercadoLibreRateLimitException $e) {
            throw $e;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Envía `POST /items` y reintenta intercambiando `title` <-> `family_name` si la cuenta usa User Products.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function createListingWithUserProductFallback(array $payload, string $title): array
    {
        try {
            return $this->client->createListing($payload);
        } catch (MercadoLibreRateLimitException $e) {
            throw $e;
        } catch (Throwable $e) {
            $msg = mb_strtolower($e->getMessage());
            $token = $this->oauthService->getActiveToken();
            $sellerKey = trim((string) ($token?->user_id ?? 'default'));

            if (array_key_exists('title', $payload) && (str_contains($msg, 'family_name') || str_contains($msg, 'body.required_fields'))) {
                unset($payload['title']);
                $payload['family_name'] = $title;
                Cache::put("ml_user_product_seller_{$sellerKey}", true, now()->addMinutes(60));

                return $this->client->createListing($payload);
            }

            if (array_key_exists('family_name', $payload) && str_contains($msg, 'family_name') && str_contains($msg, 'invalid')) {
                unset($payload['family_name']);
                $payload['title'] = $title;
                Cache::put("ml_user_product_seller_{$sellerKey}", false, now()->addMinutes(60));

                return $this->client->createListing($payload);
            }

            if ((str_contains($msg, 'gtin') || str_contains($msg, 'empty_gtin_reason') || str_contains($msg, 'body.required_fields'))
                && ! $this->payloadHasAttribute($payload, 'EMPTY_GTIN_REASON')) {
                $payload['attributes'] = array_values(array_merge(
                    (array) ($payload['attributes'] ?? []),
                    [['id' => 'EMPTY_GTIN_REASON', 'value_name' => 'El producto no tiene código registrado']]
                ));

                return $this->client->createListing($payload);
            }

            throw $e;
        }
    }

    /**
     * Finaliza (`status = closed`) una publicación en Mercado Libre y archiva el producto en la web (`draft`, stock 0)
     * preservando su registro histórico.
     *
     * @return array{status: string, message: string}
     */
    public function closeListing(Product $product): array
    {
        if (empty($product->mercadolibre_id)) {
            return [
                'status' => 'skipped',
                'message' => 'El artículo no tiene un ID de Mercado Libre vinculado.',
            ];
        }

        if (! $this->oauthService->getActiveToken()) {
            return [
                'status' => 'error',
                'message' => 'Sin cuenta de Mercado Libre conectada para finalizar la publicación.',
            ];
        }

        $externalId = trim((string) $product->mercadolibre_id);
        $alreadyUnavailable = false;

        try {
            $remote = $this->client->fetchListing($externalId);
            $remoteStatus = strtolower((string) ($remote['status'] ?? 'active'));

            if ($remoteStatus !== 'closed') {
                $this->client->updateListing($externalId, ['status' => 'closed']);
            } else {
                $alreadyUnavailable = true;
            }
        } catch (MercadoLibreNotFoundException) {
            $alreadyUnavailable = true;
        } catch (MercadoLibreRateLimitException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->recordPushOutcome($product, 'error', $e->getMessage());
            $this->recordSyncEvent($product->id, $externalId, 'manual', 'error', 'Error al finalizar en ML: ' . $e->getMessage());

            return [
                'status' => 'error',
                'message' => 'No se pudo finalizar la publicación en Mercado Libre: ' . $e->getMessage(),
            ];
        }

        $note = $alreadyUnavailable
            ? 'La publicación ya se encontraba finalizada en Mercado Libre; archivada en la tienda web.'
            : 'Publicación finalizada en Mercado Libre y archivada en la tienda web.';

        $product->update([
            'status' => 'draft',
            'mercadolibre_sync_status' => 'closed',
            'mercadolibre_sync_error' => $note,
            'mercadolibre_pushed_at' => now(),
        ]);
        $this->stockService->setStock($product, 0);
        $this->recordSyncEvent($product->id, $externalId, 'manual', 'closed', $note);

        return [
            'status' => 'closed',
            'message' => $note,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasAttribute(array $payload, string $attributeId): bool
    {
        $target = strtoupper($attributeId);
        foreach ((array) ($payload['attributes'] ?? []) as $attr) {
            if (is_array($attr) && strtoupper((string) ($attr['id'] ?? '')) === $target) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function resolveCategoryAutoDefaultAttributes(string $categoryId): array
    {
        try {
            $required = app(MercadoLibrePublishMetadataService::class)->getRequiredAttributes($categoryId);
            $defaults = [];
            foreach ($required as $attr) {
                if (! empty($attr['id']) && ! empty($attr['auto_default'])) {
                    $defaults[strtoupper((string) $attr['id'])] = (string) $attr['auto_default'];
                }
            }

            return $defaults;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Construye la carga útil exacta según el modo solicitado y estado remoto.
     *
     * @param  array<string, mixed>  $remote
     * @param  array<int, string>  $warnings
     * @return array<string, mixed>
     */
    private function buildUpdatePayload(Product $product, array $remote, string $mode, array &$warnings = []): array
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

        $picturesPayload = $this->resolvePicturesForUpdate($product, $remote, $warnings);
        if ($picturesPayload !== null) {
            $payload['pictures'] = $picturesPayload;
        }

        return $payload;
    }

    /**
     * Envía PUT /items/{id} degradando con seguridad si ML bloquea título o fotografías.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $warnings
     */
    private function sendUpdateWithFallbacks(string $externalId, array $payload, array &$warnings): void
    {
        $remaining = $payload;
        $fallbacks = [
            'title' => 'Mercado Libre bloqueó la edición del título (publicación con historial/restricción), pero se actualizaron el resto de los campos.',
            'pictures' => 'Mercado Libre rechazó la actualización de fotografías en esta publicación.',
            'available_quantity' => 'Mercado Libre pausó la publicación (no permitió enviar existencia 0 directamente en PUT).',
        ];

        while (true) {
            try {
                $this->client->updateListing($externalId, $remaining);

                return;
            } catch (MercadoLibreRateLimitException|MercadoLibreNotFoundException $e) {
                throw $e;
            } catch (Throwable $e) {
                $stripped = false;

                foreach ($fallbacks as $key => $warningMessage) {
                    if (! array_key_exists($key, $remaining)) {
                        continue;
                    }
                    if ($key === 'available_quantity' && (($remaining['available_quantity'] ?? null) !== 0 || ($remaining['status'] ?? 'paused') !== 'paused')) {
                        continue;
                    }

                    unset($remaining[$key]);
                    $warnings[] = $warningMessage;
                    $stripped = true;
                    break;
                }

                if (! $stripped) {
                    throw $e;
                }

                if (empty($remaining)) {
                    return;
                }
            }
        }
    }

    /**
     * Prepara `pictures` si las fotos locales o su orden difieren de la publicación remota.
     *
     * @param  array<string, mixed>  $remote
     * @param  array<int, string>  $warnings
     * @return array<int, array<string, string>>|null
     */
    private function resolvePicturesForUpdate(Product $product, array $remote, array &$warnings): ?array
    {
        $remotePictures = (array) ($remote['pictures'] ?? []);
        $remoteSignatures = [];
        $remoteIdByUrl = [];

        foreach ($remotePictures as $pic) {
            if (! is_array($pic)) {
                continue;
            }

            $picId = trim((string) ($pic['id'] ?? ''));
            $urls = array_filter([
                $pic['secure_url'] ?? null,
                $pic['url'] ?? null,
            ]);

            if ($picId !== '') {
                $remoteSignatures[] = "id:{$picId}";
                foreach ($urls as $u) {
                    $remoteIdByUrl[$this->normalizePictureUrl((string) $u)] = $picId;
                }
            } elseif (! empty($urls)) {
                $firstUrl = (string) reset($urls);
                $remoteSignatures[] = 'url:' . $this->normalizePictureUrl($firstUrl);
            }
        }

        $resolved = $this->resolveDesiredPictures($product, $remoteIdByUrl, $warnings);
        if ($resolved === null || $resolved['pictures'] === [] || $resolved['signatures'] === $remoteSignatures) {
            return null;
        }

        return $resolved['pictures'];
    }

    /**
     * Resuelve las fotografías reales del artículo, subiendo archivos locales nuevos a ML si faltan.
     *
     * @param  array<string, string>  $remoteIdByUrl
     * @param  array<int, string>  $warnings
     * @return array{pictures: array<int, array<string, string>>, signatures: array<int, string>}|null
     */
    private function resolveDesiredPictures(Product $product, array $remoteIdByUrl, array &$warnings): ?array
    {
        $product->loadMissing('photos');

        if ($product->photos->isEmpty()) {
            return null;
        }

        $desiredPictures = [];
        $desiredSignatures = [];

        foreach ($product->photos as $photo) {
            $path = trim((string) $photo->path);
            if ($path === '' || Str::startsWith($path, 'imagenes/placeholders/')) {
                continue;
            }

            $storedPicId = trim((string) ($photo->mercadolibre_picture_id ?? ''));
            if ($storedPicId !== '') {
                $desiredPictures[] = ['id' => $storedPicId];
                $desiredSignatures[] = "id:{$storedPicId}";
                continue;
            }

            if (Str::startsWith($path, ['http://', 'https://'])) {
                $normalized = $this->normalizePictureUrl($path);
                if (isset($remoteIdByUrl[$normalized])) {
                    $matchedId = $remoteIdByUrl[$normalized];
                    $photo->update(['mercadolibre_picture_id' => $matchedId]);
                    $desiredPictures[] = ['id' => $matchedId];
                    $desiredSignatures[] = "id:{$matchedId}";
                } else {
                    $desiredPictures[] = ['source' => $path];
                    $desiredSignatures[] = "url:{$normalized}";
                }
                continue;
            }

            $localFilePath = $this->resolveLocalPhotoPath($path);
            if ($localFilePath === null) {
                $warnings[] = "No se pudo sincronizar la fotografía local ({$path}): archivo no encontrado en disco.";

                return null;
            }

            try {
                $uploaded = $this->client->uploadPicture($localFilePath);
            } catch (MercadoLibreRateLimitException $e) {
                throw $e;
            } catch (Throwable $e) {
                $warnings[] = 'No se pudieron subir las fotografías nuevas a Mercado Libre: ' . $e->getMessage();

                return null;
            }

            $photo->update(['mercadolibre_picture_id' => $uploaded['id']]);
            $desiredPictures[] = ['id' => $uploaded['id']];
            $desiredSignatures[] = "id:{$uploaded['id']}";
        }

        return [
            'pictures' => $desiredPictures,
            'signatures' => $desiredSignatures,
        ];
    }

    /**
     * Construye los atributos completos para crear una publicación nueva en ML (`POST /items`).
     *
     * @param  array<string, string>  $categoryAutoDefaults
     * @return array<int, array{id: string, value_name: string}>
     */
    private function buildCreateAttributes(Product $product, array $categoryAutoDefaults = []): array
    {
        $byId = [];

        $addAttr = static function (string $id, ?string $value) use (&$byId): void {
            $cleanId = strtoupper(trim($id));
            $cleanVal = trim((string) $value);
            if ($cleanId !== '' && $cleanVal !== '') {
                $byId[$cleanId] = ['id' => $cleanId, 'value_name' => $cleanVal];
            }
        };

        $addAttr('BRAND', $product->vehicle_brand);
        $addAttr('MODEL', $product->vehicle_model);

        foreach ($this->buildTechnicalAttributes($product) as $attr) {
            $addAttr($attr['id'], $attr['value_name']);
        }

        foreach ($this->buildPackageAttributes($product) as $attr) {
            $addAttr($attr['id'], $attr['value_name']);
        }

        foreach ($categoryAutoDefaults as $attrId => $defaultVal) {
            $addAttr((string) $attrId, (string) $defaultVal);
        }

        foreach ((array) ($product->mercadolibre_publish_attributes ?? []) as $attrId => $attrValue) {
            $addAttr((string) $attrId, is_scalar($attrValue) ? (string) $attrValue : '');
        }

        return array_values($byId);
    }

    private function normalizePictureUrl(string $url): string
    {
        $trimmed = trim($url);
        if (Str::startsWith($trimmed, 'http://')) {
            return 'https://' . substr($trimmed, 7);
        }

        return $trimmed;
    }

    private function resolveLocalPhotoPath(string $path): ?string
    {
        $candidates = [];

        if (Str::startsWith($path, 'storage/')) {
            $relative = ltrim(Str::after($path, 'storage/'), '/');
            $candidates[] = Storage::disk('public')->path($relative);
        }

        $candidates[] = public_path(ltrim($path, '/'));

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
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

    private function recordSyncEvent(?int $productId, ?string $mlId, string $mode, string $event, string $summary): void
    {
        $trigger = $mode === self::MODE_DIMENSIONS ? 'audit' : 'manual';

        app(MercadoLibreSyncEventService::class)->record(
            $productId,
            $mlId,
            MercadoLibreSyncEventService::DIRECTION_WEB_TO_ML,
            $trigger,
            $event,
            $summary
        );
    }
}
