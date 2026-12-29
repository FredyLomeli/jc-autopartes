<?php

namespace Tests\Feature;

use App\Mail\OrderStatusUpdatedCustomerMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\CompanySettingService;
use App\Services\Shipping\PaquetexpressShipmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PaquetexpressShipmentServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private Order $shippingOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        config([
            'services.paquetexpress.env' => 'qa',
            'services.paquetexpress.base_url_qa' => 'https://qaglp.paquetexpress.com.mx',
            'services.paquetexpress.base_url_prod' => 'https://cc.paquetexpress.com.mx',
            'services.paquetexpress.timeout' => 12,
            'services.paquetexpress.rad.user' => 'TEST_RAD_USER',
            'services.paquetexpress.rad.password_base64' => base64_encode('TEST_RAD_PASS'),
            'services.paquetexpress.rad.client_id' => '99999999',
        ]);

        $settings = app(CompanySettingService::class);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ENV, 'qa', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_ZIP, '47656', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_COLONY, 'LOS ADOBES', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_STREET, 'BERTHA PADILLA GUTIERREZ', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_ORIGIN_EXT_NUMBER, '2020', ['group' => 'shipping', 'type' => 'string']);
        $settings->set(CompanySettingService::KEY_PAQUETEXPRESS_DEFAULT_SAT_KEY, '01010101', ['group' => 'shipping', 'type' => 'string']);

        $this->product = Product::query()->create([
            'sku' => 'PQX-D3-01',
            'title' => 'Faro Toyota Corolla 2020',
            'slug' => 'faro-toyota-corolla-2020',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Toyota',
            'vehicle_model' => 'Corolla',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 3200.00,
            'stock' => 2,
            'weight_kg' => 3.5,
            'length_cm' => 60,
            'width_cm' => 35,
            'height_cm' => 28,
            'status' => 'published',
        ]);

        $this->shippingOrder = Order::query()->create([
            'order_number' => 'JC-2026-D3001',
            'customer_name' => 'María López',
            'customer_email' => 'maria@ejemplo.com',
            'customer_phone' => '3312345678',
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'shipping_address' => 'Av. Vallarta #1450',
            'shipping_neighborhood' => 'Americana',
            'shipping_city' => 'Guadalajara',
            'shipping_state' => 'Jalisco',
            'shipping_postal_code' => '44160',
            'items_subtotal' => 3200.00,
            'shipping_cost' => 450.00,
            'total' => 3650.00,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_READY_TO_SHIP,
            'payment_gateway' => Order::GATEWAY_MERCADOPAGO,
            'paid_at' => now(),
            'metadata' => ['delivery_variant' => 'domicilio'],
        ]);

        OrderItem::query()->create([
            'order_id' => $this->shippingOrder->id,
            'product_id' => $this->product->id,
            'product_title' => $this->product->title,
            'product_sku' => $this->product->sku,
            'unit_price' => 3200.00,
            'quantity' => 1,
            'subtotal' => 3200.00,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function guideFormPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'destination' => [
                'street' => 'Av. Vallarta',
                'ext_number' => '1450',
                'neighborhood' => 'Americana',
                'city' => 'Guadalajara',
                'state' => 'Jalisco',
                'postal_code' => '44160',
                'contact_name' => 'María López',
                'phone' => '3312345678',
                'email' => 'maria@ejemplo.com',
                'notes' => 'Entre Chapultepec y Marsella',
            ],
            'packages' => [
                [
                    'srvc_id' => 'PACKETS',
                    'product_id_sat' => '25170000',
                    'weight_kg' => 3.5,
                    'length_cm' => 60,
                    'width_cm' => 35,
                    'height_cm' => 28,
                    'quantity' => 1,
                    'content' => 'Faro Toyota Corolla 2020',
                ],
            ],
            'insurance_enabled' => false,
            'declared_value' => 3200.00,
            'mark_as_shipped' => false,
            'notify_customer' => false,
        ], $overrides);
    }

    public function test_split_street_and_number_helper(): void
    {
        $this->assertSame(
            ['street' => 'Bertha Padilla Gutierrez', 'ext_number' => '2020'],
            PaquetexpressShipmentService::splitStreetAndNumber('Bertha Padilla Gutierrez #2020')
        );
        $this->assertSame(
            ['street' => 'Av. Juárez', 'ext_number' => '123-A'],
            PaquetexpressShipmentService::splitStreetAndNumber('Av. Juárez No. 123-A')
        );
        $this->assertSame(
            ['street' => 'Camino Real', 'ext_number' => 'S/N'],
            PaquetexpressShipmentService::splitStreetAndNumber('Camino Real')
        );
    }

    public function test_admin_can_test_rad_login_and_handles_401(): void
    {
        Http::fakeSequence('https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/loginv1/login')
            ->push(['body' => ['response' => ['success' => true, 'data' => ['token' => 'JWT_FAKE_TOKEN'], 'time' => '450.0 miliseconds']]], 200)
            ->push(['body' => ['response' => ['success' => false, 'messages' => [['code' => '401', 'description' => 'Combinacion incorrecta', 'typeError' => 'ERROR']]]]], 200);

        $ok = $this->actingAs($this->admin)
            ->postJson(route('admin.settings.paquetexpress.test-rad-login'), ['env' => 'qa']);
        $ok->assertOk()->assertJsonPath('ok', true)->assertJsonPath('env', 'qa');

        $fail = $this->actingAs($this->admin)
            ->postJson(route('admin.settings.paquetexpress.test-rad-login'), ['env' => 'qa']);
        $fail->assertStatus(422)->assertJsonPath('ok', false);
    }

    public function test_creates_domicilio_guide_without_auto_shipping_and_preserves_tracking(): void
    {
        Mail::fake();

        Http::fake([
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/loginv1/login' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => ['token' => 'JWT_DOMICILIO']]],
            ], 200),
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/v1/guia' => Http::response([
                'body' => [
                    'response' => [
                        'success' => true,
                        'data' => '05169990001',
                        'objectDTO' => 'folioLetterPorte:TEP01WE0000123',
                        'additionalData' => ['creditAmnt' => 10000, 'subTotlAmnt' => 380.0, 'totalAmnt' => 440.8],
                        'time' => '750.0 miliseconds',
                    ],
                ],
            ], 200),
        ]);

        $res = $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.create', $this->shippingOrder), $this->guideFormPayload());

        $res->assertRedirect()->assertSessionHas('success');

        $order = $this->shippingOrder->fresh();
        $this->assertSame(Order::STATUS_READY_TO_SHIP, $order->order_status);
        $this->assertSame('Paquetexpress', $order->trackingCarrier());
        $this->assertSame('05169990001', $order->trackingNumber());
        $this->assertSame('TEP01WE0000123', $order->metadata['paquetexpress_shipment']['folio_letter_porte']);
        Mail::assertNothingSent();

        Http::assertSent(function (HttpRequest $req) {
            if (! str_ends_with($req->url(), '/rad/v1/guia')) {
                return false;
            }
            $data = $req->data()['body']['request']['data'][0];
            $services = array_column($data['listSrvcItemDTO'], 'srvcId');
            $item = $data['radSrvcItemDTOList'][0];

            return $data['billClntId'] === '99999999'
                && $data['typeSrvcId'] === 'STD-T'
                && $data['listRefs'][0]['grGuiaRefr'] === 'JC-2026-D3001'
                && $services === ['EAD', 'RAD']
                && $item['srvcId'] === 'PACKETS'
                && $item['productIdSAT'] === '25170000'
                && $item['weight'] === '3.5'
                && $item['qunt'] === '1';
        });
    }

    public function test_creates_ocurre_guide_with_insurance_and_optional_shipped_notification(): void
    {
        Mail::fake();

        $meta = $this->shippingOrder->metadata ?? [];
        $meta['delivery_variant'] = 'ocurre';
        $this->shippingOrder->update(['metadata' => $meta]);

        Http::fake([
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/loginv1/login' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => ['token' => 'JWT_OCURRE']]],
            ], 200),
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/v1/guia' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => '05169990002', 'objectDTO' => 'folioLetterPorte:TEP01WE0000124']],
            ], 200),
        ]);

        $res = $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.create', $this->shippingOrder), $this->guideFormPayload([
                'insurance_enabled' => true,
                'declared_value' => 3200.00,
                'mark_as_shipped' => true,
                'notify_customer' => true,
            ]));

        $res->assertRedirect()->assertSessionHas('success');

        $order = $this->shippingOrder->fresh();
        $this->assertSame(Order::STATUS_SHIPPED, $order->order_status);
        Mail::assertSent(OrderStatusUpdatedCustomerMail::class, fn ($m) => $m->hasTo('maria@ejemplo.com'));

        Http::assertSent(function (HttpRequest $req) {
            if (! str_ends_with($req->url(), '/rad/v1/guia')) {
                return false;
            }
            $data = $req->data()['body']['request']['data'][0];
            $services = array_column($data['listSrvcItemDTO'], 'srvcId');
            $inv = collect($data['listSrvcItemDTO'])->firstWhere('srvcId', 'INV');

            return ! in_array('EAD', $services, true)
                && in_array('RAD', $services, true)
                && $inv !== null
                && $inv['value1'] === '3200.00';
        });
    }

    public function test_downloads_letter_pdf_schedules_pickup_and_cancels_guide_preserving_history(): void
    {
        $meta = $this->shippingOrder->metadata ?? [];
        $meta['paquetexpress_shipment'] = [
            'status' => 'active',
            'tracking_number' => '05169990003',
            'folio_letter_porte' => 'TEP01WE0000125',
            'env' => 'qa',
            'delivery_variant' => 'domicilio',
            'packages_count' => 2,
            'pickup_order' => null,
        ];
        $meta['tracking_carrier'] = 'Paquetexpress';
        $meta['tracking_number'] = '05169990003';
        $this->shippingOrder->update(['metadata' => $meta]);

        Http::fake([
            'https://qaglp.paquetexpress.com.mx/wsReportPaquetexpress/GenCartaPorte*' => Http::response('%PDF-1.4 fake pdf content', 200, ['Content-Type' => 'application/pdf']),
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/loginv1/login' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => ['token' => 'JWT_ACTION']]],
            ], 200),
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/v1/order' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => 'OR213000575979']],
            ], 200),
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/v1/cancelguia' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => 'Cancelación exitosa']],
            ], 200),
        ]);

        // 1. PDF tamaño carta (sin measure=4x6)
        $pdfRes = $this->actingAs($this->admin)
            ->get(route('admin.orders.paquetexpress.pdf', $this->shippingOrder));
        $pdfRes->assertOk()->assertHeader('Content-Type', 'application/pdf');
        Http::assertSent(fn (HttpRequest $req) => str_contains($req->url(), 'trackingNoGen=05169990003')
            && ! str_contains($req->url(), 'measure=4x6'));

        // 2. Programar recolección
        $tomorrow = now('America/Mexico_City')->addDay()->format('Y-m-d');
        $pickupRes = $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.pickup', $this->shippingOrder), [
                'pickup_date' => $tomorrow,
                'hour_from' => '11:00',
                'hour_to' => '14:00',
            ]);
        $pickupRes->assertRedirect()->assertSessionHas('success');
        $this->assertSame(
            'OR213000575979',
            $this->shippingOrder->fresh()->metadata['paquetexpress_shipment']['pickup_order']['order_number']
        );

        // 3. Cancelar guía y guardar en historial
        $cancelRes = $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.cancel', $this->shippingOrder));
        $cancelRes->assertRedirect()->assertSessionHas('success');

        $freshMeta = $this->shippingOrder->fresh()->metadata;
        $this->assertNull($freshMeta['paquetexpress_shipment']);
        $this->assertArrayNotHasKey('tracking_number', $freshMeta);
        $this->assertCount(1, $freshMeta['paquetexpress_shipment_history']);
        $this->assertSame('cancelled', $freshMeta['paquetexpress_shipment_history'][0]['status']);
        $this->assertSame('05169990003', $freshMeta['paquetexpress_shipment_history'][0]['tracking_number']);
    }

    public function test_blocks_guide_creation_for_pickup_orders(): void
    {
        $pickupOrder = Order::query()->create([
            'order_number' => 'JC-2026-PICK1',
            'customer_name' => 'Pedro Gómez',
            'customer_email' => 'pedro@ejemplo.com',
            'customer_phone' => '3781234567',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'items_subtotal' => 1000.00,
            'shipping_cost' => 0.00,
            'total' => 1000.00,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_PREPARING,
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
        ]);

        $res = $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.create', $pickupOrder), $this->guideFormPayload());

        $res->assertRedirect()->assertSessionHasErrors('paquetexpress');
    }

    public function test_blocks_guide_creation_until_order_is_paid_and_ready_to_ship(): void
    {
        Http::fake([
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/loginv1/login' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => ['token' => 'JWT_GATE']]],
            ], 200),
            'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/v1/guia' => Http::response([
                'body' => ['response' => ['success' => true, 'data' => '05169990099', 'objectDTO' => 'folioLetterPorte:TEP01WE0000199']],
            ], 200),
        ]);

        // 1. Bloquea en pending
        $this->shippingOrder->update(['order_status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_PAID]);
        $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.create', $this->shippingOrder), $this->guideFormPayload())
            ->assertRedirect()
            ->assertSessionHasErrors('paquetexpress');

        // 2. Bloquea en preparing
        $this->shippingOrder->update(['order_status' => Order::STATUS_PREPARING, 'payment_status' => Order::PAYMENT_PAID]);
        $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.create', $this->shippingOrder), $this->guideFormPayload())
            ->assertRedirect()
            ->assertSessionHasErrors('paquetexpress');

        // 3. Bloquea si no está pagado aunque esté en ready_to_ship
        $this->shippingOrder->update(['order_status' => Order::STATUS_READY_TO_SHIP, 'payment_status' => Order::PAYMENT_PENDING]);
        $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.create', $this->shippingOrder), $this->guideFormPayload())
            ->assertRedirect()
            ->assertSessionHasErrors('paquetexpress');

        // 4. Permite emitir una vez pagado y en ready_to_ship
        $this->shippingOrder->update(['order_status' => Order::STATUS_READY_TO_SHIP, 'payment_status' => Order::PAYMENT_PAID]);
        $this->actingAs($this->admin)
            ->post(route('admin.orders.paquetexpress.create', $this->shippingOrder), $this->guideFormPayload())
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('05169990099', $this->shippingOrder->fresh()->trackingNumber());
    }

    public function test_schedule_pickup_allows_same_day_future_window_clamps_active_window_and_rejects_past_window(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 28, 11, 11, 0, 'America/Mexico_City'));

        try {
            Http::fake([
                'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/loginv1/login' => Http::response([
                    'body' => ['response' => ['success' => true, 'data' => ['token' => 'JWT_SAMEDAY']]],
                ], 200),
                'https://qaglp.paquetexpress.com.mx/RadRestFul/api/rad/v1/order' => Http::response([
                    'body' => ['response' => ['success' => true, 'data' => 'OR9990001']],
                ], 200),
            ]);

            $service = app(PaquetexpressShipmentService::class);

            // 1. Mismo día con hora futura (12:00–17:00) -> planCollDate = 2026-12-28 12:00 MX (NO medianoche)
            $future = $service->schedulePickup('11168706373', 1, [
                'pickup_date' => '2026-12-28',
                'hour_from' => '12:00',
                'hour_to' => '17:00',
                'env' => 'qa',
            ]);
            $this->assertTrue($future['ok']);
            $this->assertSame('12:00', $future['hour_from']);
            $expectedFutureMs = Carbon::create(2026, 12, 28, 12, 0, 0, 'America/Mexico_City')->getTimestampMs();
            Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/rad/v1/order')
                && $req->data()['body']['request']['data'][0]['planCollDate'] === $expectedFutureMs);

            // 2. Ventana ya iniciada (11:00–17:00) -> ajusta planCollDate a now + 2 min (11:13 MX)
            $clamped = $service->schedulePickup('11168706373', 1, [
                'pickup_date' => '2026-12-28',
                'hour_from' => '11:00',
                'hour_to' => '17:00',
                'env' => 'qa',
            ]);
            $this->assertTrue($clamped['ok']);
            $this->assertSame('11:13', $clamped['hour_from']);
            $expectedClampedMs = Carbon::create(2026, 12, 28, 11, 13, 0, 'America/Mexico_City')->getTimestampMs();
            Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/rad/v1/order')
                && $req->data()['body']['request']['data'][0]['planCollDate'] === $expectedClampedMs);

            $sentBeforePast = count(Http::recorded());

            // 3. Ventana vencida (09:00–11:00) -> rechaza localmente sin llamar a la API
            $past = $service->schedulePickup('11168706373', 1, [
                'pickup_date' => '2026-12-28',
                'hour_from' => '09:00',
                'hour_to' => '11:00',
                'env' => 'qa',
            ]);
            $this->assertFalse($past['ok']);
            $this->assertSame('PAST_PICKUP_WINDOW', $past['error_code']);
            $this->assertCount($sentBeforePast, Http::recorded());
        } finally {
            Carbon::setTestNow();
        }
    }
}
