<?php

namespace Tests\Feature;

use App\Contracts\MarketplaceClient;
use App\Jobs\ProcessMercadoLibreWebhookJob;
use App\Jobs\SyncMercadoLibreIncrementalJob;
use App\Jobs\SyncMercadoLibreOrdersJob;
use App\Jobs\SyncProductStockToMercadoLibreJob;
use App\Jobs\SyncProductToMercadoLibreJob;
use App\Models\MarketplaceToken;
use App\Models\MercadoLibreOrder;
use App\Models\Product;
use App\Services\AdminProductService;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\MercadoLibre\MercadoLibreOrdersSyncService;
use App\Services\OrderService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MercadoLibreBidirectionalSyncTest extends TestCase
{
    use RefreshDatabase;

    private function createConnectedMeliToken(): MarketplaceToken
    {
        return MarketplaceToken::query()->create([
            'marketplace' => 'mercadolibre',
            'user_id' => '99887766',
            'access_token' => 'test-meli-access-token',
            'refresh_token' => 'test-meli-refresh-token',
            'token_type' => 'Bearer',
            'expires_at' => now()->addHours(6),
        ]);
    }

    public function test_mercado_libre_webhook_accepts_items_notification_and_dispatches_job(): void
    {
        Queue::fake([ProcessMercadoLibreWebhookJob::class]);
        config(['mercadolibre.app_id' => '1234567890']);

        $response = $this->postJson('/api/webhooks/mercadolibre', [
            '_id' => 'notif-1',
            'topic' => 'items',
            'resource' => '/items/MLM123456789',
            'user_id' => 99887766,
            'application_id' => 1234567890,
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'accepted',
                'topic' => 'items',
                'resource' => '/items/MLM123456789',
            ]);

        Queue::assertPushed(ProcessMercadoLibreWebhookJob::class, function (ProcessMercadoLibreWebhookJob $job) {
            return $job->topic === 'items'
                && $job->resource === '/items/MLM123456789'
                && $job->userId === '99887766';
        });
    }

    public function test_mercado_libre_webhook_rejects_mismatched_application_id(): void
    {
        config(['mercadolibre.app_id' => '1234567890']);

        $this->postJson('/api/webhooks/mercadolibre', [
            'topic' => 'items',
            'resource' => '/items/MLM123456789',
            'application_id' => 9999999,
        ])->assertStatus(401);
    }

    public function test_webhook_job_syncs_paused_zero_stock_item_and_preserves_locked_dimensions(): void
    {
        $this->createConnectedMeliToken();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM123456',
            'title' => 'Faro Delantero Toyota Tacoma 2018',
            'slug' => 'faro-delantero-toyota-tacoma-2018-mlm123456',
            'sku' => 'TOTAC18-FARO',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Toyota',
            'vehicle_model' => 'Tacoma',
            'year_start' => 2018,
            'year_end' => 2020,
            'condition' => 'A',
            'price' => 2000.00,
            'mercadolibre_price' => 2577.78,
            'stock' => 2,
            'weight_kg' => 4.80,
            'height_cm' => 30.00,
            'width_cm' => 40.00,
            'length_cm' => 55.00,
            'dimensions_locked' => true,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM123456*' => Http::response([
                'id' => 'MLM123456',
                'title' => 'Faro Delantero Toyota Tacoma 2018 Usado Original',
                'status' => 'paused',
                'price' => 2577.78,
                'available_quantity' => 0,
                'category_id' => 'MLM158318',
                'permalink' => 'https://articulo.mercadolibre.com.mx/MLM-123456',
                'attributes' => [
                    ['id' => 'BRAND', 'value_name' => 'Toyota'],
                    ['id' => 'MODEL', 'value_name' => 'Tacoma'],
                    ['id' => 'PART_NUMBER', 'value_name' => 'TOTAC18-FARO'],
                ],
                'shipping' => [
                    'dimensions' => '10x10x10,500',
                ],
                'pictures' => [],
            ], 200),
        ]);

        $job = new ProcessMercadoLibreWebhookJob('items', '/items/MLM123456', '99887766');
        $job->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(MercadoLibreCatalogSyncService::class),
            app(MercadoLibreOrdersSyncService::class),
        );

        $product->refresh();
        $this->assertSame(0, $product->stock);
        $this->assertSame('draft', $product->status);
        $this->assertEquals(4.80, (float) $product->weight_kg);
        $this->assertEquals(30.00, (float) $product->height_cm);
        $this->assertTrue($product->dimensions_locked);
    }

    public function test_webhook_orders_v2_syncs_order_fees_and_item_stock(): void
    {
        $this->createConnectedMeliToken();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM777888',
            'title' => 'Alternador Honda Civic 2019 Original',
            'slug' => 'alternador-honda-civic-2019-mlm777888',
            'sku' => 'HOCIV19-ALT',
            'category' => 'Eléctrico y Sensores',
            'vehicle_brand' => 'Honda',
            'vehicle_model' => 'Civic',
            'year_start' => 2019,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => 1500.00,
            'stock' => 1,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/orders/20000999888*' => Http::response([
                'id' => 20000999888,
                'status' => 'paid',
                'date_created' => '2026-12-16T15:00:00.000-06:00',
                'date_closed' => '2026-12-16T15:01:00.000-06:00',
                'total_amount' => 1933.33,
                'paid_amount' => 1933.33,
                'currency_id' => 'MXN',
                'buyer' => ['nickname' => 'COMPRADOR_PRUEBA'],
                'order_items' => [
                    [
                        'item' => [
                            'id' => 'MLM777888',
                            'title' => 'Alternador Honda Civic 2019 Original',
                            'category_id' => 'MLM165000',
                        ],
                        'quantity' => 1,
                        'unit_price' => 1933.33,
                        'sale_fee' => 318.50,
                    ],
                ],
            ], 200),
            'https://api.mercadolibre.com/items/MLM777888*' => Http::response([
                'id' => 'MLM777888',
                'title' => 'Alternador Honda Civic 2019 Original',
                'status' => 'paused',
                'price' => 1933.33,
                'available_quantity' => 0,
                'attributes' => [
                    ['id' => 'BRAND', 'value_name' => 'Honda'],
                    ['id' => 'MODEL', 'value_name' => 'Civic'],
                    ['id' => 'PART_NUMBER', 'value_name' => 'HOCIV19-ALT'],
                ],
                'pictures' => [],
            ], 200),
        ]);

        $job = new ProcessMercadoLibreWebhookJob('orders_v2', '/orders/20000999888', '99887766');
        $job->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(MercadoLibreCatalogSyncService::class),
            app(MercadoLibreOrdersSyncService::class),
        );

        $mlOrder = MercadoLibreOrder::query()->where('external_order_id', '20000999888')->first();
        $this->assertNotNull($mlOrder);
        $this->assertSame('paid', $mlOrder->status);
        $this->assertEquals(318.50, $mlOrder->sale_fee_total);
        $this->assertSame('Eléctrico y Sensores', $mlOrder->items()->first()->category);

        $product->refresh();
        $this->assertSame(0, $product->stock);
        $this->assertSame('draft', $product->status);
    }

    public function test_web_order_payment_and_refund_restock_dispatch_outbound_ml_stock_sync(): void
    {
        Queue::fake([
            SyncProductStockToMercadoLibreJob::class,
            SyncProductToMercadoLibreJob::class,
        ]);

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM555111',
            'title' => 'Parrilla Nissan Versa 2021',
            'slug' => 'parrilla-nissan-versa-2021',
            'sku' => 'NIVER21-PARR',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2021,
            'year_end' => 2023,
            'condition' => 'A',
            'price' => 1200.00,
            'stock' => 2,
            'status' => 'published',
        ]);

        $orderService = app(OrderService::class);
        $order = $orderService->createOrderFromCart(
            [
                'customer_name' => 'Cliente Web',
                'customer_email' => 'cliente@example.com',
                'customer_phone' => '3781001122',
                'delivery_method' => 'pickup',
                'payment_gateway' => 'cash_on_pickup',
            ],
            [
                'subtotal' => 1200.00,
                'discount' => 0.00,
                'items' => [
                    [
                        'product_id' => $product->id,
                        'title' => $product->title,
                        'sku' => $product->sku,
                        'unit_price' => 1200.00,
                        'quantity' => 1,
                        'subtotal' => 1200.00,
                    ],
                ],
            ]
        );

        $orderService->reserveCashOnPickupOrder($order);

        Queue::assertPushed(SyncProductStockToMercadoLibreJob::class, 1);

        $orderService->cancelOrder($order, 'Cliente canceló recolección');

        Queue::assertPushed(SyncProductStockToMercadoLibreJob::class, 2);

        $paidOrder = $orderService->createOrderFromCart(
            [
                'customer_name' => 'Cliente MercadoPago',
                'customer_email' => 'mp@example.com',
                'customer_phone' => '3781001133',
                'delivery_method' => 'pickup',
                'payment_gateway' => 'cash_on_pickup',
            ],
            [
                'subtotal' => 1200.00,
                'discount' => 0.00,
                'items' => [
                    [
                        'product_id' => $product->id,
                        'title' => $product->title,
                        'sku' => $product->sku,
                        'unit_price' => 1200.00,
                        'quantity' => 1,
                        'subtotal' => 1200.00,
                    ],
                ],
            ]
        );

        $orderService->markOrderAsPaid($paidOrder, ['payment_id' => 'cash_paid_1']);
        Queue::assertPushed(SyncProductStockToMercadoLibreJob::class, 3);

        $orderService->refundOrder($paidOrder, 1200.00, 'Reembolso de prueba', true);
        Queue::assertPushed(SyncProductStockToMercadoLibreJob::class, 4);

        app(AdminProductService::class)->updateProduct($product->fresh(), [
            'sku' => $product->sku,
            'mercadolibre_id' => $product->mercadolibre_id,
            'title' => $product->title,
            'category' => $product->category,
            'vehicle_brand' => $product->vehicle_brand,
            'vehicle_model' => $product->vehicle_model,
            'year_start' => $product->year_start,
            'year_end' => $product->year_end,
            'condition' => $product->condition,
            'price' => 1200.00,
            'stock' => 3,
            'status' => 'published',
        ]);

        Queue::assertPushed(SyncProductToMercadoLibreJob::class, 1);
    }

    public function test_outbound_stock_sync_job_reactivates_paused_listing_when_restocked(): void
    {
        $this->createConnectedMeliToken();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM555111',
            'title' => 'Bomba de Frenos Mazda 3',
            'slug' => 'bomba-frenos-mazda-3',
            'sku' => 'MA3-BOMBA',
            'category' => 'Frenos',
            'vehicle_brand' => 'Mazda',
            'vehicle_model' => 'Mazda 3',
            'year_start' => 2019,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 950.00,
            'stock' => 1,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM555111' => Http::sequence()
                ->push(['id' => 'MLM555111', 'available_quantity' => 0, 'status' => 'paused'], 200)
                ->push(['id' => 'MLM555111', 'available_quantity' => 1, 'status' => 'active'], 200),
        ]);

        $job = new SyncProductStockToMercadoLibreJob($product->id);
        $job->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(StockService::class),
        );

        Http::assertSent(function ($request) {
            return $request->method() === 'PUT'
                && str_contains($request->url(), '/items/MLM555111')
                && ($request['available_quantity'] ?? null) === 1
                && ($request['status'] ?? null) === 'active';
        });
    }

    public function test_sync_incremental_job_chains_from_active_to_paused_statuses(): void
    {
        Queue::fake([SyncMercadoLibreIncrementalJob::class]);

        $syncServiceMock = $this->createMock(MercadoLibreCatalogSyncService::class);
        $syncServiceMock->method('syncBatch')->willReturn([
            'processed_count' => 10,
            'created_count' => 0,
            'updated_count' => 10,
            'has_more' => false,
            'next_scroll_id' => null,
            'next_offset' => 10,
        ]);

        $oauthMock = $this->createMock(MercadoLibreOAuthService::class);

        $job = new SyncMercadoLibreIncrementalJob(
            limit: 50,
            status: 'active',
            autoContinue: true,
            fixture: true,
            remainingStatuses: ['paused'],
        );

        $job->handle($syncServiceMock, $oauthMock);

        Queue::assertPushed(SyncMercadoLibreIncrementalJob::class, function (SyncMercadoLibreIncrementalJob $next) {
            return $next->status === 'paused'
                && $next->autoContinue === true
                && $next->remainingStatuses === [];
        });
    }

    public function test_webhook_job_handles_404_deleted_listing_cleanly_without_failing(): void
    {
        $this->createConnectedMeliToken();

        $localProduct = Product::query()->create([
            'mercadolibre_id' => 'MLM5473810498',
            'title' => 'Pieza Eliminada en ML',
            'slug' => 'pieza-eliminada-ml',
            'sku' => 'DEL-5473',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 500.00,
            'stock' => 1,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM5473810498*' => Http::response([
                'message' => 'Item with id MLM5473810498 not found',
                'error' => 'not_found',
                'status' => 404,
            ], 404),
            'https://api.mercadolibre.com/items/MLM9999999999*' => Http::response([
                'message' => 'Item with id MLM9999999999 not found',
                'error' => 'not_found',
                'status' => 404,
            ], 404),
        ]);

        $job1 = new ProcessMercadoLibreWebhookJob('items', '/items/MLM5473810498', '99887766');
        $job1->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(MercadoLibreCatalogSyncService::class),
            app(MercadoLibreOrdersSyncService::class),
        );

        $localProduct->refresh();
        $this->assertSame('draft', $localProduct->status);
        $this->assertSame(0, $localProduct->stock);
        $this->assertSame('closed', $localProduct->mercadolibre_sync_status);

        $job2 = new ProcessMercadoLibreWebhookJob('items', '/items/MLM9999999999', '99887766');
        $job2->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(MercadoLibreCatalogSyncService::class),
            app(MercadoLibreOrdersSyncService::class),
        );

        $this->assertDatabaseMissing('products', ['mercadolibre_id' => 'MLM9999999999']);
    }

    public function test_webhook_ignores_closed_or_deleted_listing_when_not_present_locally(): void
    {
        $this->createConnectedMeliToken();

        Http::fake([
            'https://api.mercadolibre.com/items/MLM6794981586*' => Http::response([
                'id' => 'MLM6794981586',
                'title' => 'Faro Prueba Cerrado',
                'category_id' => 'MLM158318',
                'price' => 5000,
                'available_quantity' => 1,
                'status' => 'closed',
                'sub_status' => ['deleted', 'paused_by_seller'],
                'attributes' => [],
                'pictures' => [],
            ], 200),
        ]);

        $job = new ProcessMercadoLibreWebhookJob('items', '/items/MLM6794981586', '99887766');
        $job->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(MercadoLibreCatalogSyncService::class),
            app(MercadoLibreOrdersSyncService::class),
        );

        $this->assertDatabaseMissing('products', ['mercadolibre_id' => 'MLM6794981586']);
    }

    public function test_webhook_job_has_progressive_backoff_and_five_attempts(): void
    {
        $job = new ProcessMercadoLibreWebhookJob('items', '/items/MLM123456', '99887766');

        $this->assertSame(5, $job->tries);
        $this->assertSame([15, 45, 120, 300], $job->backoff());
    }

    public function test_sync_incremental_job_accumulates_report_across_statuses_and_reconciles_missing_published(): void
    {
        $this->createConnectedMeliToken();

        $stalePublished = Product::query()->create([
            'mercadolibre_id' => 'MLM888111000',
            'title' => 'Sensor Cerrado Sin Webhook',
            'slug' => 'sensor-cerrado-sin-webhook',
            'sku' => 'SEN-8881',
            'category' => 'Eléctrico y Sensores',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2018,
            'year_end' => 2020,
            'condition' => 'A',
            'price' => 950.00,
            'stock' => 2,
            'status' => 'published',
            'last_synced_at' => now()->subDays(2),
        ]);

        Http::fake([
            'https://api.mercadolibre.com/users/99887766/items/search*' => Http::sequence()
                ->push(['results' => ['MLM3001001'], 'scroll_id' => null, 'paging' => ['total' => 1]], 200)
                ->push(['results' => ['MLM3001002'], 'scroll_id' => null, 'paging' => ['total' => 1]], 200),
            'https://api.mercadolibre.com/items/MLM3001001' => Http::response([
                'id' => 'MLM3001001',
                'title' => 'Motor Versa Activo',
                'price' => 18500,
                'available_quantity' => 1,
                'status' => 'active',
                'category_id' => 'MLM169191',
                'attributes' => [['id' => 'BRAND', 'value_name' => 'Nissan'], ['id' => 'SELLER_SKU', 'value_name' => 'ACT-1']],
                'pictures' => [],
            ], 200),
            'https://api.mercadolibre.com/items/MLM3001002' => Http::response([
                'id' => 'MLM3001002',
                'title' => 'Faro Versa Pausado',
                'price' => 2200,
                'available_quantity' => 1,
                'status' => 'paused',
                'category_id' => 'MLM158318',
                'attributes' => [['id' => 'BRAND', 'value_name' => 'Nissan'], ['id' => 'SELLER_SKU', 'value_name' => 'PAU-2']],
                'pictures' => [],
            ], 200),
            'https://api.mercadolibre.com/items/MLM888111000' => Http::response([
                'id' => 'MLM888111000',
                'title' => 'Sensor Cerrado Sin Webhook',
                'price' => 950,
                'available_quantity' => 0,
                'status' => 'closed',
                'sub_status' => ['deleted'],
                'attributes' => [],
                'pictures' => [],
            ], 200),
        ]);

        Queue::fake([SyncMercadoLibreIncrementalJob::class]);

        $syncService = app(MercadoLibreCatalogSyncService::class);
        $oauthService = app(MercadoLibreOAuthService::class);
        $startedAt = now()->subSeconds(5)->toIso8601String();

        // Lote 1: active
        (new SyncMercadoLibreIncrementalJob(
            limit: 50,
            status: 'active',
            autoContinue: true,
            remainingStatuses: ['paused'],
            resetReport: true,
            runStartedAt: $startedAt,
        ))->handle($syncService, $oauthService);

        // Lote 2: transición a paused (simula ejecución del job encadenado)
        (new SyncMercadoLibreIncrementalJob(
            limit: 50,
            status: 'paused',
            autoContinue: true,
            remainingStatuses: [],
            resetReport: false,
            isStatusTransition: true,
            runStartedAt: $startedAt,
        ))->handle($syncService, $oauthService);

        $report = $syncService->getDiagnosticReport();
        $this->assertSame(2, $report['resumen']['total_publicaciones_detectadas']);
        $this->assertSame(2, $report['resumen']['total_procesados_acumulados']);

        $stalePublished->refresh();
        $this->assertSame('draft', $stalePublished->status);
        $this->assertSame(0, $stalePublished->stock);
        $this->assertDatabaseHas('products', ['id' => $stalePublished->id]);
    }

    public function test_sync_orders_job_releases_cleanly_on_http_429_rate_limit(): void
    {
        $this->createConnectedMeliToken();

        Http::fake([
            'https://api.mercadolibre.com/orders/search*' => Http::response(
                ['message' => 'local_rate_limited'],
                429,
                ['Retry-After' => '25']
            ),
        ]);

        $job = \Mockery::mock(SyncMercadoLibreOrdersJob::class, [4, 50])->makePartial();
        $job->shouldReceive('release')->once()->with(25);

        $job->handle(
            app(MercadoLibreOrdersSyncService::class),
            app(MercadoLibreOAuthService::class),
        );

        $this->assertSame(5, $job->tries);
        $this->assertSame([15, 45, 90], $job->backoff());
    }

    public function test_webhook_marks_closed_listing_as_closed_and_preserves_local_curated_fields_on_update(): void
    {
        $this->createConnectedMeliToken();

        $closedProduct = Product::query()->create([
            'mercadolibre_id' => 'MLM6660001',
            'title' => 'Faro BMW Serie 3',
            'slug' => 'faro-bmw-serie-3-closed',
            'sku' => 'BMSER-CLOSED',
            'category' => 'Iluminación',
            'vehicle_brand' => 'BMW',
            'vehicle_model' => 'Serie 3',
            'year_start' => 2021,
            'year_end' => 2024,
            'condition' => 'A',
            'price' => 9200.00,
            'stock' => 1,
            'status' => 'published',
        ]);

        $customProduct = Product::query()->create([
            'mercadolibre_id' => 'MLM6660002',
            'title' => 'Asiento Cruze Piel',
            'slug' => 'asiento-cruze-piel-local',
            'sku' => 'CHCRU-ASIENTO',
            'category' => 'Interior y Seguridad',
            'vehicle_brand' => 'Chevrolet',
            'vehicle_model' => 'Cruze',
            'year_start' => 2011,
            'year_end' => 2016,
            'condition' => 'B',
            'is_featured' => true,
            'description' => 'Descripción detallada escrita manualmente en el panel web.',
            'price' => 1550.00,
            'stock' => 1,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM6660001*' => Http::response([
                'id' => 'MLM6660001',
                'title' => 'Faro BMW Serie 3',
                'status' => 'closed',
                'available_quantity' => 0,
                'price' => 11933.08,
                'attributes' => [],
                'pictures' => [],
            ], 200),
            'https://api.mercadolibre.com/items/MLM6660002*' => Http::response([
                'id' => 'MLM6660002',
                'title' => 'Asiento Cruze Piel',
                'status' => 'active',
                'available_quantity' => 2,
                'price' => 1999.00,
                'attributes' => [
                    ['id' => 'BRAND', 'value_name' => 'Chevrolet'],
                    ['id' => 'MODEL', 'value_name' => 'Cruze'],
                    ['id' => 'SELLER_SKU', 'value_name' => 'CHCRU-ASIENTO'],
                ],
                'pictures' => [],
            ], 200),
        ]);

        (new ProcessMercadoLibreWebhookJob('items', '/items/MLM6660001', '99887766'))->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(MercadoLibreCatalogSyncService::class),
            app(MercadoLibreOrdersSyncService::class),
        );

        $closedProduct->refresh();
        $this->assertSame('closed', $closedProduct->mercadolibre_sync_status);
        $this->assertSame('draft', $closedProduct->status);
        $this->assertSame(0, $closedProduct->stock);

        (new ProcessMercadoLibreWebhookJob('items', '/items/MLM6660002', '99887766'))->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(MercadoLibreCatalogSyncService::class),
            app(MercadoLibreOrdersSyncService::class),
        );

        $customProduct->refresh();
        $this->assertSame(2, $customProduct->stock);
        $this->assertSame('Descripción detallada escrita manualmente en el panel web.', $customProduct->description);
        $this->assertTrue((bool) $customProduct->is_featured);
        $this->assertSame('B', $customProduct->condition);
    }

    public function test_outbound_stock_sync_pauses_item_when_ml_rejects_zero_stock_and_webhook_echo_preserves_zero_stock(): void
    {
        $this->createConnectedMeliToken();

        $product = Product::query()->create([
            'mercadolibre_id' => 'MLM3998736579',
            'title' => 'Tapa Centro Rin Chevrolet Cruze 2011-2016',
            'slug' => 'tapa-centro-rin-chevrolet-cruze-2011-2016',
            'sku' => 'CHCRU11-2124',
            'category' => 'Carrocería y Colisión',
            'vehicle_brand' => 'Chevrolet',
            'vehicle_model' => 'Cruze',
            'year_start' => 2011,
            'year_end' => 2016,
            'condition' => 'A',
            'price' => 260.10,
            'stock' => 0,
            'status' => 'published',
        ]);

        Http::fake([
            'https://api.mercadolibre.com/items/MLM3998736579*' => Http::sequence()
                // 1. Outbound sync (stock=0): GET remote active stock=1
                ->push(['id' => 'MLM3998736579', 'status' => 'active', 'available_quantity' => 1], 200)
                // 2. First PUT {available_quantity: 0, status: paused} rejected by ML
                ->push([
                    'message' => 'Validation error',
                    'cause' => [
                        ['type' => 'error', 'message' => 'Stock of item should be more than 0.'],
                    ],
                ], 400)
                // 3. Fallback PUT {status: paused} succeeds
                ->push(['id' => 'MLM3998736579', 'status' => 'paused', 'available_quantity' => 1], 200)
                // 4. Inbound webhook echo returns paused with available_quantity=1
                ->push([
                    'id' => 'MLM3998736579',
                    'title' => 'Tapa Centro Rin Chevrolet Cruze 2011-2016',
                    'status' => 'paused',
                    'available_quantity' => 1,
                    'price' => 335.00,
                    'attributes' => [
                        ['id' => 'BRAND', 'value_name' => 'Chevrolet'],
                        ['id' => 'MODEL', 'value_name' => 'Cruze'],
                        ['id' => 'SELLER_SKU', 'value_name' => 'CHCRU11-2124'],
                    ],
                    'pictures' => [],
                ], 200)
                // 5. Reactivation after cancel/restock: GET remote paused stock=1
                ->push(['id' => 'MLM3998736579', 'status' => 'paused', 'available_quantity' => 1], 200)
                // 6. PUT {available_quantity: 1, status: active} succeeds
                ->push(['id' => 'MLM3998736579', 'status' => 'active', 'available_quantity' => 1], 200),
        ]);

        // 1. Outbound sync pauses ML despite HTTP 400 on available_quantity=0
        (new SyncProductStockToMercadoLibreJob($product->id))->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(StockService::class),
        );

        $putPayloads = collect(Http::recorded())
            ->filter(fn (array $pair) => $pair[0]->method() === 'PUT' && str_contains($pair[0]->url(), '/items/MLM3998736579'))
            ->map(fn (array $pair) => $pair[0]->data())
            ->values()
            ->all();

        $this->assertCount(2, $putPayloads);
        $this->assertSame(['available_quantity' => 0, 'status' => 'paused'], $putPayloads[0]);
        $this->assertSame(['status' => 'paused'], $putPayloads[1]);

        // 2. Inbound webhook echo with status=paused & available_quantity=1 preserves local stock=0 and sets draft
        (new ProcessMercadoLibreWebhookJob('items', '/items/MLM3998736579', '99887766'))->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(MercadoLibreCatalogSyncService::class),
            app(MercadoLibreOrdersSyncService::class),
        );

        $product->refresh();
        $this->assertSame(0, $product->stock);
        $this->assertSame('draft', $product->status);

        // 3. Restocking to 1 reactivates ML AND sets local status back to published
        $product->update(['stock' => 1]);
        (new SyncProductStockToMercadoLibreJob($product->id))->handle(
            app(MarketplaceClient::class),
            app(MercadoLibreOAuthService::class),
            app(StockService::class),
        );

        $product->refresh();
        $this->assertSame('published', $product->status);

        $allPuts = collect(Http::recorded())
            ->filter(fn (array $pair) => $pair[0]->method() === 'PUT' && str_contains($pair[0]->url(), '/items/MLM3998736579'))
            ->map(fn (array $pair) => $pair[0]->data())
            ->values()
            ->all();

        $this->assertCount(3, $allPuts);
        $this->assertSame(['available_quantity' => 1, 'status' => 'active'], $allPuts[2]);
    }
}
