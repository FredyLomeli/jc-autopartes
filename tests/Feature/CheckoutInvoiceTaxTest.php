<?php

namespace Tests\Feature;

use App\Contracts\PaymentGateway;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutInvoiceTaxTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = Product::query()->create([
            'sku' => 'INV-TEST-01',
            'title' => 'Alternador Nissan Versa 2018',
            'slug' => 'alternador-nissan-versa-2018',
            'category' => 'Eléctrico y Sensores',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2016,
            'year_end' => 2020,
            'condition' => 'A',
            'price' => 1000.00,
            'stock' => 3,
            'weight_kg' => 5.0,
            'height_cm' => 20,
            'width_cm' => 20,
            'length_cm' => 25,
            'status' => 'published',
        ]);
    }

    public function test_checkout_without_invoice_charges_zero_tax_and_leaves_fiscal_fields_empty(): void
    {
        $capturedPayload = null;
        $gatewayMock = $this->createMock(PaymentGateway::class);
        $gatewayMock->expects($this->once())
            ->method('createCheckoutPreference')
            ->willReturnCallback(function (array $payload) use (&$capturedPayload) {
                $capturedPayload = $payload;

                return [
                    'id' => 'pref_no_tax',
                    'init_point' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_no_tax',
                    'sandbox_init_point' => 'https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_no_tax',
                    'external_reference' => $payload['order_number'],
                ];
            });
        $this->app->instance(PaymentGateway::class, $gatewayMock);

        $this->post(route('cart.add'), ['product_id' => $this->product->id, 'quantity' => 1]);

        $response = $this->post(route('checkout.store'), [
            'customer_name' => 'Juan Pérez',
            'customer_phone' => '3781234567',
            'customer_email' => 'juan@ejemplo.com',
            'delivery_method' => 'pickup',
            'delivery_variant' => 'pickup',
        ]);

        $response->assertRedirect('https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_no_tax');

        $order = Order::query()->firstOrFail();
        $this->assertFalse($order->requiresInvoice());
        $this->assertSame(0.0, $order->taxAmount());
        $this->assertSame(1000.0, (float) $order->total);
        $this->assertNull($order->billing_rfc);
        $this->assertCount(1, $capturedPayload['items']);
    }

    public function test_checkout_with_invoice_requires_fiscal_fields(): void
    {
        $this->post(route('cart.add'), ['product_id' => $this->product->id, 'quantity' => 1]);

        $response = $this->post(route('checkout.store'), [
            'customer_name' => 'Empresa Demo',
            'customer_phone' => '3781234567',
            'customer_email' => 'facturas@ejemplo.com',
            'delivery_method' => 'pickup',
            'delivery_variant' => 'pickup',
            'requires_invoice' => '1',
            'billing_rfc' => 'INVALIDO',
            'billing_name' => '',
            'billing_postal_code' => '123',
        ]);

        $response->assertSessionHasErrors([
            'billing_rfc',
            'billing_name',
            'billing_tax_regime',
            'billing_cfdi_use',
            'billing_postal_code',
        ]);
    }

    public function test_checkout_with_invoice_calculates_16_percent_tax_on_products_minus_coupon_without_double_taxing_shipping_and_matches_gateway_payload(): void
    {
        Coupon::query()->create([
            'code' => 'WEB100',
            'type' => 'fixed',
            'value' => 100.00,
            'is_active' => true,
        ]);

        $capturedPayload = null;
        $gatewayMock = $this->createMock(PaymentGateway::class);
        $gatewayMock->expects($this->once())
            ->method('createCheckoutPreference')
            ->willReturnCallback(function (array $payload) use (&$capturedPayload) {
                $capturedPayload = $payload;

                return [
                    'id' => 'pref_with_tax',
                    'init_point' => 'https://www.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_with_tax',
                    'sandbox_init_point' => 'https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_with_tax',
                    'external_reference' => $payload['order_number'],
                ];
            });
        $this->app->instance(PaymentGateway::class, $gatewayMock);

        $this->post(route('cart.add'), ['product_id' => $this->product->id, 'quantity' => 1]);
        $this->post(route('cart.coupon.apply'), ['coupon_code' => 'WEB100']);

        $response = $this->post(route('checkout.store'), [
            'customer_name' => 'Taller Automotriz Tepa',
            'customer_phone' => '3781234567',
            'customer_email' => 'taller@ejemplo.com',
            'delivery_method' => 'shipping',
            'delivery_variant' => 'domicilio',
            'shipping_postal_code' => '47656',
            'shipping_address' => 'Hidalgo 100',
            'shipping_neighborhood' => 'Los Adobes',
            'shipping_city' => 'Tepatitlán',
            'shipping_state' => 'Jalisco',
            'requires_invoice' => '1',
            'billing_rfc' => 'tat200101abc',
            'billing_name' => 'Taller Automotriz Tepa S.A. de C.V.',
            'billing_tax_regime' => '601',
            'billing_cfdi_use' => 'G03',
            'billing_postal_code' => '47656',
        ]);

        $response->assertRedirect('https://sandbox.mercadopago.com.mx/checkout/v1/redirect?pref_id=pref_with_tax');

        $order = Order::query()->firstOrFail();
        $expectedMerchandiseBase = round(1000.0 - 100.0, 2);
        $expectedTax = round($expectedMerchandiseBase * 0.16, 2);
        $expectedTotal = round($expectedMerchandiseBase + $expectedTax + (float) $order->shipping_cost, 2);

        $this->assertTrue($order->requiresInvoice());
        $this->assertSame('TAT200101ABC', $order->billing_rfc);
        $this->assertSame($expectedTax, $order->taxAmount());
        $this->assertSame($expectedTotal, (float) $order->total);

        // Validar que el payload enviado a Mercado Pago sume exactamente order->total
        $itemsSum = collect($capturedPayload['items'])
            ->sum(fn ($item) => round($item['unit_price'] * $item['quantity'], 2));
        $gatewayTotal = round($itemsSum + (float) ($capturedPayload['shipping_cost'] ?? 0.0), 2);
        $this->assertSame($expectedTotal, $gatewayTotal);

        // Validar vista de éxito y vista Admin Show
        $this->get(route('checkout.success', ['external_reference' => $order->order_number]))
            ->assertOk()
            ->assertSee('IVA (16% — Facturación):', false)
            ->assertSee('TAT200101ABC', false);

        $admin = User::factory()->create();
        $this->actingAs($admin)
            ->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Orders/Show')
                ->where('order.requires_invoice', true)
                ->where('order.billing_rfc', 'TAT200101ABC')
                ->where('order.tax_amount', fn ($value) => abs((float) $value - $expectedTax) < 0.001)
            );
    }

    public function test_quote_shipping_endpoint_computes_iva_on_merchandise_only_when_requires_invoice_is_true(): void
    {
        $this->post(route('cart.add'), ['product_id' => $this->product->id, 'quantity' => 1]);

        $res = $this->postJson(route('checkout.quote-shipping'), [
            'postal_code' => '47656',
            'delivery_variant' => 'domicilio',
            'requires_invoice' => true,
        ]);

        $res->assertOk()->assertJsonPath('ok', true);
        $shipping = (float) $res->json('quote.cost');
        $expectedTax = round(1000.0 * 0.16, 2);
        $expectedGrandTotal = round(1000.0 + $expectedTax + $shipping, 2);
        $this->assertSame($expectedTax, (float) $res->json('tax_amount'));
        $this->assertSame($expectedGrandTotal, (float) $res->json('grand_total'));
    }
}
