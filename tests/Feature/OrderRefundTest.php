<?php

namespace Tests\Feature;

use App\Mail\OrderRefundedCustomerMail;
use App\Models\MarketplaceToken;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRefund;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OrderRefundTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::query()->create([
            'name' => 'Admin Reembolsos',
            'email' => 'reembolsos@jcautopartes.test',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);
    }

    private function createPaidOrder(string $gateway = Order::GATEWAY_MERCADOPAGO, float $total = 1500.00, int $stock = 2): array
    {
        $product = Product::query()->create([
            'sku' => 'JC-REF-' . random_int(1000, 9999),
            'title' => 'Bomba Gasolina Toyota Corolla 2019',
            'slug' => 'bomba-toyota-corolla-' . random_int(1000, 9999),
            'category' => 'Partes de Motor e Inyección',
            'vehicle_brand' => 'Toyota',
            'vehicle_model' => 'Corolla',
            'year_start' => 2017,
            'year_end' => 2021,
            'condition' => 'A',
            'price' => $total,
            'stock' => $stock,
            'weight_kg' => 2.5,
            'height_cm' => 15,
            'width_cm' => 15,
            'length_cm' => 20,
            'status' => 'published',
        ]);

        $order = Order::query()->create([
            'order_number' => 'JC-2026-' . random_int(10000, 99999),
            'customer_name' => 'Carlos Ramírez',
            'customer_email' => 'carlos@example.com',
            'customer_phone' => '3781234567',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'items_subtotal' => $total,
            'shipping_cost' => 0.0,
            'total' => $total,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_PREPARING,
            'payment_gateway' => $gateway,
            'mercadopago_merchant_order_id' => $gateway === Order::GATEWAY_MERCADOPAGO ? 'ORD01REFUND999' : null,
            'mercadopago_payment_id' => $gateway === Order::GATEWAY_MERCADOPAGO ? 'PAY01REFUND888' : null,
            'mercadopago_payment_type' => $gateway === Order::GATEWAY_MERCADOPAGO ? 'credit_card' : null,
            'paid_at' => now(),
            'metadata' => ['stock_reserved' => true],
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_title' => $product->title,
            'product_sku' => $product->sku,
            'unit_price' => $total,
            'quantity' => 1,
            'subtotal' => $total,
            'warranty_days' => 15,
        ]);

        return [$order, $product];
    }

    public function test_full_refund_via_orders_api_restocks_items_marks_refunded_and_sends_email(): void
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

        Http::fake([
            'https://api.mercadopago.com/v1/orders/ORD01REFUND999/refund' => Http::response([
                'id' => 'ORD01REFUND999',
                'status' => 'refunded',
                'transactions' => [
                    'refunds' => [
                        ['id' => 'RFD01FULL999', 'status' => 'processed', 'amount' => '1500.00'],
                    ],
                ],
            ], 201),
        ]);

        $admin = $this->createAdmin();
        [$order, $product] = $this->createPaidOrder(Order::GATEWAY_MERCADOPAGO, 1500.00, 1);

        $this->actingAs($admin)
            ->post("/admin/pedidos/{$order->id}/reembolsar", [
                'refund_type' => 'full',
                'reason' => 'Pieza no compatible, devolución autorizada',
                'restock_items' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(Order::PAYMENT_REFUNDED, $order->payment_status);
        $this->assertSame(Order::STATUS_CANCELLED, $order->order_status);
        $this->assertSame(2, $product->fresh()->stock);
        $this->assertSame(1500.0, $order->refundedAmount());
        $this->assertSame(0.0, $order->refundableRemaining());
        $this->assertFalse($order->canBeRefunded());

        $refund = OrderRefund::query()->firstOrFail();
        $this->assertSame('RFD01FULL999', $refund->gateway_refund_id);
        $this->assertFalse($refund->is_partial);
        $this->assertTrue($refund->restock_items);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.mercadopago.com/v1/orders/ORD01REFUND999/refund'
                && $request->hasHeader('X-Idempotency-Key')
                && $request->body() === '{}';
        });

        Mail::assertSent(OrderRefundedCustomerMail::class, 1);
    }

    public function test_partial_refunds_track_remaining_balance_and_prevent_over_refund_or_double_restock(): void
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

        Http::fake([
            'https://api.mercadopago.com/v1/orders/ORD01REFUND999/refund' => Http::sequence()
                ->push([
                    'id' => 'ORD01REFUND999',
                    'status' => 'processed',
                    'status_detail' => 'partially_refunded',
                    'transactions' => [
                        'refunds' => [['id' => 'RFD01PARTIAL1', 'amount' => '400.00']],
                    ],
                ], 201)
                ->push([
                    'id' => 'ORD01REFUND999',
                    'status' => 'refunded',
                    'transactions' => [
                        'refunds' => [['id' => 'RFD01PARTIAL2', 'amount' => '600.00']],
                    ],
                ], 201),
        ]);

        $admin = $this->createAdmin();
        [$order, $product] = $this->createPaidOrder(Order::GATEWAY_MERCADOPAGO, 1000.00, 3);

        // 1. Primer reembolso parcial sin reingresar stock
        $this->actingAs($admin)
            ->post("/admin/pedidos/{$order->id}/reembolsar", [
                'refund_type' => 'partial',
                'amount' => 400.00,
                'reason' => 'Bonificación parcial por detalle estético',
                'restock_items' => false,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(Order::PAYMENT_PARTIALLY_REFUNDED, $order->payment_status);
        $this->assertSame(Order::STATUS_PREPARING, $order->order_status);
        $this->assertSame(400.0, $order->refundedAmount());
        $this->assertSame(600.0, $order->refundableRemaining());
        $this->assertSame(3, $product->fresh()->stock);

        Http::assertSent(function ($request) {
            $data = $request->data();

            return ($data['transactions'][0]['id'] ?? null) === 'PAY01REFUND888'
                && ($data['transactions'][0]['amount'] ?? null) === '400.00';
        });

        // 2. Intentar reembolsar más del saldo restante ($700 > $600) debe fallar
        $this->actingAs($admin)
            ->post("/admin/pedidos/{$order->id}/reembolsar", [
                'refund_type' => 'partial',
                'amount' => 700.00,
                'reason' => 'Intento excedente',
            ])
            ->assertSessionHasErrors('refund');

        // 3. Reembolso del resto ($600) con reingreso de stock
        $this->actingAs($admin)
            ->post("/admin/pedidos/{$order->id}/reembolsar", [
                'refund_type' => 'full',
                'reason' => 'Cliente devolvió la pieza completa',
                'restock_items' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(Order::PAYMENT_REFUNDED, $order->payment_status);
        $this->assertSame(Order::STATUS_CANCELLED, $order->order_status);
        $this->assertSame(4, $product->fresh()->stock);
        $this->assertSame(0.0, $order->refundableRemaining());
        $this->assertFalse($order->canRestockOnRefund());

        // 4. Cancelación adicional no duplica stock
        $this->actingAs($admin)->patch("/admin/pedidos/{$order->id}/status", [
            'order_status' => Order::STATUS_CANCELLED,
        ])->assertRedirect();

        $this->assertSame(4, $product->fresh()->stock);
        Mail::assertSent(OrderRefundedCustomerMail::class, 2);
    }

    public function test_cash_on_pickup_paid_order_can_be_refunded_locally_without_calling_mercadopago(): void
    {
        Mail::fake();
        Http::fake();

        $admin = $this->createAdmin();
        [$order, $product] = $this->createPaidOrder(Order::GATEWAY_CASH_ON_PICKUP, 850.00, 1);

        $this->actingAs($admin)
            ->post("/admin/pedidos/{$order->id}/reembolsar", [
                'refund_type' => 'full',
                'reason' => 'Devolución en efectivo en mostrador por garantía',
                'restock_items' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(Order::PAYMENT_REFUNDED, $order->payment_status);
        $this->assertSame(2, $product->fresh()->stock);
        Http::assertNothingSent();
        Mail::assertSent(OrderRefundedCustomerMail::class, 1);
    }
}
