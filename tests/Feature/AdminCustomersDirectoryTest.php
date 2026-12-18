<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MercadoLibreOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CustomerDirectoryService;
use App\Services\MercadoLibre\MercadoLibreOrdersSyncService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCustomersDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_command_creates_and_deduplicates_customers_from_web_and_ml_orders(): void
    {
        // Dos pedidos web del mismo cliente usando variaciones de teléfono MX (10 dígitos vs 521...)
        Order::query()->create([
            'order_number' => 'JC-2026-0001',
            'customer_name' => 'Carlos Méndez',
            'customer_email' => 'carlos@taller.mx',
            'customer_phone' => '378 111 2233',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'items_subtotal' => 1000,
            'shipping_cost' => 0,
            'total' => 1000,
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_DELIVERED,
        ]);

        Order::query()->create([
            'order_number' => 'JC-2026-0002',
            'customer_name' => 'Carlos Méndez',
            'customer_email' => 'carlos@taller.mx',
            'customer_phone' => '+52 1 378 111 2233',
            'delivery_method' => Order::DELIVERY_SHIPPING,
            'shipping_postal_code' => '47600',
            'items_subtotal' => 2500,
            'shipping_cost' => 200,
            'total' => 2700,
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_SHIPPED,
        ]);

        // Dos órdenes ML del mismo comprador
        MercadoLibreOrder::query()->create([
            'external_order_id' => '200001',
            'status' => 'paid',
            'total_amount' => 1500,
            'paid_amount' => 1500,
            'buyer_nickname' => 'TALLER_TEPA',
            'items_count' => 1,
            'raw_payload' => [
                'buyer' => [
                    'id' => 778899,
                    'nickname' => 'TALLER_TEPA',
                    'first_name' => 'Luis',
                    'last_name' => 'Gómez',
                ],
            ],
        ]);

        MercadoLibreOrder::query()->create([
            'external_order_id' => '200002',
            'status' => 'paid',
            'total_amount' => 800,
            'paid_amount' => 800,
            'buyer_nickname' => 'TALLER_TEPA',
            'items_count' => 1,
            'raw_payload' => [
                'buyer' => [
                    'id' => 778899,
                    'nickname' => 'TALLER_TEPA',
                ],
            ],
        ]);

        $this->artisan('customers:backfill')->assertSuccessful();

        $this->assertSame(2, Customer::query()->count());

        $webCustomer = Customer::query()->where('normalized_phone', '523781112233')->firstOrFail();
        $this->assertSame(2, $webCustomer->orders()->count());

        $mlCustomer = Customer::query()->where('mercadolibre_buyer_id', '778899')->firstOrFail();
        $this->assertSame('Luis Gómez', $mlCustomer->name);
        $this->assertSame(2, $mlCustomer->mercadolibreOrders()->count());

        // Idempotencia al volver a correr
        $result = app(CustomerDirectoryService::class)->backfillFromExistingOrders();
        $this->assertSame(0, $result['web_linked']);
        $this->assertSame(0, $result['ml_linked']);
    }

    public function test_new_web_order_and_ml_order_sync_automatically_link_customers(): void
    {
        $product = Product::query()->create([
            'title' => 'Faro Nissan Versa 2020',
            'slug' => 'faro-versa-2020-cust',
            'sku' => 'NIVER20-FAR-CUST',
            'category' => 'Iluminación',
            'vehicle_brand' => 'Nissan',
            'vehicle_model' => 'Versa',
            'year_start' => 2020,
            'year_end' => 2022,
            'condition' => 'A',
            'price' => 1200,
            'stock' => 5,
            'status' => 'published',
        ]);

        $order = app(OrderService::class)->createOrderFromCart(
            [
                'customer_name' => 'Ana Torres',
                'customer_email' => 'ana@ejemplo.mx',
                'customer_phone' => '3785551234',
                'delivery_method' => 'pickup',
                'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            ],
            [
                'subtotal' => 1200.00,
                'discount' => 0.00,
                'items' => [
                    [
                        'product' => $product,
                        'product_id' => $product->id,
                        'title' => $product->title,
                        'sku' => $product->sku,
                        'unit_price' => 1200.00,
                        'quantity' => 1,
                        'line_subtotal' => 1200.00,
                    ],
                ],
            ]
        );

        $this->assertNotNull($order->customer_id);
        $this->assertDatabaseHas('customers', [
            'id' => $order->customer_id,
            'normalized_phone' => '523785551234',
            'source' => 'web',
        ]);

        $mlOrder = app(MercadoLibreOrdersSyncService::class)->upsertFromOrderPayload([
            'id' => '9001122',
            'status' => 'paid',
            'total_amount' => 1500,
            'paid_amount' => 1500,
            'currency_id' => 'MXN',
            'buyer' => [
                'id' => 445566,
                'nickname' => 'COMPRADOR_ML_99',
            ],
            'order_items' => [
                [
                    'item' => [
                        'id' => 'MLM123',
                        'title' => 'Faro Nissan Versa 2020',
                        'category_id' => 'MLM158318',
                    ],
                    'quantity' => 1,
                    'unit_price' => 1500,
                    'sale_fee' => 180,
                ],
            ],
        ]);

        $this->assertNotNull($mlOrder->customer_id);
        $this->assertDatabaseHas('customers', [
            'id' => $mlOrder->customer_id,
            'mercadolibre_buyer_id' => '445566',
            'mercadolibre_nickname' => 'COMPRADOR_ML_99',
        ]);
    }

    public function test_admin_can_view_filter_create_and_update_customers(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.customers.store'), [
                'name' => 'Refaccionaria Los Altos',
                'phone' => '378 999 0011',
                'email' => 'compras@losaltos.mx',
                'rfc' => 'ral010101abc',
                'city' => 'Tepatitlán',
                'notes' => 'Cliente mayorista',
            ])
            ->assertRedirect();

        $customer = Customer::query()->where('normalized_phone', '523789990011')->firstOrFail();
        $this->assertSame('RAL010101ABC', $customer->rfc);

        $this->actingAs($admin)
            ->get(route('admin.customers.index', ['q' => 'Los Altos']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Customers/Index')
                ->where('customers.data.0.name', 'Refaccionaria Los Altos')
                ->where('stats.total_customers', 1)
            );

        $this->actingAs($admin)
            ->get(route('admin.customers.show', $customer))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Customers/Show')
                ->where('customer.name', 'Refaccionaria Los Altos')
            );

        $this->actingAs($admin)
            ->put(route('admin.customers.update', $customer), [
                'name' => 'Refaccionaria Los Altos SA',
                'phone' => '378 999 0011',
                'email' => 'compras@losaltos.mx',
                'notes' => 'Prefiere Paquetexpress ocurre',
            ])
            ->assertRedirect();

        $this->assertSame('Prefiere Paquetexpress ocurre', $customer->fresh()->notes);
    }
}
