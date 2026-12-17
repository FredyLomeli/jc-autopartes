<?php

namespace Tests\Feature;

use App\Models\MarketplaceToken;
use App\Models\MercadoLibreOrder;
use App\Models\MercadoLibreOrderItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ChannelAnalyticsReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_multichannel_and_ten_categories_report(): void
    {
        $admin = User::factory()->create();

        $engineProduct = Product::query()->create([
            'mercadolibre_id' => 'MLM900001',
            'title' => 'Motor Completo Honda CR-V 2018',
            'slug' => 'motor-completo-honda-crv-2018',
            'sku' => 'HOCR18-MOTOR',
            'category' => 'Motores',
            'vehicle_brand' => 'Honda',
            'vehicle_model' => 'CR-V',
            'year_start' => 2018,
            'year_end' => 2020,
            'condition' => 'A',
            'price' => 25000.00,
            'stock' => 1,
            'status' => 'published',
        ]);

        $webOrder = Order::query()->create([
            'order_number' => 'JC-2026-88001',
            'customer_name' => 'Taller Tepatitlán',
            'customer_email' => 'taller@example.com',
            'customer_phone' => '3781112233',
            'delivery_method' => Order::DELIVERY_PICKUP,
            'items_subtotal' => 25000.00,
            'shipping_cost' => 0.00,
            'total' => 25000.00,
            'currency' => 'MXN',
            'payment_status' => Order::PAYMENT_PAID,
            'order_status' => Order::STATUS_DELIVERED,
            'payment_gateway' => Order::GATEWAY_CASH_ON_PICKUP,
            'paid_at' => now()->subDays(3),
        ]);

        OrderItem::query()->create([
            'order_id' => $webOrder->id,
            'product_id' => $engineProduct->id,
            'product_title' => $engineProduct->title,
            'product_sku' => $engineProduct->sku,
            'unit_price' => 25000.00,
            'quantity' => 1,
            'subtotal' => 25000.00,
            'warranty_days' => 30,
        ]);

        $mlOrder = MercadoLibreOrder::query()->create([
            'external_order_id' => '200011223344',
            'seller_id' => '99887766',
            'status' => 'paid',
            'date_created' => now()->subDays(2),
            'date_closed' => now()->subDays(2),
            'total_amount' => 4500.00,
            'paid_amount' => 4500.00,
            'sale_fee_total' => 742.50,
            'currency_id' => 'MXN',
            'items_count' => 1,
        ]);

        MercadoLibreOrderItem::query()->create([
            'mercadolibre_order_id' => $mlOrder->id,
            'product_id' => null,
            'external_item_id' => 'MLM900002',
            'title' => 'Faro LED Volkswagen Jetta 2020',
            'category' => 'Iluminación',
            'quantity' => 1,
            'unit_price' => 4500.00,
            'subtotal' => 4500.00,
            'sale_fee' => 742.50,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.reports.index', ['period' => '30d']));

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Reports/Index')
            ->where('report.period', '30d')
            ->where('report.web.collected_revenue', 25000)
            ->where('report.web.orders_count', 1)
            ->where('report.mercadolibre.gross_revenue', 4500)
            ->where('report.mercadolibre.marketplace_fees', 742.5)
            ->where('report.mercadolibre.net_revenue', 3757.5)
            ->where('report.combined.gross_revenue', 29500)
            ->has('report.categories', 10)
            ->where('report.categories.0.category', 'Motores')
            ->where('report.categories.0.web_revenue', 25000)
            ->where('report.categories.1.category', 'Iluminación')
            ->where('report.categories.1.ml_revenue', 4500)
        );
    }

    public function test_admin_can_trigger_manual_mercado_libre_orders_sync(): void
    {
        $admin = User::factory()->create();

        MarketplaceToken::query()->create([
            'marketplace' => 'mercadolibre',
            'user_id' => '99887766',
            'access_token' => 'test-token',
            'refresh_token' => 'test-refresh',
            'token_type' => 'Bearer',
            'expires_at' => now()->addHours(4),
        ]);

        Http::fake([
            'https://api.mercadolibre.com/orders/search*' => Http::response([
                'paging' => ['total' => 1, 'offset' => 0, 'limit' => 50],
                'results' => [
                    [
                        'id' => '2000555666',
                        'status' => 'paid',
                        'date_created' => '2026-12-15T10:00:00.000-06:00',
                        'date_closed' => '2026-12-15T10:02:00.000-06:00',
                        'total_amount' => 3200.00,
                        'paid_amount' => 3200.00,
                        'currency_id' => 'MXN',
                        'buyer' => ['nickname' => 'TALLER_NORTE'],
                        'order_items' => [
                            [
                                'item' => [
                                    'id' => 'MLM888111',
                                    'title' => 'Transmisión Automática Nissan Sentra 2017',
                                    'category_id' => 'MLM165100',
                                ],
                                'quantity' => 1,
                                'unit_price' => 3200.00,
                                'sale_fee' => 520.00,
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.reports.sync-ml'));

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('mercadolibre_orders', [
            'external_order_id' => '2000555666',
            'status' => 'paid',
            'sale_fee_total' => 520.00,
        ]);
    }
}
