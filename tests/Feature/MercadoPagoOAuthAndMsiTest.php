<?php

namespace Tests\Feature;

use App\Models\MarketplaceToken;
use App\Models\Product;
use App\Models\User;
use App\Services\CompanySettingService;
use App\Services\Payments\MercadoPagoOAuthService;
use App\Services\Payments\MercadoPagoPaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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
            'https://api.mercadopago.com/checkout/preferences' => Http::response([
                'id' => 'pref_oauth_123',
                'init_point' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_oauth_123',
                'sandbox_init_point' => 'https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_oauth_123',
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

        // 1. MSI desactivado por defecto -> installments: 1
        $gateway->createCheckoutPreference($payload);

        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer APP_USR-LIVE-OAUTH-TOKEN')
                && ($request->data()['payment_methods']['installments'] ?? null) === 1
                && str_contains((string) ($request->data()['notification_url'] ?? ''), '/api/webhooks/mercadopago');
        });

        // 2. Activar 6 MSI desde SettingsController
        $this->actingAs($admin)->put('/admin/ajustes', [
            'settings' => [
                CompanySettingService::KEY_MP_MSI_ENABLED => '1',
                CompanySettingService::KEY_MP_MSI_MAX_INSTALLMENTS => '6',
            ],
        ])->assertRedirect();

        Http::fake([
            'https://api.mercadopago.com/checkout/preferences' => Http::response([
                'id' => 'pref_msi_6',
                'init_point' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_msi_6',
                'sandbox_init_point' => 'https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_msi_6',
            ], 201),
        ]);

        $gateway->createCheckoutPreference($payload);

        Http::assertSent(function ($request) {
            return ($request->data()['payment_methods']['installments'] ?? null) === 6;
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
}
