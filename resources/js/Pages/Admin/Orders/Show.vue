<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { confirmDialog } from '@/composables/useConfirm';

const props = defineProps({
    order: {
        type: Object,
        required: true,
    },
    business: {
        type: Object,
        required: true,
    },
});

const statusForm = useForm({
    order_status: props.order.order_status,
    notes: props.order.admin_notes || '',
    tracking_carrier: props.order.tracking_carrier || '',
    tracking_number: props.order.tracking_number || '',
    notify_customer: true,
});

const cancellationPresets = [
    'Pieza no localizada en almacén',
    'Pieza no está en óptimas condiciones',
    'Cliente decidió no llevarla al recoger en tienda',
];

const cashForm = useForm({});

const showStatusModal = ref(false);

const confirmCashPayment = async () => {
    const ok = await confirmDialog({
        title: 'Confirmar Cobro en Efectivo',
        message: `¿Confirmar que el cliente pagó ${props.order.formatted_total} en efectivo directo en tienda?`,
        confirmText: 'Sí, confirmar cobro',
        variant: 'success',
    });

    if (!ok) {
        return;
    }

    cashForm.post(route('admin.orders.confirm-cash-payment', props.order.id), {
        preserveScroll: true,
    });
};

const updateStatus = async () => {
    if (statusForm.order_status === 'cancelled') {
        const ok = await confirmDialog({
            title: `Cancelar pedido ${props.order.order_number}`,
            message: '¿Estás seguro de cancelar este pedido? Si el pedido ya estaba pagado o apartado, el stock de las refacciones se restituirá automáticamente al inventario.',
            confirmText: 'Sí, cancelar pedido',
            variant: 'danger',
        });

        if (!ok) {
            return;
        }
    }

    statusForm.patch(route('admin.orders.update-status', props.order.id), {
        preserveScroll: true,
        onSuccess: () => {
            showStatusModal.value = false;
            statusForm.notes = '';
        },
    });
};

const showRefundModal = ref(false);

const refundPresets = [
    'Devolución por garantía dentro de plazo',
    'Pieza incompatible con el vehículo del cliente',
    'Daño o incidencia ocurrida en paquetería',
    'Acuerdo de reembolso parcial con el cliente',
];

const refundForm = useForm({
    refund_type: 'full',
    amount: props.order.refundable_remaining || 0,
    reason: '',
    restock_items: Boolean(props.order.can_restock_on_refund),
});

const openRefundModal = () => {
    showRefundModal.value = !showRefundModal.value;
    if (showRefundModal.value) {
        refundForm.refund_type = 'full';
        refundForm.amount = props.order.refundable_remaining || 0;
        refundForm.restock_items = Boolean(props.order.can_restock_on_refund);
        refundForm.clearErrors();
    }
};

const submitRefund = async () => {
    const labelAmount = refundForm.refund_type === 'full'
        ? props.order.formatted_refundable_remaining
        : `$${Number(refundForm.amount || 0).toFixed(2)} MXN`;

    const ok = await confirmDialog({
        title: `Emitir reembolso (${labelAmount})`,
        message: `¿Confirmar emisión de reembolso (${labelAmount}) para el pedido ${props.order.order_number}? Esta acción notificará al cliente por correo electrónico.`,
        confirmText: 'Sí, emitir reembolso',
        variant: 'purple',
    });

    if (!ok) {
        return;
    }

    refundForm.post(route('admin.orders.refund', props.order.id), {
        preserveScroll: true,
        onSuccess: () => {
            showRefundModal.value = false;
            refundForm.reason = '';
        },
    });
};

const getPaymentBadgeClass = (status) => {
    switch (status) {
        case 'paid':
            return 'bg-emerald-100 text-emerald-800 border-emerald-200';
        case 'pending_payment':
            return 'bg-amber-100 text-amber-800 border-amber-200';
        case 'failed':
            return 'bg-red-100 text-red-800 border-red-200';
        case 'partially_refunded':
            return 'bg-orange-100 text-orange-800 border-orange-200';
        case 'refunded':
            return 'bg-purple-100 text-purple-800 border-purple-200';
        default:
            return 'bg-gray-100 text-gray-800 border-gray-200';
    }
};

const getOrderStatusBadgeClass = (status) => {
    switch (status) {
        case 'preparing':
            return 'bg-blue-100 text-blue-800 border-blue-200';
        case 'ready_for_pickup':
            return 'bg-teal-100 text-teal-800 border-teal-200';
        case 'shipped':
            return 'bg-indigo-100 text-indigo-800 border-indigo-200';
        case 'delivered':
            return 'bg-emerald-100 text-emerald-800 border-emerald-200';
        case 'cancelled':
            return 'bg-red-100 text-red-800 border-red-200';
        default:
            return 'bg-gray-100 text-gray-800 border-gray-200';
    }
};
</script>

<template>
    <Head :title="`Pedido ${order.order_number} — Administración JC Autopartes`" />

    <AdminLayout
        :title="`Pedido ${order.order_number}`"
        subtitle="Detalle de venta, refacciones empaquetadas, comprobante y logística"
    >
        <!-- Barra Superior: Navegación y Acciones -->
        <div class="mb-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                <Link
                    :href="route('admin.orders.index')"
                    class="bg-white hover:bg-surface text-gray-700 font-bold px-3 py-1.5 rounded-base text-xs border border-border transition-colors flex items-center gap-1 shadow-xs"
                >
                    &larr; Volver a pedidos
                </Link>
                <span class="text-xs text-gray-400">|</span>
                <span class="text-xs text-gray-500">
                    Registrado el <strong>{{ order.created_at_formatted }}</strong>
                </span>
            </div>

            <!-- Botones de Acción -->
            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="order.can_confirm_cash_payment"
                    type="button"
                    @click="confirmCashPayment"
                    :disabled="cashForm.processing"
                    class="bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white font-extrabold px-4 py-2 rounded-base text-xs transition-colors shadow-sm flex items-center gap-1.5 cursor-pointer"
                >
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span>Confirmar Cobro en Efectivo</span>
                </button>

                <button
                    v-if="order.can_refund"
                    type="button"
                    @click="openRefundModal"
                    class="bg-purple-700 hover:bg-purple-800 text-white font-extrabold px-4 py-2 rounded-base text-xs transition-colors shadow-sm flex items-center gap-1.5 cursor-pointer"
                >
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6" />
                    </svg>
                    <span>Emitir Reembolso / Devolución</span>
                </button>

                <button
                    type="button"
                    @click="showStatusModal = !showStatusModal"
                    class="bg-primary hover:bg-primary-dark text-white font-extrabold px-4 py-2 rounded-base text-xs transition-colors shadow-sm flex items-center gap-1.5 cursor-pointer"
                >
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                    </svg>
                    <span>Actualizar Estado Logístico</span>
                </button>
            </div>
        </div>

        <!-- Formulario Desplegable de Cambio de Estado -->
        <div v-if="showStatusModal" class="bg-white rounded-card border-2 border-primary/30 p-5 shadow-sm mb-6 space-y-4">
            <div class="flex items-center justify-between border-b border-border pb-2">
                <h3 class="text-sm font-extrabold text-dark flex items-center gap-2">
                    <span class="w-2 h-2 rounded-full bg-primary"></span>
                    Actualizar Estado del Pedido {{ order.order_number }}
                </h3>
                <button
                    type="button"
                    @click="showStatusModal = false"
                    class="text-xs text-gray-400 hover:text-gray-600 font-bold"
                >
                    ✕ Cerrar
                </button>
            </div>

            <form @submit.prevent="updateStatus" class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                            Nuevo Estado ({{ order.delivery_method === 'pickup' ? 'Mostrador' : 'Envío Paquetería' }})
                        </label>
                        <select
                            v-model="statusForm.order_status"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs text-dark focus:border-primary focus:bg-white"
                        >
                            <option
                                v-for="option in order.allowed_order_statuses"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                            {{ statusForm.order_status === 'cancelled' ? 'Motivo de Cancelación (Opcional)' : 'Notas Internas (Opcional)' }}
                        </label>
                        <input
                            v-model="statusForm.notes"
                            type="text"
                            :placeholder="statusForm.order_status === 'cancelled' ? 'Ej. Pieza no localizada o dañada' : 'Ej. Revisada y empaquetada sin novedad'"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs text-dark focus:border-primary focus:bg-white"
                        />
                    </div>
                </div>

                <!-- Datos de Paquetería (Solo envíos marcados como enviados) -->
                <div
                    v-if="order.delivery_method === 'shipping' && statusForm.order_status === 'shipped'"
                    class="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-1"
                >
                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Paquetería</label>
                        <input
                            v-model="statusForm.tracking_carrier"
                            type="text"
                            placeholder="Ej. Paquetexpress, Estafeta, FedEx"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs text-dark focus:border-primary focus:bg-white"
                        />
                    </div>
                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Número de Guía</label>
                        <input
                            v-model="statusForm.tracking_number"
                            type="text"
                            placeholder="Ej. PE1234567890"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs font-mono text-dark focus:border-primary focus:bg-white"
                        />
                    </div>
                </div>

                <!-- Recordatorio de cobro en mostrador -->
                <div
                    v-if="order.can_confirm_cash_payment && statusForm.order_status === 'delivered'"
                    class="bg-amber-50 border border-amber-200 p-3 rounded-base text-xs text-amber-900"
                >
                    💵 <strong>Cobro pendiente en efectivo:</strong> Recuerda presionar <strong>«Confirmar Cobro en Efectivo»</strong> al recibir los {{ order.formatted_total }} del cliente en mostrador.
                </div>

                <!-- Motivos rápidos y alerta al cancelar -->
                <div v-if="statusForm.order_status === 'cancelled'" class="space-y-2.5 bg-red-50 border border-red-200 p-3.5 rounded-base text-xs text-red-800">
                    <div>
                        ⚠️ <strong>Atención:</strong> Cancelar este pedido marcará la orden como cancelada y devolverá automáticamente las refacciones apartadas/pagadas al stock disponible.
                        <span v-if="!order.is_cash_on_pickup && order.payment_status === 'paid'">
                            Si el cobro ya fue acreditado en Mercado Pago, el reembolso monetario se realiza desde el panel de Mercado Pago.
                        </span>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="preset in cancellationPresets"
                            :key="preset"
                            type="button"
                            @click="statusForm.notes = preset"
                            class="px-2 py-1 rounded bg-white hover:bg-red-100 border border-red-200 text-red-900 font-semibold text-[11px] transition-colors cursor-pointer"
                        >
                            {{ preset }}
                        </button>
                    </div>
                </div>

                <label
                    v-if="statusForm.order_status !== 'pending'"
                    class="flex items-center gap-2 text-xs font-semibold text-gray-700 cursor-pointer pt-1"
                >
                    <input
                        v-model="statusForm.notify_customer"
                        type="checkbox"
                        class="rounded border-gray-300 text-primary focus:ring-primary"
                    />
                    <span>Notificar cambio de estado por correo al cliente ({{ order.customer_email }})</span>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        @click="showStatusModal = false"
                        class="bg-surface hover:bg-gray-200 text-gray-700 font-bold px-3 py-1.5 rounded-base text-xs transition-colors border border-border"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        :disabled="statusForm.processing"
                        class="bg-dark hover:bg-gray-800 text-white font-extrabold px-4 py-1.5 rounded-base text-xs transition-colors disabled:opacity-50"
                    >
                        {{ statusForm.processing ? 'Guardando...' : 'Confirmar Cambio de Estado' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Formulario Desplegable de Devolución y Reembolso -->
        <div v-if="showRefundModal" class="bg-white rounded-card border-2 border-purple-300 p-5 shadow-sm mb-6 space-y-4">
            <div class="flex items-center justify-between border-b border-border pb-2">
                <div>
                    <h3 class="text-sm font-extrabold text-dark flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full bg-purple-600"></span>
                        Emitir Reembolso — Pedido {{ order.order_number }}
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5">
                        {{ order.is_cash_on_pickup
                            ? 'Se registrará la devolución en efectivo y se notificará al cliente por correo.'
                            : 'Se ejecutará el reembolso vía Mercado Pago y se notificará al cliente por correo.' }}
                    </p>
                </div>
                <button
                    type="button"
                    @click="showRefundModal = false"
                    class="text-xs text-gray-400 hover:text-gray-600 font-bold cursor-pointer"
                >
                    ✕ Cerrar
                </button>
            </div>

            <div v-if="refundForm.errors.refund || refundForm.errors.amount || refundForm.errors.reason" class="bg-red-50 border border-red-200 text-red-800 rounded-base p-3 text-xs space-y-1">
                <p v-if="refundForm.errors.refund">{{ refundForm.errors.refund }}</p>
                <p v-if="refundForm.errors.amount">{{ refundForm.errors.amount }}</p>
                <p v-if="refundForm.errors.reason">{{ refundForm.errors.reason }}</p>
            </div>

            <form @submit.prevent="submitRefund" class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Tipo de Reembolso</label>
                        <select
                            v-model="refundForm.refund_type"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs text-dark focus:border-purple-600 focus:bg-white"
                        >
                            <option value="full">
                                Reembolso Total (Saldo disponible: {{ order.formatted_refundable_remaining }})
                            </option>
                            <option value="partial">
                                Reembolso Parcial (capturar monto exacto)
                            </option>
                        </select>
                    </div>

                    <div v-if="refundForm.refund_type === 'partial'">
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                            Monto a Reembolsar (Máx. {{ order.formatted_refundable_remaining }})
                        </label>
                        <input
                            v-model="refundForm.amount"
                            type="number"
                            step="0.01"
                            min="0.01"
                            :max="order.refundable_remaining"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs font-mono font-bold text-dark focus:border-purple-600 focus:bg-white"
                            required
                        />
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                        Motivo de la Devolución / Reembolso <span class="text-primary">*</span>
                    </label>
                    <input
                        v-model="refundForm.reason"
                        type="text"
                        placeholder="Describe el motivo obligatorio para historial y correo al cliente"
                        class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs text-dark focus:border-purple-600 focus:bg-white"
                        required
                    />
                    <div class="flex flex-wrap gap-1.5 mt-2">
                        <button
                            v-for="preset in refundPresets"
                            :key="preset"
                            type="button"
                            @click="refundForm.reason = preset"
                            class="px-2 py-1 rounded bg-surface hover:bg-purple-50 border border-border text-gray-700 font-semibold text-[11px] transition-colors cursor-pointer"
                        >
                            {{ preset }}
                        </button>
                    </div>
                </div>

                <label
                    class="flex items-start gap-2.5 p-3 rounded-base border text-xs"
                    :class="order.can_restock_on_refund ? 'bg-emerald-50/60 border-emerald-200 cursor-pointer' : 'bg-gray-50 border-border opacity-70 cursor-not-allowed'"
                >
                    <input
                        v-model="refundForm.restock_items"
                        type="checkbox"
                        :disabled="!order.can_restock_on_refund"
                        class="mt-0.5 rounded border-gray-300 text-emerald-600 focus:ring-emerald-600"
                    />
                    <div>
                        <span class="block font-extrabold text-dark">Reingresar piezas al stock disponible del almacén</span>
                        <span class="block text-gray-600 mt-0.5">
                            {{ order.can_restock_on_refund
                                ? 'Marca esta casilla si las refacciones regresaron en buen estado para volver a ponerse a la venta.'
                                : 'El inventario de este pedido ya fue restituido anteriormente (no se volverá a duplicar).' }}
                        </span>
                    </div>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        @click="showRefundModal = false"
                        class="bg-surface hover:bg-gray-200 text-gray-700 font-bold px-3 py-1.5 rounded-base text-xs transition-colors border border-border cursor-pointer"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        :disabled="refundForm.processing"
                        class="bg-purple-700 hover:bg-purple-800 text-white font-extrabold px-4 py-1.5 rounded-base text-xs transition-colors disabled:opacity-50 cursor-pointer"
                    >
                        {{ refundForm.processing ? 'Procesando reembolso...' : 'Confirmar Reembolso' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Cuadrícula Principal -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
            <!-- Columna Izquierda: Partidas y Cobro (8 Cols) -->
            <div class="lg:col-span-8 space-y-6">
                <!-- Resumen de Estados del Pedido -->
                <div class="bg-white rounded-card border border-border p-5 shadow-sm flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <span class="text-xs uppercase font-extrabold text-gray-500 block">Folio Comercial</span>
                        <strong class="font-mono text-xl sm:text-2xl font-extrabold text-primary">
                            {{ order.order_number }}
                        </strong>
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <div class="text-right">
                            <span class="text-[11px] uppercase font-bold text-gray-400 block">Cobro</span>
                            <span
                                class="px-2.5 py-1 rounded-full text-xs font-extrabold inline-block border mt-0.5"
                                :class="getPaymentBadgeClass(order.payment_status)"
                            >
                                {{ order.payment_status_label }}
                            </span>
                        </div>

                        <div class="text-right">
                            <span class="text-[11px] uppercase font-bold text-gray-400 block">Logística</span>
                            <span
                                class="px-2.5 py-1 rounded-full text-xs font-extrabold inline-block border mt-0.5"
                                :class="getOrderStatusBadgeClass(order.order_status)"
                            >
                                {{ order.order_status_label }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Lista de Refacciones Vendidas -->
                <div class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                    <h2 class="text-base font-extrabold text-dark border-b border-border pb-3">
                        Refacciones Compradas ({{ order.items.length }})
                    </h2>

                    <div class="divide-y divide-border">
                        <div
                            v-for="item in order.items"
                            :key="item.id"
                            class="py-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4"
                        >
                            <div class="flex items-center gap-3 min-w-0">
                                <img
                                    v-if="item.photo_url"
                                    :src="item.photo_url"
                                    :alt="item.product_title"
                                    class="w-14 h-14 rounded object-cover border border-border shrink-0 bg-surface"
                                />
                                <div
                                    v-else
                                    class="w-14 h-14 rounded bg-surface border border-border flex items-center justify-center text-gray-400 shrink-0 text-xs font-bold"
                                >
                                    Sin foto
                                </div>

                                <div class="min-w-0">
                                    <h3 class="font-extrabold text-dark text-sm leading-snug truncate">
                                        {{ item.product_title }}
                                    </h3>
                                    <div class="text-xs text-gray-500 mt-1 space-x-2">
                                        <span>SKU: <strong class="font-mono text-dark">{{ item.product_sku }}</strong></span>
                                        <span v-if="item.part_number">· No. Parte: <strong class="font-mono text-dark">{{ item.part_number }}</strong></span>
                                    </div>
                                </div>
                            </div>

                            <div class="text-right shrink-0 sm:pl-4">
                                <span class="font-extrabold text-dark font-mono text-sm block">
                                    {{ item.formatted_subtotal }}
                                </span>
                                <span class="text-xs text-gray-400 block">
                                    {{ item.quantity }} x {{ item.formatted_unit_price }}
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Desglose de Totales -->
                    <div class="border-t border-border pt-4 max-w-xs ml-auto space-y-1.5 text-sm">
                        <div class="flex justify-between text-gray-600">
                            <span>Subtotal piezas:</span>
                            <span class="font-bold text-dark font-mono">{{ order.formatted_subtotal }}</span>
                        </div>
                        <div v-if="order.discount_amount > 0" class="flex justify-between text-emerald-700 font-bold">
                            <span>Cupón {{ order.coupon_code ? `(${order.coupon_code})` : 'aplicado' }}:</span>
                            <span class="font-mono">-{{ order.formatted_discount_amount }}</span>
                        </div>
                        <div class="flex justify-between text-gray-600">
                            <span>Costo de envío:</span>
                            <span class="font-bold text-dark font-mono">
                                {{ order.shipping_cost > 0 ? order.formatted_shipping_cost : 'Sin costo' }}
                            </span>
                        </div>
                        <div v-if="order.tax_amount > 0" class="flex justify-between text-gray-700 font-semibold">
                            <span>IVA (16% — Facturación):</span>
                            <span class="font-bold text-dark font-mono">{{ order.formatted_tax_amount }}</span>
                        </div>
                        <div class="flex justify-between items-baseline pt-2 border-t border-border">
                            <span class="font-extrabold text-dark">Total del Pedido:</span>
                            <span class="font-extrabold text-primary font-mono text-lg">{{ order.formatted_total }}</span>
                        </div>
                    </div>
                </div>

                <!-- Datos de Pago -->
                <div class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                    <h2 class="text-base font-extrabold text-dark border-b border-border pb-3 flex items-center justify-between gap-2">
                        <span>Detalles de Transacción ({{ order.payment_gateway_label }})</span>
                        <span class="text-xs text-gray-400 uppercase font-mono">{{ order.payment_gateway || 'mercadopago' }}</span>
                    </h2>

                    <dl v-if="order.is_cash_on_pickup" class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                        <div>
                            <dt class="font-bold text-gray-500 uppercase">Método de Cobro</dt>
                            <dd class="text-sm font-bold text-emerald-700 mt-0.5">
                                {{ order.payment_gateway_label }}
                            </dd>
                        </div>
                        <div>
                            <dt class="font-bold text-gray-500 uppercase">Fecha de Cobro en Mostrador</dt>
                            <dd class="font-medium text-dark mt-0.5">
                                {{ order.paid_at_formatted || 'Pendiente de cobro al recoger en tienda' }}
                            </dd>
                        </div>
                    </dl>

                    <dl v-else class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                        <div>
                            <dt class="font-bold text-gray-500 uppercase">ID de Cobro en Mercado Pago</dt>
                            <dd class="font-mono text-sm font-bold text-dark mt-0.5">
                                {{ order.mercadopago_payment_id || 'Pendiente de acreditación' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="font-bold text-gray-500 uppercase">Tipo de Medio de Pago</dt>
                            <dd class="text-sm font-bold text-dark mt-0.5">
                                {{ order.mercadopago_payment_type || 'Checkout Pro' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="font-bold text-gray-500 uppercase">Fecha de Acreditación</dt>
                            <dd class="font-medium text-dark mt-0.5">
                                {{ order.paid_at_formatted || 'No acreditado aún' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="font-bold text-gray-500 uppercase">ID de Orden / Sesión Checkout</dt>
                            <dd class="font-mono text-xs text-gray-600 mt-0.5 truncate" :title="order.mercadopago_merchant_order_id || order.mercadopago_preference_id">
                                {{ order.mercadopago_merchant_order_id || order.mercadopago_preference_id || 'N/A' }}
                            </dd>
                        </div>
                    </dl>
                </div>

                <!-- Historial de Reembolsos -->
                <div v-if="order.refunds && order.refunds.length > 0" class="bg-white rounded-card border border-purple-200 p-6 shadow-sm space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border pb-3">
                        <h2 class="text-base font-extrabold text-dark">Historial de Reembolsos</h2>
                        <span class="text-xs font-bold text-purple-800 bg-purple-50 border border-purple-200 px-2.5 py-1 rounded-full">
                            Reembolsado: {{ order.formatted_refunded_amount }} · Saldo: {{ order.formatted_refundable_remaining }}
                        </span>
                    </div>

                    <ul class="divide-y divide-border text-xs">
                        <li v-for="refund in order.refunds" :key="refund.id" class="py-3 space-y-1">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <span class="font-extrabold font-mono text-sm text-purple-800">{{ refund.formatted_amount }}</span>
                                    <span class="px-2 py-0.5 rounded bg-purple-100 text-purple-900 font-bold text-[10px]">
                                        {{ refund.is_partial ? 'Parcial' : 'Total / Liquidación' }}
                                    </span>
                                    <span v-if="refund.restock_items" class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-bold text-[10px]">
                                        Stock Reingresado
                                    </span>
                                </div>
                                <span class="text-gray-400">{{ refund.created_at_formatted }}</span>
                            </div>
                            <p class="text-gray-700 font-medium">Motivo: {{ refund.reason }}</p>
                            <div class="flex flex-wrap gap-3 text-[11px] text-gray-500">
                                <span v-if="refund.gateway_refund_id">Ref. Pasarela: <code class="font-mono text-dark">{{ refund.gateway_refund_id }}</code></span>
                                <span v-if="refund.processed_by">Autorizó: {{ refund.processed_by }}</span>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>

            <!-- Columna Derecha: Cliente y Entrega (4 Cols) -->
            <div class="lg:col-span-4 space-y-6">
                <!-- Tarjeta del Comprador -->
                <div class="bg-white rounded-card border border-border p-5 shadow-sm space-y-3">
                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-dark border-b border-border pb-2">
                        Datos del Comprador
                    </h3>

                    <div class="space-y-2 text-xs">
                        <div>
                            <span class="text-gray-500 block">Nombre completo:</span>
                            <strong class="text-dark text-sm block">{{ order.customer_name }}</strong>
                        </div>

                        <div>
                            <span class="text-gray-500 block">Teléfono / WhatsApp:</span>
                            <div class="flex items-center justify-between mt-0.5">
                                <span class="font-mono font-bold text-dark text-sm">{{ order.customer_phone }}</span>
                                <a
                                    v-if="order.customer_phone"
                                    :href="`https://wa.me/${order.customer_phone.replace(/[^0-9]/g, '')}?text=${encodeURIComponent(`Hola ${order.customer_name}, te escribimos de JC Autopartes sobre tu pedido web ${order.order_number}.`)}`"
                                    target="_blank"
                                    class="bg-emerald-50 text-emerald-700 hover:bg-emerald-100 px-2 py-1 rounded text-xs font-bold transition-colors inline-flex items-center gap-1 border border-emerald-200"
                                >
                                    <span>Escribir WA</span>
                                </a>
                            </div>
                        </div>

                        <div>
                            <span class="text-gray-500 block">Correo electrónico:</span>
                            <a :href="`mailto:${order.customer_email}`" class="text-primary hover:underline font-medium break-all">
                                {{ order.customer_email }}
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Tarjeta de Logística y Entrega -->
                <div class="bg-white rounded-card border border-border p-5 shadow-sm space-y-3">
                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-dark border-b border-border pb-2 flex items-center justify-between">
                        <span>Modalidad de Entrega</span>
                        <span
                            class="px-2 py-0.5 rounded text-[10px] font-bold border"
                            :class="order.delivery_method === 'pickup' ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-blue-50 text-blue-800 border-blue-200'"
                        >
                            {{ order.delivery_method === 'pickup' ? 'Mostrador' : 'Paquetería' }}
                        </span>
                    </h3>

                    <div v-if="order.delivery_method === 'shipping'" class="text-xs space-y-2 text-gray-700">
                        <div>
                            <span class="text-gray-500 block">Dirección de Envío:</span>
                            <strong class="text-dark block mt-0.5 leading-relaxed">
                                {{ order.shipping_address }}<br />
                                Col. {{ order.shipping_neighborhood }}<br />
                                {{ order.shipping_city }}, {{ order.shipping_state }}<br />
                                C.P. {{ order.shipping_postal_code }}
                            </strong>
                        </div>

                        <div v-if="order.shipping_notes" class="bg-surface p-2.5 rounded border border-border mt-2">
                            <span class="text-[11px] font-bold text-gray-500 block">Referencias:</span>
                            <p class="text-gray-700 italic mt-0.5">{{ order.shipping_notes }}</p>
                        </div>
                    </div>

                    <div v-else class="text-xs space-y-2 text-gray-700">
                        <div>
                            <span class="text-gray-500 block">Sucursal de Entrega:</span>
                            <strong class="text-dark block mt-0.5 leading-relaxed">
                                {{ business.address }}
                            </strong>
                        </div>
                        <p class="text-gray-500 text-[11px]">
                            Horario: {{ business.hours.weekdays }} · {{ business.hours.saturday }}
                        </p>
                    </div>
                </div>

                <!-- Tarjeta de Seguimiento Logístico / Motivo de Cancelación -->
                <div
                    v-if="order.tracking_number || order.tracking_carrier || order.admin_notes || order.cancellation_reason"
                    class="bg-white rounded-card border border-border p-5 shadow-sm space-y-2.5 text-xs"
                >
                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-dark border-b border-border pb-2">
                        Seguimiento y Notas de Almacén
                    </h3>

                    <div v-if="order.tracking_carrier || order.tracking_number">
                        <span class="text-gray-500 block">Guía de Paquetería:</span>
                        <strong class="text-dark font-mono block">
                            {{ [order.tracking_carrier, order.tracking_number].filter(Boolean).join(' · ') }}
                        </strong>
                    </div>

                    <div v-if="order.admin_notes">
                        <span class="text-gray-500 block">Notas internas:</span>
                        <p class="text-dark font-medium">{{ order.admin_notes }}</p>
                    </div>

                    <div v-if="order.cancellation_reason" class="bg-red-50 border border-red-200 rounded p-2.5 text-red-900">
                        <span class="font-bold uppercase text-[10px] block">Motivo de Cancelación:</span>
                        <p class="font-semibold mt-0.5">{{ order.cancellation_reason }}</p>
                        <span v-if="order.cancelled_at_formatted" class="block text-[10px] text-red-700 mt-1">
                            Cancelado el {{ order.cancelled_at_formatted }}
                        </span>
                    </div>
                </div>

                <!-- Tarjeta de Facturación CFDI -->
                <div v-if="order.requires_invoice" class="bg-blue-50/70 rounded-card border border-blue-200 p-5 shadow-sm space-y-2.5 text-xs">
                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-blue-950 border-b border-blue-200 pb-2 flex items-center justify-between">
                        <span>Datos Fiscales para Facturar</span>
                        <span class="px-2 py-0.5 rounded bg-blue-100 text-blue-900 font-bold text-[10px]">+16% IVA</span>
                    </h3>
                    <div>
                        <span class="text-blue-800 block">RFC:</span>
                        <strong class="font-mono text-sm text-blue-950">{{ order.billing_rfc }}</strong>
                    </div>
                    <div>
                        <span class="text-blue-800 block">Razón Social:</span>
                        <strong class="text-blue-950 block">{{ order.billing_name }}</strong>
                    </div>
                    <div>
                        <span class="text-blue-800 block">Régimen Fiscal:</span>
                        <span class="font-semibold text-blue-950">{{ order.billing_tax_regime_label }}</span>
                    </div>
                    <div>
                        <span class="text-blue-800 block">Uso de CFDI / C.P. Fiscal:</span>
                        <span class="font-semibold text-blue-950">{{ order.billing_cfdi_use_label }} · C.P. {{ order.billing_postal_code }}</span>
                    </div>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>
