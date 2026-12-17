<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use Throwable;

class AdminDashboardService
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly PriceService $priceService,
        private readonly ?MercadoLibreOAuthService $meliOAuthService = null,
        private readonly ?ChannelAnalyticsService $channelAnalyticsService = null,
    ) {}

    /**
     * Obtiene las métricas del panel administrativo combinando el estado real del catálogo
     * con las tarjetas operativas claramente etiquetadas como demostrativas (Fase A0).
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(): array
    {
        $products = Product::query()->with('primaryPhoto')->orderByDesc('id')->get();

        $totalProducts = $products->count();
        $publishedProducts = $products->where('status', 'published')->count();
        $draftProducts = $products->where('status', 'draft')->count();

        $totalStockUnits = 0;
        $inventoryValue = 0.0;

        foreach ($products as $product) {
            $stock = $this->stockService->getAvailableStock($product);
            $price = $this->priceService->getUnitPrice($product);
            $totalStockUnits += $stock;
            $inventoryValue += ($stock * $price);
        }

        $recentProducts = $products->take(5)->map(function (Product $product) {
            $unitPrice = $this->priceService->getUnitPrice($product);
            $stock = $this->stockService->getAvailableStock($product);

            return [
                'id' => $product->id,
                'sku' => $product->sku,
                'title' => $product->title,
                'category' => $product->category,
                'vehicle' => "{$product->vehicle_brand} {$product->vehicle_model} ({$product->year_start}–{$product->year_end})",
                'status' => $product->status,
                'stock' => $stock,
                'formatted_price' => $this->priceService->format($unitPrice),
                'photo_url' => $product->primary_photo_url,
            ];
        })->values()->all();

        $paidOrdersCount = 0;
        $paidRevenue = 0.0;
        $preparingOrdersCount = 0;

        try {
            $paidQuery = Order::query()->where('payment_status', Order::PAYMENT_PAID);
            $paidOrdersCount = (clone $paidQuery)->count();
            $paidRevenue = (float) (clone $paidQuery)->sum('total');
            $preparingOrdersCount = Order::query()->where('order_status', Order::STATUS_PREPARING)->count();
        } catch (Throwable) {
            // Entorno offline / testing
        }

        $meliConnected = false;
        try {
            $oauthService = $this->meliOAuthService ?? app(MercadoLibreOAuthService::class);
            $meliConnected = $oauthService->isConnected();
        } catch (Throwable) {
            // Entorno offline / testing
        }

        $channelSummary = null;
        try {
            $analytics = $this->channelAnalyticsService ?? app(ChannelAnalyticsService::class);
            $report30 = $analytics->getComparisonReport('30d');
            $channelSummary = [
                'period_label' => $report30['period_label'],
                'web' => $report30['web'],
                'mercadolibre' => $report30['mercadolibre'],
                'combined' => $report30['combined'],
                'top_categories' => array_slice($report30['categories'] ?? [], 0, 3),
            ];
        } catch (Throwable) {
            // Entorno offline / testing
        }

        return [
            'catalogStats' => [
                'total_products' => $totalProducts,
                'published_products' => $publishedProducts,
                'draft_products' => $draftProducts,
                'total_stock_units' => $totalStockUnits,
                'formatted_inventory_value' => $this->priceService->format($inventoryValue),
            ],
            'orderStats' => [
                'paid_orders' => $paidOrdersCount,
                'total_revenue' => $paidRevenue,
                'formatted_revenue' => $this->priceService->format($paidRevenue),
                'preparing_orders' => $preparingOrdersCount,
            ],
            'channelSummary' => $channelSummary,
            'demoCards' => [
                [
                    'label' => 'Ventas Web Pagadas',
                    'value' => $this->priceService->format($paidRevenue),
                    'subtext' => "{$paidOrdersCount} órdenes acreditadas en línea",
                    'badge' => 'Tienda Web',
                ],
                [
                    'label' => 'Pedidos por Despachar',
                    'value' => "{$preparingOrdersCount} pedidos",
                    'subtext' => 'En preparación para paquetería o entrega',
                    'badge' => 'Almacén',
                ],
                [
                    'label' => 'Consultas de WhatsApp Hoy',
                    'value' => '23 prospectos',
                    'subtext' => 'Atención directa de compatibilidad y cotizaciones',
                    'badge' => 'Atención',
                ],
                [
                    'label' => 'Sincronización Mercado Libre',
                    'value' => $meliConnected ? 'Bidireccional Activa' : 'Sin vincular',
                    'subtext' => $meliConnected
                        ? 'Catálogo, webhooks y existencias vinculados en ambos canales'
                        : 'Vincula tu cuenta en Configuración para sincronizar en vivo',
                    'badge' => 'Canal',
                ],
            ],
            'recentProducts' => $recentProducts,
        ];
    }
}
