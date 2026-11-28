<?php

namespace Tests\Feature;

use App\Contracts\PaymentGateway;
use App\Mail\OrderConfirmedCustomerMail;
use App\Mail\OrderNotificationAdminMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CashOnPickupCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function createProduct(float $price = 1000.00, int $stock = 4): Product
    {
        return Product::query()->create([
            'sku' => 'JC-CASH-' . random_int(1000, 9999),
            'title' => 'Alternador Original Nissan Sentra 2018',
            'slug' => 'alternador-sentra-' . random_int(1000, 9999),
            'category' => 'Eléctrico y Sensores',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Sentra',
            'year_start' => 2016,
            'year_end' => 2020,
            'condition' => 'A',
            'price' => $price,
            'stock' => $stock,
            'weight_kg' => 5.0,
            'height_cm' => 20,
            'width_cm' => 20,
            'length_cm' => 25,
            'status' => 'published',
        ]);
    }

    public function test_cash_on_pickup_is_rejected_for_shipping_orders(): void
    {
        $product = $this->createProduct(1200.00, 3);

        $this->post(route('cart.add'), [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertRedirect();

        $response = $this->post(route('checkout.store'), [
            'customer_name' => 'Cliente Envio',
            'customer_phone' => '3781234567',
            'customer_email' => 'cliente@example.com',
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'delivery_variant' => 'domicilio',
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            'shipping_postal_code' => '47600',
            'shipping_address' => 'Hidalgo 120',
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'Tepatitlán',
            'shipping_state' => 'Jalisco',
        ]);

        $response->assertSessionHasErrors('payment_gateway');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_cash_on_pickup_reserves_stock_skips_mercadopago_sends_emails_and_redirects_to_success(): void
    {
        Mail::fake();

        $gatewayMock = $this->createMock(PaymentGateway::class);
        $gatewayMock->expects($this->never())->method('createCheckoutPreference');
        $this->app->instance(PaymentGateway::class, $gatewayMock);

        $product = $this->createProduct(1500.00, 5);

        $this->post(route('cart.add'), [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertRedirect();

        $response = $this->post(route('checkout.store'), [
            'customer_name' => 'Roberto Navarro',
            'customer_phone' => '3781112233',
            'customer_email' => 'roberto@example.com',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'delivery_variant' => 'pickup',
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            'requires_invoice' => false,
        ]);

        /** @var Order $order */
        $order = Order::query()->firstOrFail();

        $response->assertRedirect(route('checkout.success', ['external_reference' => $order->order_number]));

        $this->assertSame(Order::GATEWAY_CASH_ON_PICKUP, $order->payment_gateway);
        $this->assertSame(Order::DELIVERY_PICKUP, $order->delivery_method);
        $this->assertSame(Order::PAYMENT_PENDING, $order->payment_status);
        $this->assertSame(Order::STATUS_PREPARING, $order->order_status);
        $this->assertTrue((bool) ($order->metadata['stock_reserved'] ?? false));
        $this->assertSame(3000.0, (float) $order->total);
        $this->assertSame(3, $product->fresh()->stock);

        Mail::assertSent(OrderConfirmedCustomerMail::class, 1);
        Mail::assertSent(OrderNotificationAdminMail::class, 1);

        $successResponse = $this->get(route('checkout.success', ['external_reference' => $order->order_number]));
        $successResponse->assertOk();
        $successResponse->assertSee('Pedido Apartado — Pago en Efectivo al Recoger');
        $successResponse->assertSee($order->order_number);
    }

    public function test_cancelling_cash_on_pickup_order_restores_reserved_stock_without_double_restoration(): void
    {
        Mail::fake();

        $product = $this->createProduct(1000.00, 4);

        $this->post(route('cart.add'), [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertRedirect();

        $this->post(route('checkout.store'), [
            'customer_name' => 'Cliente Cancelacion',
            'customer_phone' => '3781112233',
            'customer_email' => 'cancel@example.com',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'delivery_variant' => 'pickup',
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
        ])->assertRedirect();

        $this->assertSame(2, $product->fresh()->stock);

        $order = Order::query()->firstOrFail();
        $admin = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin@jcautopartes.test',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);

        $this->actingAs($admin)->patch("/admin/pedidos/{$order->id}/status", [
            'order_status' => Order::STATUS_CANCELLED,
            'notes' => 'Cliente no acudió a recoger',
        ])->assertRedirect();

        $this->assertSame(4, $product->fresh()->stock);
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->order_status);
        $this->assertFalse((bool) ($order->fresh()->metadata['stock_reserved'] ?? false));

        // Segunda cancelación no debe duplicar stock
        $this->actingAs($admin)->patch("/admin/pedidos/{$order->id}/status", [
            'order_status' => Order::STATUS_CANCELLED,
        ])->assertRedirect();

        $this->assertSame(4, $product->fresh()->stock);
    }

    public function test_admin_can_confirm_cash_pickup_payment_idempotently_without_redecrementing_stock(): void
    {
        Mail::fake();

        $product = $this->createProduct(2200.00, 5);

        $this->post(route('cart.add'), [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertRedirect();

        $this->post(route('checkout.store'), [
            'customer_name' => 'Luis Perez',
            'customer_phone' => '3789998877',
            'customer_email' => 'luis@example.com',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'delivery_variant' => 'pickup',
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
        ])->assertRedirect();

        $order = Order::query()->firstOrFail();
        $this->assertSame(4, $product->fresh()->stock);
        $this->assertTrue($order->isPendingPayment());

        $admin = User::query()->create([
            'name' => 'Admin Mostrador',
            'email' => 'mostrador@jcautopartes.test',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);

        $this->actingAs($admin)
            ->post("/admin/pedidos/{$order->id}/confirmar-efectivo")
            ->assertRedirect();

        $order->refresh();
        $this->assertTrue($order->isPaid());
        $this->assertNotNull($order->paid_at);
        $this->assertSame(4, $product->fresh()->stock);

        // Idempotente en segunda llamada
        $this->actingAs($admin)
            ->post("/admin/pedidos/{$order->id}/confirmar-efectivo")
            ->assertRedirect();

        $this->assertSame(4, $product->fresh()->stock);
    }
}
