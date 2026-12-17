<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    report: {
        type: Object,
        required: true,
    },
    periods: {
        type: Array,
        required: true,
    },
    mercadolibreConnected: {
        type: Boolean,
        default: false,
    },
    webhookUrl: {
        type: String,
        required: true,
    },
});

const syncingMl = ref(false);
const copiedWebhook = ref(false);

const changePeriod = (periodKey) => {
    router.get(route('admin.reports.index'), { period: periodKey }, {
        preserveScroll: true,
        preserveState: true,
    });
};

const syncMercadoLibreOrders = () => {
    if (syncingMl.value) return;
    syncingMl.value = true;
    router.post(route('admin.reports.sync-ml'), {}, {
        preserveScroll: true,
        onFinish: () => {
            syncingMl.value = false;
        },
    });
};

const copyWebhookUrl = async () => {
    try {
        await navigator.clipboard.writeText(props.webhookUrl);
        copiedWebhook.value = true;
        setTimeout(() => {
            copiedWebhook.value = false;
        }, 2200);
    } catch {
        copiedWebhook.value = false;
    }
};

const formatMxn = (value) => {
    return new Intl.NumberFormat('es-MX', {
        style: 'currency',
        currency: 'MXN',
        minimumFractionDigits: 2,
    }).format(Number(value || 0));
};

const lastSyncedLabel = computed(() => {
    const raw = props.report?.mercadolibre?.last_synced_at;
    if (!raw) return 'Sin registros sincronizados aún';
    try {
        return new Date(raw).toLocaleString('es-MX', {
            dateStyle: 'medium',
            timeStyle: 'short',
        });
    } catch {
        return raw;
    }
});
</script>

<template>
    <Head title="Analítica Multicanal — JC Autopartes" />

    <AdminLayout
        title="Analítica Multicanal y Categorías"
        subtitle="Comparativa de ventas, piezas y comisiones reales entre Tienda Web y Mercado Libre"
    >
        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="mercadolibreConnected"
                    type="button"
                    :disabled="syncingMl"
                    @click="syncMercadoLibreOrders"
                    class="bg-yellow-400 hover:bg-yellow-500 disabled:opacity-60 text-gray-900 font-black px-4 py-2 rounded-base text-xs sm:text-sm transition-colors inline-flex items-center gap-2"
                >
                    <svg v-if="syncingMl" class="w-4 h-4 animate-spin" viewBox="0 0 24 24" fill="none">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z" />
                    </svg>
                    <span>{{ syncingMl ? 'Actualizando ventas ML...' : 'Actualizar Ventas de ML' }}</span>
                </button>
                <Link
                    v-else
                    :href="route('admin.settings.index')"
                    class="bg-amber-100 hover:bg-amber-200 text-amber-900 font-bold px-3.5 py-2 rounded-base text-xs sm:text-sm transition-colors"
                >
                    Conectar Mercado Libre &rarr;
                </Link>
            </div>
        </template>

        <div class="space-y-6">
            <!-- Selector de Periodo + Estado de Webhook Bidireccional -->
            <section class="bg-white rounded-card border border-border p-4 sm:p-5 shadow-sm flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-extrabold uppercase text-gray-500 mr-1">Periodo:</span>
                    <button
                        v-for="p in periods"
                        :key="p.key"
                        type="button"
                        @click="changePeriod(p.key)"
                        :class="report.period === p.key
                            ? 'bg-dark text-white border-dark'
                            : 'bg-surface text-gray-700 border-border hover:bg-gray-100'"
                        class="px-3 py-1.5 rounded-base border text-xs font-bold transition-colors"
                    >
                        {{ p.label }}
                    </button>
                </div>

                <div class="flex flex-col sm:flex-row sm:items-center gap-2 text-xs text-gray-600">
                    <span class="font-semibold">
                        Última actualización ML:
                        <strong class="text-dark">{{ lastSyncedLabel }}</strong>
                    </span>
                </div>
            </section>

            <!-- KPIs Principales por Canal -->
            <section class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <!-- Tienda Web -->
                <div class="bg-white rounded-card border border-border p-5 shadow-sm space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-extrabold uppercase tracking-wider text-primary">
                            Tienda Web Directa
                        </span>
                        <span class="px-2 py-0.5 rounded bg-rose-50 text-primary text-[11px] font-extrabold">
                            {{ report.web.share_pct }}% del ingreso
                        </span>
                    </div>
                    <div>
                        <p class="text-2xl font-extrabold text-dark">
                            {{ report.web.formatted_collected_revenue }}
                        </p>
                        <p class="text-xs text-gray-500 mt-0.5">
                            {{ report.web.orders_count }} pedidos acreditados · {{ report.web.units_sold }} piezas vendidas
                        </p>
                    </div>
                    <div class="pt-3 border-t border-border/70 grid grid-cols-2 gap-2 text-xs">
                        <div>
                            <span class="block text-gray-500">Ticket promedio</span>
                            <strong class="text-dark">{{ report.web.formatted_average_ticket }}</strong>
                        </div>
                        <div>
                            <span class="block text-gray-500">Neto est. (post MP)</span>
                            <strong class="text-emerald-700">{{ report.web.formatted_net_revenue }}</strong>
                        </div>
                    </div>
                    <p class="text-[11px] text-gray-400">
                        Comisión est. pasarela Mercado Pago: {{ report.web.formatted_estimated_gateway_fees }}
                        <span v-if="report.web.cash_orders_count > 0">
                            ({{ report.web.cash_orders_count }} en efectivo mostrador sin comisión)
                        </span>
                    </p>
                </div>

                <!-- Mercado Libre -->
                <div class="bg-white rounded-card border border-border p-5 shadow-sm space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-extrabold uppercase tracking-wider text-amber-700">
                            Mercado Libre
                        </span>
                        <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 text-[11px] font-extrabold">
                            {{ report.mercadolibre.share_pct }}% del ingreso
                        </span>
                    </div>
                    <div>
                        <p class="text-2xl font-extrabold text-dark">
                            {{ report.mercadolibre.formatted_gross_revenue }}
                        </p>
                        <p class="text-xs text-gray-500 mt-0.5">
                            {{ report.mercadolibre.orders_count }} ventas pagadas · {{ report.mercadolibre.units_sold }} piezas vendidas
                        </p>
                    </div>
                    <div class="pt-3 border-t border-border/70 grid grid-cols-2 gap-2 text-xs">
                        <div>
                            <span class="block text-gray-500">Comisiones ML ({{ report.mercadolibre.fee_pct }}%)</span>
                            <strong class="text-rose-700">-{{ report.mercadolibre.formatted_marketplace_fees }}</strong>
                        </div>
                        <div>
                            <span class="block text-gray-500">Ingreso neto real</span>
                            <strong class="text-emerald-700">{{ report.mercadolibre.formatted_net_revenue }}</strong>
                        </div>
                    </div>
                    <p class="text-[11px] text-gray-400">
                        Ticket promedio ML: {{ report.mercadolibre.formatted_average_ticket }}
                    </p>
                </div>

                <!-- Consolidado & Rentabilidad Canal Propio -->
                <div class="bg-white rounded-card border border-border p-5 shadow-sm space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-extrabold uppercase tracking-wider text-emerald-700">
                            Consolidado Omnicanal
                        </span>
                        <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 text-[11px] font-extrabold">
                            {{ report.period_label }}
                        </span>
                    </div>
                    <div>
                        <p class="text-2xl font-extrabold text-dark">
                            {{ report.combined.formatted_gross_revenue }}
                        </p>
                        <p class="text-xs text-gray-500 mt-0.5">
                            {{ report.combined.orders_count }} órdenes totales · {{ report.combined.units_sold }} piezas desplazadas
                        </p>
                    </div>
                    <div class="pt-3 border-t border-border/70 grid grid-cols-2 gap-2 text-xs">
                        <div>
                            <span class="block text-gray-500">Ingreso neto conjunto</span>
                            <strong class="text-dark">{{ report.combined.formatted_net_revenue }}</strong>
                        </div>
                        <div>
                            <span class="block text-gray-500">Ahorro est. canal web</span>
                            <strong class="text-emerald-700">+{{ formatMxn(report.combined.estimated_fee_savings_web) }}</strong>
                        </div>
                    </div>

                    <!-- Barra de participación Web vs ML -->
                    <div class="pt-1">
                        <div class="w-full h-2.5 rounded-full bg-gray-100 overflow-hidden flex">
                            <div
                                class="bg-primary h-full transition-all"
                                :style="{ width: `${report.web.share_pct}%` }"
                                title="Tienda Web"
                            />
                            <div
                                class="bg-amber-400 h-full transition-all"
                                :style="{ width: `${report.mercadolibre.share_pct}%` }"
                                title="Mercado Libre"
                            />
                        </div>
                        <div class="flex justify-between text-[11px] font-semibold text-gray-500 mt-1">
                            <span>Web {{ report.web.share_pct }}%</span>
                            <span>ML {{ report.mercadolibre.share_pct }}%</span>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Tabla por las 10 Categorías Oficiales -->
            <section class="bg-white rounded-card border border-border shadow-sm overflow-hidden">
                <div class="px-5 sm:px-6 py-4 border-b border-border flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-extrabold text-dark">
                            Desglose por las 10 Categorías Oficiales
                        </h2>
                        <p class="text-xs text-gray-500">
                            Comparativa de monto, piezas vendidas, comisiones de ML y participación total sobre ingresos
                        </p>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-border text-sm">
                        <thead class="bg-surface text-[11px] font-extrabold uppercase text-gray-600">
                            <tr>
                                <th class="px-5 py-3 text-left">Categoría</th>
                                <th class="px-4 py-3 text-right">Tienda Web</th>
                                <th class="px-4 py-3 text-right">Pzas Web</th>
                                <th class="px-4 py-3 text-right">Mercado Libre</th>
                                <th class="px-4 py-3 text-right">Comisión ML</th>
                                <th class="px-4 py-3 text-right">Neto ML</th>
                                <th class="px-4 py-3 text-right">Pzas ML</th>
                                <th class="px-5 py-3 text-right">Total y Participación</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border bg-white">
                            <tr
                                v-for="row in report.categories"
                                :key="row.category"
                                class="hover:bg-surface/60 transition-colors"
                            >
                                <td class="px-5 py-3.5 font-bold text-dark">
                                    {{ row.category }}
                                </td>
                                <td class="px-4 py-3.5 text-right font-bold text-dark whitespace-nowrap">
                                    {{ row.formatted_web_revenue }}
                                    <span class="block text-[11px] font-normal text-gray-400">
                                        {{ row.web_share_pct }}% web
                                    </span>
                                </td>
                                <td class="px-4 py-3.5 text-right text-gray-700 font-semibold">
                                    {{ row.web_units }}
                                </td>
                                <td class="px-4 py-3.5 text-right font-bold text-dark whitespace-nowrap">
                                    {{ row.formatted_ml_revenue }}
                                    <span class="block text-[11px] font-normal text-gray-400">
                                        {{ row.ml_share_pct }}% ML
                                    </span>
                                </td>
                                <td class="px-4 py-3.5 text-right text-rose-700 font-semibold whitespace-nowrap">
                                    -{{ row.formatted_ml_fees }}
                                </td>
                                <td class="px-4 py-3.5 text-right text-emerald-700 font-bold whitespace-nowrap">
                                    {{ row.formatted_ml_net_revenue }}
                                </td>
                                <td class="px-4 py-3.5 text-right text-gray-700 font-semibold">
                                    {{ row.ml_units }}
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                    <div class="font-extrabold text-dark">
                                        {{ row.formatted_total_revenue }}
                                    </div>
                                    <div class="flex items-center justify-end gap-2 mt-1">
                                        <span class="text-[11px] text-gray-500">
                                            {{ row.total_units }} pzas · {{ row.total_share_pct }}%
                                        </span>
                                        <div class="w-16 h-1.5 bg-gray-100 rounded-full overflow-hidden">
                                            <div
                                                class="h-full bg-primary rounded-full"
                                                :style="{ width: `${Math.min(100, row.total_share_pct)}%` }"
                                            />
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Nota Operativa de Webhook Bidireccional ML -->
            <section class="bg-white rounded-card border border-border p-5 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="space-y-1">
                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-dark">
                        Endpoint de Notificaciones Oficiales (Webhooks Mercado Libre)
                    </h3>
                    <p class="text-xs text-gray-500">
                        Configura los tópicos <code class="font-mono bg-surface px-1 py-0.5 rounded">items</code> y
                        <code class="font-mono bg-surface px-1 py-0.5 rounded">orders_v2</code> en tu aplicación de Mercado Libre Developers apuntando a esta URL para reflejar cambios en tiempo real.
                    </p>
                    <p class="text-xs font-mono text-gray-700 break-all pt-1">
                        {{ webhookUrl }}
                    </p>
                </div>
                <button
                    type="button"
                    @click="copyWebhookUrl"
                    class="px-4 py-2 rounded-base border border-border bg-surface hover:bg-gray-100 text-xs font-bold text-dark shrink-0"
                >
                    {{ copiedWebhook ? '¡URL Copiada!' : 'Copiar URL Webhook' }}
                </button>
            </section>
        </div>
    </AdminLayout>
</template>
