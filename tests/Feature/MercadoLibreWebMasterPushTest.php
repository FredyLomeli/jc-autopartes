<?php

namespace Tests\Feature;

use App\Exceptions\MercadoLibreRateLimitException;
use App\Jobs\SyncProductToMercadoLibreJob;
use App\Models\MarketplaceToken;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\User;
use App\Services\AdminProductService;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreProductPushService;
use App\Services\PriceService;
use App\Services\ProductDimensionsAuditService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MercadoLibreWebMasterPushTest extends TestCase
{
    use RefreshDatabase;

    private function connectMeli(): void
    {
        MarketplaceToken::query()->create([
            'marketplace' => 'mercadolibre',
            'user_id' => '99887766',
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'token_type' => 'Bearer',
            'expires_at' => now()->addHours(6),
        ]);
    }

    public function test_price_service_calculates_ml_price_from_web_with_editable_commission(): void
    {
        $priceService = app(PriceService::class);

        // Con 10% por defecto: ($900 * 1.16) / 0.90 = $1,160.00 MXN
        $this->assertEquals(1160.00, $priceService->calculateMercadoLibrePriceFromWeb(900.00));

        // Editar comisión desde Ajustes a 20%: ($900 * 1.16) / 0.80 = $1,305.00 MXN
        $admin = User::factory()->create();
        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'settings' => [
                'ml_web_discount_percentage' => '10',
                'ml_commission_percentage' => '20',
            ],
        ])->assertRedirect();

        $this->assertEquals(20.0, $priceService->getMercadoLibreCommissionPercentage());
        $this->assertEquals(1305.00, $priceService->calculateMercadoLibrePriceFromWeb(900.00));
    }

    public function test_dimensions_audit_update_queues_ml_dimensions_push_and_sends_package_attributes(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM101010',
            'title' => 'Motor Nissan NP300 2.5L 2020',
            'slug' => 'motor-nissan-np300-2020',
            'sku' => 'NINP20-MOT',
            'category' => 'Motores',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'NP300',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 35000.00,
            'stock' => 1,
            'weight_kg' => 1.00,
            'height_cm' => 10.00,
            'width_cm' => 10.00,
            'length_cm' => 10.00,
            'status' => 'published',
        ]);

        Queue::fake([SyncProductToMercadoLibreJob::class]);

        app(ProductDimensionsAuditService::class)->updateDimensions($product, [
            'weight_kg' => 145.5,
            'length_cm' => 95,
            'width_cm' => 75,
            'height_cm' => 88,
            'dimensions_locked' => true,
        ]);

        Queue::assertPushed(SyncProductToMercadoLibreJob::class, function (SyncProductToMercadoLibreJob $job) use ($product) {
            return $job->productId === $product->id
                && $job->mode === MercadoLibreProductPushService::MODE_DIMENSIONS;
        });

        Http::fake([
            'https://api.mercadolibre.com/items/MLM101010' => Http::sequence()
                ->push(['id' => 'MLM101010', 'status' => 'active', 'available_quantity' => 1], 200)
                ->push(['id' => 'MLM101010', 'status' => 'active'], 200),
        ]);

        $result = app(MercadoLibreProductPushService::class)->pushProduct(
            $product->fresh(),
            MercadoLibreProductPushService::MODE_DIMENSIONS
        );

        $this->assertSame('synced', $result['status']);
        $this->assertSame('synced', $product->fresh()->mercadolibre_sync_status);

        Http::assertSent(function ($request) {
            if ($request->method() !== 'PUT') {
                return false;
            }
            $attrs = collect($request['attributes'] ?? [])->keyBy('id');

            return ($attrs['SELLER_PACKAGE_WEIGHT']['value_name'] ?? null) === '145500 g'
                && ($attrs['SELLER_PACKAGE_HEIGHT']['value_name'] ?? null) === '88 cm'
                && ($attrs['SELLER_PACKAGE_WIDTH']['value_name'] ?? null) === '75 cm'
                && ($attrs['SELLER_PACKAGE_LENGTH']['value_name'] ?? null) === '95 cm';
        });
    }

    public function test_full_push_retries_without_title_if_ml_rejects_title_change_and_pushes_rest(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM202020',
            'title' => 'Faro Chevrolet Silverado 2021 Nuevo Título',
            'slug' => 'faro-silverado-2021',
            'sku' => 'CHSIL21-FARO',
            'part_number' => '84501920',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Chevrolet',
            'vehicle_model' => 'Silverado',
            'year_start' => 2021,
            'year_end' => 2023,
            'condition' => 'A',
            'price' => 900.00,
            'mercadolibre_price' => null,
            'stock' => 2,
            'weight_kg' => 3.2,
            'height_cm' => 28,
            'width_cm' => 32,
            'length_cm' => 45,
            'description' => 'Faro original revisado.',
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM202020/description' => Http::response(['plain_text' => 'Faro original revisado.'], 200),
            'https://api.mercadolibre.com/items/MLM202020' => Http::sequence()
                ->push([
                    'id' => 'MLM202020',
                    'title' => 'Faro Chevrolet Silverado 2021 Anterior',
                    'status' => 'active',
                    'available_quantity' => 1,
                    'sold_quantity' => 0,
                ], 200)
                ->push(['message' => 'Item title is not_modifiable'], 400)
                ->push(['id' => 'MLM202020', 'status' => 'active'], 200),
        ]);

        $admin = User::factory()->create();
        $this->actingAs($admin)
            ->post(route('admin.products.push-meli', $product))
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $product->fresh();
        $this->assertSame('partial', $fresh->mercadolibre_sync_status);
        $this->assertStringContainsString('título', (string) $fresh->mercadolibre_sync_error);

        Http::assertSent(function ($request) {
            return $request->method() === 'PUT'
                && ! str_contains($request->url(), '/description')
                && ! array_key_exists('title', $request->data())
                && (float) ($request['price'] ?? 0) === 1160.0
                && ($request['available_quantity'] ?? null) === 2;
        });
    }

    public function test_manual_push_enforces_cooldown_on_repeated_clicks(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM303030',
            'title' => 'Alternador Honda CR-V 2018',
            'slug' => 'alternador-honda-crv-2018-ml',
            'sku' => 'HOCR18-ALT',
            'category' => 'Eléctrico y Sensores',
            'vehicle_brand' => 'Honda',
            'vehicle_model' => 'CR-V',
            'year_start' => 2018,
            'year_end' => 2020,
            'condition' => 'A',
            'price' => 1000.00,
            'mercadolibre_price' => 1288.89,
            'stock' => 1,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM303030' => Http::response([
                'id' => 'MLM303030',
                'title' => 'Alternador Honda CR-V 2018',
                'status' => 'active',
                'price' => 1288.89,
                'available_quantity' => 1,
                'sold_quantity' => 0,
                'attributes' => [
                    ['id' => 'SELLER_SKU', 'value_name' => 'HOCR18-ALT'],
                ],
            ], 200),
        ]);

        $admin = User::factory()->create();

        // 1er clic: pasa y detecta que ya coincide con ML (0 PUT enviados)
        $this->actingAs($admin)
            ->post(route('admin.products.push-meli', $product))
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');

        // 2do clic inmediato (<20s): bloqueado por enfriamiento sin volver a llamar a ML
        $this->actingAs($admin)
            ->post(route('admin.products.push-meli', $product))
            ->assertRedirect()
            ->assertSessionHas('error');

        Http::assertSentCount(1);
    }

    public function test_double_dimensions_edit_consolidates_into_single_unique_delayed_job(): void
    {
        config(['queue.default' => 'database']);

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM404040',
            'title' => 'Radiador Ford Ranger 2019',
            'slug' => 'radiador-ford-ranger-2019',
            'sku' => 'FORAN19-RAD',
            'category' => 'Enfriamiento y Clima (A/C)',
            'vehicle_brand' => 'Ford',
            'vehicle_model' => 'Ranger',
            'year_start' => 2019,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => 2200.00,
            'stock' => 1,
            'weight_kg' => 2.0,
            'height_cm' => 20,
            'width_cm' => 20,
            'length_cm' => 20,
            'status' => 'published',
        ]);

        $auditService = app(ProductDimensionsAuditService::class);

        // Dos ediciones seguidas por corrección de captura en <1 minuto
        $auditService->updateDimensions($product, [
            'weight_kg' => 8.5,
            'length_cm' => 70,
            'width_cm' => 55,
            'height_cm' => 18,
        ]);
        $auditService->updateDimensions($product->fresh(), [
            'weight_kg' => 9.2,
            'length_cm' => 72,
            'width_cm' => 55,
            'height_cm' => 18,
        ]);

        $job = new SyncProductToMercadoLibreJob($product->id, MercadoLibreProductPushService::MODE_DIMENSIONS);
        $this->assertInstanceOf(ShouldBeUniqueUntilProcessing::class, $job);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertEquals(9.2, (float) $product->fresh()->weight_kg);
    }

    public function test_http_429_from_ml_throws_rate_limit_exception(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM505050',
            'title' => 'Calavera Toyota Hilux 2020',
            'slug' => 'calavera-hilux-2020',
            'sku' => 'TOHIL20-CAL',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Toyota',
            'vehicle_model' => 'Hilux',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 1500.00,
            'stock' => 1,
            'weight_kg' => 2.5,
            'height_cm' => 20,
            'width_cm' => 25,
            'length_cm' => 30,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM505050' => Http::sequence()
                ->push(['id' => 'MLM505050', 'status' => 'active', 'available_quantity' => 1], 200)
                ->push(['message' => 'Too many requests'], 429, ['Retry-After' => '45']),
        ]);

        $this->expectException(MercadoLibreRateLimitException::class);

        app(MercadoLibreProductPushService::class)->pushProduct(
            $product,
            MercadoLibreProductPushService::MODE_DIMENSIONS
        );
    }

    public function test_manual_batch_sync_blocks_when_background_job_sync_is_active(): void
    {
        $this->connectMeli();
        $admin = User::factory()->create();

        Cache::put(
            MercadoLibreCatalogSyncService::FULL_SYNC_ACTIVE_CACHE_KEY,
            ['source' => 'job', 'status' => 'active'],
            now()->addMinutes(10)
        );

        $this->actingAs($admin)
            ->postJson(route('admin.mercadolibre.sync-chunk'), ['fixture' => false, 'limit' => 50])
            ->assertStatus(409)
            ->assertJson([
                'success' => false,
                'error_type' => 'AUTO_SYNC_IN_PROGRESS',
            ]);

        Cache::forget(MercadoLibreCatalogSyncService::FULL_SYNC_ACTIVE_CACHE_KEY);

        $this->actingAs($admin)
            ->get(route('admin.settings.index'))
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page
                ->where('mercadolibreStatus.connected', true)
                ->where('mercadolibreSyncState.auto_sync_enabled', true)
            );
    }

    public function test_full_push_uploads_local_photos_and_reuses_existing_ml_picture_ids(): void
    {
        $this->connectMeli();
        Storage::fake('public');
        Queue::fake([SyncProductToMercadoLibreJob::class]);

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM606060',
            'title' => 'Espejo Lateral Mazda 3 2020',
            'slug' => 'espejo-mazda-3-2020',
            'sku' => 'MA320-ESP',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Mazda',
            'vehicle_model' => '3',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 1000.00,
            'mercadolibre_price' => 1288.89,
            'stock' => 1,
            'status' => 'published',
        ]);

        ProductPhoto::query()->create([
            'product_id' => $product->id,
            'path' => 'https://http2.mlstatic.com/D_111-O.jpg',
            'sort_order' => 1,
        ]);

        $uploadedFile = UploadedFile::fake()->image('espejo-nuevo.jpg', 800, 600);

        $updated = app(AdminProductService::class)->updateProduct($product, [
            'sku' => 'MA320-ESP',
            'mercadolibre_id' => 'MLM606060',
            'title' => 'Espejo Lateral Mazda 3 2020',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Mazda',
            'vehicle_model' => '3',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 1000.00,
            'mercadolibre_price' => 1288.89,
            'stock' => 1,
            'status' => 'published',
            'photo_urls' => ['https://http2.mlstatic.com/D_111-O.jpg'],
        ], [$uploadedFile]);

        $this->assertCount(2, $updated->photos);
        Queue::assertPushed(SyncProductToMercadoLibreJob::class);

        Http::fake([
            'https://api.mercadolibre.com/pictures/items/upload' => Http::response([
                'id' => '999-NEW-PIC',
                'variations' => [
                    ['secure_url' => 'https://http2.mlstatic.com/D_999-O.jpg'],
                ],
            ], 201),
            'https://api.mercadolibre.com/items/MLM606060' => Http::sequence()
                ->push([
                    'id' => 'MLM606060',
                    'title' => 'Espejo Lateral Mazda 3 2020',
                    'status' => 'active',
                    'price' => 1288.89,
                    'available_quantity' => 1,
                    'sold_quantity' => 0,
                    'attributes' => [
                        ['id' => 'SELLER_SKU', 'value_name' => 'MA320-ESP'],
                    ],
                    'pictures' => [
                        ['id' => '111-MLM', 'secure_url' => 'https://http2.mlstatic.com/D_111-O.jpg'],
                    ],
                ], 200)
                ->push(['id' => 'MLM606060', 'status' => 'active'], 200)
                ->push([
                    'id' => 'MLM606060',
                    'title' => 'Espejo Lateral Mazda 3 2020',
                    'status' => 'active',
                    'price' => 1288.89,
                    'available_quantity' => 1,
                    'sold_quantity' => 0,
                    'attributes' => [
                        ['id' => 'SELLER_SKU', 'value_name' => 'MA320-ESP'],
                    ],
                    'pictures' => [
                        ['id' => '111-MLM', 'secure_url' => 'https://http2.mlstatic.com/D_111-O.jpg'],
                        ['id' => '999-NEW-PIC', 'secure_url' => 'https://http2.mlstatic.com/D_999-O.jpg'],
                    ],
                ], 200),
        ]);

        $pushService = app(MercadoLibreProductPushService::class);
        $firstResult = $pushService->pushProduct($updated->fresh('photos'), MercadoLibreProductPushService::MODE_FULL);
        $this->assertSame('synced', $firstResult['status']);

        $persistedIds = $updated->fresh('photos')->photos->pluck('mercadolibre_picture_id')->all();
        $this->assertSame(['111-MLM', '999-NEW-PIC'], $persistedIds);

        Http::assertSent(function ($request) {
            if ($request->method() !== 'PUT') {
                return false;
            }

            return ($request['pictures'] ?? []) === [
                ['id' => '111-MLM'],
                ['id' => '999-NEW-PIC'],
            ];
        });

        // Segunda ejecución sin cambios en fotos ni campos: no vuelve a subir ni a enviar PUT
        $secondResult = $pushService->pushProduct($updated->fresh('photos'), MercadoLibreProductPushService::MODE_FULL);
        $this->assertSame('synced', $secondResult['status']);

        $uploadRequests = collect(Http::recorded())->filter(
            fn ($pair) => str_contains($pair[0]->url(), '/pictures/items/upload')
        );
        $this->assertCount(1, $uploadRequests);
    }

    public function test_full_push_sends_reordered_pictures_without_reuploading(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM707070',
            'title' => 'Fascia Delantera Kia Forte 2021',
            'slug' => 'fascia-kia-forte-2021',
            'sku' => 'KIFOR21-FAS',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Kia',
            'vehicle_model' => 'Forte',
            'year_start' => 2021,
            'year_end' => 2023,
            'condition' => 'A',
            'price' => 1000.00,
            'mercadolibre_price' => 1288.89,
            'stock' => 1,
            'status' => 'published',
        ]);

        ProductPhoto::query()->create([
            'product_id' => $product->id,
            'path' => 'storage/products/foto-a.jpg',
            'mercadolibre_picture_id' => 'PIC-A',
            'sort_order' => 1,
        ]);
        ProductPhoto::query()->create([
            'product_id' => $product->id,
            'path' => 'storage/products/foto-b.jpg',
            'mercadolibre_picture_id' => 'PIC-B',
            'sort_order' => 2,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM707070' => Http::sequence()
                ->push([
                    'id' => 'MLM707070',
                    'title' => 'Fascia Delantera Kia Forte 2021',
                    'status' => 'active',
                    'price' => 1288.89,
                    'available_quantity' => 1,
                    'sold_quantity' => 0,
                    'attributes' => [
                        ['id' => 'SELLER_SKU', 'value_name' => 'KIFOR21-FAS'],
                    ],
                    'pictures' => [
                        ['id' => 'PIC-B', 'secure_url' => 'https://http2.mlstatic.com/D_B.jpg'],
                        ['id' => 'PIC-A', 'secure_url' => 'https://http2.mlstatic.com/D_A.jpg'],
                    ],
                ], 200)
                ->push(['id' => 'MLM707070', 'status' => 'active'], 200),
        ]);

        $result = app(MercadoLibreProductPushService::class)->pushProduct(
            $product->fresh('photos'),
            MercadoLibreProductPushService::MODE_FULL
        );

        $this->assertSame('synced', $result['status']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/pictures/items/upload'));
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && ($request['pictures'] ?? []) === [
            ['id' => 'PIC-A'],
            ['id' => 'PIC-B'],
        ]);
    }

    public function test_full_push_falls_back_cleanly_if_ml_rejects_pictures_update(): void
    {
        $this->connectMeli();
        Storage::fake('public');

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM808080',
            'title' => 'Bomba Gasolina Nissan Versa 2020',
            'slug' => 'bomba-versa-2020',
            'sku' => 'NIVER20-BOM',
            'category' => 'Partes de Motor e Inyección',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 900.00,
            'mercadolibre_price' => 1160.00,
            'stock' => 2,
            'status' => 'published',
        ]);

        $storedPath = UploadedFile::fake()->image('bomba.jpg', 600, 600)->store('products', 'public');
        ProductPhoto::query()->create([
            'product_id' => $product->id,
            'path' => 'storage/' . $storedPath,
            'sort_order' => 1,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/pictures/items/upload' => Http::response(['id' => 'PIC-LOCAL-1'], 201),
            'https://api.mercadolibre.com/items/MLM808080' => Http::sequence()
                ->push([
                    'id' => 'MLM808080',
                    'title' => 'Bomba Gasolina Nissan Versa 2020',
                    'status' => 'active',
                    'price' => 1000.00,
                    'available_quantity' => 2,
                    'sold_quantity' => 1,
                    'attributes' => [
                        ['id' => 'SELLER_SKU', 'value_name' => 'NIVER20-BOM'],
                    ],
                    'pictures' => [],
                ], 200)
                ->push(['message' => 'Item pictures are not modifiable'], 400)
                ->push(['id' => 'MLM808080', 'status' => 'active'], 200),
        ]);

        $result = app(MercadoLibreProductPushService::class)->pushProduct(
            $product->fresh('photos'),
            MercadoLibreProductPushService::MODE_FULL
        );

        $this->assertSame('partial', $result['status']);
        $this->assertStringContainsString('fotografías', $result['message']);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && ! array_key_exists('pictures', $request->data())
            && (float) ($request['price'] ?? 0) === 1160.0);
    }

    public function test_cannot_delete_product_linked_to_mercadolibre_until_unlinked(): void
    {
        $admin = User::factory()->create();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM123456',
            'mercadolibre_permalink' => 'https://articulo.mercadolibre.com.mx/MLM-123456-test.html',
            'title' => 'Cofre Nissan Sentra 2020',
            'slug' => 'cofre-sentra-2020',
            'sku' => 'NISEN20-COF',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Sentra',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 4500.00,
            'stock' => 1,
            'status' => 'published',
        ]);

        // Bloqueado mientras conserve mercadolibre_id
        $this->actingAs($admin)
            ->delete(route('admin.products.destroy', $product))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('products', ['id' => $product->id]);

        // Desvincular de ML
        $this->actingAs($admin)
            ->post(route('admin.products.unlink-meli', $product))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNull($product->fresh()->mercadolibre_id);

        // Ahora sí permite eliminar del catálogo web
        $this->actingAs($admin)
            ->delete(route('admin.products.destroy', $product))
            ->assertRedirect(route('admin.products.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_full_push_falls_back_to_paused_status_if_ml_rejects_zero_quantity_on_pause(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM999111',
            'title' => 'Alternador Toyota Corolla 2019',
            'slug' => 'alternador-corolla-2019',
            'sku' => 'TOCOR19-ALT',
            'category' => 'Eléctrico y Sensores',
            'vehicle_brand' => 'Toyota',
            'vehicle_model' => 'Corolla',
            'year_start' => 2019,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => 1500.00,
            'mercadolibre_price' => 1933.33,
            'stock' => 0,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM999111' => Http::sequence()
                ->push([
                    'id' => 'MLM999111',
                    'title' => 'Alternador Toyota Corolla 2019',
                    'status' => 'active',
                    'price' => 1933.33,
                    'available_quantity' => 1,
                    'sold_quantity' => 0,
                    'attributes' => [
                        ['id' => 'SELLER_SKU', 'value_name' => 'TOCOR19-ALT'],
                    ],
                ], 200)
                ->push(['message' => 'available_quantity must be >= 1'], 400)
                ->push(['id' => 'MLM999111', 'status' => 'paused'], 200),
        ]);

        $result = app(MercadoLibreProductPushService::class)->pushProduct(
            $product,
            MercadoLibreProductPushService::MODE_FULL
        );

        $this->assertSame('partial', $result['status']);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && ! array_key_exists('available_quantity', $request->data())
            && ($request['status'] ?? null) === 'paused');
    }

    public function test_update_preserves_existing_mercadolibre_link_and_allows_linking_when_empty(): void
    {
        $admin = User::factory()->create();

        // 1. Artículo ya vinculado: PUT no puede sobrescribir ni borrar mercadolibre_id ni permalink
        $linked = Product::query()->create([
            'mercadolibre_id' => 'MLM111222333',
            'mercadolibre_permalink' => 'https://articulo.mercadolibre.com.mx/MLM-111222333-original.html',
            'title' => 'Salpicadera Honda Civic 2020',
            'slug' => 'salpicadera-civic-2020',
            'sku' => 'HOCIV20-SAL',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Honda',
            'vehicle_model' => 'Civic',
            'year_start' => 2020,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => 1900.00,
            'stock' => 1,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.products.update', $linked), [
                'sku' => 'HOCIV20-SAL',
                'mercadolibre_id' => 'MLM999999999',
                'mercadolibre_permalink' => 'https://articulo.mercadolibre.com.mx/MLM-999999999-otro.html',
                'title' => 'Salpicadera Honda Civic 2020',
                'category' => 'Carrocería y Colisión',
                'vehicle_brand' => 'Honda',
                'vehicle_model' => 'Civic',
                'year_start' => 2020,
                'year_end' => 2021,
                'condition' => 'A',
                'price' => 1900.00,
                'stock' => 1,
                'status' => 'draft',
            ])
            ->assertRedirect(route('admin.products.index'));

        $this->assertSame('MLM111222333', $linked->fresh()->mercadolibre_id);
        $this->assertSame('https://articulo.mercadolibre.com.mx/MLM-111222333-original.html', $linked->fresh()->mercadolibre_permalink);

        // 2. Artículo sin vínculo previo: sí permite vincular manualmente por única vez
        $unlinked = Product::query()->create([
            'title' => 'Espejo Kia Rio 2021',
            'slug' => 'espejo-kia-rio-2021',
            'sku' => 'KIRIO21-ESP',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Kia',
            'vehicle_model' => 'Rio',
            'year_start' => 2021,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 1200.00,
            'stock' => 1,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.products.update', $unlinked), [
                'sku' => 'KIRIO21-ESP',
                'mercadolibre_id' => 'MLM444555666',
                'mercadolibre_permalink' => 'https://articulo.mercadolibre.com.mx/MLM-444555666-espejo.html',
                'title' => 'Espejo Kia Rio 2021',
                'category' => 'Carrocería y Colisión',
                'vehicle_brand' => 'Kia',
                'vehicle_model' => 'Rio',
                'year_start' => 2021,
                'year_end' => 2022,
                'condition' => 'A',
                'price' => 1200.00,
                'stock' => 1,
                'status' => 'draft',
            ])
            ->assertRedirect(route('admin.products.index'));

        $this->assertSame('MLM444555666', $unlinked->fresh()->mercadolibre_id);
        $this->assertSame('https://articulo.mercadolibre.com.mx/MLM-444555666-espejo.html', $unlinked->fresh()->mercadolibre_permalink);
    }

    public function test_unlinked_published_product_does_not_auto_republish_on_save(): void
    {
        $this->connectMeli();
        Http::fake();
        $admin = User::factory()->create();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM777888999',
            'title' => 'Faro Chevrolet Chevy 2001',
            'slug' => 'faro-chevy-2001-unlink',
            'sku' => 'CHCHEVY-01-UNL',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Chevrolet',
            'vehicle_model' => 'Chevy',
            'year_start' => 2001,
            'year_end' => 2003,
            'condition' => 'A',
            'price' => 1500.00,
            'stock' => 1,
            'status' => 'published',
            'mercadolibre_category_id' => 'MLM158318',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.products.unlink-meli', $product))
            ->assertRedirect();

        $this->assertNull($product->fresh()->mercadolibre_id);
        $this->assertSame('unlinked', $product->fresh()->mercadolibre_sync_status);

        // Guardar después como publicado no debe volver a crear/publicar en ML
        $this->actingAs($admin)
            ->put(route('admin.products.update', $product), [
                'sku' => 'CHCHEVY-01-UNL',
                'title' => 'Faro Chevrolet Chevy 2001 Editado',
                'category' => 'Iluminación',
                'vehicle_brand' => 'Chevrolet',
                'vehicle_model' => 'Chevy',
                'year_start' => 2001,
                'year_end' => 2003,
                'condition' => 'A',
                'price' => 1600.00,
                'stock' => 1,
                'status' => 'published',
                'photo_urls' => ['https://example.com/faro.jpg'],
            ])
            ->assertRedirect(route('admin.products.index'));

        $this->assertNull($product->fresh()->mercadolibre_id);
        $this->assertSame('unlinked', $product->fresh()->mercadolibre_sync_status);
        Http::assertNothingSent();
    }

    public function test_close_in_mercadolibre_archives_product_and_blocks_subsequent_auto_push(): void
    {
        $this->connectMeli();
        $admin = User::factory()->create();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM555666777',
            'mercadolibre_permalink' => 'https://articulo.mercadolibre.com.mx/MLM-555666777-faro.html',
            'title' => 'Faro Ford Focus 2016',
            'slug' => 'faro-focus-2016-close',
            'sku' => 'FOFOC16-FAR',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Ford',
            'vehicle_model' => 'Focus',
            'year_start' => 2016,
            'year_end' => 2018,
            'condition' => 'A',
            'price' => 2100.00,
            'stock' => 2,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM555666777' => Http::sequence()
                ->push(['id' => 'MLM555666777', 'status' => 'active'], 200)
                ->push(['id' => 'MLM555666777', 'status' => 'closed'], 200),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.products.close-meli', $product))
            ->assertRedirect()
            ->assertSessionHas('success');

        $product->refresh();
        $this->assertSame('draft', $product->status);
        $this->assertSame(0, $product->stock);
        $this->assertSame('closed', $product->mercadolibre_sync_status);
        $this->assertSame('MLM555666777', $product->mercadolibre_id);

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/items/MLM555666777')
            && ($request['status'] ?? null) === 'closed');

        // Editar el registro archivado localmente no debe intentar empujar cambios a ML
        Http::fake();
        $this->actingAs($admin)
            ->put(route('admin.products.update', $product), [
                'sku' => 'FOFOC16-FAR',
                'title' => 'Faro Ford Focus 2016 (Historial)',
                'category' => 'Iluminación',
                'vehicle_brand' => 'Ford',
                'vehicle_model' => 'Focus',
                'year_start' => 2016,
                'year_end' => 2018,
                'condition' => 'A',
                'price' => 2100.00,
                'stock' => 0,
                'status' => 'draft',
                'photo_urls' => ['https://example.com/faro.jpg'],
            ])
            ->assertRedirect(route('admin.products.index'));

        Http::assertNothingSent();
    }

    public function test_publish_new_product_autofills_fixed_single_value_and_retries_with_empty_gtin_reason(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'title' => 'Faro Derecho Nissan Sentra 2019',
            'slug' => 'faro-sentra-2019-gtin',
            'sku' => 'NISEN19-FAR',
            'part_number' => '26010-3YU0A',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Sentra',
            'year_start' => 2019,
            'year_end' => 2019,
            'condition' => 'A',
            'price' => 2400.00,
            'stock' => 1,
            'status' => 'published',
            'mercadolibre_category_id' => 'MLM158318',
        ]);

        $product->photos()->create([
            'path' => 'https://example.com/faro-sentra.jpg',
            'alt_text' => 'Faro',
            'sort_order' => 1,
        ]);

        Http::fake([
            'https://api.mercadolibre.com/users/me' => Http::response(['id' => 99887766, 'tags' => ['user_product_seller']], 200),
            'https://api.mercadolibre.com/categories/MLM158318/attributes' => Http::response([
                [
                    'id' => 'VEHICLE_TYPE',
                    'name' => 'Tipo de vehículo',
                    'tags' => ['required' => true, 'fixed' => true],
                    'value_type' => 'list',
                    'values' => [['id' => '11377043', 'name' => 'Carro/Camioneta']],
                ],
            ], 200),
            'https://api.mercadolibre.com/items' => Http::sequence()
                ->push(['message' => 'Validation error', 'cause' => [['type' => 'error', 'message' => 'The attribute EMPTY_GTIN_REASON is required']]], 400)
                ->push(['id' => 'MLM90909090', 'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-90909090'], 201),
            'https://api.mercadolibre.com/items/MLM90909090/description' => Http::response(['plain_text' => 'ok'], 201),
        ]);

        $result = app(MercadoLibreProductPushService::class)->publishNewProduct($product->fresh('photos'));

        $this->assertSame('synced', $result['status']);
        $this->assertSame('MLM90909090', $product->fresh()->mercadolibre_id);

        Http::assertSent(function ($request) {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/items')) {
                return false;
            }
            $attrs = collect($request['attributes'] ?? [])->keyBy('id');

            return ($attrs['VEHICLE_TYPE']['value_name'] ?? null) === 'Carro/Camioneta'
                && ($attrs['EMPTY_GTIN_REASON']['value_name'] ?? null) === 'El producto no tiene código registrado';
        });

        $this->assertDatabaseHas('mercadolibre_sync_events', [
            'product_id' => $product->id,
            'mercadolibre_id' => 'MLM90909090',
            'direction' => 'web_to_ml',
            'event' => 'created',
        ]);

        $admin = User::factory()->create();
        $this->actingAs($admin)
            ->get(route('admin.products.edit', $product))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Products/Form')
                ->has('product.ml_sync_events', 1)
                ->where('product.ml_sync_events.0.event', 'created')
                ->where('product.ml_sync_events.0.direction_label', 'Web → ML')
            );
    }

    public function test_sync_events_prune_old_removes_entries_older_than_ninety_days(): void
    {
        $product = Product::query()->create([
            'title' => 'Pieza Bitácora Retención',
            'slug' => 'pieza-bitacora-retencion',
            'sku' => 'BIT-90D',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 500,
            'stock' => 1,
            'status' => 'draft',
        ]);

        \App\Models\MercadoLibreSyncEvent::query()->create([
            'product_id' => $product->id,
            'mercadolibre_id' => 'MLM111',
            'direction' => 'ml_to_web',
            'trigger' => 'webhook',
            'event' => 'updated',
            'summary' => 'Evento viejo (>90d)',
            'created_at' => now()->subDays(95),
        ]);

        \App\Models\MercadoLibreSyncEvent::query()->create([
            'product_id' => $product->id,
            'mercadolibre_id' => 'MLM111',
            'direction' => 'web_to_ml',
            'trigger' => 'manual',
            'event' => 'updated',
            'summary' => 'Evento reciente',
            'created_at' => now()->subDays(2),
        ]);

        $deleted = app(\App\Services\MercadoLibre\MercadoLibreSyncEventService::class)->pruneOld(90);

        $this->assertSame(1, $deleted);
        $this->assertDatabaseCount('mercadolibre_sync_events', 1);
        $this->assertDatabaseHas('mercadolibre_sync_events', ['summary' => 'Evento reciente']);
    }

    public function test_push_product_marks_closed_remote_listing_as_closed_not_error(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM7770001',
            'title' => 'Faro Finalizado Remoto',
            'slug' => 'faro-finalizado-remoto',
            'sku' => 'FAR-CLOSED-1',
            'category' => 'Iluminación',
            'vehicle_brand' => 'BMW',
            'vehicle_model' => 'Serie 3',
            'year_start' => 2021,
            'year_end' => 2024,
            'condition' => 'A',
            'price' => 5000.00,
            'stock' => 1,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM7770001' => Http::response([
                'id' => 'MLM7770001',
                'status' => 'closed',
                'available_quantity' => 0,
            ], 200),
        ]);

        $result = app(MercadoLibreProductPushService::class)->pushProduct(
            $product,
            MercadoLibreProductPushService::MODE_FULL
        );

        $this->assertSame('closed', $result['status']);
        $this->assertSame('closed', $product->fresh()->mercadolibre_sync_status);
    }

    public function test_push_product_skips_auto_generated_fallback_description_and_pushes_custom_description_alone(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM7770002',
            'title' => 'Salpicadera Cruze Izquierda',
            'slug' => 'salpicadera-cruze-izq',
            'sku' => 'CRU-SALP-1',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Chevrolet',
            'vehicle_model' => 'Cruze',
            'year_start' => 2011,
            'year_end' => 2016,
            'condition' => 'A',
            'price' => 619.91,
            'mercadolibre_price' => 799.00,
            'stock' => 1,
            'description' => 'Salpicadera Cruze Izquierda compatible con Chevrolet Cruze (2011–2016). Garantía oficial de JC Autopartes.',
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM7770002/description' => Http::response(['plain_text' => 'ok'], 200),
            'https://api.mercadolibre.com/items/MLM7770002' => Http::response([
                'id' => 'MLM7770002',
                'title' => 'Salpicadera Cruze Izquierda',
                'status' => 'active',
                'price' => 799.00,
                'available_quantity' => 1,
                'sold_quantity' => 0,
                'attributes' => [
                    ['id' => 'SELLER_SKU', 'value_name' => 'CRU-SALP-1'],
                ],
                'pictures' => [],
            ], 200),
        ]);

        $pushService = app(MercadoLibreProductPushService::class);

        // Con la frase genérica autogenerada no debe sobrescribir la descripción en ML
        $resFallback = $pushService->pushProduct($product, MercadoLibreProductPushService::MODE_FULL);
        $this->assertSame('synced', $resFallback['status']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/description'));

        // Con una descripción real, aunque no cambien precio/stock/fotos, sí debe enviarla a ML
        $product->update(['description' => 'Salpicadera original usada con pintura intacta y soportes completos.']);
        $resCustom = $pushService->pushProduct($product->fresh(), MercadoLibreProductPushService::MODE_FULL);
        $this->assertSame('synced', $resCustom['status']);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request->url() === 'https://api.mercadolibre.com/items/MLM7770002/description'
            && ($request['plain_text'] ?? null) === 'Salpicadera original usada con pintura intacta y soportes completos.');
    }

    public function test_dimensions_push_rounds_decimal_centimeters_up_to_integers(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM3029957971',
            'title' => 'Pieza Con Medidas Decimales',
            'slug' => 'pieza-medidas-decimales',
            'sku' => 'VOJET19-DEC',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Volkswagen',
            'vehicle_model' => 'Jetta',
            'year_start' => 2019,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 1200.00,
            'stock' => 1,
            'weight_kg' => 1.5,
            'length_cm' => 15.2,
            'width_cm' => 19.9,
            'height_cm' => 25.0,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM3029957971' => Http::sequence()
                ->push(['id' => 'MLM3029957971', 'status' => 'active', 'available_quantity' => 1], 200)
                ->push(['id' => 'MLM3029957971', 'status' => 'active'], 200),
        ]);

        $result = app(MercadoLibreProductPushService::class)->pushProduct(
            $product,
            MercadoLibreProductPushService::MODE_DIMENSIONS
        );

        $this->assertSame('synced', $result['status']);
        Http::assertSent(function ($request) {
            if ($request->method() !== 'PUT') {
                return false;
            }
            $attrs = collect($request['attributes'] ?? [])->keyBy('id');

            return ($attrs['SELLER_PACKAGE_LENGTH']['value_name'] ?? null) === '16 cm'
                && ($attrs['SELLER_PACKAGE_WIDTH']['value_name'] ?? null) === '20 cm'
                && ($attrs['SELLER_PACKAGE_HEIGHT']['value_name'] ?? null) === '25 cm'
                && ($attrs['SELLER_PACKAGE_WEIGHT']['value_name'] ?? null) === '1500 g';
        });
    }

    public function test_sync_job_records_friendly_spanish_error_and_does_not_throw_on_http_400_validation_error(): void
    {
        $this->connectMeli();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM3889883374',
            'title' => 'Pieza Con Alto Muy Chico',
            'slug' => 'pieza-alto-chico',
            'sku' => 'KIFOR14-SMALL',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Kia',
            'vehicle_model' => 'Forte',
            'year_start' => 2014,
            'year_end' => 2018,
            'condition' => 'A',
            'price' => 1200.00,
            'stock' => 1,
            'weight_kg' => 6.5,
            'length_cm' => 20,
            'width_cm' => 25,
            'height_cm' => 30,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM3889883374' => Http::sequence()
                ->push(['id' => 'MLM3889883374', 'status' => 'active', 'available_quantity' => 1], 200)
                ->push([
                    'message' => 'Validation error',
                    'error' => 'validation_error',
                    'cause' => [
                        [
                            'type' => 'error',
                            'message' => 'The packaging attributes [seller_package_height] are too small for the product dimensions',
                        ],
                    ],
                ], 400),
        ]);

        $job = new SyncProductToMercadoLibreJob($product->id, MercadoLibreProductPushService::MODE_DIMENSIONS);
        $job->handle(app(MercadoLibreProductPushService::class));

        $fresh = $product->fresh();
        $this->assertSame('error', $fresh->mercadolibre_sync_status);
        $this->assertStringContainsString('Alto del paquete (seller_package_height)', (string) $fresh->mercadolibre_sync_error);
        $this->assertStringContainsString('demasiado pequeña', (string) $fresh->mercadolibre_sync_error);
    }
}
