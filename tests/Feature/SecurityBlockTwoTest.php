<?php

namespace Tests\Feature;

use App\Contracts\PaymentGateway;
use App\Contracts\ShippingLabelProvider;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Public\OrderTrackingController;
use App\Models\Customer;
use App\Models\HomeBanner;
use App\Models\Order;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\CompanySettingService;
use App\Services\MercadoLibre\MercadoLibrePublishMetadataService;
use App\Services\ProductDimensionsAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SecurityBlockTwoTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'order_number' => 'JC-2026-S2001',
            'customer_name' => 'Cliente Seguridad',
            'customer_email' => 'cliente@seguridad.test',
            'customer_phone' => '3781234567',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            'payment_status' => Order::PAYMENT_PENDING,
            'order_status' => Order::STATUS_PENDING,
            'items_subtotal' => 500,
            'shipping_cost' => 0,
            'discount_amount' => 0,
            'total' => 500,
        ], $overrides));
    }

    public function test_seg10_order_tracking_rate_limits_per_order_number_and_clears_on_success(): void
    {
        $orderA = $this->makeOrder([
            'order_number' => 'JC-2026-BLK01',
            'customer_email' => 'uno@test.com',
            'customer_phone' => '3781112233',
        ]);
        $orderB = $this->makeOrder([
            'order_number' => 'JC-2026-BLK02',
            'customer_email' => 'dos@test.com',
            'customer_phone' => '3784445566',
        ]);

        for ($i = 0; $i < OrderTrackingController::ORDER_MAX_ATTEMPTS; $i++) {
            $this->post(route('public.tracking.lookup'), [
                'order_number' => $orderA->order_number,
                'verification' => '0000',
            ])->assertRedirect(route('public.tracking.index'));
        }

        // Sexto intento sobre el folio bloqueado falla por rate limit incluso con dato correcto
        $this->post(route('public.tracking.lookup'), [
            'order_number' => strtolower($orderA->order_number),
            'verification' => '2233',
        ])
            ->assertRedirect(route('public.tracking.index'))
            ->assertSessionHasErrors('lookup');

        $errors = session('errors');
        $this->assertStringContainsString('Demasiados intentos fallidos', $errors->first('lookup'));

        // Otro folio sigue operativo de manera independiente
        $this->post(route('public.tracking.lookup'), [
            'order_number' => $orderB->order_number,
            'verification' => '5566',
        ])->assertOk();
    }

    public function test_seg11_url_and_google_maps_embed_allowlist_and_sanitization(): void
    {
        $this->assertTrue(CompanySettingService::isSafePublicUrl('https://jc-autopartes.frexal.net/refacciones'));
        $this->assertTrue(CompanySettingService::isSafePublicUrl('/refacciones', true));
        $this->assertFalse(CompanySettingService::isSafePublicUrl('/refacciones', false));
        $this->assertFalse(CompanySettingService::isSafePublicUrl('//evil.com/path', true));
        $this->assertFalse(CompanySettingService::isSafePublicUrl('/\\evil.com', true));
        $this->assertFalse(CompanySettingService::isSafePublicUrl('javascript:alert(1)', true));
        $this->assertFalse(CompanySettingService::isSafePublicUrl('data:text/html,<script>alert(1)</script>', false));

        $this->assertTrue(CompanySettingService::isSafeGoogleMapsEmbedUrl('https://www.google.com/maps/embed?pb=!1m18'));
        $this->assertTrue(CompanySettingService::isSafeGoogleMapsEmbedUrl('https://maps.google.com/maps?q=Tepatitlan&output=embed'));
        $this->assertTrue(CompanySettingService::isSafeGoogleMapsEmbedUrl('https://www.google.com.mx/maps/embed?pb=123'));
        $this->assertFalse(CompanySettingService::isSafeGoogleMapsEmbedUrl('http://www.google.com/maps/embed?pb=123'));
        $this->assertFalse(CompanySettingService::isSafeGoogleMapsEmbedUrl('https://evil.com/maps/embed?pb=123'));
        $this->assertFalse(CompanySettingService::isSafeGoogleMapsEmbedUrl('https://user:pass@www.google.com/maps/embed?pb=123'));
        $this->assertFalse(CompanySettingService::isSafeGoogleMapsEmbedUrl('https://www.google.com/search?q=maps'));

        Storage::fake('public');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $this->actingAs($admin)
            ->post(route('admin.banners.store'), [
                'title' => 'Banner Malicioso',
                'image' => UploadedFile::fake()->image('b.jpg', 100, 100),
                'button_text' => 'Ver',
                'button_url' => 'javascript:alert(1)',
                'is_active' => true,
            ])
            ->assertSessionHasErrors('button_url');

        $this->actingAs($admin)
            ->post(route('admin.banners.store'), [
                'title' => 'Banner Seguro',
                'image' => UploadedFile::fake()->image('ok.jpg', 100, 100),
                'button_text' => 'Ver catálogo',
                'button_url' => '/refacciones',
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), [
                'settings' => [
                    'contact_maps_embed' => 'https://evil.example/iframe',
                    'contact_maps_url' => 'javascript:alert(1)',
                    'social_facebook' => 'data:text/html,xss',
                ],
            ])
            ->assertSessionHasErrors([
                'settings.contact_maps_embed',
                'settings.contact_maps_url',
                'settings.social_facebook',
            ]);

        $this->actingAs($admin)
            ->post(route('admin.products.store'), [
                'sku' => 'SEG11-SKU',
                'title' => 'Faro prueba URL',
                'category' => 'Iluminación',
                'vehicle_brand' => 'Nissan',
                'vehicle_model' => 'Versa',
                'year_start' => 2020,
                'year_end' => 2022,
                'condition' => 'A',
                'price' => 1500,
                'stock' => 1,
                'status' => 'published',
                'mercadolibre_permalink' => 'javascript:alert(1)',
            ])
            ->assertSessionHasErrors('mercadolibre_permalink');

        // Defensa en profundidad en Blade si un dato malicioso ya existiera en BD
        HomeBanner::query()->create([
            'title' => 'Banner XSS',
            'image_path' => 'banners/xss.jpg',
            'button_text' => 'Click',
            'button_url' => 'javascript:alert(999)',
            'order' => 10,
            'is_active' => true,
        ]);
        SiteSetting::updateOrCreate(['key' => 'contact_maps_embed'], ['value' => 'https://evil.test/embed', 'group' => 'contact', 'type' => 'text', 'label' => 'Embed']);
        SiteSetting::updateOrCreate(['key' => 'contact_maps_url'], ['value' => 'javascript:alert(888)', 'group' => 'contact', 'type' => 'string', 'label' => 'Maps']);
        Cache::forget('jc_site_settings_all');

        $homeHtml = $this->get(route('home'))->assertOk()->getContent();
        $this->assertStringNotContainsString('javascript:alert(999)', $homeHtml);
        $this->assertStringNotContainsString('javascript:alert(888)', $homeHtml);
        $this->assertStringNotContainsString('https://evil.test/embed', $homeHtml);
    }

    public function test_seg12_inactive_user_cannot_login_or_use_existing_session(): void
    {
        $inactive = User::factory()->create([
            'email' => 'inactivo@jc.test',
            'password' => bcrypt('StrongPass123'),
            'role' => User::ROLE_ADMIN,
            'is_active' => false,
        ]);

        $this->post('/login', [
            'email' => $inactive->email,
            'password' => 'StrongPass123',
        ])
            ->assertSessionHasErrors('email');

        $this->assertGuest();

        $this->actingAs($inactive)->get('/dashboard')->assertForbidden();
        $this->assertGuest();

        $this->actingAs($inactive)->get('/profile')->assertForbidden();
        $this->assertGuest();

        $this->actingAs($inactive)->get('/admin')->assertForbidden();
        $this->assertGuest();

        $this->actingAs($inactive)->put('/password', [
            'current_password' => 'StrongPass123',
            'password' => 'AnotherStrong123',
            'password_confirmation' => 'AnotherStrong123',
        ])->assertForbidden();
        $this->assertGuest();
    }

    public function test_seg13_profile_destroy_route_and_controller_are_disabled(): void
    {
        $this->assertFalse(Route::has('profile.destroy'));

        $user = User::factory()->create(['role' => User::ROLE_SALES, 'is_active' => true]);
        $this->actingAs($user)->delete('/profile')->assertStatus(405);

        $controller = new ProfileController();
        $request = Request::create('/profile', 'DELETE');
        $request->setUserResolver(fn () => $user);

        try {
            $controller->destroy($request);
            $this->fail('Se esperaba excepción HTTP 403 en ProfileController::destroy().');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_seg14_ml_category_attributes_rejects_invalid_category_id(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $this->actingAs($admin)
            ->getJson('/admin/articulos/ml/categorias/invalid-cat/atributos')
            ->assertNotFound();

        $metadata = $this->createMock(MercadoLibrePublishMetadataService::class);
        $metadata->expects($this->never())->method('getRequiredAttributes');

        $controller = app(ProductController::class);
        $response = $controller->mercadoLibreCategoryAttributes('../users/me', $metadata);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['ok']);
    }

    public function test_seg15_csv_export_neutralizes_spreadsheet_formulas(): void
    {
        $this->assertSame("'=CMD|' /C calc'!A0", ProductDimensionsAuditService::escapeCsvCell("=CMD|' /C calc'!A0"));
        $this->assertSame("'+1+1", ProductDimensionsAuditService::escapeCsvCell('+1+1'));
        $this->assertSame("'-1+1", ProductDimensionsAuditService::escapeCsvCell('-1+1'));
        $this->assertSame("'@SUM(A1:A2)", ProductDimensionsAuditService::escapeCsvCell('@SUM(A1:A2)'));
        $this->assertSame("'\t=1+1", ProductDimensionsAuditService::escapeCsvCell("\t=1+1"));
        $this->assertSame("'\r=1+1", ProductDimensionsAuditService::escapeCsvCell("\r=1+1"));
        $this->assertSame('-12.5', ProductDimensionsAuditService::escapeCsvCell('-12.5'));
        $this->assertSame('Faro Izquierdo', ProductDimensionsAuditService::escapeCsvCell('Faro Izquierdo'));

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        Product::query()->create([
            'sku' => 'CSV-SAFE-1',
            'title' => '=HYPERLINK("http://evil.test","click")',
            'slug' => 'csv-safe-1',
            'category' => 'Motores',
            'vehicle_brand' => 'Ford',
            'vehicle_model' => 'Lobo',
            'year_start' => 2018,
            'year_end' => 2020,
            'condition' => 'A',
            'price' => 1000,
            'stock' => 1,
            'weight_kg' => 5,
            'length_cm' => 10,
            'width_cm' => 10,
            'height_cm' => 10,
            'status' => 'published',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.products.dimensions-audit.export', ['scope' => 'all']));
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK(", $csv);
    }

    public function test_seg16_crm_scopes_conversations_and_restricts_reassign_and_simulate_to_admin(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'area' => User::AREA_ADMIN, 'available_for_crm' => true]);
        $salesA = User::factory()->create(['role' => User::ROLE_SALES, 'area' => User::AREA_SALES, 'available_for_crm' => true]);
        $salesB = User::factory()->create(['role' => User::ROLE_SALES, 'area' => User::AREA_SALES, 'available_for_crm' => true]);

        $custMine = Customer::query()->create(['name' => 'Cliente A', 'phone' => '3310000001', 'normalized_phone' => '523310000001', 'source' => Customer::SOURCE_WHATSAPP]);
        $custUnassigned = Customer::query()->create(['name' => 'Cliente Libre', 'phone' => '3310000002', 'normalized_phone' => '523310000002', 'source' => Customer::SOURCE_WHATSAPP]);
        $custOther = Customer::query()->create(['name' => 'Cliente B', 'phone' => '3310000003', 'normalized_phone' => '523310000003', 'source' => Customer::SOURCE_WHATSAPP]);
        $custNew = Customer::query()->create(['name' => 'Cliente Nuevo', 'phone' => '3310000004', 'normalized_phone' => '523310000004', 'source' => Customer::SOURCE_WEB]);

        $convMine = WhatsAppConversation::query()->create(['customer_id' => $custMine->id, 'phone' => '523310000001', 'status' => WhatsAppConversation::STATUS_OPEN, 'assigned_user_id' => $salesA->id, 'assigned_area' => User::AREA_SALES, 'last_message_at' => now(), 'is_simulated' => true]);
        $convUnassigned = WhatsAppConversation::query()->create(['customer_id' => $custUnassigned->id, 'phone' => '523310000002', 'status' => WhatsAppConversation::STATUS_OPEN, 'assigned_user_id' => null, 'assigned_area' => User::AREA_SALES, 'last_message_at' => now(), 'is_simulated' => true]);
        $convOther = WhatsAppConversation::query()->create(['customer_id' => $custOther->id, 'phone' => '523310000003', 'status' => WhatsAppConversation::STATUS_OPEN, 'assigned_user_id' => $salesB->id, 'assigned_area' => User::AREA_SALES, 'last_message_at' => now(), 'is_simulated' => true]);

        // Asesor A solo ve su chat + sin asignar
        $this->actingAs($salesA)
            ->get(route('admin.crm.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/WhatsApp/Index')
                ->where('stats.total', 2)
                ->where('crmPermissions.can_reassign', false)
                ->where('crmPermissions.can_simulate_inbound', false)
                ->where('crmPermissions.can_view_all', false)
                ->has('conversations', 2)
                ->has('agents', 0)
            );

        // Asesor A recibe 403 al intentar acceder o actuar sobre chat de Asesor B
        $this->actingAs($salesA)->get(route('admin.crm.index', ['conversation' => $convOther->id]))->assertForbidden();
        $this->actingAs($salesA)->post(route('admin.crm.open-customer', $custOther))->assertForbidden();
        $this->actingAs($salesA)->post(route('admin.crm.send-message', $convOther), ['body' => 'Hola', 'message_type' => WhatsAppMessage::TYPE_TEXT])->assertForbidden();
        $this->actingAs($salesA)->post(route('admin.crm.mark-read', $convOther))->assertForbidden();
        $this->actingAs($salesA)->patch(route('admin.crm.update-assignment', $convMine), ['assigned_user_id' => $salesB->id])->assertForbidden();
        $this->actingAs($salesA)->post(route('admin.crm.simulate-inbound'), ['phone' => '3319998888', 'body' => 'Test'])->assertForbidden();

        // Al abrir una conversación nueva, un asesor no admin queda asignado a sí mismo
        $this->actingAs($salesA)->post(route('admin.crm.open-customer', $custNew))->assertRedirect();
        $newConv = WhatsAppConversation::query()->where('customer_id', $custNew->id)->firstOrFail();
        $this->assertSame($salesA->id, $newConv->assigned_user_id);

        // Admin ve todas y puede reasignar
        $this->actingAs($admin)
            ->get(route('admin.crm.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.total', 4)
                ->where('crmPermissions.can_reassign', true)
                ->where('crmPermissions.can_view_all', true)
            );

        $this->actingAs($admin)
            ->patch(route('admin.crm.update-assignment', $convUnassigned), ['assigned_user_id' => $salesB->id])
            ->assertRedirect();
        $this->assertSame($salesB->id, $convUnassigned->fresh()->assigned_user_id);
    }

    public function test_seg16_simulate_inbound_blocked_for_admin_when_meta_cloud_active(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'area' => User::AREA_ADMIN]);
        config([
            'services.whatsapp.phone_number_id' => '1234567890',
            'services.whatsapp.access_token' => 'token-real-demo',
        ]);
        SiteSetting::updateOrCreate(
            ['key' => CompanySettingService::KEY_WHATSAPP_MODE],
            ['value' => CompanySettingService::WHATSAPP_MODE_META_CLOUD, 'group' => 'whatsapp', 'type' => 'string', 'label' => 'Modo']
        );
        Cache::forget('jc_site_settings_all');

        $this->actingAs($admin)
            ->post(route('admin.crm.simulate-inbound'), [
                'phone' => '3312345678',
                'body' => 'Intento en modo real',
            ])
            ->assertForbidden();
    }

    public function test_seg17_logos_reject_svg_and_allow_raster_formats(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $svgContent = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $svgFile = UploadedFile::fake()->createWithContent('logo.svg', $svgContent);

        $this->actingAs($admin)
            ->post(route('admin.settings.logo.upload'), ['logo' => $svgFile])
            ->assertSessionHasErrors('logo');

        $this->actingAs($admin)
            ->post(route('admin.brand-logos.store'), [
                'name' => 'Marca SVG',
                'logo' => UploadedFile::fake()->createWithContent('brand.svg', $svgContent),
                'is_active' => true,
            ])
            ->assertSessionHasErrors('logo');

        $this->actingAs($admin)
            ->post(route('admin.settings.logo.upload'), [
                'logo' => UploadedFile::fake()->image('logo.png', 200, 80),
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->actingAs($admin)
            ->post(route('admin.brand-logos.store'), [
                'name' => 'Marca Segura',
                'logo' => UploadedFile::fake()->image('brand.webp', 160, 80),
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
    }

    public function test_seg20_team_member_enforces_strong_password_defaults(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $this->actingAs($admin)
            ->post(route('admin.team.store'), [
                'name' => 'Nuevo Ventas',
                'email' => 'debil@jc.test',
                'role' => User::ROLE_SALES,
                'area' => User::AREA_SALES,
                'is_active' => true,
                'available_for_crm' => true,
                'password' => 'password123',
            ])
            ->assertSessionHasErrors('password');

        $this->actingAs($admin)
            ->post(route('admin.team.store'), [
                'name' => 'Nuevo Ventas',
                'email' => 'fuerte@jc.test',
                'role' => User::ROLE_SALES,
                'area' => User::AREA_SALES,
                'is_active' => true,
                'available_for_crm' => true,
                'password' => 'StrongPass123',
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_seg21_orphan_controllers_are_removed(): void
    {
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Auth/RegisteredUserController.php'));
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Admin/PlaceholderModuleController.php'));
    }

    public function test_seg22_percentage_coupon_cannot_exceed_100_percent(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $this->actingAs($admin)
            ->post(route('admin.coupons.store'), [
                'code' => 'EXCESO150',
                'type' => 'percentage',
                'value' => 150,
            ])
            ->assertSessionHasErrors('value');

        $this->actingAs($admin)
            ->post(route('admin.coupons.store'), [
                'code' => 'TOPE100',
                'type' => 'percentage',
                'value' => 100,
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post(route('admin.coupons.store'), [
                'code' => 'FIJO250',
                'type' => 'fixed',
                'value' => 250,
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_seg23_mp_webhook_does_not_log_sensitive_headers_or_leak_exception_details(): void
    {
        Log::spy();

        $gateway = $this->createMock(PaymentGateway::class);
        $gateway->method('verifyWebhookSignature')->willReturn(false);
        $this->app->instance(PaymentGateway::class, $gateway);

        $this->postJson('/api/webhooks/mercadopago', ['type' => 'order', 'data' => ['id' => 'ORD123']], [
            'Authorization' => 'Bearer SECRET_DO_NOT_LOG',
            'Cookie' => 'session=SECRET_COOKIE',
            'x-request-id' => 'req-seg23',
        ])->assertStatus(401);

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context): bool {
                return str_contains($message, 'firma HMAC inválida')
                    && array_key_exists('x_signature_present', $context)
                    && ($context['x_request_id'] ?? null) === 'req-seg23'
                    && ! array_key_exists('headers', $context)
                    && ! str_contains(json_encode($context), 'SECRET_DO_NOT_LOG')
                    && ! str_contains(json_encode($context), 'SECRET_COOKIE');
            });
    }

    public function test_seg23_mp_webhook_exception_returns_generic_error_message(): void
    {
        $gateway = $this->createMock(PaymentGateway::class);
        $gateway->method('verifyWebhookSignature')->willReturn(true);
        $gateway->method('getPaymentDetails')->willThrowException(new \RuntimeException('SQLSTATE[HY000]: secret db detail'));
        $this->app->instance(PaymentGateway::class, $gateway);

        $this->postJson('/api/webhooks/mercadopago', [
            'type' => 'payment',
            'data' => ['id' => 'PAY999'],
        ])
            ->assertOk()
            ->assertJson([
                'status' => 'error_handled',
                'message' => 'Error interno al procesar la notificación.',
            ]);
    }

    public function test_seg23_paquetexpress_pdf_filename_is_sanitized_in_content_disposition(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $order = $this->makeOrder([
            'order_number' => 'JC-2026-PDF01',
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'payment_status' => Order::PAYMENT_PAID,
            'metadata' => ['paquetexpress_shipment' => ['status' => 'active', 'tracking_number' => 'TRK123', 'env' => 'qa']],
        ]);

        $provider = $this->createMock(ShippingLabelProvider::class);
        $provider->method('downloadLabelPdf')->willReturn([
            'ok' => true,
            'env' => 'qa',
            'content' => '%PDF-1.4 demo',
            'filename' => "CartaPorte-123\"\r\nX-Injected: evil.pdf",
            'content_type' => 'application/pdf',
        ]);
        $this->app->instance(ShippingLabelProvider::class, $provider);

        $response = $this->actingAs($admin)->get(route('admin.orders.paquetexpress.pdf', $order));
        $response->assertOk();

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('inline; filename="CartaPorte-123X-Injectedevil.pdf"', $disposition);
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
    }

    public function test_inertia_put_on_expired_session_redirects_via_inertia_location_instead_of_405(): void
    {
        $this->withHeader('X-Inertia', 'true')
            ->put('/admin/equipo/1', ['is_active' => true])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('login'));
    }

    public function test_standard_put_on_expired_session_redirects_to_login(): void
    {
        $this->put('/admin/equipo/1', ['is_active' => true])
            ->assertRedirect(route('login'));
    }
}
