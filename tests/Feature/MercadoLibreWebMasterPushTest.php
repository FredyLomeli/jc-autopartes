<?php

namespace Tests\Feature;

use App\Exceptions\MercadoLibreRateLimitException;
use App\Jobs\SyncProductToMercadoLibreJob;
use App\Models\MarketplaceToken;
use App\Models\Product;
use App\Models\User;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreProductPushService;
use App\Services\PriceService;
use App\Services\ProductDimensionsAuditService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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
}
