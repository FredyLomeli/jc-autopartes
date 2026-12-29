<?php

namespace Tests\Feature;

use App\Models\MarketplaceToken;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\CompanySettingService;
use App\Services\Payments\MercadoPagoOAuthService;
use App\Services\Payments\MercadoPagoPaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MercadoPagoOAuthAndMsiTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::query()->create([
            'name' => 'Admin Pagos',
            'email' => 'pagos@jcautopartes.test',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);
    }

    public function test_admin_oauth_redirect_stores_state_and_builds_mercadopago_authorization_url(): void
    {
        config()->set('mercadopago.client_id', 'MP_CLIENT_123');
        config()->set('mercadopago.client_secret', 'MP_SECRET_XYZ');
        config()->set('mercadopago.redirect_uri', 'https://jc-autopartes-tepa.com/admin/mercadopago/callback');

        $admin = $this->createAdmin();

        $response = $this->actingAs($admin)->get('/admin/mercadopago/conectar');

        $response->assertRedirect();
        $location = $response->headers->get('Location');

        $this->assertStringStartsWith('https://auth.mercadopago.com.mx/authorization?', $location);
        $this->assertStringContainsString('client_id=MP_CLIENT_123', $location);
        $this->assertStringContainsString('platform_id=mp', $location);
        $this->assertNotEmpty(session('mp_oauth_state'));
    }

    public function test_oauth_callback_stores_encrypted_tokens_refreshes_near_expiry_and_disconnects(): void
    {
        config()->set('mercadopago.client_id', 'MP_CLIENT_123');
        config()->set('mercadopago.client_secret', 'MP_SECRET_XYZ');
        config()->set('mercadopago.redirect_uri', 'https://jc-autopartes-tepa.com/admin/mercadopago/callback');
        config()->set('mercadopago.base_url', 'https://api.mercadopago.com');

        Http::fake([
            'https://api.mercadopago.com/oauth/token' => Http::sequence()
                ->push([
                    'access_token' => 'APP_USR-INITIAL-TOKEN',
                    'refresh_token' => 'TG-REFRESH-1',
                    'user_id' => 998877,
                    'expires_in' => 15552000,
                    'token_type' => 'Bearer',
                    'scope' => 'offline_access read write',
                ], 200)
                ->push([
                    'access_token' => 'APP_USR-REFRESHED-TOKEN',
                    'refresh_token' => 'TG-REFRESH-2',
                    'user_id' => 998877,
                    'expires_in' => 15552000,
                ], 200),
        ]);

        $admin = $this->createAdmin();

        $this->actingAs($admin)
            ->withSession(['mp_oauth_state' => 'state_abc_123'])
            ->get('/admin/mercadopago/callback?code=TG-AUTH-CODE&state=state_abc_123')
            ->assertRedirect('/admin/ajustes')
            ->assertSessionHas('success');

        $token = MarketplaceToken::query()->where('marketplace', 'mercadopago')->firstOrFail();
        $this->assertSame('998877', $token->user_id);
        $this->assertSame('APP_USR-INITIAL-TOKEN', $token->access_token);
        $this->assertSame('TG-REFRESH-1', $token->refresh_token);

        // Simular vencimiento próximo para validar renovación automática
        $token->update(['expires_at' => now()->addMinutes(5)]);

        $oauthService = app(MercadoPagoOAuthService::class);
        $freshAccessToken = $oauthService->getValidAccessToken();
        $this->assertSame('APP_USR-REFRESHED-TOKEN', $freshAccessToken);

        // Desvincular
        $this->actingAs($admin)
            ->delete('/admin/mercadopago/desconectar')
            ->assertRedirect('/admin/ajustes');

        $this->assertNull($oauthService->getActiveToken());
    }

    public function test_gateway_prioritizes_oauth_token_and_respects_msi_toggle_and_limits(): void
    {
        MarketplaceToken::query()->create([
            'marketplace' => 'mercadopago',
            'user_id' => '554433',
            'access_token' => 'APP_USR-LIVE-OAUTH-TOKEN',
            'refresh_token' => 'TG-LIVE-REFRESH',
            'token_type' => 'Bearer',
            'expires_at' => now()->addDays(90),
        ]);

        Http::fake([
            'https://api.mercadopago.com/v1/orders' => Http::response([
                'id' => 'ORD01OAUTH123',
                'status' => 'created',
                'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD01OAUTH123',
            ], 201),
        ]);

        $admin = $this->createAdmin();
        $gateway = app(MercadoPagoPaymentGateway::class);
        $payload = [
            'order_number' => 'JC-2026-00501',
            'customer_name' => 'Jorge Ruiz',
            'customer_email' => 'jorge@example.com',
            'customer_phone' => '3781234567',
            'items' => [
                [
                    'product_id' => 1,
                    'title' => 'Radiador Nissan Sentra',
                    'sku' => 'JC-RAD-1',
                    'quantity' => 1,
                    'unit_price' => 1800.00,
                ],
            ],
            'shipping_cost' => 0.0,
        ];

        // 1. MSI desactivado por defecto -> max_installments: 1
        $gateway->createCheckoutPreference($payload);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.mercadopago.com/v1/orders'
                && $request->hasHeader('Authorization', 'Bearer APP_USR-LIVE-OAUTH-TOKEN')
                && $request->hasHeader('X-Idempotency-Key')
                && ($request->data()['config']['payment_method']['max_installments'] ?? null) === 1;
        });

        // 2. Activar 6 MSI desde SettingsController
        $this->actingAs($admin)->put('/admin/ajustes', [
            'settings' => [
                CompanySettingService::KEY_MP_MSI_ENABLED => '1',
                CompanySettingService::KEY_MP_MSI_MAX_INSTALLMENTS => '6',
            ],
        ])->assertRedirect();

        Http::fake([
            'https://api.mercadopago.com/v1/orders' => Http::response([
                'id' => 'ORD01MSI6',
                'status' => 'created',
                'checkout_url' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?order_id=ORD01MSI6',
            ], 201),
        ]);

        $gateway->createCheckoutPreference($payload);

        Http::assertSent(function ($request) {
            return ($request->data()['config']['payment_method']['max_installments'] ?? null) === 6;
        });

        // 3. Checkout muestra texto de 6 MSI
        $product = Product::query()->create([
            'sku' => 'JC-MSI-1',
            'title' => 'Alternador Honda CR-V',
            'slug' => 'alternador-honda-crv',
            'category' => 'Eléctrico y Sensores',
            'vehicle_brand' => 'Honda',
            'vehicle_model' => 'CR-V',
            'year_start' => 2017,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => 2500.00,
            'stock' => 2,
            'weight_kg' => 4.0,
            'height_cm' => 20,
            'width_cm' => 20,
            'length_cm' => 20,
            'status' => 'published',
        ]);

        $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1]);
        $checkoutResponse = $this->get('/checkout');
        $checkoutResponse->assertOk();
        $checkoutResponse->assertSee('hasta 6 MSI');
    }

    public function test_orders_api_webhook_credits_order_and_decrements_stock(): void
    {
        Mail::fake();

        MarketplaceToken::query()->create([
            'marketplace' => 'mercadopago',
            'user_id' => '554433',
            'access_token' => 'APP_USR-LIVE-OAUTH-TOKEN',
            'refresh_token' => 'TG-LIVE-REFRESH',
            'token_type' => 'Bearer',
            'expires_at' => now()->addDays(90),
        ]);

        $product = Product::query()->create([
            'sku' => 'JC-ORD-WH-1',
            'title' => 'Marcha Nissan Frontier',
            'slug' => 'marcha-nissan-frontier',
            'category' => 'Eléctrico y Sensores',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Frontier',
            'year_start' => 2018,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 1900.00,
            'stock' => 3,
            'weight_kg' => 4.0,
            'height_cm' => 20,
            'width_cm' => 20,
            'length_cm' => 20,
            'status' => 'published',
        ]);

        $order = Order::query()->create([
            'order_number' => 'JC-2026-00777',
            'customer_name' => 'Sofía Gómez',
            'customer_email' => 'sofia@example.com',
            'customer_phone' => '3785554433',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'items_subtotal' => 1900.00,
            'shipping_cost' => 0.0,
            'total' => 1900.00,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PENDING,
            'order_status' => Order::STATUS_PENDING,
            'payment_gateway' => Order::GATEWAY_MERCADOPAGO,
            'mercadopago_merchant_order_id' => 'ORD01TESTWEBHOOK777',
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_title' => $product->title,
            'product_sku' => $product->sku,
            'unit_price' => 1900.00,
            'quantity' => 1,
            'subtotal' => 1900.00,
            'warranty_days' => 7,
        ]);

        Http::fake([
            'https://api.mercadopago.com/v1/orders/ORD01TESTWEBHOOK777' => Http::response([
                'id' => 'ORD01TESTWEBHOOK777',
                'status' => 'processed',
                'status_detail' => 'accredited',
                'external_reference' => 'JC-2026-00777',
                'total_paid_amount' => '1900.00',
                'currency' => 'MXN',
                'transactions' => [
                    'payments' => [
                        [
                            'id' => 'PAY01TEST999',
                            'status' => 'processed',
                            'payment_method' => [
                                'id' => 'master',
                                'type' => 'credit_card',
                                'installments' => 3,
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $secret = 'test_wh_secret_orders';
        config()->set('mercadopago.webhook_secret', $secret);
        $ts = (string) now()->timestamp;
        $requestId = 'req-ord-webhook-777';
        $manifest = "id:ord01testwebhook777;request-id:{$requestId};ts:{$ts};";
        $v1 = hash_hmac('sha256', $manifest, $secret);

        $this->withHeaders([
            'x-signature' => "ts={$ts},v1={$v1}",
            'x-request-id' => $requestId,
        ])->postJson('/api/webhooks/mercadopago', [
            'id' => 'wh_evt_1',
            'live_mode' => false,
            'type' => 'order',
            'data' => [
                'id' => 'ORD01TESTWEBHOOK777',
            ],
        ])->assertOk()->assertJson(['status' => 'success']);

        $order->refresh();
        $this->assertTrue($order->isPaid());
        $this->assertSame(Order::STATUS_PREPARING, $order->order_status);
        $this->assertSame('PAY01TEST999', $order->mercadopago_payment_id);
        $this->assertSame('credit_card', $order->mercadopago_payment_type);
        $this->assertSame('ORD01TESTWEBHOOK777', $order->mercadopago_merchant_order_id);
        $this->assertSame(2, $product->fresh()->stock);
    }
}
