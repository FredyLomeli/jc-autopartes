<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\MercadoLibre\MercadoLibreOAuthService;
use Illuminate\Support\Facades\DB;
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
     * Obtiene las métricas del panel administrativo segmentadas por rol:
     * - Administrador: tablero ejecutivo completo con inventario, ventas y canales.
     * - Otros roles (Ventas, Almacén, Soporte): tablero operativo personalizado sin totales globales financieros/inventario.
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(?User $user = null): array
    {
        if ($user !== null && ! $user->isAdmin()) {
            return [
                'dashboardMode' => 'member',
                'catalogStats' => null,
                'orderStats' => null,
                'channelSummary' => null,
                'demoCards' => [],
                'recentProducts' => [],
                'memberDashboard' => $this->buildMemberDashboard($user),
            ];
        }

        return [
            'dashboardMode' => 'admin',
            'memberDashboard' => null,
            ...$this->buildAdminDashboard(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAdminDashboard(): array
    {
        $productAgg = DB::table('products')
            ->selectRaw("
                COUNT(*) as total_products,
                COALESCE(SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END), 0) as published_products,
                COALESCE(SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END), 0) as draft_products,
                COALESCE(SUM(CASE WHEN stock > 0 THEN stock ELSE 0 END), 0) as total_stock_units,
                COALESCE(SUM(CASE WHEN stock > 0 AND price > 0 THEN stock * price ELSE 0 END), 0) as inventory_value
            ")
            ->first();

        $totalProducts = (int) ($productAgg->total_products ?? 0);
        $publishedProducts = (int) ($productAgg->published_products ?? 0);
        $draftProducts = (int) ($productAgg->draft_products ?? 0);
        $totalStockUnits = (int) ($productAgg->total_stock_units ?? 0);
        $inventoryValue = (float) ($productAgg->inventory_value ?? 0.0);

        $recentProducts = Product::query()
            ->select([
                'id',
                'sku',
                'title',
                'category',
                'vehicle_brand',
                'vehicle_model',
                'year_start',
                'year_end',
                'status',
                'stock',
                'price',
            ])
            ->with('primaryPhoto')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(function (Product $product) {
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
            $orderAgg = DB::table('orders')
                ->selectRaw('
                    COALESCE(SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END), 0) as paid_orders,
                    COALESCE(SUM(CASE WHEN payment_status = ? THEN total ELSE 0 END), 0) as paid_revenue,
                    COALESCE(SUM(CASE WHEN order_status = ? THEN 1 ELSE 0 END), 0) as preparing_orders
                ', [Order::PAYMENT_PAID, Order::PAYMENT_PAID, Order::STATUS_PREPARING])
                ->first();

            $paidOrdersCount = (int) ($orderAgg->paid_orders ?? 0);
            $paidRevenue = (float) ($orderAgg->paid_revenue ?? 0.0);
            $preparingOrdersCount = (int) ($orderAgg->preparing_orders ?? 0);
        } catch (Throwable) {
            // Entorno offline / testing
        }

        $crmOpenCount = 0;
        $crmInboundToday = 0;
        try {
            $crmOpenCount = WhatsAppConversation::query()
                ->whereIn('status', [WhatsAppConversation::STATUS_OPEN, WhatsAppConversation::STATUS_PENDING])
                ->count();
            $crmInboundToday = WhatsAppMessage::query()
                ->where('direction', WhatsAppMessage::DIRECTION_INBOUND)
                ->whereDate('sent_at', today())
                ->count();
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
                    'label' => 'CRM WhatsApp Activo',
                    'value' => "{$crmOpenCount} activas",
                    'subtext' => "{$crmInboundToday} mensaje(s) entrantes recibidos hoy",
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

    /**
     * Construye métricas personales u operativas para roles no administradores,
     * ocultando totales globales de ventas e inventario.
     *
     * @return array<string, mixed>
     */
    private function buildMemberDashboard(User $user): array
    {
        $role = $user->role ?: User::ROLE_SALES;
        $crmEnabled = $user->canAccessModule('crm');

        $crmMetrics = $this->collectUserCrmMetrics($user);
        $orderCounts = $this->collectOperationalOrderCounts();

        $kpis = match ($role) {
            User::ROLE_WAREHOUSE => $this->buildWarehouseKpis($crmMetrics, $orderCounts, $crmEnabled),
            User::ROLE_SUPPORT => $this->buildSupportKpis($crmMetrics, $orderCounts, $crmEnabled),
            default => $this->buildSalesKpis($crmMetrics, $orderCounts, $crmEnabled),
        };

        $myConversations = [];
        if ($crmEnabled) {
            $myConversations = $this->fetchUserConversations($user);
        }

        $operationalStatuses = match ($role) {
            User::ROLE_WAREHOUSE => [Order::STATUS_PREPARING, Order::STATUS_READY_TO_SHIP, Order::STATUS_READY_FOR_PICKUP, Order::STATUS_PENDING],
            User::ROLE_SUPPORT => [Order::STATUS_CANCELLED, Order::STATUS_PENDING, Order::STATUS_READY_TO_SHIP, Order::STATUS_READY_FOR_PICKUP],
            default => [Order::STATUS_PENDING, Order::STATUS_PREPARING, Order::STATUS_READY_TO_SHIP, Order::STATUS_READY_FOR_PICKUP],
        };

        $operationalOrders = $this->fetchOperationalOrders($operationalStatuses);

        $lowStockProducts = [];
        if ($role === User::ROLE_WAREHOUSE && $user->canAccessModule('products')) {
            $lowStockProducts = $this->fetchLowStockProducts();
        }

        return [
            'role' => $role,
            'role_label' => $user->roleLabel(),
            'area_label' => $user->areaLabel(),
            'user_name' => $user->name,
            'available_for_crm' => (bool) $user->available_for_crm,
            'crm_enabled' => $crmEnabled,
            'kpis' => $kpis,
            'my_conversations' => $myConversations,
            'operational_orders' => $operationalOrders,
            'low_stock_products' => $lowStockProducts,
            'quick_actions' => $this->buildQuickActions($user),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function collectUserCrmMetrics(User $user): array
    {
        try {
            return [
                'active_chats' => WhatsAppConversation::query()
                    ->where('assigned_user_id', $user->id)
                    ->whereIn('status', [WhatsAppConversation::STATUS_OPEN, WhatsAppConversation::STATUS_PENDING])
                    ->count(),
                'unread_messages' => (int) WhatsAppConversation::query()
                    ->where('assigned_user_id', $user->id)
                    ->sum('unread_count'),
                'resolved_chats' => WhatsAppConversation::query()
                    ->where('assigned_user_id', $user->id)
                    ->where('status', WhatsAppConversation::STATUS_RESOLVED)
                    ->count(),
                'contacted_today' => WhatsAppMessage::query()
                    ->where('sender_user_id', $user->id)
                    ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
                    ->whereDate('sent_at', today())
                    ->distinct()
                    ->count('conversation_id'),
                'contacted_total' => WhatsAppMessage::query()
                    ->where('sender_user_id', $user->id)
                    ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
                    ->distinct()
                    ->count('conversation_id'),
            ];
        } catch (Throwable) {
            return [
                'active_chats' => 0,
                'unread_messages' => 0,
                'resolved_chats' => 0,
                'contacted_today' => 0,
                'contacted_total' => 0,
            ];
        }
    }

    /**
     * @return array<string, int>
     */
    private function collectOperationalOrderCounts(): array
    {
        $counts = [
            'pending' => 0,
            'preparing' => 0,
            'ready_for_pickup' => 0,
            'ready_to_ship' => 0,
            'shipped' => 0,
            'cancelled' => 0,
        ];

        try {
            $grouped = Order::query()
                ->selectRaw('order_status, COUNT(*) as aggregate')
                ->groupBy('order_status')
                ->pluck('aggregate', 'order_status');

            $counts['pending'] = (int) ($grouped[Order::STATUS_PENDING] ?? 0);
            $counts['preparing'] = (int) ($grouped[Order::STATUS_PREPARING] ?? 0);
            $counts['ready_for_pickup'] = (int) ($grouped[Order::STATUS_READY_FOR_PICKUP] ?? 0);
            $counts['ready_to_ship'] = (int) ($grouped[Order::STATUS_READY_TO_SHIP] ?? 0);
            $counts['shipped'] = (int) ($grouped[Order::STATUS_SHIPPED] ?? 0);
            $counts['cancelled'] = (int) ($grouped[Order::STATUS_CANCELLED] ?? 0);
        } catch (Throwable) {
            // Entorno offline / testing
        }

        return $counts;
    }

    /**
     * @param  array<string, int>  $crm
     * @param  array<string, int>  $orders
     * @return list<array<string, string>>
     */
    private function buildSalesKpis(array $crm, array $orders, bool $crmEnabled): array
    {
        $activeOrders = $orders['pending'] + $orders['preparing'] + $orders['ready_for_pickup'] + $orders['ready_to_ship'];

        if (! $crmEnabled) {
            return [
                [
                    'label' => 'Pedidos en Seguimiento',
                    'value' => "{$activeOrders} pedidos",
                    'subtext' => 'Órdenes activas en proceso',
                    'badge' => 'Operación',
                ],
                [
                    'label' => 'Listos en Mostrador',
                    'value' => "{$orders['ready_for_pickup']} pedidos",
                    'subtext' => 'Esperando recolección presencial',
                    'badge' => 'Mostrador',
                ],
                [
                    'label' => 'En Preparación',
                    'value' => "{$orders['preparing']} pedidos",
                    'subtext' => 'En proceso de surtido y empaque',
                    'badge' => 'Almacén',
                ],
                [
                    'label' => 'Enviados con Guía',
                    'value' => "{$orders['shipped']} pedidos",
                    'subtext' => 'Órdenes despachadas por paquetería',
                    'badge' => 'Envíos',
                ],
            ];
        }

        return [
            [
                'label' => 'Mis Chats Activos',
                'value' => (string) $crm['active_chats'],
                'subtext' => "{$crm['unread_messages']} mensaje(s) sin leer asignados a ti",
                'badge' => 'Mi CRM',
            ],
            [
                'label' => 'Clientes Contactados Hoy',
                'value' => (string) $crm['contacted_today'],
                'subtext' => "Histórico atendidos por ti: {$crm['contacted_total']} cliente(s)",
                'badge' => 'Mi Gestión',
            ],
            [
                'label' => 'Mis Casos Resueltos',
                'value' => (string) $crm['resolved_chats'],
                'subtext' => 'Conversaciones cerradas bajo tu atención',
                'badge' => 'Cierre',
            ],
            [
                'label' => 'Pedidos en Seguimiento',
                'value' => "{$activeOrders} pedidos",
                'subtext' => "{$orders['ready_for_pickup']} listos en mostrador · {$orders['preparing']} en almacén",
                'badge' => 'Operación',
            ],
        ];
    }

    /**
     * @param  array<string, int>  $crm
     * @param  array<string, int>  $orders
     * @return list<array<string, string>>
     */
    private function buildWarehouseKpis(array $crm, array $orders, bool $crmEnabled): array
    {
        try {
            $lowStockCount = Product::query()
                ->where('status', 'published')
                ->where('stock', '<=', 3)
                ->count();
        } catch (Throwable) {
            $lowStockCount = 0;
        }

        if ($crmEnabled) {
            return [
                [
                    'label' => 'Pedidos por Empacar',
                    'value' => "{$orders['preparing']} pedidos",
                    'subtext' => 'Listos para surtido y empaque',
                    'badge' => 'Almacén',
                ],
                [
                    'label' => 'Alertas de Stock Bajo',
                    'value' => "{$lowStockCount} piezas",
                    'subtext' => 'Publicaciones activas con 3 unidades o menos',
                    'badge' => 'Surtido',
                ],
                [
                    'label' => 'Mis Chats Activos',
                    'value' => (string) $crm['active_chats'],
                    'subtext' => "{$crm['unread_messages']} mensaje(s) sin leer en CRM",
                    'badge' => 'Ventas CRM',
                ],
                [
                    'label' => 'Clientes Contactados Hoy',
                    'value' => (string) $crm['contacted_today'],
                    'subtext' => "Histórico atendidos por ti: {$crm['contacted_total']} cliente(s)",
                    'badge' => 'Mi Gestión',
                ],
            ];
        }

        return [
            [
                'label' => 'Pedidos por Empacar',
                'value' => "{$orders['preparing']} pedidos",
                'subtext' => 'Listos para surtido y empaque',
                'badge' => 'Prioridad',
            ],
            [
                'label' => 'Listos en Mostrador',
                'value' => "{$orders['ready_for_pickup']} pedidos",
                'subtext' => 'Esperando recolección presencial del cliente',
                'badge' => 'Mostrador',
            ],
            [
                'label' => 'Enviados con Guía',
                'value' => "{$orders['shipped']} pedidos",
                'subtext' => 'Órdenes despachadas en tránsito',
                'badge' => 'Paquetería',
            ],
            [
                'label' => 'Alertas de Stock Bajo',
                'value' => "{$lowStockCount} piezas",
                'subtext' => 'Publicaciones activas con 3 unidades o menos',
                'badge' => 'Surtido',
            ],
        ];
    }

    /**
     * @param  array<string, int>  $crm
     * @param  array<string, int>  $orders
     * @return list<array<string, string>>
     */
    private function buildSupportKpis(array $crm, array $orders, bool $crmEnabled): array
    {
        $followUpCount = $orders['cancelled'] + $orders['pending'];

        if (! $crmEnabled) {
            return [
                [
                    'label' => 'Pedidos por Revisar',
                    'value' => "{$followUpCount} órdenes",
                    'subtext' => "{$orders['cancelled']} cancelados · {$orders['pending']} pendientes",
                    'badge' => 'Seguimiento',
                ],
                [
                    'label' => 'Listos en Mostrador',
                    'value' => "{$orders['ready_for_pickup']} pedidos",
                    'subtext' => 'Esperando recolección del cliente',
                    'badge' => 'Mostrador',
                ],
                [
                    'label' => 'En Preparación',
                    'value' => "{$orders['preparing']} pedidos",
                    'subtext' => 'En almacén listos para despacho',
                    'badge' => 'Almacén',
                ],
                [
                    'label' => 'Enviados con Guía',
                    'value' => "{$orders['shipped']} pedidos",
                    'subtext' => 'Órdenes en tránsito',
                    'badge' => 'Paquetería',
                ],
            ];
        }

        return [
            [
                'label' => 'Mis Casos Abiertos',
                'value' => (string) $crm['active_chats'],
                'subtext' => "{$crm['unread_messages']} mensaje(s) pendientes por responder",
                'badge' => 'Mi Bandeja',
            ],
            [
                'label' => 'Clientes Atendidos Hoy',
                'value' => (string) $crm['contacted_today'],
                'subtext' => "Histórico atendidos por ti: {$crm['contacted_total']} cliente(s)",
                'badge' => 'Atención',
            ],
            [
                'label' => 'Casos Resueltos por Mí',
                'value' => (string) $crm['resolved_chats'],
                'subtext' => 'Garantías o dudas cerradas por ti',
                'badge' => 'Resolución',
            ],
            [
                'label' => 'Pedidos por Revisar',
                'value' => "{$followUpCount} órdenes",
                'subtext' => "{$orders['cancelled']} cancelados · {$orders['pending']} pendientes",
                'badge' => 'Seguimiento',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchUserConversations(User $user): array
    {
        try {
            return WhatsAppConversation::query()
                ->with('customer')
                ->where('assigned_user_id', $user->id)
                ->orderByDesc('last_message_at')
                ->orderByDesc('id')
                ->limit(6)
                ->get()
                ->map(fn (WhatsAppConversation $conv) => [
                    'id' => $conv->id,
                    'customer_name' => $conv->customer?->name ?? 'Cliente WhatsApp',
                    'phone' => $conv->customer?->phone ?: $conv->phone,
                    'status_label' => WhatsAppConversation::statusOptions()[$conv->status] ?? $conv->status,
                    'unread_count' => (int) $conv->unread_count,
                    'last_message_preview' => $conv->last_message_preview ?? 'Conversación iniciada',
                    'last_message_at_formatted' => $conv->last_message_at?->format('d/m H:i') ?? $conv->created_at?->format('d/m H:i'),
                    'url' => route('admin.crm.index', ['conversation' => $conv->id]),
                ])
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  list<string>  $statuses
     * @return list<array<string, mixed>>
     */
    private function fetchOperationalOrders(array $statuses): array
    {
        try {
            return Order::query()
                ->withCount('items')
                ->whereIn('order_status', $statuses)
                ->orderByDesc('id')
                ->limit(6)
                ->get()
                ->map(fn (Order $order) => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_name' => $order->customer_name,
                    'items_count' => (int) ($order->items_count ?? 0),
                    'delivery_label' => $order->delivery_method === Order::DELIVERY_PICKUP ? 'Mostrador' : 'Paquetería',
                    'order_status' => $order->order_status,
                    'order_status_label' => $order->orderStatusLabel(),
                    'created_at_formatted' => $order->created_at?->format('d/m H:i'),
                    'url' => route('admin.orders.show', $order->id),
                ])
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchLowStockProducts(int $limit = 6): array
    {
        try {
            return Product::query()
                ->select([
                    'id',
                    'sku',
                    'title',
                    'vehicle_brand',
                    'vehicle_model',
                    'year_start',
                    'year_end',
                    'stock',
                ])
                ->where('status', 'published')
                ->where('stock', '<=', 3)
                ->orderBy('stock')
                ->orderBy('id')
                ->limit($limit)
                ->get()
                ->map(fn (Product $product) => [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'title' => $product->title,
                    'vehicle' => "{$product->vehicle_brand} {$product->vehicle_model} ({$product->year_start}–{$product->year_end})",
                    'stock' => (int) $product->stock,
                    'url' => route('admin.products.edit', $product->id),
                ])
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, string>>
     */
    private function buildQuickActions(User $user): array
    {
        $actions = [];

        if ($user->canAccessModule('crm')) {
            $actions[] = [
                'label' => 'Ir a mi Bandeja CRM',
                'url' => route('admin.crm.index', ['scope' => 'mine']),
                'primary' => '1',
            ];
        }

        if ($user->canAccessModule('orders')) {
            $actions[] = [
                'label' => 'Ver Pedidos Operativos',
                'url' => route('admin.orders.index'),
                'primary' => $user->canAccessModule('crm') ? '0' : '1',
            ];
        }

        if ($user->canAccessModule('customers')) {
            $actions[] = [
                'label' => 'Directorio de Clientes',
                'url' => route('admin.customers.index'),
                'primary' => '0',
            ];
        }

        return $actions;
    }
}
