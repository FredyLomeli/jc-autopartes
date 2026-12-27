<?php

namespace Tests\Feature;

use App\Contracts\PaymentGateway;
use App\Contracts\ShippingQuoteProvider;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CompanySettingService;
use App\Services\Shipping\PaquetexpressQuoteProvider;
use App\Services\Shipping\ShippingQuoteManager;
use App\Services\Shipping\SimulatedPaquetexpressQuoteProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaquetexpressQuoteProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'services.paquetexpress.env' => 'qa',
            'services.paquetexpress.base_url_qa' => 'https://qaglp.paquetexpress.com.mx',
            'services.paquetexpress.base_url_prod' => 'https://cc.paquetexpress.com.mx',
            'services.paquetexpress.timeout' => 12,
            'services.paquetexpress.cache_ttl' => 300,
            'services.paquetexpress.default_shp_code' => '2',
            'services.paquetexpress.heavy_shp_code' => '2',
            'services.paquetexpress.quoter.user' => 'TEST_QUOTER_USER',
            'services.paquetexpress.quoter.password' => 'TEST_QUOTER_PASS',
            'services.paquetexpress.quoter.type' => 1,
            'services.paquetexpress.quoter.token' => 'TEST_QUOTER_CONTRACT_TOKEN',
        ]);

        $settings = app(CompanySettingService::class);
        $settings->set(CompanySettingService::KEY_SHIPPING_MODE, 'paquetexpress', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ENV, 'qa', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_ZIP, '47656', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_COLONY, 'LOS ADOBES', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_INSURANCE_ENABLED, '0', ['group' => 'shipping', 'type' => 'boolean']);
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $messages
     * @return array<string, mixed>
     */
    private function successPayload(float $total = 643.17, string $slabNo = 'T6', ?array $messages = null, float $insuranceAmt = 0.0): array
    {
        return [
            'header' => null,
            'body' => [
                'request' => null,
                'response' => [
                    'success' => true,
                    'messages' => $messages,
                    'data' => [
                        'clientAddrOrig' => ['zipCode' => '47656', 'colonyName' => 'LOS ADOBES', 'branch' => 'TEP01', 'zone' => 'CENTRO'],
                        'clientAddrDest' => ['zipCode' => '44100', 'colonyName' => 'CENTRO', 'branch' => 'GDL01', 'zone' => 'SECTOR 1'],
                        'quotations' => [
                            [
                                'id' => 'STD-T',
                                'serviceType' => 'ST',
                                'serviceName' => 'Standard',
                                'serviceInfoDescr' => 'Entrega estimada en 2 días',
                                'promiseDate' => '2026-12-29',
                                'promiseDateDaysQty' => 2,
                                'shipmentDetail' => [
                                    'shipments' => [
                                        ['sequence' => 1, 'slabNo' => $slabNo, 'convenio' => 'Y'],
                                    ],
                                ],
                                'services' => [
                                    'invTypeAmt' => $insuranceAmt,
                                ],
                                'amount' => [
                                    'shpAmnt' => 456.03,
                                    'discAmnt' => 0.09,
                                    'srvcAmnt' => 114.25,
                                    'subTotlAmnt' => 570.19,
                                    'taxAmnt' => 91.22,
                                    'taxRetAmnt' => 18.24,
                                    'totalAmnt' => $total,
                                ],
                            ],
                        ],
                    ],
                    'time' => '1850.0 miliseconds',
                ],
            ],
        ];
    }

    public function test_quotes_domicilio_and_ocurre_with_expected_payload_and_breakdown(): void
    {
        Http::fake([
            'https://qaglp.paquetexpress.com.mx/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation' => Http::response($this->successPayload(643.17), 200),
        ]);

        $provider = app(PaquetexpressQuoteProvider::class);
        $packages = [['quantity' => 1, 'weight_kg' => 12.5, 'length_cm' => 40, 'width_cm' => 30, 'height_cm' => 25]];

        $domicilio = $provider->quote('44100', $packages, 'domicilio', ['declared_value' => 3000.0]);
        $this->assertTrue($domicilio['valid']);
        $this->assertFalse($domicilio['is_simulated']);
        $this->assertTrue($domicilio['tax_included']);
        $this->assertFalse($domicilio['insurance_applied']);
        $this->assertSame(643.17, $domicilio['cost']);
        $this->assertSame('STD-T', $domicilio['service_id']);
        $this->assertSame('T6', $domicilio['breakdown']['slab_no']);
        $this->assertTrue($domicilio['breakdown']['agreement']);

        Http::assertSent(function (HttpRequest $req) {
            $data = $req->data()['body']['request']['data'];
            $sec = $req->data()['header']['security'];

            return $sec['user'] === 'TEST_QUOTER_USER'
                && $sec['type'] === 1
                && $data['clientAddrOrig']['zipCode'] === '47656'
                && $data['clientAddrOrig']['colonyName'] === 'LOS ADOBES'
                && $data['clientAddrDest']['zipCode'] === '44100'
                && $data['services']['dlvyType'] === '1'
                && $data['services']['radType'] === '1'
                && $data['services']['invType'] === 'N'
                && $data['services']['totlDeclVlue'] === 0
                && $data['quoteServices'] === ['ST'];
        });

        $ocurre = $provider->quote('44100', $packages, 'ocurre', ['colony_name' => 'Servicio Ocurre']);
        $this->assertTrue($ocurre['valid']);
        Http::assertSent(fn (HttpRequest $req) => $req->data()['body']['request']['data']['services']['dlvyType'] === '0'
            && $req->data()['body']['request']['data']['clientAddrDest']['colonyName'] === 'CENTRO');
    }

    public function test_insurance_toggle_sends_type_a_and_falls_back_on_error_37(): void
    {
        app(CompanySettingService::class)->set(
            CompanySettingService::KEY_PAQUETEXPRESS_INSURANCE_ENABLED,
            '1',
            ['group' => 'shipping', 'type' => 'boolean']
        );

        Http::fakeSequence('https://qaglp.paquetexpress.com.mx/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation')
            ->push([
                'body' => [
                    'response' => [
                        'success' => false,
                        'messages' => [
                            ['code' => '37', 'description' => 'MONTO ASEGURADO NO PERMITIDO PARA OPERADOR LOGISTICO', 'typeError' => 'ERROR'],
                        ],
                        'data' => null,
                    ],
                ],
            ], 200)
            ->push($this->successPayload(710.00, 'T3', [['code' => '43', 'description' => 'EL DOMICILIO DESTINO ES ZONA EXTENDIDA', 'typeError' => 'INFO']]), 200);

        $provider = app(PaquetexpressQuoteProvider::class);
        $quote = $provider->quote('99900', [['quantity' => 1, 'weight_kg' => 8, 'length_cm' => 30, 'width_cm' => 25, 'height_cm' => 20]], 'domicilio', [
            'declared_value' => 4500.00,
        ]);

        $this->assertTrue($quote['valid']);
        $this->assertFalse($quote['insurance_applied']);
        $this->assertTrue($quote['extended_zone']);
        $this->assertStringContainsString('no permite seguro adicional', $quote['notice']);
        Http::assertSentCount(2);

        $requests = Http::recorded();
        $this->assertSame('A', $requests[0][0]->data()['body']['request']['data']['services']['invType']);
        $this->assertSame(4500.0, $requests[0][0]->data()['body']['request']['data']['services']['totlDeclVlue']);
        $this->assertSame('N', $requests[1][0]->data()['body']['request']['data']['services']['invType']);
    }

    public function test_consolidates_more_than_six_distinct_packages_and_supports_heavy_t7(): void
    {
        Http::fake([
            'https://qaglp.paquetexpress.com.mx/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation' => Http::response($this->successPayload(1950.00, 'T7'), 200),
        ]);

        $packages = [];
        for ($i = 1; $i <= 8; $i++) {
            $packages[] = [
                'quantity' => 1,
                'weight_kg' => 10.0 + $i,
                'length_cm' => 30 + $i,
                'width_cm' => 25,
                'height_cm' => 20,
            ];
        }

        $quote = app(PaquetexpressQuoteProvider::class)->quote('64000', $packages, 'domicilio');
        $this->assertTrue($quote['valid']);
        $this->assertSame('T7', $quote['breakdown']['slab_no']);

        Http::assertSent(function (HttpRequest $req) {
            $shipments = $req->data()['body']['request']['data']['shipmentDetail']['shipments'];

            return count($shipments) === 6
                && $shipments[0]['sequence'] === 1
                && $shipments[5]['sequence'] === 6
                && $shipments[5]['weight'] === (16.0 + 17.0 + 18.0);
        });
    }

    public function test_maps_business_error_codes_46_42_and_44(): void
    {
        Http::fakeSequence('https://qaglp.paquetexpress.com.mx/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation')
            ->push(['body' => ['response' => ['success' => false, 'messages' => [['code' => '46', 'description' => 'NO OCURRE', 'typeError' => 'ERROR']]]]], 200)
            ->push(['body' => ['response' => ['success' => false, 'messages' => [['code' => '42', 'description' => 'NO T7 EN ZONA EXT', 'typeError' => 'ERROR']]]]], 200)
            ->push(['body' => ['response' => ['success' => false, 'messages' => [['code' => '44', 'description' => 'SIN COBERTURA', 'typeError' => 'ERROR']]]]], 200);

        $provider = app(PaquetexpressQuoteProvider::class);
        $pkg = [['quantity' => 1, 'weight_kg' => 80, 'length_cm' => 80, 'width_cm' => 60, 'height_cm' => 70]];

        $err46 = $provider->quote('44100', $pkg, 'ocurre', ['bypass_cache' => true]);
        $this->assertFalse($err46['valid']);
        $this->assertSame('46', $err46['error_code']);
        $this->assertStringContainsString('Ocurre', $err46['message']);

        $err42 = $provider->quote('44100', $pkg, 'domicilio', ['bypass_cache' => true]);
        $this->assertFalse($err42['valid']);
        $this->assertSame('42', $err42['error_code']);
        $this->assertStringContainsString('carga pesada', $err42['message']);

        $err44 = $provider->quote('99999', $pkg, 'domicilio', ['bypass_cache' => true]);
        $this->assertFalse($err44['valid']);
        $this->assertSame('44', $err44['error_code']);
        $this->assertStringContainsString('cobertura', $err44['message']);
    }

    public function test_caches_successful_quotations_and_manager_switches_safely(): void
    {
        Http::fake([
            'https://qaglp.paquetexpress.com.mx/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation' => Http::response($this->successPayload(555.00), 200),
        ]);

        $manager = app(ShippingQuoteManager::class);
        $this->assertInstanceOf(PaquetexpressQuoteProvider::class, $manager->activeProvider());

        $pkg = [['quantity' => 1, 'weight_kg' => 5, 'length_cm' => 30, 'width_cm' => 25, 'height_cm' => 20]];
        $first = $manager->quote('44100', $pkg, 'domicilio');
        $second = $manager->quote('44100', $pkg, 'domicilio');
        $this->assertSame($first['cost'], $second['cost']);
        Http::assertSentCount(1);

        // Si se cambia a modo simulado, vuelve a SimulatedPaquetexpressQuoteProvider
        app(CompanySettingService::class)->set(CompanySettingService::KEY_SHIPPING_MODE, 'simulated', ['group' => 'shipping', 'type' => 'string']);
        $this->assertInstanceOf(SimulatedPaquetexpressQuoteProvider::class, $manager->activeProvider());

        // Si se pone paquetexpress pero faltan credenciales en .env, cae seguro a simulado
        app(CompanySettingService::class)->set(CompanySettingService::KEY_SHIPPING_MODE, 'paquetexpress', ['group' => 'shipping', 'type' => 'string']);
        config(['services.paquetexpress.quoter.token' => '']);
        $this->assertInstanceOf(SimulatedPaquetexpressQuoteProvider::class, $manager->activeProvider());
    }

    public function test_checkout_uses_real_provider_without_double_iva_and_blocks_order_when_quote_fails(): void
    {
        $product = Product::query()->create([
            'sku' => 'PQX-CHK-01',
            'title' => 'Faro Mazda 3 2019',
            'slug' => 'faro-mazda-3-2019',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Mazda',
            'vehicle_model' => '3',
            'year_start' => 2019,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => 2000.00,
            'stock' => 2,
            'weight_kg' => 3.5,
            'height_cm' => 30,
            'width_cm' => 35,
            'length_cm' => 60,
            'status' => 'published',
        ]);

        Http::fakeSequence('https://qaglp.paquetexpress.com.mx/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation')
            ->push($this->successPayload(500.00), 200)
            ->push(['body' => ['response' => ['success' => false, 'messages' => [['code' => '44', 'description' => 'SIN COBERTURA', 'typeError' => 'ERROR']]]]], 200);

        $gatewayMock = $this->createMock(PaymentGateway::class);
        $gatewayMock->expects($this->once())
            ->method('createCheckoutPreference')
            ->willReturn([
                'id' => 'pref_pqx_1',
                'init_point' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_pqx_1',
                'sandbox_init_point' => 'https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_pqx_1',
                'external_reference' => 'JC-TEST',
            ]);
        $this->app->instance(PaymentGateway::class, $gatewayMock);

        $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1]);

        $response = $this->post(route('checkout.store'), [
            'customer_name' => 'Carlos Méndez',
            'customer_phone' => '3312345678',
            'customer_email' => 'carlos@ejemplo.com',
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'delivery_variant' => 'domicilio',
            'shipping_postal_code' => '44100',
            'shipping_address' => 'Av. Vallarta 1000',
            'shipping_neighborhood' => 'Americana',
            'shipping_city' => 'Guadalajara',
            'shipping_state' => 'Jalisco',
            'requires_invoice' => '1',
            'billing_rfc' => 'XAXX010101000',
            'billing_name' => 'Carlos Méndez',
            'billing_tax_regime' => '612',
            'billing_cfdi_use' => 'G03',
            'billing_postal_code' => '44100',
        ]);

        $response->assertRedirect('https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_pqx_1');

        $order = Order::query()->firstOrFail();
        $this->assertSame(500.00, $order->shipping_cost);
        // IVA 16% solo sobre $2,000.00 = $320.00; envío $500.00 sin doble IVA -> total $2,820.00
        $this->assertSame(320.00, $order->taxAmount());
        $this->assertSame(2820.00, (float) $order->total);
        $this->assertSame('STD-T', $order->metadata['shipping_quote']['service_id'] ?? null);
        $this->assertFalse($order->metadata['shipping_quote']['is_simulated'] ?? true);

        // Si la cotización falla (código 44), bloquea el pedido en vez de cobrar $0 de envío
        $failResp = $this->post(route('checkout.store'), [
            'customer_name' => 'Carlos Méndez',
            'customer_phone' => '3312345678',
            'customer_email' => 'carlos@ejemplo.com',
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'delivery_variant' => 'domicilio',
            'shipping_postal_code' => '99999',
            'shipping_address' => 'Calle 1',
            'shipping_neighborhood' => 'Colonia',
            'shipping_city' => 'Ciudad',
            'shipping_state' => 'Jalisco',
        ]);

        $failResp->assertRedirect(route('checkout.index'));
        $failResp->assertSessionHas('error');
        $this->assertSame(1, Order::query()->count());
        $this->assertInstanceOf(ShippingQuoteManager::class, app(ShippingQuoteProvider::class));
    }

    public function test_admin_can_save_paquetexpress_settings_and_run_test_quote_without_changing_mode(): void
    {
        $admin = User::factory()->create();

        app(CompanySettingService::class)->set(CompanySettingService::KEY_SHIPPING_MODE, 'simulated', ['group' => 'shipping', 'type' => 'string']);

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), [
                'settings' => [
                    'shipping_mode' => 'simulated',
                    'paquetexpress_env' => 'qa',
                    'paquetexpress_origin_zip' => '47656',
                    'paquetexpress_origin_colony' => 'Los Adobes',
                    'paquetexpress_insurance_enabled' => '1',
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $cfg = app(CompanySettingService::class)->getPaquetexpressConfig();
        $this->assertSame('simulated', $cfg['mode']);
        $this->assertTrue($cfg['insurance_enabled']);
        $this->assertSame('LOS ADOBES', $cfg['origin_colony']);

        Http::fake([
            'https://qaglp.paquetexpress.com.mx/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation' => Http::response($this->successPayload(488.50, 'T1', null, 13.95), 200),
        ]);

        $res = $this->actingAs($admin)
            ->postJson(route('admin.settings.paquetexpress.test-quote'), [
                'postal_code' => '44100',
                'colony_name' => 'CENTRO',
                'delivery_variant' => 'domicilio',
                'weight_kg' => 10,
                'length_cm' => 40,
                'width_cm' => 30,
                'height_cm' => 25,
                'declared_value' => 2500,
                'insurance_enabled' => true,
                'env' => 'qa',
            ]);

        $res->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('quote.cost', 488.5)
            ->assertJsonPath('quote.insurance_applied', true)
            ->assertJsonPath('quote.is_simulated', false);

        // El modo público sigue siendo simulado
        $this->assertSame('simulated', app(CompanySettingService::class)->getPaquetexpressConfig()['mode']);
    }
}
