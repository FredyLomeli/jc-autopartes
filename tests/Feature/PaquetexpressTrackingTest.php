<?php

namespace Tests\Feature;

use App\Jobs\SyncPaquetexpressTrackingJob;
use App\Mail\OrderStatusUpdatedCustomerMail;
use App\Models\Order;
use App\Models\User;
use App\Services\AdminOrderService;
use App\Services\CompanySettingService;
use App\Services\Shipping\PaquetexpressShipmentService;
use App\Services\Shipping\PaquetexpressTrackingCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PaquetexpressTrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Order $shippedOrder;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        config([
            'services.paquetexpress.env' => 'qa',
            'services.paquetexpress.base_url_qa' => 'https://qaglp.paquetexpress.com.mx',
            'services.paquetexpress.base_url_prod' => 'https://cc.paquetexpress.com.mx',
            'services.paquetexpress.timeout' => 12,
            'services.paquetexpress.rad.user' => 'TEST_RAD_USER',
            'services.paquetexpress.rad.password_base64' => base64_encode('TEST_RAD_PASS'),
            'services.paquetexpress.rad.client_id' => '99999999',
            'services.paquetexpress.tracking.token' => 'FAKE_STATIC_TRACKING_TOK',
            'services.paquetexpress.tracking.cache_ttl' => 300,
        ]);

        $settings = app(CompanySettingService::class);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ENV, 'qa', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED, '0', ['group' => 'shipping', 'type' => 'boolean']);

        $this->shippedOrder = Order::query()->create([
            'order_number' => 'JC-2026-TRK01',
            'customer_name' => 'Carlos Méndez',
            'customer_email' => 'carlos@ejemplo.com',
            'customer_phone' => '3312345678',
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'shipping_address' => 'Av. Vallarta #1450',
            'shipping_neighborhood' => 'Americana',
            'shipping_city' => 'Guadalajara',
            'shipping_state' => 'Jalisco',
            'shipping_postal_code' => '44160',
            'items_subtotal' => 2500.00,
            'shipping_cost' => 320.00,
            'total' => 2820.00,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_SHIPPED,
            'payment_gateway' => Order::GATEWAY_MERCADOPAGO,
            'paid_at' => now(),
            'metadata' => [
                'delivery_variant' => 'domicilio',
                'tracking_carrier' => 'Paquetexpress',
                'tracking_number' => '11199900011',
                'paquetexpress_shipment' => [
                    'status' => 'active',
                    'tracking_number' => '11199900011',
                    'folio_letter_porte' => 'TPT01WE0000999',
                    'env' => 'qa',
                    'delivery_variant' => 'domicilio',
                    'packages_count' => 1,
                ],
            ],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    private function trackingResponse(array $events): array
    {
        return [
            'header' => null,
            'body' => [
                'request' => null,
                'response' => [
                    'success' => true,
                    'messages' => null,
                    'data' => $events,
                    'objectDTO' => null,
                    'time' => '132.0 miliseconds',
                ],
            ],
        ];
    }

    public function test_fetches_tracking_history_maps_statuses_cleans_strings_and_caches(): void
    {
        Http::fake([
            'https://qaglp.paquetexpress.com.mx/ptxws/rest/api/v3/guia/historico/*' => Http::response($this->trackingResponse([
                [
                    'fecha' => ' 27 De Diciembre Del 2026',
                    'hora' => '10:00',
                    'sucursal' => 'Tepatitlán',
                    'status' => 'Documentación WEB',
                    'eventoId' => 'SWB',
                    'eventoDescripcion' => 'null',
                    'sucursalOrigen' => 'TPT01',
                    'promesa' => ' 29 de Diciembre del 2026',
                    'ciudadDestino' => 'Guadalajara, Jalisco, Mexico',
                    'ciudadEvento' => 'Tepatitlán, Jalisco, Mexico',
                    'guia' => 'TPT01WE0000999',
                    'rastreo' => '11199900011',
                    'referencia' => 'JC-2026-TRK01',
                    'tipoEntrega' => 'ENT_EAD',
                    'fechahora' => 1798387200000,
                ],
                [
                    'fecha' => ' 27 De Diciembre Del 2026',
                    'hora' => '18:00',
                    'sucursal' => 'Guadalajara',
                    'status' => 'Validación de Tarifas',
                    'eventoId' => 'CRT',
                    'eventoDescripcion' => 'Peso real 6.5 kg',
                    'promesa' => ' 29 de Diciembre del 2026',
                    'ciudadEvento' => 'Guadalajara, Jalisco, Mexico',
                    'fechahora' => 1798416000000,
                ],
                [
                    'fecha' => ' 28 De Diciembre Del 2026',
                    'hora' => '09:30',
                    'sucursal' => 'Guadalajara',
                    'status' => 'Mercancía En Tránsito',
                    'eventoId' => 'TRN',
                    'eventoDescripcion' => 'null',
                    'promesa' => ' 29 de Diciembre del 2026',
                    'ciudadEvento' => 'Tlaquepaque, Jalisco, Mexico',
                    'fechahora' => 1798471800000,
                ],
                [
                    'fecha' => ' 29 De Diciembre Del 2026',
                    'hora' => '13:15',
                    'sucursal' => 'Guadalajara',
                    'status' => 'Mercancía Entregada A Domicilio, recibió Juan Pérez',
                    'eventoId' => 'HDC',
                    'eventoDescripcion' => 'null',
                    'promesa' => ' 29 de Diciembre del 2026',
                    'ciudadEvento' => 'Guadalajara, Jalisco, Mexico',
                    'fechahora' => 1798571700000,
                ],
            ]), 200),
        ]);

        $service = app(PaquetexpressShipmentService::class);
        $first = $service->fetchTrackingHistory('11199900011', 'qa', false);

        $this->assertTrue($first['ok']);
        $this->assertFalse($first['from_cache']);
        $this->assertSame('dedicated_token', $first['auth_mode']);
        $this->assertTrue($first['summary']['is_delivered']);
        $this->assertTrue($first['summary']['has_rate_adjustment']);
        $this->assertSame(5, $first['summary']['progress_step']);
        $this->assertSame('29 de Diciembre del 2026', $first['summary']['promise_date']);
        $this->assertSame('domicilio', $first['summary']['delivery_type']);
        $this->assertSame('Mercancía Entregada A Domicilio, recibió Juan Pérez', $first['summary']['latest_label']);
        $this->assertSame('HDC', $first['events'][0]['code']);
        $this->assertSame('27 De Diciembre Del 2026', $first['events'][3]['date']);
        $this->assertSame('Guía electrónica generada en Paquetexpress.', $first['events'][3]['description']);

        Http::assertSent(fn (HttpRequest $req) => str_contains($req->url(), '/ptxws/rest/api/v3/guia/historico/11199900011/FAKE_STATIC_TRACKING_TOK'));

        // Segunda llamada sin forceRefresh usa caché
        $second = $service->fetchTrackingHistory('11199900011', 'qa', false);
        $this->assertTrue($second['from_cache']);
        Http::assertSentCount(1);

        // forceRefresh vuelve a consultar API
        $third = $service->fetchTrackingHistory('11199900011', 'qa', true);
        $this->assertFalse($third['from_cache']);
        Http::assertSentCount(2);
    }

    public function test_falls_back_to_rad_login_jwt_when_dedicated_tracking_token_is_missing(): void
    {
        config(['services.paquetexpress.tracking.token' => '']);

        Http::fake([
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/loginv1/login' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => ['token' => 'FAKE_RAD_JWT']]],
            ], 200),
            'https://qaglp.paquetexpress.com.mx/ptxws/rest/api/v3/guia/historico/*' => Http::response($this->trackingResponse([]), 200),
        ]);

        $res = app(PaquetexpressShipmentService::class)->fetchTrackingHistory('11199900011', 'qa', true);

        $this->assertTrue($res['ok']);
        $this->assertSame('rad_login_jwt', $res['auth_mode']);
        $this->assertSame(0, $res['summary']['events_count']);
        Http::assertSent(fn (HttpRequest $req) => str_contains($req->url(), '/ptxws/rest/api/v3/guia/historico/11199900011/FAKE_RAD_JWT'));
    }

    public function test_reversal_after_delivery_clears_is_delivered_and_detects_exceptions(): void
    {
        $events = [
            array_merge(PaquetexpressTrackingCatalog::describeEvent('SWB'), ['epoch_ms' => 1000, 'date' => '27 Dic', 'time' => '10:00']),
            array_merge(PaquetexpressTrackingCatalog::describeEvent('HDC'), ['epoch_ms' => 3000, 'date' => '28 Dic', 'time' => '12:00']),
            array_merge(PaquetexpressTrackingCatalog::describeEvent('HCE'), ['epoch_ms' => 4000, 'date' => '28 Dic', 'time' => '13:00']),
        ];

        $summary = PaquetexpressTrackingCatalog::summarizeHistory($events);
        $this->assertFalse($summary['is_delivered']);
        $this->assertTrue($summary['is_cancelled']);
        $this->assertSame(4, $summary['progress_step']);

        foreach (['HDR', 'HNR', 'EXL'] as $exCode) {
            $exSummary = PaquetexpressTrackingCatalog::summarizeHistory([
                array_merge(PaquetexpressTrackingCatalog::describeEvent($exCode), ['epoch_ms' => 5000]),
            ]);
            $this->assertTrue($exSummary['has_exception'], "Expected {$exCode} to flag has_exception");
            $this->assertFalse($exSummary['is_delivered']);
        }
    }

    public function test_admin_can_refresh_tracking_and_sees_mark_delivered_flag(): void
    {
        Http::fake([
            'https://qaglp.paquetexpress.com.mx/ptxws/rest/api/v3/guia/historico/*' => Http::response($this->trackingResponse([
                [
                    'fecha' => '29 De Diciembre Del 2026',
                    'hora' => '14:00',
                    'sucursal' => 'Guadalajara',
                    'status' => 'Entregada en Sucursal, recibió Carlos',
                    'eventoId' => 'BDL',
                    'eventoDescripcion' => 'null',
                    'ciudadEvento' => 'Guadalajara, Jalisco',
                    'fechahora' => 1798574400000,
                ],
            ]), 200),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.tracking', $this->shippedOrder))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->shippedOrder->refresh();
        $this->assertTrue($this->shippedOrder->metadata['paquetexpress_tracking']['summary']['is_delivered']);

        $this->actingAs($this->admin)
            ->get(route('admin.orders.show', $this->shippedOrder))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Orders/Show')
                ->where('order.can_mark_delivered_from_tracking', true)
                ->where('order.paquetexpress_tracking.summary.latest_code', 'BDL')
                ->where('paquetexpressMeta.has_tracking_credentials', true)
            );
    }

    public function test_scheduled_sync_job_respects_auto_mark_delivered_setting(): void
    {
        Mail::fake();

        Http::fake([
            'https://qaglp.paquetexpress.com.mx/ptxws/rest/api/v3/guia/historico/*' => Http::response($this->trackingResponse([
                [
                    'fecha' => '29 De Diciembre Del 2026',
                    'hora' => '15:00',
                    'sucursal' => 'Guadalajara',
                    'status' => 'Mercancía Entregada A Domicilio',
                    'eventoId' => 'HDC',
                    'ciudadEvento' => 'Guadalajara, Jalisco',
                    'fechahora' => 1798578000000,
                ],
            ]), 200),
        ]);

        $settings = app(CompanySettingService::class);
        $adminOrderService = app(AdminOrderService::class);

        // 1. Auto-entregado apagado -> permanece shipped y no envía correo
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED, '0', ['group' => 'shipping', 'type' => 'boolean']);
        (new SyncPaquetexpressTrackingJob(10))->handle($settings, $adminOrderService);

        $this->assertSame(Order::STATUS_SHIPPED, $this->shippedOrder->fresh()->order_status);
        Mail::assertNothingSent();

        // 2. Auto-entregado encendido -> pasa a delivered y notifica por correo
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_AUTO_MARK_DELIVERED, '1', ['group' => 'shipping', 'type' => 'boolean']);
        Cache::flush();
        (new SyncPaquetexpressTrackingJob(10))->handle($settings, $adminOrderService);

        $this->assertSame(Order::STATUS_DELIVERED, $this->shippedOrder->fresh()->order_status);
        Mail::assertSent(OrderStatusUpdatedCustomerMail::class, fn ($m) => $m->hasTo('carlos@ejemplo.com'));
    }

    public function test_public_tracking_lookup_signed_url_and_privacy_filtering(): void
    {
        Http::fake([
            'https://qaglp.paquetexpress.com.mx/ptxws/rest/api/v3/guia/historico/*' => Http::response($this->trackingResponse([
                [
                    'fecha' => '27 De Diciembre Del 2026',
                    'hora' => '10:00',
                    'status' => 'Documentación WEB',
                    'eventoId' => 'SWB',
                    'ciudadEvento' => 'Tepatitlán, Jalisco',
                    'fechahora' => 1798387200000,
                ],
                [
                    'fecha' => '27 De Diciembre Del 2026',
                    'hora' => '12:00',
                    'status' => 'RAD No Realizada',
                    'eventoId' => 'HNR',
                    'ciudadEvento' => 'Tepatitlán, Jalisco',
                    'fechahora' => 1798394400000,
                ],
                [
                    'fecha' => '27 De Diciembre Del 2026',
                    'hora' => '18:00',
                    'status' => 'Validación de Tarifas',
                    'eventoId' => 'CRT',
                    'eventoDescripcion' => 'Ajuste interno peso real',
                    'ciudadEvento' => 'Guadalajara, Jalisco',
                    'fechahora' => 1798416000000,
                ],
                [
                    'fecha' => '28 De Diciembre Del 2026',
                    'hora' => '08:00',
                    'status' => 'Mercancía En Tránsito',
                    'eventoId' => 'TRN',
                    'ciudadEvento' => 'Guadalajara, Jalisco',
                    'fechahora' => 1798466400000,
                ],
            ]), 200),
        ]);

        // 1. Verificación incorrecta es rechazada
        $this->post(route('public.tracking.lookup'), [
            'order_number' => 'JC-2026-TRK01',
            'verification' => 'otro@correo.com',
        ])->assertRedirect(route('public.tracking.index'))->assertSessionHasErrors('lookup');

        // 2. Verificación por correo (case-insensitive)
        $byEmail = $this->post(route('public.tracking.lookup'), [
            'order_number' => 'jc-2026-trk01',
            'verification' => 'CARLOS@EJEMPLO.COM',
        ]);
        $byEmail->assertOk()
            ->assertSee('JC-2026-TRK01')
            ->assertSee('Guadalajara, Jalisco')
            ->assertSee('En tránsito')
            ->assertDontSee('Validación de tarifas')
            ->assertDontSee('Ajuste interno peso real')
            ->assertDontSee('RAD No Realizada')
            ->assertDontSee('Recolección no realizada')
            ->assertDontSee('Av. Vallarta #1450')
            ->assertDontSee('3312345678')
            ->assertDontSee('carlos@ejemplo.com');

        // 3. Verificación por últimos 4 dígitos del teléfono
        $this->post(route('public.tracking.lookup'), [
            'order_number' => 'JC-2026-TRK01',
            'verification' => '5678',
        ])->assertOk()->assertSee('En tránsito');

        // 4. Correo de estatus SHIPPED incluye URL firmada válida
        $mailHtml = (new OrderStatusUpdatedCustomerMail($this->shippedOrder))->render();
        $this->assertStringContainsString('Rastrear mi Envío en Línea', $mailHtml);
        $this->assertStringContainsString('signature=', $mailHtml);

        $signedUrl = URL::signedRoute('public.tracking.index', ['order' => 'JC-2026-TRK01']);
        $this->get($signedUrl)
            ->assertOk()
            ->assertSee('JC-2026-TRK01')
            ->assertSee('En tránsito')
            ->assertDontSee('Av. Vallarta #1450');
    }
}
