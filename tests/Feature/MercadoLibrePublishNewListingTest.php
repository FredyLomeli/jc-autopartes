<?php

namespace Tests\Feature;

use App\Models\MarketplaceToken;
use App\Models\Product;
use App\Models\User;
use App\Services\CompanySettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MercadoLibrePublishNewListingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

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

    public function test_auto_publish_creates_active_listing_and_description_on_ml_when_published(): void
    {
        $this->connectMeli();
        Storage::fake('public');
        $admin = User::factory()->create();

        Http::fake([
            'https://api.mercadolibre.com/pictures/items/upload' => Http::response([
                'id' => 'PIC-NEW-100',
            ], 201),
            'https://api.mercadolibre.com/items' => Http::response([
                'id' => 'MLM909090',
                'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-909090-puerta.html',
                'status' => 'active',
            ], 201),
            'https://api.mercadolibre.com/items/MLM909090/description' => Http::response([
                'plain_text' => 'Puerta original en excelente estado.',
            ], 201),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'NIVER20-PTA-01',
                'part_number' => '80100-5EE0A',
                'title' => 'Puerta Delantera Izquierda Nissan Versa 2020 Original',
                'category' => 'Carrocería y Colisión',
                'vehicle_brand' => 'Nissan',
                'vehicle_model' => 'Versa',
                'year_start' => 2020,
                'year_end' => 2022,
                'condition' => 'A',
                'price' => 900.00,
                'stock' => 1,
                'description' => 'Puerta original en excelente estado.',
                'status' => 'published',
                'mercadolibre_category_id' => 'MLM100676',
                'mercadolibre_listing_type' => 'gold_special',
                'mercadolibre_publish_attributes' => [
                    'SIDE' => 'Izquierdo',
                ],
                'photos' => [
                    UploadedFile::fake()->image('puerta.jpg', 800, 800),
                ],
            ])
            ->assertRedirect(route('admin.products.index'));

        $product = Product::query()->where('sku', 'NIVER20-PTA-01')->firstOrFail();
        $this->assertSame('MLM909090', $product->mercadolibre_id);
        $this->assertSame('https://articulo.mercadolibre.com.mx/MLM-909090-puerta.html', $product->mercadolibre_permalink);
        $this->assertSame('synced', $product->mercadolibre_sync_status);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://api.mercadolibre.com/items' || $request->method() !== 'POST') {
                return false;
            }
            $attrs = collect($request['attributes'] ?? [])->keyBy('id');

            return $request['category_id'] === 'MLM100676'
                && $request['listing_type_id'] === 'gold_special'
                && $request['condition'] === 'used'
                && (float) $request['price'] === 1160.0
                && ($request['pictures'] ?? []) === [['id' => 'PIC-NEW-100']]
                && ($attrs['BRAND']['value_name'] ?? null) === 'Nissan'
                && ($attrs['MODEL']['value_name'] ?? null) === 'Versa'
                && ($attrs['SIDE']['value_name'] ?? null) === 'Izquierdo'
                && ($attrs['SELLER_SKU']['value_name'] ?? null) === 'NIVER20-PTA-01';
        });

        Http::assertSent(fn ($request) => $request->url() === 'https://api.mercadolibre.com/items/MLM909090/description'
            && $request->method() === 'POST');
    }

    public function test_draft_product_with_publish_paused_creates_listing_and_pauses_immediately(): void
    {
        $this->connectMeli();
        $admin = User::factory()->create();

        Http::fake([
            'https://api.mercadolibre.com/items' => Http::response([
                'id' => 'MLM919191',
                'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-919191-faro.html',
                'status' => 'active',
            ], 201),
            'https://api.mercadolibre.com/items/MLM919191' => Http::response([
                'id' => 'MLM919191',
                'status' => 'paused',
            ], 200),
            'https://api.mercadolibre.com/items/MLM919191/description' => Http::response(['plain_text' => 'Prueba'], 201),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'TEST-PAUSED-01',
                'title' => 'Faro Prueba Pausada Nissan Sentra 2021',
                'category' => 'Iluminación',
                'vehicle_brand' => 'Nissan',
                'vehicle_model' => 'Sentra',
                'year_start' => 2021,
                'year_end' => 2022,
                'condition' => 'A',
                'price' => 900.00,
                'stock' => 1,
                'description' => 'Prueba',
                'status' => 'draft',
                'publish_to_ml_paused' => true,
                'mercadolibre_category_id' => 'MLM158318',
                'photo_urls' => ['https://example.com/faro-prueba.jpg'],
            ])
            ->assertRedirect(route('admin.products.index'));

        $product = Product::query()->where('sku', 'TEST-PAUSED-01')->firstOrFail();
        $this->assertSame('MLM919191', $product->mercadolibre_id);
        $this->assertSame('synced', $product->mercadolibre_sync_status);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.mercadolibre.com/items/MLM919191'
            && $request->method() === 'PUT'
            && ($request['status'] ?? null) === 'paused');
    }

    public function test_draft_product_without_publish_paused_does_not_publish(): void
    {
        $this->connectMeli();
        Http::fake();
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'DRAFT-ONLY-01',
                'title' => 'Borrador Interno Sin ML',
                'category' => 'Motores',
                'vehicle_brand' => 'Ford',
                'vehicle_model' => 'Focus',
                'year_start' => 2016,
                'year_end' => 2018,
                'condition' => 'B',
                'price' => 5000.00,
                'stock' => 1,
                'status' => 'draft',
                'mercadolibre_category_id' => 'MLM100676',
            ])
            ->assertRedirect(route('admin.products.index'));

        $product = Product::query()->where('sku', 'DRAFT-ONLY-01')->firstOrFail();
        $this->assertNull($product->mercadolibre_id);
        $this->assertNull($product->mercadolibre_sync_status);
        Http::assertNothingSent();
    }

    public function test_auto_publish_records_clear_error_without_losing_local_product_when_disconnected_or_rejected(): void
    {
        $admin = User::factory()->create();

        // Caso A: sin cuenta ML conectada
        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'NO-ACC-01',
                'title' => 'Alternador Honda Civic 2019',
                'category' => 'Eléctrico y Sensores',
                'vehicle_brand' => 'Honda',
                'vehicle_model' => 'Civic',
                'year_start' => 2019,
                'year_end' => 2021,
                'condition' => 'A',
                'price' => 1800.00,
                'stock' => 1,
                'status' => 'published',
                'mercadolibre_category_id' => 'MLM100676',
                'photo_urls' => ['https://example.com/alt.jpg'],
            ])
            ->assertRedirect(route('admin.products.index'));

        $disconnectedProduct = Product::query()->where('sku', 'NO-ACC-01')->firstOrFail();
        $this->assertNull($disconnectedProduct->mercadolibre_id);
        $this->assertSame('error', $disconnectedProduct->mercadolibre_sync_status);
        $this->assertStringContainsString('cuenta de Mercado Libre', (string) $disconnectedProduct->mercadolibre_sync_error);

        // El listado de /admin/articulos expone el estado y error para el usuario
        $this->actingAs($admin)
            ->get(route('admin.products.index'))
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page
                ->where('products.data.0.mercadolibre_sync_status', 'error')
            );

        // Caso B: cuenta conectada, pero ML rechaza el POST /items (HTTP 400)
        $this->connectMeli();
        Http::fake([
            'https://api.mercadolibre.com/items' => Http::response([
                'message' => 'Validation error: missing required attribute POSITION',
            ], 400),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'ML-ERR-400',
                'title' => 'Amortiguador Mazda CX-5 2020',
                'category' => 'Suspensión y Dirección',
                'vehicle_brand' => 'Mazda',
                'vehicle_model' => 'CX-5',
                'year_start' => 2020,
                'year_end' => 2022,
                'condition' => 'A',
                'price' => 1200.00,
                'stock' => 1,
                'status' => 'published',
                'mercadolibre_category_id' => 'MLM100676',
                'photo_urls' => ['https://example.com/amort.jpg'],
            ])
            ->assertRedirect(route('admin.products.index'));

        $rejectedProduct = Product::query()->where('sku', 'ML-ERR-400')->firstOrFail();
        $this->assertNull($rejectedProduct->mercadolibre_id);
        $this->assertSame('error', $rejectedProduct->mercadolibre_sync_status);
        $this->assertStringContainsString('POSITION', (string) $rejectedProduct->mercadolibre_sync_error);
    }

    public function test_auto_publish_respects_disabled_global_toggle_and_manual_button_publishes_on_demand(): void
    {
        $this->connectMeli();
        $admin = User::factory()->create();

        app(CompanySettingService::class)->set(
            CompanySettingService::KEY_ML_AUTO_PUBLISH_NEW_PRODUCTS,
            '0',
            ['group' => 'social', 'type' => 'boolean', 'label' => 'Auto']
        );

        Http::fake([
            'https://api.mercadolibre.com/items' => Http::response([
                'id' => 'MLM929292',
                'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-929292-radiador.html',
                'status' => 'active',
            ], 201),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'MANUAL-ML-01',
                'title' => 'Radiador Chevrolet Aveo 2020',
                'category' => 'Enfriamiento y Clima (A/C)',
                'vehicle_brand' => 'Chevrolet',
                'vehicle_model' => 'Aveo',
                'year_start' => 2020,
                'year_end' => 2022,
                'condition' => 'A',
                'price' => 1400.00,
                'stock' => 2,
                'status' => 'published',
                'mercadolibre_category_id' => 'MLM100676',
                'photo_urls' => ['https://example.com/radiador.jpg'],
            ])
            ->assertRedirect(route('admin.products.index'));

        $product = Product::query()->where('sku', 'MANUAL-ML-01')->firstOrFail();
        $this->assertNull($product->mercadolibre_id);
        Http::assertNothingSent();

        // Publicación manual desde la ficha
        $this->actingAs($admin)
            ->post(route('admin.products.push-meli', $product))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('MLM929292', $product->fresh()->mercadolibre_id);
        $this->assertSame('synced', $product->fresh()->mercadolibre_sync_status);
    }

    public function test_user_product_seller_sends_family_name_without_title_and_exposes_cause_details_on_error(): void
    {
        $this->connectMeli();
        $admin = User::factory()->create();

        Http::fake([
            'https://api.mercadolibre.com/users/me' => Http::response([
                'id' => 99887766,
                'tags' => ['business', 'user_product_seller'],
            ], 200),
            'https://api.mercadolibre.com/items' => Http::sequence()
                ->push([
                    'message' => 'Validation error',
                    'error' => 'validation_error',
                    'status' => 400,
                    'cause' => [
                        [
                            'type' => 'error',
                            'code' => 'item.attributes.missing_required',
                            'message' => 'The attributes [PART_NUMBER] are required for category MLM158318.',
                        ],
                    ],
                ], 400)
                ->push([
                    'id' => 'MLM939393',
                    'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-939393-faro.html',
                    'status' => 'active',
                ], 201),
        ]);

        // 1er intento: ML devuelve cause con detalle exacto
        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'UP-TEST-01',
                'title' => 'Faro Derecho Chevrolet Chevy 2001',
                'category' => 'Iluminación',
                'vehicle_brand' => 'Chevrolet',
                'vehicle_model' => 'Chevy',
                'year_start' => 2001,
                'year_end' => 2003,
                'condition' => 'A',
                'price' => 3879.31,
                'mercadolibre_price' => 5000.00,
                'stock' => 1,
                'status' => 'published',
                'mercadolibre_category_id' => 'MLM158318',
                'photo_urls' => ['https://example.com/faro.jpg'],
            ])
            ->assertRedirect(route('admin.products.index'));

        $product = Product::query()->where('sku', 'UP-TEST-01')->firstOrFail();
        $this->assertNull($product->mercadolibre_id);
        $this->assertSame('error', $product->mercadolibre_sync_status);
        $this->assertStringContainsString('PART_NUMBER', (string) $product->mercadolibre_sync_error);

        // 2do intento corrigiendo part_number: envía family_name sin title
        $this->actingAs($admin)
            ->put(route('admin.products.update', $product), [
                'sku' => 'UP-TEST-01',
                'part_number' => 'CHEVY-FARO-01',
                'title' => 'Faro Derecho Chevrolet Chevy 2001',
                'category' => 'Iluminación',
                'vehicle_brand' => 'Chevrolet',
                'vehicle_model' => 'Chevy',
                'year_start' => 2001,
                'year_end' => 2003,
                'condition' => 'A',
                'price' => 3879.31,
                'mercadolibre_price' => 5000.00,
                'stock' => 1,
                'status' => 'published',
                'mercadolibre_category_id' => 'MLM158318',
                'photo_urls' => ['https://example.com/faro.jpg'],
            ])
            ->assertRedirect(route('admin.products.index'));

        $this->assertSame('MLM939393', $product->fresh()->mercadolibre_id);
        $this->assertSame('synced', $product->fresh()->mercadolibre_sync_status);

        $postItemsRequests = collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->url() === 'https://api.mercadolibre.com/items' && $pair[0]->method() === 'POST')
            ->values();
        $this->assertCount(2, $postItemsRequests);
        $lastPayload = $postItemsRequests[1][0]->data();
        $this->assertArrayHasKey('family_name', $lastPayload);
        $this->assertArrayNotHasKey('title', $lastPayload);
        $this->assertSame('me2', $lastPayload['shipping']['mode'] ?? null);
    }

    public function test_publish_new_product_appends_default_unit_and_normalizes_number_unit_attributes(): void
    {
        $this->connectMeli();

        Http::fake([
            'https://api.mercadolibre.com/users/me' => Http::response(['id' => 99887766, 'tags' => []], 200),
            'https://api.mercadolibre.com/categories/MLM22582/attributes' => Http::response([
                [
                    'id' => 'RIM_DIAMETER',
                    'name' => 'Diámetro del rin',
                    'value_type' => 'number_unit',
                    'tags' => ['required' => true],
                    'default_unit' => '"',
                    'allowed_units' => [
                        ['id' => '"', 'name' => '"'],
                        ['id' => 'cm', 'name' => 'cm'],
                    ],
                ],
            ], 200),
            'https://api.mercadolibre.com/items' => Http::sequence()
                ->push(['id' => 'MLM100001', 'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-100001'], 201)
                ->push(['id' => 'MLM100002', 'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-100002'], 201)
                ->push(['id' => 'MLM100003', 'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-100003'], 201),
        ]);

        $pushService = app(\App\Services\MercadoLibre\MercadoLibreProductPushService::class);
        $cases = [
            ['sku' => 'RIM-UNIT-1', 'raw' => '18', 'expected' => '18 "'],
            ['sku' => 'RIM-UNIT-2', 'raw' => '18”', 'expected' => '18 "'],
            ['sku' => 'RIM-UNIT-3', 'raw' => '18 pulgadas', 'expected' => '18 pulgadas'],
        ];

        foreach ($cases as $idx => $case) {
            $product = Product::query()->create([
                'title' => "Rin Prueba {$idx} R18",
                'slug' => "rin-prueba-{$idx}",
                'sku' => $case['sku'],
                'category' => 'Carrocería y Colisión',
                'vehicle_brand' => 'Chevrolet',
                'vehicle_model' => 'Cruze',
                'year_start' => 2011,
                'year_end' => 2016,
                'condition' => 'A',
                'price' => 3499.00,
                'stock' => 1,
                'status' => 'published',
                'mercadolibre_category_id' => 'MLM22582',
                'mercadolibre_publish_attributes' => ['RIM_DIAMETER' => $case['raw']],
            ]);
            $product->photos()->create([
                'path' => 'https://example.com/rin.jpg',
                'alt_text' => 'Rin',
                'sort_order' => 1,
            ]);

            $result = $pushService->publishNewProduct($product->fresh('photos'));
            $this->assertSame('synced', $result['status']);
        }

        $posts = collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->url() === 'https://api.mercadolibre.com/items' && $pair[0]->method() === 'POST')
            ->values();

        $this->assertCount(3, $posts);

        foreach ($cases as $idx => $case) {
            $attrs = collect($posts[$idx][0]->data()['attributes'] ?? [])->keyBy('id');
            $this->assertSame($case['expected'], $attrs['RIM_DIAMETER']['value_name'] ?? null);
        }
    }
}
