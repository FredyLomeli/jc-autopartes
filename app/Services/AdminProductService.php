<?php

namespace App\Services;

use App\Jobs\SyncProductToMercadoLibreJob;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Services\MercadoLibre\MercadoLibreProductPushService;
use App\Services\MercadoLibre\MercadoLibreSyncEventService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Servicio de gestión administrativa de artículos (/admin/articulos).
 *
 * Toda lectura y actualización de precios y existencias se delega estrictamente a
 * `App\Services\PriceService` y `App\Services\StockService`.
 */
class AdminProductService
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly PriceService $priceService,
    ) {}

    /**
     * Columnas ligeras requeridas en el listado administrativo.
     *
     * @var array<int, string>
     */
    private const LISTING_COLUMNS = [
        'id',
        'mercadolibre_id',
        'mercadolibre_permalink',
        'mercadolibre_sync_status',
        'mercadolibre_sync_error',
        'title',
        'slug',
        'sku',
        'part_number',
        'oem_number',
        'category',
        'vehicle_brand',
        'vehicle_model',
        'year_start',
        'year_end',
        'side',
        'position',
        'condition',
        'price',
        'mercadolibre_price',
        'stock',
        'status',
        'is_featured',
    ];

    /**
     * Lista paginada y filtrada de artículos para la tabla de /admin/articulos.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getPaginatedProducts(array $filters = [], int $perPage = 12): LengthAwarePaginator
    {
        $query = Product::query()
            ->select(self::LISTING_COLUMNS)
            ->with('primaryPhoto');

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            app(CatalogService::class)->applySearchFilter($query, $search, false);
        }

        $category = trim((string) ($filters['category'] ?? ''));
        if ($category !== '') {
            $query->where('category', $category);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if (in_array($status, ['published', 'draft'], true)) {
            $query->where('status', $status);
        }

        return $query
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(function (Product $product) {
                $unitPrice = $this->priceService->getUnitPrice($product);
                $mlPrice = $product->mercadolibre_price !== null ? (float) $product->mercadolibre_price : null;
                $availableStock = $this->stockService->getAvailableStock($product);

                return [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'part_number' => $product->part_number,
                    'oem_number' => $product->oem_number,
                    'mercadolibre_id' => $product->mercadolibre_id,
                    'mercadolibre_permalink' => $product->mercadolibre_permalink,
                    'mercadolibre_sync_status' => $product->mercadolibre_sync_status,
                    'mercadolibre_sync_error' => $product->mercadolibre_sync_error,
                    'is_meli_synced' => $product->isMercadoLibreSynced(),
                    'title' => $product->title,
                    'slug' => $product->slug,
                    'category' => $product->category,
                    'vehicle_brand' => $product->vehicle_brand,
                    'vehicle_model' => $product->vehicle_model,
                    'year_start' => $product->year_start,
                    'year_end' => $product->year_end,
                    'side' => $product->side,
                    'position' => $product->position,
                    'side_position_label' => $product->sideAndPositionLabel(),
                    'condition' => $product->condition,
                    'warranty_days' => $product->warrantyDays(),
                    'price' => $unitPrice,
                    'formatted_price' => $this->priceService->format($unitPrice),
                    'mercadolibre_price' => $mlPrice,
                    'formatted_mercadolibre_price' => $mlPrice !== null ? $this->priceService->format($mlPrice) : null,
                    'stock' => $availableStock,
                    'has_stock' => $this->stockService->hasStock($product),
                    'status' => $product->status,
                    'is_featured' => (bool) $product->is_featured,
                    'primary_photo_url' => $product->primary_photo_url,
                ];
            });
    }

    /**
     * Catálogos y opciones para filtros y formulario de alta/edición.
     *
     * @return array<string, mixed>
     */
    public function getFilterAndFormOptions(): array
    {
        return [
            'categories' => array_keys(config('catalog.categories', [])),
            'conditions' => [
                ['value' => 'A', 'label' => 'Grado A — Excelente estado estético y funcional'],
                ['value' => 'B', 'label' => 'Grado B — Buen estado funcional con detalles menores'],
                ['value' => 'C', 'label' => 'Grado C — Funcional para reacondicionar o despiece'],
            ],
            'statuses' => [
                ['value' => 'published', 'label' => 'Publicado (Visible en tienda)'],
                ['value' => 'draft', 'label' => 'Borrador (Oculto al público)'],
            ],
            'brands' => [
                'Nissan',
                'Chevrolet',
                'Volkswagen',
                'Ford',
                'Toyota',
                'Honda',
                'Mazda',
                'Kia',
                'Hyundai',
                'Dodge',
                'Jeep',
            ],
        ];
    }

    /**
     * Formatea un artículo para su edición en el formulario de Vue.
     *
     * @return array<string, mixed>
     */
    public function formatProductForForm(Product $product): array
    {
        $product->loadMissing('photos');

        return [
            'id' => $product->id,
            'mercadolibre_id' => $product->mercadolibre_id,
            'mercadolibre_permalink' => $product->mercadolibre_permalink,
            'mercadolibre_category_id' => $product->mercadolibre_category_id ?? '',
            'mercadolibre_listing_type' => $product->mercadolibre_listing_type ?? '',
            'mercadolibre_publish_attributes' => is_array($product->mercadolibre_publish_attributes)
                ? $product->mercadolibre_publish_attributes
                : (object) [],
            'mercadolibre_sync_status' => $product->mercadolibre_sync_status,
            'mercadolibre_sync_error' => $product->mercadolibre_sync_error,
            'mercadolibre_pushed_at' => $product->mercadolibre_pushed_at?->toIso8601String(),
            'ml_sync_events' => app(MercadoLibreSyncEventService::class)->getRecentForProduct($product, 10),
            'sku' => $product->sku,
            'part_number' => $product->part_number ?? '',
            'oem_number' => $product->oem_number ?? '',
            'title' => $product->title,
            'slug' => $product->slug,
            'category' => $product->category,
            'vehicle_brand' => $product->vehicle_brand,
            'vehicle_model' => $product->vehicle_model,
            'year_start' => (int) $product->year_start,
            'year_end' => (int) $product->year_end,
            'side' => $product->side ?? '',
            'position' => $product->position ?? '',
            'condition' => $product->condition,
            'price' => $this->priceService->getUnitPrice($product),
            'mercadolibre_price' => $product->mercadolibre_price !== null ? (float) $product->mercadolibre_price : null,
            'stock' => $this->stockService->getAvailableStock($product),
            'description' => $product->description ?? '',
            'weight_kg' => $product->weight_kg !== null ? (float) $product->weight_kg : null,
            'height_cm' => $product->height_cm !== null ? (float) $product->height_cm : null,
            'width_cm' => $product->width_cm !== null ? (float) $product->width_cm : null,
            'length_cm' => $product->length_cm !== null ? (float) $product->length_cm : null,
            'dimensions_locked' => (bool) $product->dimensions_locked,
            'dimensions_source_incomplete' => (bool) $product->dimensions_source_incomplete,
            'status' => $product->status,
            'is_featured' => (bool) $product->is_featured,
            'photo_urls' => $product->photos->map(fn (ProductPhoto $photo) => $photo->path)->values()->all(),
            'photos_preview' => $product->photos->map(fn (ProductPhoto $photo) => [
                'id' => $photo->id,
                'path' => $photo->path,
                'url' => $photo->url,
            ])->values()->all(),
        ];
    }

    /**
     * Crea un nuevo artículo delegando el precio a PriceService y la existencia a StockService.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<int, UploadedFile>  $uploadedPhotos
     */
    public function createProduct(array $validated, array $uploadedPhotos = []): Product
    {
        return DB::transaction(function () use ($validated, $uploadedPhotos) {
            $slug = $this->generateUniqueSlug(
                $validated['slug'] ?? null,
                (string) $validated['title'],
                (string) $validated['sku']
            );

            $product = Product::query()->create([
                'sku' => strtoupper(trim((string) $validated['sku'])),
                'mercadolibre_id' => ! empty($validated['mercadolibre_id']) ? trim((string) $validated['mercadolibre_id']) : null,
                'mercadolibre_permalink' => ! empty($validated['mercadolibre_permalink']) ? trim((string) $validated['mercadolibre_permalink']) : null,
                'mercadolibre_category_id' => ! empty($validated['mercadolibre_category_id']) ? strtoupper(trim((string) $validated['mercadolibre_category_id'])) : null,
                'mercadolibre_listing_type' => ! empty($validated['mercadolibre_listing_type']) ? trim((string) $validated['mercadolibre_listing_type']) : null,
                'mercadolibre_publish_attributes' => $this->normalizePublishAttributes($validated['mercadolibre_publish_attributes'] ?? null),
                'part_number' => ! empty($validated['part_number']) ? trim((string) $validated['part_number']) : null,
                'oem_number' => ! empty($validated['oem_number']) ? trim((string) $validated['oem_number']) : null,
                'title' => trim((string) $validated['title']),
                'slug' => $slug,
                'category' => (string) $validated['category'],
                'vehicle_brand' => trim((string) $validated['vehicle_brand']),
                'vehicle_model' => trim((string) $validated['vehicle_model']),
                'year_start' => (int) $validated['year_start'],
                'year_end' => (int) $validated['year_end'],
                'side' => ! empty($validated['side']) ? trim((string) $validated['side']) : null,
                'position' => ! empty($validated['position']) ? trim((string) $validated['position']) : null,
                'condition' => (string) $validated['condition'],
                'price' => 0,
                'mercadolibre_price' => isset($validated['mercadolibre_price']) && $validated['mercadolibre_price'] !== '' ? round((float) $validated['mercadolibre_price'], 2) : null,
                'stock' => 0,
                'description' => $validated['description'] ?? null,
                'weight_kg' => isset($validated['weight_kg']) && $validated['weight_kg'] !== '' ? round((float) $validated['weight_kg'], 3) : null,
                'height_cm' => $validated['height_cm'] ?? null,
                'width_cm' => $validated['width_cm'] ?? null,
                'length_cm' => $validated['length_cm'] ?? null,
                'status' => (string) $validated['status'],
                'is_featured' => (bool) ($validated['is_featured'] ?? false),
            ]);

            // Única fuente de verdad para precio y existencia
            $this->priceService->setPrice($product, (float) $validated['price']);
            $this->stockService->setStock($product, (int) $validated['stock']);

            $this->syncProductPhotos(
                $product,
                $validated['photo_urls'] ?? [],
                $uploadedPhotos
            );

            $publishPaused = filter_var($validated['publish_to_ml_paused'] ?? false, FILTER_VALIDATE_BOOL);
            $this->dispatchOutboundMercadoLibreSync($product, isCreate: true, publishPaused: $publishPaused);

            app(CatalogService::class)->clearFilterOptionsCache();

            return $product->fresh(['photos']);
        });
    }

    /**
     * Actualiza un artículo existente delegando el precio a PriceService y la existencia a StockService.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<int, UploadedFile>  $uploadedPhotos
     */
    public function updateProduct(Product $product, array $validated, array $uploadedPhotos = []): Product
    {
        return DB::transaction(function () use ($product, $validated, $uploadedPhotos) {
            $slug = $this->generateUniqueSlug(
                $validated['slug'] ?? $product->slug,
                (string) $validated['title'],
                (string) $validated['sku'],
                $product->id
            );

            $dimensionsChanged = $this->dimensionsModified($product, $validated);
            $dimensionsLocked = array_key_exists('dimensions_locked', $validated)
                ? ((bool) $validated['dimensions_locked'] || $dimensionsChanged)
                : ($product->dimensions_locked || $dimensionsChanged);
            $hasValidDimensions = ! empty($validated['weight_kg']) && (float) $validated['weight_kg'] > 0
                && ! empty($validated['height_cm']) && (float) $validated['height_cm'] > 0
                && ! empty($validated['width_cm']) && (float) $validated['width_cm'] > 0
                && ! empty($validated['length_cm']) && (float) $validated['length_cm'] > 0;

            $alreadyLinkedToMl = ! empty($product->mercadolibre_id);

            $product->update([
                'sku' => strtoupper(trim((string) $validated['sku'])),
                'mercadolibre_id' => $alreadyLinkedToMl
                    ? $product->mercadolibre_id
                    : (! empty($validated['mercadolibre_id']) ? trim((string) $validated['mercadolibre_id']) : null),
                'mercadolibre_permalink' => $alreadyLinkedToMl
                    ? $product->mercadolibre_permalink
                    : (! empty($validated['mercadolibre_permalink']) ? trim((string) $validated['mercadolibre_permalink']) : null),
                'mercadolibre_category_id' => array_key_exists('mercadolibre_category_id', $validated)
                    ? (! empty($validated['mercadolibre_category_id']) ? strtoupper(trim((string) $validated['mercadolibre_category_id'])) : null)
                    : $product->mercadolibre_category_id,
                'mercadolibre_listing_type' => array_key_exists('mercadolibre_listing_type', $validated)
                    ? (! empty($validated['mercadolibre_listing_type']) ? trim((string) $validated['mercadolibre_listing_type']) : null)
                    : $product->mercadolibre_listing_type,
                'mercadolibre_publish_attributes' => array_key_exists('mercadolibre_publish_attributes', $validated)
                    ? $this->normalizePublishAttributes($validated['mercadolibre_publish_attributes'])
                    : $product->mercadolibre_publish_attributes,
                'part_number' => ! empty($validated['part_number']) ? trim((string) $validated['part_number']) : null,
                'oem_number' => ! empty($validated['oem_number']) ? trim((string) $validated['oem_number']) : null,
                'title' => trim((string) $validated['title']),
                'slug' => $slug,
                'category' => (string) $validated['category'],
                'vehicle_brand' => trim((string) $validated['vehicle_brand']),
                'vehicle_model' => trim((string) $validated['vehicle_model']),
                'year_start' => (int) $validated['year_start'],
                'year_end' => (int) $validated['year_end'],
                'side' => ! empty($validated['side']) ? trim((string) $validated['side']) : null,
                'position' => ! empty($validated['position']) ? trim((string) $validated['position']) : null,
                'condition' => (string) $validated['condition'],
                'mercadolibre_price' => array_key_exists('mercadolibre_price', $validated)
                    ? ($validated['mercadolibre_price'] !== null && $validated['mercadolibre_price'] !== '' ? round((float) $validated['mercadolibre_price'], 2) : null)
                    : $product->mercadolibre_price,
                'description' => $validated['description'] ?? null,
                'weight_kg' => isset($validated['weight_kg']) && $validated['weight_kg'] !== '' ? round((float) $validated['weight_kg'], 3) : null,
                'height_cm' => $validated['height_cm'] ?? null,
                'width_cm' => $validated['width_cm'] ?? null,
                'length_cm' => $validated['length_cm'] ?? null,
                'dimensions_locked' => $dimensionsLocked,
                'dimensions_source_incomplete' => ($dimensionsLocked && $hasValidDimensions) ? false : (bool) $product->dimensions_source_incomplete,
                'status' => (string) $validated['status'],
                'is_featured' => (bool) ($validated['is_featured'] ?? false),
            ]);

            // Única fuente de verdad para precio y existencia
            $this->priceService->setPrice($product, (float) $validated['price']);
            $this->stockService->setStock($product, (int) $validated['stock']);

            if (array_key_exists('photo_urls', $validated) || ! empty($uploadedPhotos)) {
                $this->syncProductPhotos(
                    $product,
                    $validated['photo_urls'] ?? [],
                    $uploadedPhotos
                );
            }

            $publishPaused = filter_var($validated['publish_to_ml_paused'] ?? false, FILTER_VALIDATE_BOOL);
            $this->dispatchOutboundMercadoLibreSync($product, isCreate: false, publishPaused: $publishPaused);

            app(CatalogService::class)->clearFilterOptionsCache();

            return $product->fresh(['photos']);
        });
    }

    /**
     * Elimina un artículo y sus fotografías asociadas.
     */
    public function deleteProduct(Product $product): void
    {
        DB::transaction(function () use ($product) {
            $product->photos()->delete();
            $product->delete();
        });

        app(CatalogService::class)->clearFilterOptionsCache();
    }

    /**
     * Desvincula un artículo de su publicación en Mercado Libre conservando los datos web locales.
     */
    public function unlinkMercadoLibre(Product $product): void
    {
        $oldMlId = $product->mercadolibre_id;

        $product->update([
            'mercadolibre_id' => null,
            'mercadolibre_permalink' => null,
            'mercadolibre_sync_status' => 'unlinked',
            'mercadolibre_sync_error' => null,
            'mercadolibre_pushed_at' => null,
        ]);

        app(MercadoLibreSyncEventService::class)->record(
            $product->id,
            $oldMlId,
            MercadoLibreSyncEventService::DIRECTION_WEB_TO_ML,
            'manual',
            'unlinked',
            "Artículo desvinculado manualmente de {$oldMlId}; quedó independiente en la web."
        );
    }

    /**
     * Finaliza una publicación en Mercado Libre (`closed`) y archiva el producto en web (`draft`, stock 0)
     * preservando su historial en la tienda.
     *
     * @return array{status: string, message: string}
     */
    public function closeMercadoLibre(Product $product, MercadoLibreProductPushService $pushService): array
    {
        $result = $pushService->closeListing($product);
        app(CatalogService::class)->clearFilterOptionsCache();

        return $result;
    }

    /**
     * Valida que una URL o ruta relativa de fotografía sea segura (solo https:// o storage/products/ / imagenes/).
     */
    public static function isAllowedPhotoPath(string $path): bool
    {
        $clean = trim($path);
        if ($clean === '') {
            return false;
        }

        if (
            str_contains($clean, "\0")
            || str_contains($clean, '\\')
            || str_contains($clean, '..')
            || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1
        ) {
            return false;
        }

        if (Str::startsWith(strtolower($clean), 'https://')) {
            return filter_var($clean, FILTER_VALIDATE_URL) !== false;
        }

        if (Str::startsWith($clean, '//')) {
            return false;
        }

        $normalized = ltrim($clean, '/');

        return preg_match('#^(storage/products|imagenes)/[A-Za-z0-9._/() -]+$#', $normalized) === 1;
    }

    /**
     * Sincroniza las fotografías del artículo (tanto URLs/rutas como archivos subidos).
     *
     * @param  array<int, string|null>  $photoUrls
     * @param  array<int, UploadedFile>  $uploadedPhotos
     */
    private function syncProductPhotos(Product $product, array $photoUrls, array $uploadedPhotos): void
    {
        $cleanPaths = collect($photoUrls)
            ->map(fn ($url) => trim((string) $url))
            ->filter(fn (string $url) => $url !== '' && self::isAllowedPhotoPath($url))
            ->map(fn (string $url) => Str::startsWith(strtolower($url), 'https://') ? $url : ltrim($url, '/'))
            ->values()
            ->all();

        foreach ($uploadedPhotos as $file) {
            if ($file instanceof UploadedFile && $file->isValid()) {
                $stored = $file->store('products', 'public');
                if ($stored) {
                    $cleanPaths[] = 'storage/' . ltrim($stored, '/');
                }
            }
        }

        if (empty($cleanPaths)) {
            $cleanPaths = [$this->defaultPlaceholderForCategory($product->category)];
        }

        $existingPictureIds = $product->photos()
            ->whereNotNull('mercadolibre_picture_id')
            ->pluck('mercadolibre_picture_id', 'path')
            ->all();

        $product->photos()->delete();

        foreach (array_values($cleanPaths) as $index => $path) {
            ProductPhoto::query()->create([
                'product_id' => $product->id,
                'path' => $path,
                'mercadolibre_picture_id' => $existingPictureIds[$path] ?? null,
                'alt_text' => "{$product->title} - Imagen " . ($index + 1),
                'sort_order' => $index + 1,
            ]);
        }
    }

    private function generateUniqueSlug(?string $customSlug, string $title, string $sku, ?int $ignoreId = null): string
    {
        $base = trim((string) $customSlug) !== ''
            ? Str::slug((string) $customSlug)
            : Str::slug($title . '-' . $sku);

        if ($base === '') {
            $base = 'refaccion-' . strtolower(Str::random(6));
        }

        $slug = $base;
        $counter = 2;

        while (
            Product::query()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        return $slug;
    }

    private function defaultPlaceholderForCategory(string $category): string
    {
        $categories = config('catalog.categories', []);
        $aliases = config('catalog.category_aliases', []);
        $canonical = $aliases[$category] ?? $category;

        if (isset($categories[$canonical]['placeholder'])) {
            return (string) $categories[$canonical]['placeholder'];
        }

        return 'imagenes/placeholders/colision.svg';
    }

    /**
     * Determina si el usuario modificó peso o alguna dimensión en el formulario.
     *
     * @param  array<string, mixed>  $validated
     */
    private function dimensionsModified(Product $product, array $validated): bool
    {
        $precisions = [
            'weight_kg' => 3,
            'height_cm' => 2,
            'width_cm' => 2,
            'length_cm' => 2,
        ];

        foreach ($precisions as $field => $precision) {
            $incoming = isset($validated[$field]) && $validated[$field] !== '' ? round((float) $validated[$field], $precision) : null;
            $current = $product->{$field} !== null ? round((float) $product->{$field}, $precision) : null;

            if ($incoming !== $current) {
                return true;
            }
        }

        return false;
    }

    /**
     * Limpia el mapa de atributos extras de categoría ML eliminando valores vacíos.
     *
     * @return array<string, string>|null
     */
    private function normalizePublishAttributes(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $clean = [];
        foreach ($raw as $key => $val) {
            $attrId = strtoupper(trim((string) $key));
            $attrVal = trim((string) $val);
            if ($attrId !== '' && $attrVal !== '') {
                $clean[$attrId] = $attrVal;
            }
        }

        return $clean === [] ? null : $clean;
    }

    private function dispatchOutboundMercadoLibreSync(Product $product, bool $isCreate, bool $publishPaused): void
    {
        $productId = $product->id;

        if (! empty($product->mercadolibre_id)) {
            if ($isCreate || $product->mercadolibre_sync_status === 'closed') {
                return;
            }

            $product->update(['mercadolibre_sync_status' => 'pending']);
            DB::afterCommit(static fn () => SyncProductToMercadoLibreJob::dispatch(
                $productId,
                MercadoLibreProductPushService::MODE_FULL
            )->delay(now()->addSeconds(15)));

            return;
        }

        if (! $publishPaused && $product->mercadolibre_sync_status === 'unlinked') {
            return;
        }

        $autoPublish = app(CompanySettingService::class)->getMercadoLibrePublishConfig()['auto_publish_new_products'];
        $shouldPublish = $publishPaused || ($autoPublish && $product->status === 'published');

        if (! $shouldPublish) {
            return;
        }

        $pauseAfterCreate = $publishPaused || $product->status !== 'published';
        $product->update([
            'mercadolibre_sync_status' => 'pending',
            'mercadolibre_sync_error' => null,
        ]);

        DB::afterCommit(static fn () => SyncProductToMercadoLibreJob::dispatch(
            $productId,
            MercadoLibreProductPushService::MODE_PUBLISH,
            $pauseAfterCreate
        )->delay(now()->addSeconds(5)));
    }
}
