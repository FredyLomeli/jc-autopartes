<?php

namespace Tests\Feature;

use App\Mail\OrderStatusUpdatedCustomerMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminOrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::query()->create([
            'name' => 'Admin Almacen',
            'email' => 'almacen@jcautopartes.test',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);
    }

    private function createOrderWithDelivery(string $deliveryMethod, int $productStock = 4): array
    {
        $product = Product::query()->create([
            'sku' => 'JC-WF-' . random_int(1000, 9999),
            'title' => 'Bomba de Agua Honda Civic 2019',
            'slug' => 'bomba-agua-civic-' . random_int(1000, 9999),
            'category' => 'Motor',
            'vehicle_brand' => 'Honda',
            'vehicle_model' => 'Civic',
            'year_start' => 2016,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => 1400.00,
            'stock' => $productStock,
            'weight_kg' => 3.5,
            'height_cm' => 20,
            'width_cm' => 20,
            'length_cm' => 20,
            'status' => 'published',
        ]);

        $order = Order::query()->create([
            'order_number' => 'JC-2026-' . random_int(10000, 99999),
            'customer_name' => 'María López',
            'customer_email' => 'maria@example.com',
            'customer_phone' => '3781234567',
            'delivery_method' => $deliveryMethod,
            'shipping_address' => $deliveryMethod === Order::DELIVERY_SHIPPING ? 'Juárez 45' : null,
            'shipping_neighborhood' => $deliveryMethod === Order::DELIVERY_SHIPPING ? 'Centro' : null,
            'shipping_city' => $deliveryMethod === Order::DELIVERY_SHIPPING ? 'Guadalajara' : null,
            'shipping_state' => $deliveryMethod === Order::DELIVERY_SHIPPING ? 'Jalisco' : null,
            'shipping_postal_code' => $deliveryMethod === Order::DELIVERY_SHIPPING ? '44100' : null,
            'items_subtotal' => 1400.00,
            'shipping_cost' => $deliveryMethod === Order::DELIVERY_SHIPPING ? 250.00 : 0.00,
            'total' => $deliveryMethod === Order::DELIVERY_SHIPPING ? 1650.00 : 1400.00,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_PREPARING,
            'payment_gateway' => Order::GATEWAY_MERCADOPAGO,
            'paid_at' => now(),
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_title' => $product->title,
            'product_sku' => $product->sku,
            'unit_price' => 1400.00,
            'quantity' => 1,
            'subtotal' => 1400.00,
            'warranty_days' => 7,
        ]);

        return [$order, $product];
    }

    public function test_pickup_order_can_advance_to_ready_for_pickup_but_rejects_shipped(): void
    {
        Mail::fake();

        $admin = $this->createAdmin();
        [$order] = $this->createOrderWithDelivery(Order::DELIVERY_PICKUP);

        $this->actingAs($admin)
            ->patch("/admin/pedidos/{$order->id}/status", [
                'order_status' => Order::STATUS_SHIPPED,
            ])
            ->assertSessionHasErrors('order_status');

        $this->actingAs($admin)
            ->patch("/admin/pedidos/{$order->id}/status", [
                'order_status' => Order::STATUS_READY_TO_SHIP,
            ])
            ->assertSessionHasErrors('order_status');

        $this->actingAs($admin)
            ->patch("/admin/pedidos/{$order->id}/status", [
                'order_status' => Order::STATUS_READY_FOR_PICKUP,
                'notes' => 'Pieza revisada y esperando en ventanilla 2',
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame(Order::STATUS_READY_FOR_PICKUP, $order->order_status);
        $this->assertSame('Listo para Recoger en Mostrador', $order->orderStatusLabel());
        $this->assertSame('Pieza revisada y esperando en ventanilla 2', $order->adminNotes());

        Mail::assertSent(OrderStatusUpdatedCustomerMail::class, function (OrderStatusUpdatedCustomerMail $mail) use ($order) {
            return $mail->order->id === $order->id
                && str_contains($mail->render(), 'Tepatitlán');
        });
    }

    public function test_shipping_order_can_be_marked_shipped_with_tracking_and_rejects_ready_for_pickup(): void
    {
        Mail::fake();

        $admin = $this->createAdmin();
        [$order] = $this->createOrderWithDelivery(Order::DELIVERY_SHIPPING);

        $this->actingAs($admin)
            ->patch("/admin/pedidos/{$order->id}/status", [
                'order_status' => Order::STATUS_READY_FOR_PICKUP,
            ])
            ->assertSessionHasErrors('order_status');

        $this->actingAs($admin)
            ->patch("/admin/pedidos/{$order->id}/status", [
                'order_status' => Order::STATUS_READY_TO_SHIP,
                'notify_customer' => false,
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame(Order::STATUS_READY_TO_SHIP, $order->order_status);
        $this->assertSame('Listo para Embarcar', $order->orderStatusLabel());
        Mail::assertNothingSent();

        $this->actingAs($admin)
            ->patch("/admin/pedidos/{$order->id}/status", [
                'order_status' => Order::STATUS_SHIPPED,
                'tracking_carrier' => 'Paquetexpress',
                'tracking_number' => 'PE987654321MX',
                'notes' => 'Entregado a recolección vespertina',
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame(Order::STATUS_SHIPPED, $order->order_status);
        $this->assertSame('Enviado a Paquetería (con Guía)', $order->orderStatusLabel());
        $this->assertSame('Paquetexpress', $order->trackingCarrier());
        $this->assertSame('PE987654321MX', $order->trackingNumber());
        $this->assertSame('Entregado a recolección vespertina', $order->adminNotes());

        Mail::assertSent(OrderStatusUpdatedCustomerMail::class, function (OrderStatusUpdatedCustomerMail $mail) use ($order) {
            $html = $mail->render();

            return $mail->order->id === $order->id
                && str_contains($html, 'Paquetexpress')
                && str_contains($html, 'PE987654321MX');
        });
    }

    public function test_cancelling_paid_order_from_admin_stores_reason_and_restores_stock(): void
    {
        Mail::fake();

        $admin = $this->createAdmin();
        [$order, $product] = $this->createOrderWithDelivery(Order::DELIVERY_PICKUP, 2);

        $this->actingAs($admin)
            ->patch("/admin/pedidos/{$order->id}/status", [
                'order_status' => Order::STATUS_CANCELLED,
                'notes' => 'Pieza no está en óptimas condiciones',
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertSame(Order::STATUS_CANCELLED, $order->order_status);
        $this->assertSame('Pieza no está en óptimas condiciones', $order->cancellationReason());
        $this->assertSame(3, $product->fresh()->stock);

        Mail::assertSent(OrderStatusUpdatedCustomerMail::class, 1);
    }

    public function test_status_update_can_skip_customer_email_when_notify_customer_is_false(): void
    {
        Mail::fake();

        $admin = $this->createAdmin();
        [$order] = $this->createOrderWithDelivery(Order::DELIVERY_PICKUP);

        $this->actingAs($admin)
            ->patch("/admin/pedidos/{$order->id}/status", [
                'order_status' => Order::STATUS_READY_FOR_PICKUP,
                'notify_customer' => false,
            ])
            ->assertRedirect();

        Mail::assertNothingSent();
    }
}
