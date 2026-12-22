<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\CompanySettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MercadoLibrePublishCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_configure_ml_auto_publish_and_default_listing_type_in_settings(): void
    {
        $admin = User::factory()->create();

        // Por defecto: auto_publish activo y tipo Clásica (gold_special)
        $defaults = app(CompanySettingService::class)->getMercadoLibrePublishConfig();
        $this->assertTrue($defaults['auto_publish_new_products']);
        $this->assertSame('gold_special', $defaults['default_listing_type']);

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), [
                'settings' => [
                    'ml_auto_publish_new_products' => '0',
                    'ml_default_listing_type' => 'gold_pro',
                ],
            ])
            ->assertRedirect();

        $updated = app(CompanySettingService::class)->getMercadoLibrePublishConfig();
        $this->assertFalse($updated['auto_publish_new_products']);
        $this->assertSame('gold_pro', $updated['default_listing_type']);

        $this->actingAs($admin)
            ->get(route('admin.products.create'))
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page
                ->where('mlPublishConfig.auto_publish_new_products', false)
                ->where('mlPublishConfig.default_listing_type', 'gold_pro')
            );
    }

    public function test_suggest_categories_combines_ml_predictor_and_local_tree(): void
    {
        Cache::flush();
        $admin = User::factory()->create();

        Http::fake([
            'https://api.mercadolibre.com/sites/MLM/domain_discovery/search*' => Http::response([
                [
                    'category_id' => 'MLM100676',
                    'category_name' => 'Puertas',
                    'domain_id' => 'MLM-CAR_DOORS',
                    'domain_name' => 'Puertas para Autos y Camionetas',
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.products.ml-categories', ['q' => 'Puerta delantera']))
            ->assertStatus(200)
            ->assertJsonPath('ok', true);

        $categories = $response->json('categories');
        $this->assertNotEmpty($categories);
        $this->assertSame('MLM100676', $categories[0]['category_id']);
        $this->assertSame('mercadolibre', $categories[0]['source']);
    }

    public function test_suggest_categories_falls_back_to_local_tree_if_remote_fails(): void
    {
        Cache::flush();
        $admin = User::factory()->create();

        Http::fake([
            'https://api.mercadolibre.com/sites/MLM/domain_discovery/search*' => Http::response(['message' => 'Error'], 500),
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.products.ml-categories', ['q' => 'Puertas']))
            ->assertStatus(200)
            ->assertJsonPath('ok', true);

        $categories = $response->json('categories');
        $this->assertNotEmpty($categories);
        $this->assertSame('local', $categories[0]['source']);
    }

    public function test_category_attributes_filters_required_and_excludes_auto_filled(): void
    {
        Cache::flush();
        $admin = User::factory()->create();

        Http::fake([
            'https://api.mercadolibre.com/categories/MLM100676/attributes' => Http::response([
                [
                    'id' => 'BRAND',
                    'name' => 'Marca',
                    'value_type' => 'string',
                    'tags' => ['required' => true],
                ],
                [
                    'id' => 'SIDE',
                    'name' => 'Lado',
                    'value_type' => 'list',
                    'tags' => ['required' => true],
                    'values' => [
                        ['id' => '1', 'name' => 'Izquierdo'],
                        ['id' => '2', 'name' => 'Derecho'],
                    ],
                ],
                [
                    'id' => 'COLOR',
                    'name' => 'Color',
                    'value_type' => 'string',
                    'tags' => [],
                ],
                [
                    'id' => 'READ_ONLY_ATTR',
                    'name' => 'Solo lectura',
                    'value_type' => 'string',
                    'tags' => ['required' => true, 'read_only' => true],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.products.ml-category-attributes', 'MLM100676'))
            ->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('category_id', 'MLM100676');

        $attrs = $response->json('attributes');
        $this->assertCount(1, $attrs);
        $this->assertSame('SIDE', $attrs[0]['id']);
        $this->assertCount(2, $attrs[0]['values']);
    }

    public function test_product_store_persists_ml_category_listing_type_and_publish_attributes(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'TEST-ML-META-01',
                'title' => 'Puerta Delantera Nissan Versa 2020',
                'category' => 'Carrocería y Colisión',
                'vehicle_brand' => 'Nissan',
                'vehicle_model' => 'Versa',
                'year_start' => 2020,
                'year_end' => 2022,
                'condition' => 'A',
                'price' => 3200,
                'stock' => 1,
                'status' => 'draft',
                'mercadolibre_category_id' => 'mlm100676',
                'mercadolibre_listing_type' => 'gold_pro',
                'mercadolibre_publish_attributes' => [
                    'SIDE' => 'Izquierdo',
                    'EMPTY' => '',
                ],
            ])
            ->assertRedirect(route('admin.products.index'));

        $product = Product::query()->where('sku', 'TEST-ML-META-01')->firstOrFail();
        $this->assertSame('MLM100676', $product->mercadolibre_category_id);
        $this->assertSame('gold_pro', $product->mercadolibre_listing_type);
        $this->assertSame(['SIDE' => 'Izquierdo'], $product->mercadolibre_publish_attributes);
    }

    public function test_category_attributes_exposes_default_unit_and_allowed_units_for_number_unit_attributes(): void
    {
        Cache::flush();
        $admin = User::factory()->create();

        Http::fake([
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
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.products.ml-category-attributes', 'MLM22582'))
            ->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('attributes.0.id', 'RIM_DIAMETER')
            ->assertJsonPath('attributes.0.value_type', 'number_unit')
            ->assertJsonPath('attributes.0.default_unit', '"')
            ->assertJsonPath('attributes.0.allowed_units.0.name', '"')
            ->assertJsonPath('attributes.0.allowed_units.1.name', 'cm');
    }

    public function test_product_store_rejects_invalid_mercadolibre_category_id_format(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'TEST-BAD-CAT',
                'title' => 'Rin Aluminio R18 Chevrolet Cruze',
                'category' => 'Carrocería y Colisión',
                'vehicle_brand' => 'Chevrolet',
                'vehicle_model' => 'Cruze',
                'year_start' => 2011,
                'year_end' => 2016,
                'condition' => 'A',
                'price' => 3499,
                'stock' => 1,
                'status' => 'draft',
                'mercadolibre_category_id' => 'CHCRU11-2112',
            ])
            ->assertSessionHasErrors(['mercadolibre_category_id']);

        $this->assertDatabaseMissing('products', ['sku' => 'TEST-BAD-CAT']);
    }
}
