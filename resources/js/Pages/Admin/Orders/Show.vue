<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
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
    orderPermissions: {
        type: Object,
        default: () => ({
            can_refund: false,
            can_confirm_cash_payment: false,
            can_manage_paquetexpress: false,
        }),
    },
    paquetexpressMeta: {
        type: Object,
        default: () => ({
            env: 'qa',
            has_rad_credentials: false,
            has_tracking_credentials: false,
            auto_mark_delivered: false,
            default_sat_key: '01010101',
            default_packaging: 'PACKETS',
            insurance_enabled: false,
            packaging_options: { PACKETS: 'Caja (PACKETS)' },
        }),
    },
});

const statusForm = useForm({
    order_status: props.order.order_status,
    notes: props.order.admin_notes || '',
    tracking_carrier: props.order.tracking_carrier || '',
    tracking_number: props.order.tracking_number || '',
    notify_customer: true,
});

watch(
    () => [props.order.tracking_carrier, props.order.tracking_number, props.order.order_status],
    ([carrier, number, status]) => {
        statusForm.tracking_carrier = carrier || '';
        statusForm.tracking_number = number || '';
        statusForm.order_status = status;
    }
);

watch(
    () => statusForm.order_status,
    (st) => {
        statusForm.notify_customer = st !== 'ready_to_ship';
    }
);

const readyToShipForm = useForm({
    order_status: 'ready_to_ship',
    notify_customer: false,
});

const markReadyToShip = async () => {
    const ok = await confirmDialog({
        title: 'Marcar como Listo para Embarcar',
        message: `¿Confirmas que las refacciones del pedido ${props.order.order_number} ya están empacadas y listas para generar la guía Paquetexpress?`,
        confirmText: 'Sí, listo para embarcar',
        variant: 'primary',
    });

    if (!ok) {
        return;
    }

    readyToShipForm.patch(route('admin.orders.update-status', props.order.id), {
        preserveScroll: true,
    });
};

const showGuideForm = ref(false);
const defaultPickupDate = () => {
    const d = new Date();
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

const guideForm = useForm({
    destination: {
        street: props.order.paquetexpress_draft_destination?.street || '',
        ext_number: props.order.paquetexpress_draft_destination?.ext_number || 'S/N',
        neighborhood: props.order.paquetexpress_draft_destination?.neighborhood || '',
        city: props.order.paquetexpress_draft_destination?.city || '',
        state: props.order.paquetexpress_draft_destination?.state || '',
        postal_code: props.order.paquetexpress_draft_destination?.postal_code || '',
        contact_name: props.order.paquetexpress_draft_destination?.contact_name || props.order.customer_name || '',
        phone: props.order.paquetexpress_draft_destination?.phone || props.order.customer_phone || '',
        email: props.order.paquetexpress_draft_destination?.email || props.order.customer_email || '',
        notes: props.order.paquetexpress_draft_destination?.notes || '',
    },
    packages: Array.isArray(props.order.paquetexpress_draft_packages) && props.order.paquetexpress_draft_packages.length > 0
        ? props.order.paquetexpress_draft_packages.map((p) => ({ ...p }))
        : [{
            srvc_id: props.paquetexpressMeta.default_packaging || 'PACKETS',
            product_id_sat: props.paquetexpressMeta.default_sat_key || '01010101',
            weight_kg: 4,
            length_cm: 35,
            width_cm: 30,
            height_cm: 25,
            quantity: 1,
            content: 'Refacciones automotrices',
        }],
    insurance_enabled: Boolean(props.paquetexpressMeta.insurance_enabled),
    declared_value: Math.max(0, Number(props.order.items_subtotal || 0) - Number(props.order.discount_amount || 0)),
    mark_as_shipped: false,
    notify_customer: false,
});

const addGuidePackage = () => {
    guideForm.packages.push({
        srvc_id: props.paquetexpressMeta.default_packaging || 'PACKETS',
        product_id_sat: props.paquetexpressMeta.default_sat_key || '01010101',
        weight_kg: 4,
        length_cm: 35,
        width_cm: 30,
        height_cm: 25,
        quantity: 1,
        content: 'Refacciones automotrices',
    });
};

const removeGuidePackage = (idx) => {
    if (guideForm.packages.length > 1) {
        guideForm.packages.splice(idx, 1);
    }
};

const submitGuide = async () => {
    const modeLabel = props.order.delivery_variant === 'ocurre' ? 'Servicio Ocurre (solo RAD)' : 'Domicilio (RAD + EAD)';
    const envLabel = (props.paquetexpressMeta.env || 'qa').toUpperCase();

    const ok = await confirmDialog({
        title: `Generar Guía Paquetexpress (${envLabel})`,
        message: `¿Confirmas emitir la Carta Porte para el pedido ${props.order.order_number} en modalidad ${modeLabel}?`,
        confirmText: 'Sí, emitir guía',
        variant: 'primary',
    });

    if (!ok) {
        return;
    }

    guideForm.post(route('admin.orders.paquetexpress.create', props.order.id), {
        preserveScroll: true,
        onSuccess: () => {
            showGuideForm.value = false;
        },
    });
};

const cancelGuideForm = useForm({});
const cancelPaquetexpressGuide = async () => {
    const tracking = props.order.paquetexpress_shipment?.tracking_number || '';
    const ok = await confirmDialog({
        title: `Cancelar guía ${tracking}`,
        message: 'Solo puedes cancelar la guía mientras Paquetexpress no haya recolectado el paquete. Después podrás emitir una nueva si lo necesitas.',
        confirmText: 'Sí, cancelar guía',
        variant: 'danger',
    });

    if (!ok) {
        return;
    }

    cancelGuideForm.post(route('admin.orders.paquetexpress.cancel', props.order.id), {
        preserveScroll: true,
    });
};

const pickupForm = useForm({
    pickup_date: defaultPickupDate(),
    hour_from: '11:00',
    hour_to: '14:00',
});

const trackingForm = useForm({});
const refreshTracking = () => {
    trackingForm.post(route('admin.orders.paquetexpress.tracking', props.order.id), {
        preserveScroll: true,
    });
};

const deliverForm = useForm({
    order_status: 'delivered',
    notify_customer: true,
});

const markDeliveredFromTracking = async () => {
    const ok = await confirmDialog({
        title: `Confirmar entrega de ${props.order.order_number}`,
        message: 'Paquetexpress ya reportó este paquete como entregado. ¿Confirmas cambiar el estado del pedido a «Entregado al Cliente» y notificar por correo?',
        confirmText: 'Sí, marcar como Entregado',
        variant: 'success',
    });

    if (!ok) {
        return;
    }

    deliverForm.patch(route('admin.orders.update-status', props.order.id), {
        preserveScroll: true,
    });
};

const getTrackingBadgeClass = (category) => {
    switch (category) {
        case 'delivered':
            return 'bg-emerald-100 text-emerald-800 border-emerald-200';
        case 'exception':
            return 'bg-rose-100 text-rose-800 border-rose-200';
        case 'rate_alert':
            return 'bg-amber-100 text-amber-800 border-amber-200';
        case 'cancelled':
            return 'bg-gray-200 text-gray-800 border-gray-300';
        default:
            return 'bg-sky-100 text-sky-800 border-sky-200';
    }
};

const getTrackingDotClass = (category) => {
    switch (category) {
        case 'delivered':
            return 'bg-emerald-500 border-emerald-200';
        case 'exception':
            return 'bg-rose-500 border-rose-200';
        case 'rate_alert':
            return 'bg-amber-500 border-amber-200';
        case 'cancelled':
            return 'bg-gray-500 border-gray-200';
        default:
            return 'bg-sky-500 border-sky-200';
    }
};

const submitPickupOrder = async () => {
    const ok = await confirmDialog({
        title: 'Programar Recolección Paquetexpress',
        message: `¿Solicitar recolección el ${pickupForm.pickup_date} entre ${pickupForm.hour_from} y ${pickupForm.hour_to} hrs para el pedido ${props.order.order_number}?`,
        confirmText: 'Sí, programar',
        variant: 'success',
    });

    if (!ok) {
        return;
    }

    pickupForm.post(route('admin.orders.paquetexpress.pickup', props.order.id), {
        preserveScroll: true,
    });
};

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
        case 'ready_to_ship':
            return 'bg-sky-100 text-sky-800 border-sky-200';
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
                    v-if="order.can_confirm_cash_payment && orderPermissions.can_confirm_cash_payment"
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
                    v-if="order.can_refund && orderPermissions.can_refund"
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
                    v-if="order.can_confirm_cash_payment && orderPermissions.can_confirm_cash_payment && statusForm.order_status === 'delivered'"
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
        <div v-if="showRefundModal && orderPermissions.can_refund" class="bg-white rounded-card border-2 border-purple-300 p-5 shadow-sm mb-6 space-y-4">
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
            <div class="lg:col-span-8 min-w-0 space-y-6">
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

                <!-- Tarjeta Guía Paquetexpress (Carta Porte / PDF Carta / Recolección) -->
                <div
                    v-if="order.delivery_method === 'shipping'"
                    class="bg-white rounded-card border border-border p-5 sm:p-6 shadow-sm space-y-4"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-border pb-3">
                        <div>
                            <h2 class="text-base font-extrabold text-dark flex items-center gap-2">
                                <span>Guía Paquetexpress (Carta Porte)</span>
                                <span
                                    class="px-2 py-0.5 rounded text-[10px] font-black uppercase"
                                    :class="(order.paquetexpress_shipment?.env || paquetexpressMeta.env) === 'production'
                                        ? 'bg-blue-100 text-blue-800'
                                        : 'bg-amber-100 text-amber-800'"
                                >
                                    {{ (order.paquetexpress_shipment?.env || paquetexpressMeta.env) === 'production' ? 'Producción' : 'QA' }}
                                </span>
                            </h2>
                            <p class="text-xs text-gray-500 mt-0.5">
                                Modalidad:
                                <strong>{{ order.delivery_variant === 'ocurre' ? 'Servicio Ocurre (solo RAD)' : 'Envío a Domicilio (RAD + EAD)' }}</strong>
                            </p>
                        </div>

                        <button
                            v-if="order.can_generate_paquetexpress_guide && orderPermissions.can_manage_paquetexpress && paquetexpressMeta.has_rad_credentials"
                            type="button"
                            @click="showGuideForm = !showGuideForm"
                            class="w-full sm:w-auto bg-dark hover:bg-gray-800 text-white font-bold px-4 py-2 rounded-base text-xs transition-colors cursor-pointer"
                        >
                            {{ showGuideForm ? 'Cerrar Formulario' : 'Generar Guía Paquetexpress' }}
                        </button>
                    </div>

                    <!-- Errores API Paquetexpress -->
                    <div
                        v-if="$page.props.errors?.paquetexpress"
                        class="bg-red-50 border border-red-200 text-red-800 rounded-base p-3 text-xs font-semibold"
                    >
                        {{ $page.props.errors.paquetexpress }}
                    </div>

                    <!-- Guía Activa Emitida -->
                    <div v-if="order.paquetexpress_shipment && order.paquetexpress_shipment.status === 'active'" class="space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 bg-emerald-50/60 border border-emerald-200 rounded-base p-4 text-xs">
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-emerald-700">Número de Rastreo</span>
                                <strong class="font-mono text-sm text-dark">{{ order.paquetexpress_shipment.tracking_number }}</strong>
                            </div>
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-emerald-700">Folio Carta Porte</span>
                                <strong class="font-mono text-sm text-dark">{{ order.paquetexpress_shipment.folio_letter_porte || '—' }}</strong>
                            </div>
                            <div>
                                <span class="block text-[10px] font-bold uppercase text-emerald-700">Bultos / Emitida</span>
                                <strong class="text-dark">
                                    {{ order.paquetexpress_shipment.packages_count || 1 }} pza(s)
                                    <span v-if="order.paquetexpress_shipment.created_at_formatted" class="font-normal text-gray-600">
                                        · {{ order.paquetexpress_shipment.created_at_formatted }}
                                    </span>
                                </strong>
                            </div>
                        </div>

                        <div v-if="orderPermissions.can_manage_paquetexpress" class="flex flex-col sm:flex-row sm:flex-wrap sm:items-center gap-2.5">
                            <a
                                :href="route('admin.orders.paquetexpress.pdf', order.id)"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="w-full sm:w-auto justify-center bg-primary hover:bg-primary-dark text-white font-extrabold px-4 py-2 rounded-base text-xs transition-colors inline-flex items-center gap-1.5 shadow-xs"
                            >
                                <span>Imprimir / Descargar PDF (Carta)</span>
                            </a>

                            <button
                                type="button"
                                @click="cancelPaquetexpressGuide"
                                :disabled="cancelGuideForm.processing"
                                class="w-full sm:w-auto justify-center inline-flex items-center bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold px-3.5 py-2 rounded-base text-xs transition-colors disabled:opacity-50 cursor-pointer"
                            >
                                {{ cancelGuideForm.processing ? 'Cancelando...' : 'Cancelar Guía' }}
                            </button>
                        </div>

                        <!-- Orden de Recolección (RAD) -->
                        <div class="pt-3 border-t border-border space-y-3 text-xs">
                            <div
                                v-if="order.paquetexpress_shipment.pickup_order"
                                class="bg-sky-50 border border-sky-200 rounded-base p-3.5 flex flex-wrap items-center justify-between gap-2"
                            >
                                <div>
                                    <span class="block text-[10px] font-bold uppercase text-sky-700">Orden de Recolección Programada (RAD)</span>
                                    <strong class="font-mono text-sm text-dark">{{ order.paquetexpress_shipment.pickup_order.order_number }}</strong>
                                </div>
                                <div class="sm:text-right text-gray-700">
                                    <strong>{{ order.paquetexpress_shipment.pickup_order.pickup_date }}</strong>
                                    <span class="block">{{ order.paquetexpress_shipment.pickup_order.hour_from }} – {{ order.paquetexpress_shipment.pickup_order.hour_to }} hrs</span>
                                </div>
                            </div>

                            <form v-else-if="orderPermissions.can_manage_paquetexpress" @submit.prevent="submitPickupOrder" class="bg-surface rounded-base border border-border p-3.5 space-y-3">
                                <span class="block font-extrabold text-dark">Programar Orden de Recolección (RAD)</span>
                                <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                                    <div>
                                        <label class="block font-bold text-gray-600 mb-1">Fecha</label>
                                        <input v-model="pickupForm.pickup_date" type="date" :min="defaultPickupDate()" class="w-full rounded-base border-gray-300 text-xs" required />
                                    </div>
                                    <div>
                                        <label class="block font-bold text-gray-600 mb-1">Desde</label>
                                        <input v-model="pickupForm.hour_from" type="time" class="w-full rounded-base border-gray-300 text-xs" required />
                                    </div>
                                    <div>
                                        <label class="block font-bold text-gray-600 mb-1">Hasta</label>
                                        <input v-model="pickupForm.hour_to" type="time" class="w-full rounded-base border-gray-300 text-xs" required />
                                    </div>
                                    <button
                                        type="submit"
                                        :disabled="pickupForm.processing"
                                        class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-3.5 py-2 rounded-base text-xs transition-colors disabled:opacity-50 cursor-pointer"
                                    >
                                        {{ pickupForm.processing ? 'Solicitando...' : 'Programar Recolección' }}
                                    </button>
                                </div>
                                <p v-if="pickupForm.errors.hour_to" class="text-rose-600 font-semibold">{{ pickupForm.errors.hour_to }}</p>
                            </form>
                        </div>

                        <p v-if="order.order_status !== 'shipped' && order.order_status !== 'delivered'" class="text-[11px] text-amber-800 bg-amber-50 border border-amber-200 rounded p-2.5">
                            Cuando entregues el paquete al chofer de Paquetexpress, abre <strong>«Actualizar Estado Logístico»</strong> arriba y márcalo como <strong>Enviado</strong> (el número de guía ya quedó precargado) para notificar al cliente.
                        </p>
                    </div>

                    <!-- Sin guía activa -->
                    <div v-else-if="!paquetexpressMeta.has_rad_credentials" class="bg-amber-50 border border-amber-200 rounded-base p-3.5 text-xs text-amber-900">
                        Configura las credenciales RAD (<code>PAQUETEXPRESS_RAD_USER</code>, <code>PAQUETEXPRESS_RAD_PASSWORD_BASE64</code>, <code>PAQUETEXPRESS_CLIENT_ID</code>) en <code>.env</code> para emitir guías desde el panel.
                    </div>

                    <div v-else-if="order.order_status === 'cancelled'" class="bg-gray-50 border border-border rounded-base p-3 text-xs text-gray-600">
                        Este pedido está cancelado; no es posible generar guías de envío.
                    </div>

                    <div v-else-if="order.payment_status !== 'paid'" class="bg-amber-50 border border-amber-200 rounded-base p-3.5 text-xs text-amber-900">
                        Confirma primero el pago del pedido antes de generar la guía de Paquetexpress.
                    </div>

                    <div v-else-if="order.can_mark_ready_to_ship" class="bg-sky-50 border border-sky-200 rounded-base p-3.5 text-xs text-sky-950 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <p>
                            Ubica y empaca primero la refacción física. Cuando confirmes peso y medidas reales, cambia el estado a <strong>Listo para Embarcar</strong> para habilitar la emisión de la guía.
                        </p>
                        <button
                            type="button"
                            @click="markReadyToShip"
                            :disabled="readyToShipForm.processing"
                            class="w-full sm:w-auto shrink-0 bg-sky-700 hover:bg-sky-800 disabled:opacity-50 text-white font-extrabold px-4 py-2 rounded-base text-xs transition-colors cursor-pointer"
                        >
                            {{ readyToShipForm.processing ? 'Actualizando...' : 'Marcar como Listo para Embarcar' }}
                        </button>
                    </div>

                    <p v-else-if="order.can_generate_paquetexpress_guide && orderPermissions.can_manage_paquetexpress && !showGuideForm" class="text-xs text-gray-600">
                        El pedido está <strong>Listo para Embarcar</strong>. Presiona <strong>Generar Guía Paquetexpress</strong> para confirmar peso y medidas reales y emitir la Carta Porte en PDF hoja carta.
                    </p>

                    <p v-else-if="!showGuideForm" class="text-xs text-gray-600">
                        Este pedido se encuentra en estado <strong>{{ order.order_status_label }}</strong> sin una guía activa de Paquetexpress.
                    </p>

                    <!-- Formulario de Emisión de Guía -->
                    <form v-if="showGuideForm && order.can_generate_paquetexpress_guide && orderPermissions.can_manage_paquetexpress" @submit.prevent="submitGuide" class="space-y-4 pt-2 border-t border-border text-xs">
                        <div class="space-y-2.5">
                            <h3 class="font-extrabold uppercase tracking-wider text-gray-700">1. Datos de Destino (Carta Porte)</h3>
                            <div class="grid grid-cols-2 sm:grid-cols-6 gap-3">
                                <div class="col-span-2 order-1 sm:col-span-4 sm:order-1">
                                    <label class="block font-bold text-gray-600 mb-1">Calle *</label>
                                    <input v-model="guideForm.destination.street" type="text" class="w-full rounded-base border-gray-300 text-xs" required />
                                </div>
                                <div class="col-span-1 order-2 sm:col-span-2 sm:order-2">
                                    <label class="block font-bold text-gray-600 mb-1">No. Exterior *</label>
                                    <input v-model="guideForm.destination.ext_number" type="text" placeholder="S/N" class="w-full rounded-base border-gray-300 text-xs font-mono" required />
                                </div>
                                <div class="col-span-2 order-4 sm:col-span-2 sm:order-3">
                                    <label class="block font-bold text-gray-600 mb-1">Colonia *</label>
                                    <input v-model="guideForm.destination.neighborhood" type="text" class="w-full rounded-base border-gray-300 text-xs" required />
                                </div>
                                <div class="col-span-1 order-5 sm:col-span-2 sm:order-4">
                                    <label class="block font-bold text-gray-600 mb-1">Ciudad / Municipio *</label>
                                    <input v-model="guideForm.destination.city" type="text" class="w-full rounded-base border-gray-300 text-xs" required />
                                </div>
                                <div class="col-span-1 order-6 sm:col-span-1 sm:order-5">
                                    <label class="block font-bold text-gray-600 mb-1">Estado *</label>
                                    <input v-model="guideForm.destination.state" type="text" class="w-full rounded-base border-gray-300 text-xs" required />
                                </div>
                                <div class="col-span-1 order-3 sm:col-span-1 sm:order-6">
                                    <label class="block font-bold text-gray-600 mb-1">C.P. *</label>
                                    <input v-model="guideForm.destination.postal_code" type="text" maxlength="5" class="w-full rounded-base border-gray-300 text-xs font-mono" required />
                                </div>
                            </div>
                        </div>

                        <div class="space-y-2.5 pt-2 border-t border-border">
                            <div class="flex items-center justify-between">
                                <h3 class="font-extrabold uppercase tracking-wider text-gray-700">2. Bultos a Enviar</h3>
                                <button type="button" @click="addGuidePackage" class="text-primary font-bold hover:underline cursor-pointer">
                                    + Agregar bulto
                                </button>
                            </div>

                            <div
                                v-for="(pkg, idx) in guideForm.packages"
                                :key="idx"
                                class="bg-surface border border-border rounded-base p-3 space-y-2.5"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="font-extrabold text-dark">Bulto #{{ idx + 1 }}</span>
                                    <button
                                        v-if="guideForm.packages.length > 1"
                                        type="button"
                                        @click="removeGuidePackage(idx)"
                                        class="text-rose-600 font-bold hover:underline cursor-pointer"
                                    >
                                        Quitar
                                    </button>
                                </div>

                                <!-- Fila A: Embalaje, Clave SAT y Cantidad -->
                                <div class="grid grid-cols-3 sm:grid-cols-6 gap-2.5">
                                    <div class="col-span-3 sm:col-span-3">
                                        <label class="block font-bold text-gray-600 mb-1">Embalaje</label>
                                        <select v-model="pkg.srvc_id" class="w-full rounded-base border-gray-300 text-xs">
                                            <option v-for="(label, code) in paquetexpressMeta.packaging_options" :key="code" :value="code">{{ label }}</option>
                                        </select>
                                    </div>
                                    <div class="col-span-2 sm:col-span-2">
                                        <label class="block font-bold text-gray-600 mb-1">Clave SAT (8 dígitos)</label>
                                        <input v-model="pkg.product_id_sat" type="text" maxlength="8" class="w-full rounded-base border-gray-300 text-xs font-mono" required />
                                    </div>
                                    <div class="col-span-1 sm:col-span-1">
                                        <label class="block font-bold text-gray-600 mb-1">Cant.</label>
                                        <input v-model.number="pkg.quantity" type="number" min="1" max="99" class="w-full rounded-base border-gray-300 text-xs" required />
                                    </div>
                                </div>

                                <!-- Fila B: Peso y dimensiones -->
                                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                                    <div>
                                        <label class="block font-bold text-gray-600 mb-1">Peso (kg)</label>
                                        <input v-model.number="pkg.weight_kg" type="number" step="0.1" min="0.1" class="w-full rounded-base border-gray-300 text-xs" required />
                                    </div>
                                    <div>
                                        <label class="block font-bold text-gray-600 mb-1">Largo (cm)</label>
                                        <input v-model.number="pkg.length_cm" type="number" min="1" class="w-full rounded-base border-gray-300 text-xs" required />
                                    </div>
                                    <div>
                                        <label class="block font-bold text-gray-600 mb-1">Ancho (cm)</label>
                                        <input v-model.number="pkg.width_cm" type="number" min="1" class="w-full rounded-base border-gray-300 text-xs" required />
                                    </div>
                                    <div>
                                        <label class="block font-bold text-gray-600 mb-1">Alto (cm)</label>
                                        <input v-model.number="pkg.height_cm" type="number" min="1" class="w-full rounded-base border-gray-300 text-xs" required />
                                    </div>
                                </div>

                                <!-- Fila C: Contenido -->
                                <div class="w-full">
                                    <label class="block font-bold text-gray-600 mb-1">Contenido</label>
                                    <input v-model="pkg.content" type="text" maxlength="100" class="w-full rounded-base border-gray-300 text-xs" required />
                                </div>
                            </div>
                        </div>

                        <div class="pt-2 border-t border-border space-y-2.5">
                            <div class="flex flex-wrap items-center gap-4">
                                <label class="inline-flex items-center gap-2 font-bold text-dark cursor-pointer">
                                    <input v-model="guideForm.insurance_enabled" type="checkbox" class="rounded border-gray-300 text-primary focus:ring-primary" />
                                    <span>Incluir seguro (<code>INV</code>)</span>
                                </label>
                                <div v-if="guideForm.insurance_enabled" class="flex items-center gap-2">
                                    <span class="text-gray-600 font-bold">Valor declarado ($):</span>
                                    <input v-model.number="guideForm.declared_value" type="number" step="0.01" min="0" class="w-32 rounded-base border-gray-300 text-xs font-mono" />
                                </div>
                            </div>

                            <label class="flex items-start gap-2 font-semibold text-gray-700 cursor-pointer">
                                <input v-model="guideForm.mark_as_shipped" type="checkbox" class="mt-0.5 rounded border-gray-300 text-primary focus:ring-primary" />
                                <span>
                                    Marcar pedido como <strong>Enviado</strong> ahora mismo
                                    <span class="block text-[11px] text-gray-500 font-normal">
                                        Déjalo sin marcar mientras imprimes la guía y esperas al chofer de Paquetexpress.
                                    </span>
                                </span>
                            </label>

                            <label v-if="guideForm.mark_as_shipped" class="inline-flex items-center gap-2 pl-6 font-semibold text-gray-700 cursor-pointer">
                                <input v-model="guideForm.notify_customer" type="checkbox" class="rounded border-gray-300 text-primary focus:ring-primary" />
                                <span>Notificar número de guía por correo a {{ order.customer_email }}</span>
                            </label>
                        </div>

                        <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 pt-2">
                            <button type="button" @click="showGuideForm = false" class="w-full sm:w-auto bg-surface hover:bg-gray-200 border border-border text-gray-700 font-bold px-3.5 py-2 rounded-base cursor-pointer">
                                Cancelar
                            </button>
                            <button
                                type="submit"
                                :disabled="guideForm.processing"
                                class="w-full sm:w-auto bg-primary hover:bg-primary-dark text-white font-extrabold px-5 py-2 rounded-base disabled:opacity-50 cursor-pointer"
                            >
                                {{ guideForm.processing ? 'Emitiendo guía...' : 'Confirmar y Emitir Guía' }}
                            </button>
                        </div>
                    </form>

                    <!-- Trazabilidad / Rastreo en Vivo (Tracking v3) -->
                    <div
                        v-if="order.can_refresh_paquetexpress_tracking || order.paquetexpress_tracking"
                        class="pt-4 border-t border-border space-y-3 text-xs"
                    >
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                            <div class="space-y-0.5 min-w-0">
                                <h3 class="font-extrabold uppercase tracking-wider text-gray-700 flex flex-wrap items-center gap-2">
                                    <span>Trazabilidad / Rastreo en Vivo</span>
                                    <span
                                        v-if="order.paquetexpress_tracking?.summary?.latest_label"
                                        class="px-2 py-0.5 rounded-full text-[10px] font-bold border normal-case tracking-normal"
                                        :class="getTrackingBadgeClass(order.paquetexpress_tracking.summary.latest_category)"
                                    >
                                        {{ order.paquetexpress_tracking.summary.latest_label }}
                                    </span>
                                </h3>
                                <p class="text-[11px] text-gray-500">
                                    <span v-if="order.paquetexpress_tracking?.checked_at_formatted">
                                        Última consulta: <strong>{{ order.paquetexpress_tracking.checked_at_formatted }}</strong>
                                    </span>
                                    <span v-else>Aún sin consultas registradas en Paquetexpress.</span>
                                    <span v-if="order.paquetexpress_tracking?.summary?.promise_date">
                                        · Entrega estimada: <strong class="text-dark">{{ order.paquetexpress_tracking.summary.promise_date }}</strong>
                                    </span>
                                </p>
                            </div>

                            <button
                                v-if="order.can_refresh_paquetexpress_tracking"
                                type="button"
                                @click="refreshTracking"
                                :disabled="trackingForm.processing || !paquetexpressMeta.has_tracking_credentials"
                                class="w-full sm:w-auto shrink-0 bg-sky-700 hover:bg-sky-800 disabled:opacity-50 text-white font-bold px-3.5 py-2 rounded-base text-xs transition-colors cursor-pointer"
                            >
                                {{ trackingForm.processing ? 'Consultando...' : 'Actualizar Rastreo' }}
                            </button>
                        </div>

                        <div
                            v-if="order.paquetexpress_tracking?.summary?.has_rate_adjustment"
                            class="bg-amber-50 border border-amber-200 text-amber-900 rounded-base p-3 text-xs font-medium"
                        >
                            ⚠️ <strong>Alerta de ajuste tarifario (CRT):</strong> Paquetexpress reportó una diferencia entre el peso/medidas declarados y los verificados en sucursal. Revisa la factura del flete para evitar variaciones de margen.
                        </div>

                        <div
                            v-if="order.paquetexpress_tracking?.summary?.has_exception"
                            class="bg-rose-50 border border-rose-200 text-rose-900 rounded-base p-3 text-xs space-y-0.5"
                        >
                            <strong class="block">
                                Incidencia reportada: {{ order.paquetexpress_tracking.summary.latest_label }}
                                <span v-if="order.paquetexpress_tracking.summary.latest_code" class="font-mono text-[11px]">({{ order.paquetexpress_tracking.summary.latest_code }})</span>
                            </strong>
                            <p v-if="order.paquetexpress_tracking.summary.latest_description">
                                {{ order.paquetexpress_tracking.summary.latest_description }}
                            </p>
                        </div>

                        <div
                            v-if="order.can_mark_delivered_from_tracking"
                            class="bg-emerald-50 border border-emerald-200 rounded-base p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 text-emerald-950"
                        >
                            <p>
                                <strong>Entrega confirmada por Paquetexpress.</strong> Puedes cerrar el pedido marcándolo como <strong>Entregado al Cliente</strong> y notificarlo por correo.
                            </p>
                            <button
                                type="button"
                                @click="markDeliveredFromTracking"
                                :disabled="deliverForm.processing"
                                class="w-full sm:w-auto shrink-0 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white font-extrabold px-4 py-2 rounded-base text-xs transition-colors cursor-pointer"
                            >
                                {{ deliverForm.processing ? 'Actualizando...' : 'Confirmar como Entregado' }}
                            </button>
                        </div>

                        <p v-if="!paquetexpressMeta.has_tracking_credentials" class="text-[11px] text-amber-800 bg-amber-50 border border-amber-200 rounded p-2.5">
                            Configura <code>PAQUETEXPRESS_TRACKING_TOKEN</code> (o credenciales RAD) en <code>.env</code> para habilitar la consulta en vivo.
                        </p>

                        <ol
                            v-if="order.paquetexpress_tracking?.events && order.paquetexpress_tracking.events.length > 0"
                            class="relative border-l-2 border-gray-200 ml-2.5 space-y-3 pt-1"
                        >
                            <li
                                v-for="(ev, idx) in order.paquetexpress_tracking.events"
                                :key="idx"
                                class="pl-4 relative"
                            >
                                <span
                                    class="w-2.5 h-2.5 rounded-full border-2 absolute -left-[6px] top-1"
                                    :class="getTrackingDotClass(ev.category)"
                                ></span>
                                <div class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-0.5">
                                    <strong class="text-dark font-extrabold">
                                        {{ ev.label }}
                                        <span v-if="ev.code" class="ml-1 font-mono text-[10px] font-bold text-gray-500">({{ ev.code }})</span>
                                    </strong>
                                    <span class="font-mono text-[11px] text-gray-500">
                                        {{ [ev.date, ev.time].filter(Boolean).join(' ') }}
                                    </span>
                                </div>
                                <div v-if="ev.city || ev.branch" class="text-[11px] font-semibold text-gray-600">
                                    {{ [ev.city, ev.branch && ev.city !== ev.branch ? ev.branch : ''].filter(Boolean).join(' · ') }}
                                </div>
                                <p v-if="ev.description" class="text-[11px] text-gray-500 break-words">
                                    {{ ev.description }}
                                </p>
                            </li>
                        </ol>
                        <p v-else-if="order.paquetexpress_tracking" class="text-[11px] text-gray-500 bg-surface border border-border rounded p-2.5">
                            Paquetexpress aún no registra movimientos para esta guía.
                        </p>
                    </div>

                    <!-- Historial de Guías Canceladas -->
                    <details
                        v-if="order.paquetexpress_shipment_history && order.paquetexpress_shipment_history.length > 0"
                        class="pt-2 border-t border-border text-xs"
                    >
                        <summary class="font-bold text-gray-600 cursor-pointer hover:text-dark">
                            Guías canceladas anteriormente ({{ order.paquetexpress_shipment_history.length }})
                        </summary>
                        <ul class="mt-2 space-y-1.5">
                            <li
                                v-for="(item, idx) in order.paquetexpress_shipment_history"
                                :key="idx"
                                class="bg-surface border border-border rounded px-3 py-2 flex flex-wrap justify-between gap-2 text-[11px]"
                            >
                                <span class="font-mono font-bold text-gray-700 line-through">{{ item.tracking_number }}</span>
                                <span class="text-gray-500">Cancelada: {{ item.cancelled_at_formatted || '—' }}</span>
                            </li>
                        </ul>
                    </details>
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
                            <div class="flex items-center gap-3 min-w-0 w-full">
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
                                    <h3 class="font-extrabold text-dark text-sm leading-snug break-words">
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
                            <dd class="font-mono text-xs text-gray-600 mt-0.5 break-all" :title="order.mercadopago_merchant_order_id || order.mercadopago_preference_id">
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
            <div class="lg:col-span-4 min-w-0 space-y-6">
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
