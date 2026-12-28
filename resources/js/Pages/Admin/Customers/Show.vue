<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';

const props = defineProps({
    customer: {
        type: Object,
        required: true,
    },
    webOrders: {
        type: Array,
        default: () => [],
    },
    mlOrders: {
        type: Array,
        default: () => [],
    },
});

const form = useForm({
    name: props.customer.name ?? '',
    phone: props.customer.phone ?? '',
    email: props.customer.email ?? '',
    rfc: props.customer.rfc ?? '',
    postal_code: props.customer.postal_code ?? '',
    city: props.customer.city ?? '',
    state: props.customer.state ?? '',
    notes: props.customer.notes ?? '',
});

const submit = () => {
    form.put(route('admin.customers.update', props.customer.id), {
        preserveScroll: true,
    });
};

const openInCrm = () => {
    router.post(route('admin.crm.open-customer', props.customer.id));
};
</script>

<template>
    <Head :title="`${customer.name} — Clientes JC Autopartes`" />

    <AdminLayout
        :title="customer.name"
        :subtitle="`Origen: ${customer.source_label} · ${customer.total_orders_count} compra(s) · Total acumulado ${customer.formatted_total_spent}`"
    >
        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="customer.normalized_phone || customer.phone"
                    type="button"
                    @click="openInCrm"
                    class="px-4 py-2 rounded-base bg-dark hover:bg-black text-white text-xs sm:text-sm font-extrabold transition-colors"
                >
                    Abrir en CRM WhatsApp
                </button>
                <a
                    v-if="customer.whatsapp_url"
                    :href="customer.whatsapp_url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="px-4 py-2 rounded-base bg-emerald-600 hover:bg-emerald-700 text-white text-xs sm:text-sm font-extrabold transition-colors"
                >
                    Escribir por WhatsApp ↗
                </a>
                <Link
                    :href="route('admin.customers.index')"
                    class="px-4 py-2 rounded-base border border-border bg-white hover:bg-surface text-xs sm:text-sm font-bold text-dark transition-colors"
                >
                    &larr; Volver al directorio
                </Link>
            </div>
        </template>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <!-- Columna Izquierda: Ficha Editable -->
            <div class="space-y-6">
                <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                    <div class="flex items-center justify-between border-b border-border pb-2">
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                            Datos del Cliente
                        </h2>
                        <span class="px-2 py-0.5 rounded bg-surface border border-border text-[11px] font-bold text-gray-700">
                            {{ customer.source_label }}
                        </span>
                    </div>

                    <div v-if="customer.mercadolibre_nickname" class="p-3 rounded-base bg-yellow-50 border border-yellow-200 text-xs">
                        <span class="block text-yellow-900 font-bold">Usuario Mercado Libre</span>
                        <span class="font-mono text-gray-800">{{ customer.mercadolibre_nickname }}</span>
                        <span v-if="customer.mercadolibre_buyer_id" class="block text-[11px] text-gray-500 font-mono">
                            ID {{ customer.mercadolibre_buyer_id }}
                        </span>
                    </div>

                    <form @submit.prevent="submit" class="space-y-3">
                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Nombre *</label>
                            <input
                                v-model="form.name"
                                type="text"
                                required
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="form.errors.name" />
                        </div>

                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Teléfono / WhatsApp</label>
                            <input
                                v-model="form.phone"
                                type="text"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="form.errors.phone" />
                        </div>

                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Correo electrónico</label>
                            <input
                                v-model="form.email"
                                type="email"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="form.errors.email" />
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-bold uppercase text-gray-700 mb-1">RFC</label>
                                <input
                                    v-model="form.rfc"
                                    type="text"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm uppercase text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                            <div>
                                <label class="block text-xs font-bold uppercase text-gray-700 mb-1">C.P.</label>
                                <input
                                    v-model="form.postal_code"
                                    type="text"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Ciudad</label>
                                <input
                                    v-model="form.city"
                                    type="text"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                            <div>
                                <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Estado</label>
                                <input
                                    v-model="form.state"
                                    type="text"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Notas de seguimiento</label>
                            <textarea
                                v-model="form.notes"
                                rows="4"
                                placeholder="Taller, tipo de vehículos que busca, historial de atención..."
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            ></textarea>
                        </div>

                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="w-full bg-primary hover:bg-primary-hover text-white font-extrabold py-2.5 px-4 rounded-base text-xs uppercase tracking-wider transition-colors disabled:opacity-50"
                        >
                            {{ form.processing ? 'Guardando...' : 'Guardar Cambios' }}
                        </button>
                    </form>
                </section>
            </div>

            <!-- Columna Derecha: Historial de Compras Web y ML -->
            <div class="lg:col-span-2 space-y-6">
                <!-- Pedidos Tienda Web -->
                <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                    <div class="flex items-center justify-between border-b border-border pb-2">
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                            Pedidos en Tienda Web ({{ webOrders.length }})
                        </h2>
                    </div>

                    <div v-if="webOrders.length === 0" class="text-xs text-gray-500 py-4 text-center">
                        Este cliente aún no tiene pedidos registrados en la tienda web.
                    </div>

                    <div v-else class="divide-y divide-border">
                        <div
                            v-for="order in webOrders"
                            :key="order.id"
                            class="py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs"
                        >
                            <div>
                                <Link
                                    :href="route('admin.orders.show', order.id)"
                                    class="font-extrabold text-dark hover:text-primary font-mono"
                                >
                                    {{ order.order_number }}
                                </Link>
                                <span class="text-gray-500 ml-2">{{ order.created_at_formatted }}</span>
                                <span class="block text-gray-600 mt-0.5">
                                    {{ order.items_count }} partida(s) · Modalidad: {{ order.delivery_method === 'pickup' ? 'Mostrador' : 'Paquetería' }}
                                </span>
                            </div>

                            <div class="flex items-center gap-3">
                                <span
                                    :class="{
                                        'bg-red-50 border-red-200 text-red-700': order.order_status === 'cancelled',
                                        'bg-emerald-50 border-emerald-200 text-emerald-800': order.order_status === 'delivered',
                                        'bg-blue-50 border-blue-200 text-blue-800': ['preparing', 'ready_for_pickup', 'ready_to_ship', 'shipped'].includes(order.order_status),
                                        'bg-amber-50 border-amber-200 text-amber-800': order.order_status === 'pending',
                                    }"
                                    class="px-2 py-0.5 rounded border font-bold uppercase text-[10px]"
                                >
                                    {{ order.order_status_label || order.order_status }}
                                </span>
                                <span class="font-extrabold text-dark text-sm">
                                    {{ order.formatted_total }}
                                </span>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Órdenes Mercado Libre -->
                <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                    <div class="flex items-center justify-between border-b border-border pb-2">
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                            Compras en Mercado Libre ({{ mlOrders.length }})
                        </h2>
                    </div>

                    <div v-if="mlOrders.length === 0" class="text-xs text-gray-500 py-4 text-center">
                        Sin órdenes sincronizadas de Mercado Libre para este cliente.
                    </div>

                    <div v-else class="divide-y divide-border">
                        <div
                            v-for="mlOrder in mlOrders"
                            :key="mlOrder.id"
                            class="py-3 space-y-1.5 text-xs"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-mono font-extrabold text-dark">Orden ML #{{ mlOrder.external_order_id }}</span>
                                    <span
                                        v-if="mlOrder.status_label"
                                        :class="mlOrder.status === 'cancelled' || mlOrder.status === 'invalid' ? 'bg-red-50 border-red-200 text-red-700' : 'bg-yellow-50 border-yellow-200 text-yellow-900'"
                                        class="px-2 py-0.5 rounded border font-bold uppercase text-[10px]"
                                    >
                                        {{ mlOrder.status_label }}
                                    </span>
                                    <span class="text-gray-500">{{ mlOrder.date_closed_formatted }}</span>
                                </div>
                                <span class="font-extrabold text-dark text-sm">
                                    {{ mlOrder.formatted_total }}
                                </span>
                            </div>
                            <ul class="space-y-0.5 text-gray-600 pl-3 border-l-2 border-yellow-300">
                                <li v-for="(item, idx) in mlOrder.items" :key="idx">
                                    {{ item.quantity }}x {{ item.title }}
                                    <span class="text-gray-400">({{ item.category }})</span>
                                </li>
                            </ul>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </AdminLayout>
</template>
