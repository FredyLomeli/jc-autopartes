<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    dashboardMode: {
        type: String,
        default: 'admin',
    },
    catalogStats: {
        type: Object,
        default: null,
    },
    demoCards: {
        type: Array,
        default: () => [],
    },
    recentProducts: {
        type: Array,
        default: () => [],
    },
    channelSummary: {
        type: Object,
        default: null,
    },
    memberDashboard: {
        type: Object,
        default: null,
    },
});
</script>

<template>
    <Head title="Panel de Administración — JC Autopartes" />

    <!-- Vista Operativa Personalizada para Integrantes (Ventas, Almacén, Soporte) -->
    <AdminLayout
        v-if="dashboardMode === 'member' && memberDashboard"
        :title="`Hola, ${memberDashboard.user_name}`"
        :subtitle="`Tus indicadores operativos · ${memberDashboard.role_label} (${memberDashboard.area_label})`"
    >
        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <Link
                    v-for="action in memberDashboard.quick_actions"
                    :key="action.label"
                    :href="action.url"
                    :class="action.primary === '1'
                        ? 'bg-primary hover:bg-primary-hover text-white'
                        : 'bg-white border border-border hover:bg-surface text-dark'"
                    class="font-bold px-3.5 py-2 rounded-base text-xs sm:text-sm transition-colors"
                >
                    {{ action.label }}
                </Link>
            </div>
        </template>

        <div class="space-y-8">
            <!-- KPIs personales / del área -->
            <section>
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                        Mis Indicadores del Día
                    </h2>
                    <span class="px-2.5 py-0.5 rounded-full bg-surface border border-border text-[11px] font-bold text-gray-600">
                        {{ memberDashboard.role_label }}
                    </span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div
                        v-for="kpi in memberDashboard.kpis"
                        :key="kpi.label"
                        class="bg-white rounded-card border border-border p-5 shadow-sm flex flex-col justify-between"
                    >
                        <div>
                            <div class="flex items-center justify-between gap-2 mb-2">
                                <span class="text-xs font-bold uppercase text-gray-500">{{ kpi.label }}</span>
                                <span
                                    v-if="kpi.badge"
                                    class="px-2 py-0.5 rounded bg-surface border border-border text-[10px] font-bold uppercase text-gray-600"
                                >
                                    {{ kpi.badge }}
                                </span>
                            </div>
                            <p class="text-2xl font-extrabold text-dark">{{ kpi.value }}</p>
                        </div>
                        <p class="text-xs text-gray-500 mt-3 pt-2 border-t border-border/60">
                            {{ kpi.subtext }}
                        </p>
                    </div>
                </div>
            </section>

            <!-- Paneles Operativos según Rol y habilitación CRM -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <section
                    v-if="memberDashboard.crm_enabled"
                    class="bg-white rounded-card border border-border shadow-sm overflow-hidden"
                >
                    <div class="px-5 py-4 border-b border-border flex items-center justify-between">
                        <div>
                            <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                                Mis Conversaciones CRM
                            </h2>
                            <p class="text-xs text-gray-500">Clientes asignados directamente a tu usuario</p>
                        </div>
                        <Link
                            :href="route('admin.crm.index', { scope: 'mine' })"
                            class="text-xs font-bold text-primary hover:underline"
                        >
                            Abrir bandeja &rarr;
                        </Link>
                    </div>

                    <div v-if="memberDashboard.my_conversations.length === 0" class="p-6 text-center text-xs text-gray-500">
                        Aún no tienes conversaciones asignadas en el CRM WhatsApp.
                    </div>

                    <ul v-else class="divide-y divide-border">
                        <li
                            v-for="conv in memberDashboard.my_conversations"
                            :key="conv.id"
                            class="px-5 py-3 hover:bg-surface/60"
                        >
                            <Link :href="conv.url" class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="text-sm font-bold text-dark truncate">{{ conv.customer_name }}</p>
                                    <p class="text-xs text-gray-500 truncate">{{ conv.last_message_preview }}</p>
                                </div>
                                <div class="flex flex-col items-end gap-1 flex-shrink-0">
                                    <span class="text-[11px] font-bold text-gray-500">{{ conv.status_label }}</span>
                                    <span
                                        v-if="conv.unread_count > 0"
                                        class="px-1.5 py-0.5 rounded-full bg-emerald-600 text-white text-[10px] font-extrabold"
                                    >
                                        {{ conv.unread_count }} sin leer
                                    </span>
                                </div>
                            </Link>
                        </li>
                    </ul>
                </section>

                <section
                    v-if="memberDashboard.role === 'warehouse'"
                    class="bg-white rounded-card border border-border shadow-sm overflow-hidden"
                >
                    <div class="px-5 py-4 border-b border-border flex items-center justify-between">
                        <div>
                            <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                                Alertas de Stock Bajo
                            </h2>
                            <p class="text-xs text-gray-500">Piezas publicadas con 3 unidades o menos</p>
                        </div>
                        <Link :href="route('admin.products.index')" class="text-xs font-bold text-primary hover:underline">
                            Ver catálogo &rarr;
                        </Link>
                    </div>

                    <div v-if="memberDashboard.low_stock_products.length === 0" class="p-6 text-center text-xs text-gray-500">
                        No hay piezas publicadas en nivel crítico de inventario.
                    </div>

                    <ul v-else class="divide-y divide-border">
                        <li
                            v-for="item in memberDashboard.low_stock_products"
                            :key="item.id"
                            class="px-5 py-3 flex items-center justify-between gap-3 hover:bg-surface/60"
                        >
                            <div class="min-w-0">
                                <Link :href="item.url" class="text-sm font-bold text-dark hover:text-primary truncate block">
                                    {{ item.title }}
                                </Link>
                                <p class="text-xs text-gray-500 truncate">
                                    SKU: {{ item.sku }} · {{ item.vehicle }}
                                </p>
                            </div>
                            <span
                                :class="item.stock === 0 ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800'"
                                class="px-2.5 py-1 rounded text-xs font-extrabold whitespace-nowrap"
                            >
                                {{ item.stock }} pza(s)
                            </span>
                        </li>
                    </ul>
                </section>

                <!-- Columna 2: Pedidos Operativos (sin totales generales de ventas) -->
                <section class="bg-white rounded-card border border-border shadow-sm overflow-hidden">
                    <div class="px-5 py-4 border-b border-border flex items-center justify-between">
                        <div>
                            <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                                Pedidos en Operación
                            </h2>
                            <p class="text-xs text-gray-500">Órdenes recientes por surtir, entregar o revisar</p>
                        </div>
                        <Link :href="route('admin.orders.index')" class="text-xs font-bold text-primary hover:underline">
                            Ver todos &rarr;
                        </Link>
                    </div>

                    <div v-if="memberDashboard.operational_orders.length === 0" class="p-6 text-center text-xs text-gray-500">
                        Sin pedidos pendientes en este momento.
                    </div>

                    <ul v-else class="divide-y divide-border">
                        <li
                            v-for="ord in memberDashboard.operational_orders"
                            :key="ord.id"
                            class="px-5 py-3 flex items-center justify-between gap-3 hover:bg-surface/60"
                        >
                            <div class="min-w-0">
                                <Link :href="ord.url" class="text-sm font-extrabold font-mono text-dark hover:text-primary">
                                    {{ ord.order_number }}
                                </Link>
                                <p class="text-xs text-gray-600 truncate">
                                    {{ ord.customer_name }} · {{ ord.items_count }} pza(s) · {{ ord.delivery_label }}
                                </p>
                            </div>
                            <span class="px-2.5 py-1 rounded-full bg-surface border border-border text-[11px] font-bold text-dark whitespace-nowrap">
                                {{ ord.order_status_label }}
                            </span>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AdminLayout>

    <!-- Vista Ejecutiva Completa (Administrador) -->
    <AdminLayout
        v-else
        title="Panel de Control"
        subtitle="Resumen general de catálogo e indicadores operativos"
    >
        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <Link
                    :href="route('admin.reports.index')"
                    class="bg-white border border-border hover:bg-surface text-dark font-bold px-3.5 py-2 rounded-base text-xs sm:text-sm transition-colors"
                >
                    Analítica Multicanal
                </Link>
                <Link
                    :href="route('admin.products.index')"
                    class="bg-primary hover:bg-primary-hover text-white font-bold px-4 py-2 rounded-base text-xs sm:text-sm transition-colors"
                >
                    Administrar Artículos
                </Link>
            </div>
        </template>

        <div class="space-y-8">
            <!-- Estado Real del Catálogo en Base de Datos -->
            <section v-if="catalogStats">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                        Resumen de Inventario y Catálogo
                    </h2>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="bg-white rounded-card border border-border p-5 shadow-sm">
                        <span class="text-xs font-bold uppercase text-gray-500">Artículos Registrados</span>
                        <p class="text-2xl font-extrabold text-dark mt-1">{{ catalogStats.total_products }}</p>
                        <p class="text-xs text-gray-500 mt-1">
                            {{ catalogStats.published_products }} publicados · {{ catalogStats.draft_products }} en borrador
                        </p>
                    </div>

                    <div class="bg-white rounded-card border border-border p-5 shadow-sm">
                        <span class="text-xs font-bold uppercase text-gray-500">Piezas Publicadas en Tienda</span>
                        <p class="text-2xl font-extrabold text-green-700 mt-1">{{ catalogStats.published_products }}</p>
                        <p class="text-xs text-gray-500 mt-1">Visibles en el catálogo público</p>
                    </div>

                    <div class="bg-white rounded-card border border-border p-5 shadow-sm">
                        <span class="text-xs font-bold uppercase text-gray-500">Existencias Totales</span>
                        <p class="text-2xl font-extrabold text-dark mt-1">{{ catalogStats.total_stock_units }} pzas</p>
                        <p class="text-xs text-gray-500 mt-1">Suma de unidades disponibles</p>
                    </div>

                    <div class="bg-white rounded-card border border-border p-5 shadow-sm">
                        <span class="text-xs font-bold uppercase text-gray-500">Valor de Inventario</span>
                        <p class="text-xl font-extrabold text-primary mt-1 whitespace-nowrap">{{ catalogStats.formatted_inventory_value }}</p>
                        <p class="text-xs text-gray-500 mt-1">Total estimado en almacén</p>
                    </div>
                </div>
            </section>

            <!-- Indicadores Operativos -->
            <section>
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                        Indicadores Operativos
                    </h2>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div
                        v-for="card in demoCards"
                        :key="card.label"
                        class="bg-white rounded-card border border-border p-5 shadow-sm flex flex-col justify-between"
                    >
                        <div>
                            <div class="flex items-center justify-between gap-2 mb-2">
                                <span class="text-xs font-bold uppercase text-gray-500">{{ card.label }}</span>
                                <span
                                    v-if="card.badge"
                                    class="px-2 py-0.5 rounded bg-surface border border-border text-[10px] font-bold uppercase text-gray-600"
                                >
                                    {{ card.badge }}
                                </span>
                            </div>
                            <p class="text-xl font-extrabold text-dark">{{ card.value }}</p>
                        </div>
                        <p class="text-xs text-gray-500 mt-3 pt-2 border-t border-border/60">
                            {{ card.subtext }}
                        </p>
                    </div>
                </div>
            </section>

            <!-- Comparativa rápida Tienda Web vs Mercado Libre (30 días) -->
            <section v-if="channelSummary" class="bg-white rounded-card border border-border p-5 shadow-sm">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4">
                    <div>
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                            Comparativa de Canales ({{ channelSummary.period_label }})
                        </h2>
                        <p class="text-xs text-gray-500">
                            Participación y ventas reales entre Tienda Web y Mercado Libre
                        </p>
                    </div>
                    <Link
                        :href="route('admin.reports.index')"
                        class="text-xs font-bold text-primary hover:underline whitespace-nowrap"
                    >
                        Ver desglose por 10 categorías &rarr;
                    </Link>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div class="rounded-base border border-border bg-surface/50 p-4">
                        <span class="text-[11px] font-bold uppercase text-gray-500">Tienda Web (Directa)</span>
                        <p class="text-xl font-extrabold text-dark mt-1">
                            {{ channelSummary.web.formatted_collected_revenue }}
                        </p>
                        <p class="text-xs text-gray-500 mt-1">
                            {{ channelSummary.web.orders_count }} pedidos · {{ channelSummary.web.units_sold }} pzas ({{ channelSummary.web.share_pct }}%)
                        </p>
                    </div>

                    <div class="rounded-base border border-border bg-amber-50/40 p-4">
                        <span class="text-[11px] font-bold uppercase text-amber-800">Mercado Libre</span>
                        <p class="text-xl font-extrabold text-dark mt-1">
                            {{ channelSummary.mercadolibre.formatted_gross_revenue }}
                        </p>
                        <p class="text-xs text-gray-600 mt-1">
                            {{ channelSummary.mercadolibre.orders_count }} ventas · {{ channelSummary.mercadolibre.units_sold }} pzas ({{ channelSummary.mercadolibre.share_pct }}%) · Neto: {{ channelSummary.mercadolibre.formatted_net_revenue }}
                        </p>
                    </div>

                    <div class="rounded-base border border-border bg-emerald-50/40 p-4">
                        <span class="text-[11px] font-bold uppercase text-emerald-800">Ingreso Combinado</span>
                        <p class="text-xl font-extrabold text-emerald-900 mt-1">
                            {{ channelSummary.combined.formatted_gross_revenue }}
                        </p>
                        <p class="text-xs text-emerald-700 mt-1">
                            {{ channelSummary.combined.orders_count }} órdenes totales · Neto tras comisiones: {{ channelSummary.combined.formatted_net_revenue }}
                        </p>
                    </div>
                </div>
            </section>

            <!-- Últimos Artículos en Catálogo -->
            <section class="bg-white rounded-card border border-border shadow-sm overflow-hidden">
                <div class="px-6 py-4 border-b border-border flex items-center justify-between">
                    <div>
                        <h2 class="text-base font-extrabold text-dark">Últimos Artículos Registrados</h2>
                        <p class="text-xs text-gray-500">Vista rápida de las refacciones más recientes en el catálogo</p>
                    </div>
                    <Link
                        :href="route('admin.products.index')"
                        class="text-xs font-bold text-primary hover:underline"
                    >
                        Ver todos los artículos &rarr;
                    </Link>
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-border text-sm">
                        <thead class="bg-surface text-xs font-bold uppercase text-gray-600">
                            <tr>
                                <th class="px-6 py-3 text-left">Pieza / SKU</th>
                                <th class="px-6 py-3 text-left">Vehículo Compatible</th>
                                <th class="px-6 py-3 text-left">Estado</th>
                                <th class="px-6 py-3 text-right">Existencia</th>
                                <th class="px-6 py-3 text-right">Precio</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border bg-white">
                            <tr v-for="item in recentProducts" :key="item.id" class="hover:bg-surface/60">
                                <td class="px-6 py-3.5">
                                    <div class="flex items-center gap-3">
                                        <img
                                            :src="item.photo_url"
                                            :alt="item.title"
                                            loading="lazy"
                                            decoding="async"
                                            class="w-11 h-9 rounded object-cover border border-border shrink-0"
                                        />
                                        <div>
                                            <p class="font-bold text-dark">{{ item.title }}</p>
                                            <p class="text-xs font-mono text-gray-500">SKU: {{ item.sku }} · {{ item.category }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-6 py-3.5 text-xs font-semibold text-gray-700">
                                    {{ item.vehicle }}
                                </td>
                                <td class="px-6 py-3.5">
                                    <span
                                        :class="item.status === 'published' ? 'bg-green-100 text-green-800' : 'bg-gray-200 text-gray-700'"
                                        class="px-2.5 py-0.5 rounded text-xs font-bold"
                                    >
                                        {{ item.status === 'published' ? 'Publicado' : 'Borrador' }}
                                    </span>
                                </td>
                                <td class="px-6 py-3.5 text-right font-bold text-dark">
                                    {{ item.stock }} pza(s)
                                </td>
                                <td class="px-6 py-3.5 text-right font-extrabold text-dark whitespace-nowrap">
                                    {{ item.formatted_price }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </AdminLayout>
</template>
