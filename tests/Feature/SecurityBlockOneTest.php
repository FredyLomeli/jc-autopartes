<?php

namespace Tests\Feature;

use App\Contracts\MarketplaceClient;
use App\Contracts\PaymentGateway;
use App\Jobs\ProcessMercadoLibreWebhookJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductPhoto;
use App\Models\User;
use App\Services\MercadoLibre\MercadoLibreCatalogSyncService;
use App\Services\MercadoLibre\MercadoLibreClient;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use App\Services\MercadoLibre\MercadoLibreOrdersSyncService;
use App\Services\MercadoLibre\MercadoLibreProductPushService;
use App\Services\Payments\MercadoPagoOAuthService;
use App\Services\Payments\MercadoPagoPaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class SecurityBlockOneTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(array $overrides = []): Product
    {
        return Product::query()->create(array_merge([
            'sku' => 'SEC-' . random_int(10000, 99999),
            'title' => 'Faro Seguridad Nissan Versa 2020',
            'slug' => 'faro-seguridad-' . random_int(10000, 99999),
            'category' => 'Iluminación',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2019,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 2500.00,
            'stock' => 5,
            'weight_kg' => 3.0,
            'height_cm' => 20,
            'width_cm' => 25,
            'length_cm' => 40,
            'status' => 'published',
        ], $overrides));
    }

    private function createOrderWithItem(Product $product, array $overrides = []): Order
    {
        $total = (float) ($overrides['total'] ?? $product->price);

        $order = Order::query()->create(array_merge([
            'order_number' => 'JC-2026-S' . random_int(1000, 9999),
            'customer_name' => 'Víctima Privada',
            'customer_email' => 'victima-privada@example.com',
            'customer_phone' => '3785550199',
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'shipping_address' => 'Calle Secreta 742',
            'shipping_neighborhood' => 'Colonia Privada',
            'shipping_city' => 'Tepatitlán',
            'shipping_state' => 'Jalisco',
            'shipping_postal_code' => '47656',
            'requires_invoice' => true,
            'billing_rfc' => 'VIPR850101ABC',
            'billing_name' => 'Empresa Privada SA de CV',
            'billing_tax_regime' => '601',
            'billing_cfdi_use' => 'G03',
            'billing_postal_code' => '47656',
            'items_subtotal' => $total,
            'tax_rate' => 0.0,
            'tax_amount' => 0.0,
            'shipping_cost' => 0.0,
            'total' => $total,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PENDING,
            'order_status' => Order::STATUS_PENDING,
            'payment_gateway' => Order::GATEWAY_MERCADOPAGO,
            'mercadopago_merchant_order_id' => 'ORD01LEGIT001',
        ], $overrides));

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_title' => $product->title,
            'product_sku' => $product->sku,
            'unit_price' => $product->price,
            'quantity' => 1,
            'subtotal' => $product->price,
            'warranty_days' => 7,
        ]);

        return $order;
    }

    // ------------------------------------------------------------------
    // SEG-01: Integridad de pago en /checkout/exito
    // ------------------------------------------------------------------

    public function test_checkout_success_ignores_get_mp_ids_and_does_not_overwrite_or_mark_paid(): void
    {
        Mail::fake();
        $product = $this->createProduct(['price' => 5000.00, 'stock' => 2]);
        $order = $this->createOrderWithItem($product, [
            'mercadopago_merchant_order_id' => 'ORD01ORIGINAL',
            'total' => 5000.00,
        ]);

        $gateway = $this->createMock(MercadoPagoPaymentGateway::class);
        $gateway->expects($this->once())
            ->method('getOrderDetails')
            ->with('ORD01ORIGINAL')
            ->willReturn([
                'id' => 'ORD01ORIGINAL',
                'status' => 'created',
                'external_reference' => $order->order_number,
                'transactions' => ['payments' => []],
            ]);
        $this->app->instance(PaymentGateway::class, $gateway);

        $this->withSession(['checkout.last_order_number' => $order->order_number])
            ->get(route('checkout.success', [
                'external_reference' => $order->order_number,
                'order_id' => 'ORD01ATTACKER',
                'merchant_order_id' => 'ORD01ATTACKER',
                'payment_id' => 'PAY01ATTACKER',
                'payment_type' => 'credit_card',
            ]))
            ->assertOk()
            ->assertSee('Pago Pendiente de Confirmación')
            ->assertDontSee('Pago Acreditado Exitosamente')
            ->assertDontSee('Total Pagado:');

        $order->refresh();
        $this->assertSame('ORD01ORIGINAL', $order->mercadopago_merchant_order_id);
        $this->assertNull($order->mercadopago_payment_id);
        $this->assertNull($order->mercadopago_payment_type);
        $this->assertSame(Order::PAYMENT_PENDING, $order->payment_status);
        $this->assertSame(2, $product->fresh()->stock);
    }

    public function test_checkout_success_rejects_mismatched_reference_insufficient_amount_or_wrong_currency(): void
    {
        Mail::fake();
        $product = $this->createProduct(['price' => 4000.00, 'stock' => 3]);
        $order = $this->createOrderWithItem($product, [
            'mercadopago_merchant_order_id' => 'ORD01CHECK',
            'total' => 4000.00,
            'currency' => 'MXN',
        ]);

        $badPayloads = [
            [
                'id' => 'ORD01CHECK',
                'status' => 'processed',
                'external_reference' => 'JC-2026-OTRA',
                'total_paid_amount' => '4000.00',
                'currency' => 'MXN',
            ],
            [
                'id' => 'ORD01CHECK',
                'status' => 'processed',
                'external_reference' => $order->order_number,
                'total_paid_amount' => '150.00',
                'currency' => 'MXN',
            ],
            [
                'id' => 'ORD01CHECK',
                'status' => 'processed',
                'external_reference' => $order->order_number,
                'total_paid_amount' => '4000.00',
                'currency' => 'USD',
            ],
            [
                'id' => 'ORD01CHECK',
                'status' => 'processed',
                'external_reference' => $order->order_number,
                'currency' => 'MXN',
                // Sin monto acreditado -> fail-closed
            ],
        ];

        $gateway = $this->createMock(MercadoPagoPaymentGateway::class);
        $gateway->expects($this->exactly(count($badPayloads)))
            ->method('getOrderDetails')
            ->with('ORD01CHECK')
            ->willReturnOnConsecutiveCalls(...$badPayloads);
        $this->app->instance(PaymentGateway::class, $gateway);

        foreach ($badPayloads as $ignored) {
            $this->withSession(['checkout.last_order_number' => $order->order_number])
                ->get(route('checkout.success', ['external_reference' => $order->order_number]))
                ->assertOk();

            $this->assertFalse($order->fresh()->isPaid());
            $this->assertSame(3, $product->fresh()->stock);
        }
    }

    public function test_checkout_success_marks_paid_when_persisted_order_is_fully_verified(): void
    {
        Mail::fake();
        $product = $this->createProduct(['price' => 3200.00, 'stock' => 2]);
        $order = $this->createOrderWithItem($product, [
            'mercadopago_merchant_order_id' => 'ORD01REAL',
            'total' => 3200.00,
            'currency' => 'MXN',
        ]);

        $gateway = $this->createMock(MercadoPagoPaymentGateway::class);
        $gateway->expects($this->once())
            ->method('getOrderDetails')
            ->with('ORD01REAL')
            ->willReturn([
                'id' => 'ORD01REAL',
                'status' => 'processed',
                'external_reference' => $order->order_number,
                'total_paid_amount' => '3200.00',
                'currency' => 'MXN',
                'transactions' => [
                    'payments' => [
                        [
                            'id' => 'PAY01REAL99',
                            'status' => 'processed',
                            'amount' => '3200.00',
                            'payment_method' => ['type' => 'credit_card'],
                        ],
                    ],
                ],
            ]);
        $this->app->instance(PaymentGateway::class, $gateway);

        $this->withSession(['checkout.last_order_number' => $order->order_number])
            ->get(route('checkout.success', ['external_reference' => $order->order_number]))
            ->assertOk()
            ->assertSee('Pago Acreditado Exitosamente')
            ->assertSee('Total Pagado:');

        $order->refresh();
        $this->assertTrue($order->isPaid());
        $this->assertSame('PAY01REAL99', $order->mercadopago_payment_id);
        $this->assertSame(1, $product->fresh()->stock);
    }

    // ------------------------------------------------------------------
    // SEG-02: Protección contra IDOR en /checkout/exito, /pendiente, /fallo
    // ------------------------------------------------------------------

    public function test_checkout_callback_pages_do_not_expose_pii_or_rfc_without_session_or_signature(): void
    {
        $product = $this->createProduct();
        $order = $this->createOrderWithItem($product);

        $successResp = $this->get(route('checkout.success', ['external_reference' => $order->order_number]));
        $successResp->assertRedirect(route('public.tracking.index'));
        $successResp->assertSessionHas('error');

        $pendingResp = $this->get(route('checkout.pending', ['external_reference' => $order->order_number]));
        $pendingResp->assertRedirect(route('public.tracking.index'));

        $failureResp = $this->get(route('checkout.failure', ['external_reference' => $order->order_number]));
        $failureResp->assertOk();
        $failureResp->assertDontSee($order->order_number);
        $failureResp->assertDontSee('victima-privada@example.com');
        $failureResp->assertDontSee('VIPR850101ABC');
    }

    public function test_temporary_signed_success_url_allows_extra_mp_params_and_blocks_tampering_or_expiry(): void
    {
        $product = $this->createProduct();
        $order = $this->createOrderWithItem($product, [
            'payment_status' => Order::PAYMENT_PAID,
            'paid_at' => now(),
        ]);
        $otherOrder = $this->createOrderWithItem($product, [
            'customer_name' => 'Otro Comprador',
            'customer_email' => 'otro@example.com',
            'billing_rfc' => 'OTRO850101XYZ',
        ]);

        $signedUrl = URL::temporarySignedRoute(
            'checkout.success',
            now()->addMinutes(30),
            ['external_reference' => $order->order_number]
        );

        // Mercado Pago suele anexar query params al volver -> la firma sigue siendo válida
        $this->get($signedUrl . '&payment_id=123456&status=approved&collection_status=approved')
            ->assertOk()
            ->assertSee($order->order_number)
            ->assertSee('VIPR850101ABC');

        // Manipular external_reference hacia otro pedido -> bloqueado
        $tamperedUrl = str_replace($order->order_number, $otherOrder->order_number, $signedUrl);
        $this->get($tamperedUrl)
            ->assertRedirect(route('public.tracking.index'));

        // URL expirada -> bloqueado
        $expiredUrl = URL::temporarySignedRoute(
            'checkout.success',
            now()->subMinute(),
            ['external_reference' => $order->order_number]
        );
        $this->get($expiredUrl)
            ->assertRedirect(route('public.tracking.index'));
    }

    public function test_order_to_payment_payload_uses_temporary_signed_back_urls(): void
    {
        $product = $this->createProduct();
        $order = $this->createOrderWithItem($product);

        $payload = $order->toPaymentPayload();

        foreach (['success', 'failure', 'pending'] as $key) {
            $url = $payload['back_urls'][$key] ?? '';
            $this->assertStringContainsString('external_reference=' . $order->order_number, $url);
            $this->assertStringContainsString('expires=', $url);
            $this->assertStringContainsString('signature=', $url);
        }
    }

    // ------------------------------------------------------------------
    // SEG-03: Throttle, honeypot anti-bots y límite de cash_on_pickup
    // ------------------------------------------------------------------

    public function test_checkout_shipping_quote_and_coupon_routes_enforce_throttle(): void
    {
        // checkout.store: throttle 5,1
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('checkout.store'), [])->assertStatus(302);
        }
        $this->post(route('checkout.store'), [])->assertStatus(429);

        // checkout.quote-shipping: throttle 15,1
        for ($i = 0; $i < 15; $i++) {
            $this->postJson(route('checkout.quote-shipping'), ['postal_code' => '123'])->assertStatus(422);
        }
        $this->postJson(route('checkout.quote-shipping'), ['postal_code' => '123'])->assertStatus(429);

        // cart.coupon.apply: throttle 10,1
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('cart.coupon.apply'), ['coupon_code' => 'NOEXISTE'])->assertStatus(302);
        }
        $this->post(route('cart.coupon.apply'), ['coupon_code' => 'NOEXISTE'])->assertStatus(429);
    }

    public function test_checkout_rejects_filled_honeypot_field(): void
    {
        $product = $this->createProduct();
        $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1]);

        $this->post(route('checkout.store'), [
            'customer_name' => 'Bot Spam',
            'customer_phone' => '3781234567',
            'customer_email' => 'bot@example.com',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'website' => 'https://spam.example',
        ])->assertSessionHasErrors('website');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cash_on_pickup_enforces_pending_order_limit_per_phone_and_per_ip(): void
    {
        Mail::fake();
        $product = $this->createProduct(['stock' => 10]);

        for ($i = 1; $i <= 3; $i++) {
            $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1]);
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
                ->post(route('checkout.store'), [
                    'customer_name' => "Cliente {$i}",
                    'customer_phone' => '3781234567',
                    'customer_email' => "c{$i}@example.com",
                    'delivery_method' => Order::DELIVERY_PICKUP,
                    'delivery_variant' => 'pickup',
                    'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
                ])->assertRedirect();
        }

        $this->assertDatabaseCount('orders', 3);
        $this->assertSame(7, $product->fresh()->stock);

        // 4º pedido por mismo teléfono (distinta IP) -> bloqueado
        $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->post(route('checkout.store'), [
                'customer_name' => 'Cliente Telefono Repetido',
                'customer_phone' => '523781234567',
                'customer_email' => 'c4@example.com',
                'delivery_method' => Order::DELIVERY_PICKUP,
                'delivery_variant' => 'pickup',
                'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            ])->assertSessionHasErrors('payment_gateway');

        // 4º pedido por misma IP (distinto teléfono) -> bloqueado
        $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->post(route('checkout.store'), [
                'customer_name' => 'Cliente IP Repetida',
                'customer_phone' => '3319998888',
                'customer_email' => 'c5@example.com',
                'delivery_method' => Order::DELIVERY_PICKUP,
                'delivery_variant' => 'pickup',
                'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            ])->assertSessionHasErrors('payment_gateway');

        $this->assertDatabaseCount('orders', 3);
        $this->assertSame(7, $product->fresh()->stock);
    }

    // ------------------------------------------------------------------
    // SEG-04: Validación estricta de OAuth state
    // ------------------------------------------------------------------

    public function test_oauth_callbacks_reject_missing_session_state_for_mp_and_ml(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $mpOAuth = $this->createMock(MercadoPagoOAuthService::class);
        $mpOAuth->expects($this->never())->method('handleCallback');
        $this->app->instance(MercadoPagoOAuthService::class, $mpOAuth);

        $mlOAuth = $this->createMock(MercadoLibreOAuthService::class);
        $mlOAuth->expects($this->never())->method('handleCallback');
        $this->app->instance(MercadoLibreOAuthService::class, $mlOAuth);

        $this->actingAs($admin)
            ->get('/admin/mercadopago/callback?code=TG-123')
            ->assertRedirect(route('admin.settings.index'))
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->get('/admin/mercadopago/callback?code=TG-123&state=forged_state')
            ->assertRedirect(route('admin.settings.index'))
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->get('/admin/integraciones/mercadolibre/callback?code=TG-456')
            ->assertRedirect(route('admin.settings.index'))
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->get('/admin/integraciones/mercadolibre/callback?code=TG-456&state=forged_state')
            ->assertRedirect(route('admin.settings.index'))
            ->assertSessionHas('error');
    }

    // ------------------------------------------------------------------
    // SEG-05: Hardening de Webhooks y throttle:120,1
    // ------------------------------------------------------------------

    public function test_mercadolibre_webhook_fails_closed_on_missing_app_id_and_invalid_resource(): void
    {
        Queue::fake([ProcessMercadoLibreWebhookJob::class]);

        config(['mercadolibre.app_id' => '']);
        $this->postJson('/api/webhooks/mercadolibre', [
            'topic' => 'items',
            'resource' => '/items/MLM123456',
            'application_id' => '12345',
        ])->assertStatus(503);

        config(['mercadolibre.app_id' => '1234567890']);
        $this->postJson('/api/webhooks/mercadolibre', [
            'topic' => 'items',
            'resource' => '/items/MLM123456',
        ])->assertStatus(401);

        $this->postJson('/api/webhooks/mercadolibre', [
            'topic' => 'items',
            'resource' => '/items/../../users/me',
            'application_id' => '1234567890',
        ])->assertStatus(422);

        $this->postJson('/api/webhooks/mercadolibre', [
            'topic' => 'orders_v2',
            'resource' => '/orders/not-numeric',
            'application_id' => '1234567890',
        ])->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_mercadolibre_webhook_job_skips_invalid_resource_format(): void
    {
        $client = $this->createMock(MarketplaceClient::class);
        $client->expects($this->never())->method('fetchOrder');

        $catalogSync = $this->createMock(MercadoLibreCatalogSyncService::class);
        $catalogSync->expects($this->never())->method('syncSingleItem');

        $ordersSync = $this->createMock(MercadoLibreOrdersSyncService::class);

        $oauth = $this->createMock(MercadoLibreOAuthService::class);
        $oauth->method('getActiveToken')->willReturn(new \App\Models\MarketplaceToken(['user_id' => '99887766']));

        (new ProcessMercadoLibreWebhookJob('items', '/items/../../users/me', '99887766'))
            ->handle($client, $oauth, $catalogSync, $ordersSync);

        (new ProcessMercadoLibreWebhookJob('orders_v2', '/orders/abc123', '99887766'))
            ->handle($client, $oauth, $catalogSync, $ordersSync);
    }

    public function test_whatsapp_webhook_fails_closed_without_app_secret(): void
    {
        config()->set('services.whatsapp.app_secret', '');
        config()->set('services.whatsapp.driver', 'meta_cloud');

        $this->postJson('/api/webhooks/whatsapp', ['entry' => []])
            ->assertStatus(503);

        config()->set('services.whatsapp.driver', 'simulated');
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->postJson('/api/webhooks/whatsapp', ['entry' => []])
                ->assertStatus(503);
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_mercadopago_webhook_fails_closed_without_secret_checks_ts_and_reads_query_data_id(): void
    {
        // Fail-closed sin secreto
        $noSecretGateway = new MercadoPagoPaymentGateway(webhookSecret: '');
        $this->assertFalse($noSecretGateway->verifyWebhookSignature([], '{}'));

        config()->set('mercadopago.webhook_secret', '');
        $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => '123']])
            ->assertStatus(401);

        // Con secreto: ts expirado -> rechazado
        $secret = 'mp_strict_secret_key';
        $gateway = new MercadoPagoPaymentGateway(webhookSecret: $secret);
        $expiredTs = (string) now()->subMinutes(10)->timestamp;
        $requestId = 'req-expired-1';
        $expiredSig = hash_hmac('sha256', "id:ord01query123;request-id:{$requestId};ts:{$expiredTs};", $secret);

        $this->assertFalse($gateway->verifyWebhookSignature(
            ['x-signature' => ["ts={$expiredTs},v1={$expiredSig}"], 'x-request-id' => [$requestId]],
            json_encode(['type' => 'order', 'data' => ['id' => 'ORD01QUERY123']])
        ));

        // Con secreto: ts fresco + data.id en query string (tanto data.id como data_id de PHP) -> aceptado
        $freshTs = (string) now()->timestamp;
        $freshSig = hash_hmac('sha256', "id:ord01query123;request-id:{$requestId};ts:{$freshTs};", $secret);

        $this->assertTrue($gateway->verifyWebhookSignature(
            ['x-signature' => ["ts={$freshTs},v1={$freshSig}"], 'x-request-id' => [$requestId]],
            '{}',
            ['data_id' => 'ORD01QUERY123']
        ));
    }

    public function test_mercadopago_webhook_http_accepts_fresh_signature_with_query_data_id(): void
    {
        $secret = 'mp_strict_secret_key';
        $requestId = 'req-query-http-1';
        $freshTs = (string) now()->timestamp;
        $freshSig = hash_hmac('sha256', "id:ord01query123;request-id:{$requestId};ts:{$freshTs};", $secret);

        config()->set('mercadopago.webhook_secret', $secret);
        Http::fake([
            'https://api.mercadopago.com/v1/orders/ORD01QUERY123' => Http::response([
                'id' => 'ORD01QUERY123',
                'status' => 'created',
                'external_reference' => 'JC-2026-NONE',
            ], 200),
        ]);

        $this->withHeaders([
            'x-signature' => "ts={$freshTs},v1={$freshSig}",
            'x-request-id' => $requestId,
        ])->postJson('/api/webhooks/mercadopago?data.id=ORD01QUERY123&topic=order', [])
            ->assertOk();
    }

    public function test_webhook_routes_register_throttle_middleware(): void
    {
        foreach ([
            'api.webhooks.mercadopago',
            'api.webhooks.mercadolibre',
            'api.webhooks.whatsapp.verify',
            'api.webhooks.whatsapp',
        ] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Ruta {$routeName} no encontrada");
            $this->assertContains('throttle:120,1,webhooks', $route->gatherMiddleware());
        }
    }

    // ------------------------------------------------------------------
    // SEG-06: Escape seguro en JSON-LD
    // ------------------------------------------------------------------

    public function test_product_detail_json_ld_escapes_closing_script_tags(): void
    {
        $payload = '</script><script>alert(1)</script>';
        $product = $this->createProduct([
            'title' => "Faro Prueba {$payload}",
            'description' => "Detalle {$payload}",
        ]);

        $response = $this->get(route('catalog.show', $product->slug))->assertOk();
        $content = $response->getContent();

        $this->assertStringNotContainsString('</script><script>alert(1)</script>', $content);
        $this->assertStringContainsString('\u003C/script\u003E', $content);

        preg_match('/<script type="application\/ld\+json">\s*(\{.*?\})\s*<\/script>/s', $content, $matches);
        $this->assertNotEmpty($matches[1] ?? null);
        $decoded = json_decode($matches[1], true);
        $this->assertIsArray($decoded);
        $this->assertSame($product->title, $decoded['name']);
    }

    // ------------------------------------------------------------------
    // SEG-07: RBAC fail-closed
    // ------------------------------------------------------------------

    public function test_null_empty_or_unknown_role_fails_closed_even_with_available_for_crm(): void
    {
        foreach ([null, '', 'super_fake_role'] as $invalidRole) {
            $user = User::factory()->create([
                'role' => $invalidRole ?? '',
                'area' => User::AREA_SALES,
                'is_active' => true,
                'available_for_crm' => true,
            ]);
            if ($invalidRole === null) {
                $user->role = null;
            }

            $this->assertFalse($user->isAdmin());
            $this->assertSame([], $user->allowedModules());
            $this->assertFalse($user->canAccessModule('dashboard'));
            $this->assertFalse($user->canAccessModule('crm'));

            $this->actingAs($user)->get(route('admin.dashboard'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.orders.index'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.crm.index'))->assertForbidden();
        }
    }

    // ------------------------------------------------------------------
    // SEG-08: Matriz de permisos en /admin/pedidos
    // ------------------------------------------------------------------

    public function test_orders_role_matrix_enforces_refund_cash_and_paquetexpress_permissions(): void
    {
        Mail::fake();
        $product = $this->createProduct();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'area' => User::AREA_ADMIN]);
        $sales = User::factory()->create(['role' => User::ROLE_SALES, 'area' => User::AREA_SALES]);
        $warehouse = User::factory()->create(['role' => User::ROLE_WAREHOUSE, 'area' => User::AREA_WAREHOUSE]);
        $support = User::factory()->create(['role' => User::ROLE_SUPPORT, 'area' => User::AREA_SUPPORT]);

        $cashOrder = $this->createOrderWithItem($product, [
            'delivery_method' => Order::DELIVERY_PICKUP,
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            'payment_status' => Order::PAYMENT_PENDING,
            'order_status' => Order::STATUS_PREPARING,
        ]);

        $paidOrder = $this->createOrderWithItem($product, [
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_READY_TO_SHIP,
            'paid_at' => now(),
            'metadata' => ['stock_reserved' => true],
        ]);

        // Reembolsos: solo Admin
        foreach ([$sales, $warehouse, $support] as $nonAdmin) {
            $this->actingAs($nonAdmin)
                ->post(route('admin.orders.refund', $paidOrder), [
                    'refund_type' => 'full',
                    'reason' => 'Intento no autorizado',
                ])->assertForbidden();
        }
        $this->actingAs($admin)
            ->post(route('admin.orders.refund', $paidOrder), [
                'refund_type' => 'full',
                'reason' => 'Reembolso autorizado por administrador',
            ])->assertRedirect();

        // Confirmar efectivo: Admin + Ventas
        foreach ([$warehouse, $support] as $denied) {
            $this->actingAs($denied)
                ->post(route('admin.orders.confirm-cash-payment', $cashOrder))
                ->assertForbidden();
        }
        $this->actingAs($sales)
            ->post(route('admin.orders.confirm-cash-payment', $cashOrder))
            ->assertRedirect();
        $this->assertTrue($cashOrder->fresh()->isPaid());

        $cashOrder2 = $this->createOrderWithItem($product, [
            'delivery_method' => Order::DELIVERY_PICKUP,
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            'payment_status' => Order::PAYMENT_PENDING,
            'order_status' => Order::STATUS_PREPARING,
        ]);
        $this->actingAs($admin)
            ->post(route('admin.orders.confirm-cash-payment', $cashOrder2))
            ->assertRedirect();
        $this->assertTrue($cashOrder2->fresh()->isPaid());

        // Guías Paquetexpress: Admin + Almacén (Ventas y Soporte 403)
        foreach ([$sales, $support] as $denied) {
            $this->actingAs($denied)
                ->post(route('admin.orders.paquetexpress.create', $paidOrder), [])
                ->assertForbidden();
            $this->actingAs($denied)
                ->get(route('admin.orders.paquetexpress.pdf', $paidOrder))
                ->assertForbidden();
            $this->actingAs($denied)
                ->post(route('admin.orders.paquetexpress.cancel', $paidOrder))
                ->assertForbidden();
            $this->actingAs($denied)
                ->post(route('admin.orders.paquetexpress.pickup', $paidOrder), [])
                ->assertForbidden();
        }

        // Admin y Almacén no reciben 403 en endpoints Paquetexpress
        foreach ([$admin, $warehouse] as $allowed) {
            $this->assertNotSame(403, $this->actingAs($allowed)->get(route('admin.orders.paquetexpress.pdf', $paidOrder))->getStatusCode());
            $this->assertNotSame(403, $this->actingAs($allowed)->post(route('admin.orders.paquetexpress.cancel', $paidOrder))->getStatusCode());
            $this->assertNotSame(403, $this->actingAs($allowed)->post(route('admin.orders.paquetexpress.create', $paidOrder), [])->getStatusCode());
            $this->assertNotSame(403, $this->actingAs($allowed)->post(route('admin.orders.paquetexpress.pickup', $paidOrder), [])->getStatusCode());
        }

        // Rastreo de solo lectura sigue disponible para Ventas y Soporte (no 403)
        foreach ([$sales, $support] as $reader) {
            $this->assertNotSame(403, $this->actingAs($reader)->post(route('admin.orders.paquetexpress.tracking', $paidOrder))->getStatusCode());
        }

        // Props orderPermissions en Show.vue
        $this->actingAs($admin)->get(route('admin.orders.show', $paidOrder))->assertInertia(fn (Assert $page) => $page
            ->where('orderPermissions.can_refund', true)
            ->where('orderPermissions.can_confirm_cash_payment', true)
            ->where('orderPermissions.can_manage_paquetexpress', true)
        );
        $this->actingAs($sales)->get(route('admin.orders.show', $paidOrder))->assertInertia(fn (Assert $page) => $page
            ->where('orderPermissions.can_refund', false)
            ->where('orderPermissions.can_confirm_cash_payment', true)
            ->where('orderPermissions.can_manage_paquetexpress', false)
        );
        $this->actingAs($warehouse)->get(route('admin.orders.show', $paidOrder))->assertInertia(fn (Assert $page) => $page
            ->where('orderPermissions.can_refund', false)
            ->where('orderPermissions.can_confirm_cash_payment', false)
            ->where('orderPermissions.can_manage_paquetexpress', true)
        );
        $this->actingAs($support)->get(route('admin.orders.show', $paidOrder))->assertInertia(fn (Assert $page) => $page
            ->where('orderPermissions.can_refund', false)
            ->where('orderPermissions.can_confirm_cash_payment', false)
            ->where('orderPermissions.can_manage_paquetexpress', false)
        );
    }

    // ------------------------------------------------------------------
    // SEG-09: Prevención de Path Traversal en fotos hacia Mercado Libre
    // ------------------------------------------------------------------

    public function test_save_product_request_rejects_traversal_and_disallowed_photo_urls(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $badUrls = [
            '../../.env',
            'storage/products/../../.env',
            '/etc/passwd',
            'file:///etc/passwd',
            'http://169.254.169.254/latest/meta-data/',
            'javascript:alert(1)',
            'storage/brand/logo.png',
        ];

        foreach ($badUrls as $badUrl) {
            $this->actingAs($admin)->post(route('admin.products.store'), [
                'sku' => 'BAD-' . random_int(1000, 9999),
                'title' => 'Producto Prueba Traversal',
                'category' => 'Iluminación',
                'vehicle_brand' => 'Nissan',
                'vehicle_model' => 'Versa',
                'year_start' => 2019,
                'year_end' => 2021,
                'condition' => 'A',
                'price' => 500,
                'stock' => 1,
                'status' => 'draft',
                'photo_urls' => [$badUrl],
            ])->assertSessionHasErrors('photo_urls.0');
        }

        // Rutas permitidas
        $this->actingAs($admin)->post(route('admin.products.store'), [
            'sku' => 'OK-PHOTO-1',
            'title' => 'Producto Con Fotos Seguras',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2019,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => 500,
            'stock' => 1,
            'status' => 'draft',
            'photo_urls' => [
                'https://http2.mlstatic.com/D_111-O.jpg',
                'imagenes/img_jc (3).jpeg',
            ],
        ])->assertRedirect(route('admin.products.index'));

        $this->assertDatabaseHas('products', ['sku' => 'OK-PHOTO-1']);
        $this->assertSame(2, ProductPhoto::query()->whereHas('product', fn ($q) => $q->where('sku', 'OK-PHOTO-1'))->count());
    }

    public function test_ml_push_service_and_client_reject_traversal_fake_images_and_symlinks(): void
    {
        Storage::fake('public');

        $pushService = app(MercadoLibreProductPushService::class);
        $method = new ReflectionMethod($pushService, 'resolveLocalPhotoPath');
        $method->setAccessible(true);

        // Traversal y rutas fuera de products/imagenes
        $this->assertNull($method->invoke($pushService, '../../.env'));
        $this->assertNull($method->invoke($pushService, 'storage/products/../../.env'));
        $this->assertNull($method->invoke($pushService, 'storage/brand/logo.png'));

        // Archivo falso (contenido texto con extensión .jpg) dentro de storage/products
        Storage::disk('public')->put('products/fake.jpg', 'not-a-real-image-secret-data');
        $this->assertNull($method->invoke($pushService, 'storage/products/fake.jpg'));

        // Symlink apuntando fuera de storage/products
        $outsideFile = tempnam(sys_get_temp_dir(), 'outside_secret_');
        file_put_contents($outsideFile, 'secret-outside');
        $symlinkPath = Storage::disk('public')->path('products/link.jpg');
        @mkdir(dirname($symlinkPath), 0775, true);
        symlink($outsideFile, $symlinkPath);

        try {
            $this->assertNull($method->invoke($pushService, 'storage/products/link.jpg'));

            // Imagen real dentro de storage/products sí se resuelve
            $realUpload = UploadedFile::fake()->image('real.jpg', 120, 120)->storeAs('products', 'real.jpg', 'public');
            $this->assertNotNull($realUpload);
            $this->assertNotNull($method->invoke($pushService, 'storage/products/real.jpg'));

            // MercadoLibreClient::uploadPicture también bloquea rutas externas y archivos falsos
            $oauthMock = $this->createMock(MercadoLibreOAuthService::class);
            $oauthMock->method('getValidAccessToken')->willReturn('fake-token');
            $client = new MercadoLibreClient($oauthMock);

            foreach ([$outsideFile, Storage::disk('public')->path('products/fake.jpg'), $symlinkPath] as $blockedPath) {
                try {
                    $client->uploadPicture($blockedPath);
                    $this->fail("Se esperaba RuntimeException para ruta bloqueada: {$blockedPath}");
                } catch (RuntimeException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            @unlink($symlinkPath);
            @unlink($outsideFile);
        }
    }
}
