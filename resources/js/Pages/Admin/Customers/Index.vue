<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';

const props = defineProps({
    customers: {
        type: Object,
        required: true,
    },
    filters: {
        type: Object,
        default: () => ({
            q: '',
            source: 'all',
            segment: 'all',
        }),
    },
    stats: {
        type: Object,
        default: () => ({
            total_customers: 0,
            recurring_customers: 0,
            web_customers: 0,
            mercadolibre_customers: 0,
        }),
    },
});

const filterForm = reactive({
    q: props.filters.q || '',
    source: props.filters.source || 'all',
    segment: props.filters.segment || 'all',
});

const showCreateModal = ref(false);

const createForm = useForm({
    name: '',
    phone: '',
    email: '',
    rfc: '',
    city: '',
    state: '',
    postal_code: '',
    notes: '',
    source: 'manual',
});

const applyFilters = () => {
    router.get(route('admin.customers.index'), filterForm, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
};

const resetFilters = () => {
    filterForm.q = '';
    filterForm.source = 'all';
    filterForm.segment = 'all';
    applyFilters();
};

const submitCreate = () => {
    createForm.post(route('admin.customers.store'), {
        preserveScroll: true,
        onSuccess: () => {
            showCreateModal.value = false;
            createForm.reset();
        },
    });
};

const getSourceBadgeClass = (source) => {
    switch (source) {
        case 'web':
            return 'bg-emerald-100 text-emerald-800 border-emerald-200';
        case 'mercadolibre':
            return 'bg-yellow-100 text-yellow-900 border-yellow-300';
        case 'whatsapp':
            return 'bg-green-100 text-green-800 border-green-200';
        default:
            return 'bg-gray-100 text-gray-700 border-gray-300';
    }
};
</script>

<template>
    <Head title="Clientes — Administración JC Autopartes" />

    <AdminLayout
        title="Directorio de Clientes"
        subtitle="Cartera unificada de compradores en Tienda Web y Mercado Libre"
    >
        <template #actions>
            <button
                type="button"
                @click="showCreateModal = true"
                class="bg-primary hover:bg-primary-hover text-white font-extrabold px-4 py-2 rounded-base text-xs sm:text-sm transition-colors shadow-sm inline-flex items-center gap-1.5"
            >
                <span>＋</span>
                <span>Nuevo Cliente</span>
            </button>
        </template>

        <!-- KPIs -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
            <div class="bg-white rounded-card border border-border p-5 shadow-sm">
                <span class="text-xs font-bold uppercase tracking-wider text-gray-500 block">Clientes Totales</span>
                <div class="text-2xl font-extrabold text-dark mt-1">
                    {{ stats.total_customers }}
                </div>
                <span class="text-xs text-gray-500 mt-1 block">Registrados en directorio</span>
            </div>

            <div class="bg-white rounded-card border border-border p-5 shadow-sm">
                <span class="text-xs font-bold uppercase tracking-wider text-primary block">Recurrentes (2+ compras)</span>
                <div class="text-2xl font-extrabold text-primary mt-1">
                    {{ stats.recurring_customers }}
                </div>
                <span class="text-xs text-gray-500 mt-1 block">Compradores frecuentes</span>
            </div>

            <div class="bg-white rounded-card border border-border p-5 shadow-sm">
                <span class="text-xs font-bold uppercase tracking-wider text-emerald-700 block">Tienda Web</span>
                <div class="text-2xl font-extrabold text-emerald-900 mt-1">
                    {{ stats.web_customers }}
                </div>
                <span class="text-xs text-gray-500 mt-1 block">Con correo o teléfono directo</span>
            </div>

            <div class="bg-white rounded-card border border-border p-5 shadow-sm">
                <span class="text-xs font-bold uppercase tracking-wider text-amber-700 block">Mercado Libre</span>
                <div class="text-2xl font-extrabold text-amber-900 mt-1">
                    {{ stats.mercadolibre_customers }}
                </div>
                <span class="text-xs text-gray-500 mt-1 block">Compradores sincronizados</span>
            </div>
        </div>

        <!-- Filtros -->
        <div class="bg-white rounded-card border border-border p-4 shadow-sm mb-6">
            <form @submit.prevent="applyFilters" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end">
                <div class="lg:col-span-5">
                    <label for="customer-search" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                        Buscar cliente
                    </label>
                    <input
                        id="customer-search"
                        v-model="filterForm.q"
                        type="search"
                        placeholder="Nombre, teléfono, correo, apodo ML o RFC..."
                        class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                    />
                </div>

                <div class="lg:col-span-3">
                    <label for="customer-source" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                        Canal de origen
                    </label>
                    <select
                        id="customer-source"
                        v-model="filterForm.source"
                        @change="applyFilters"
                        class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                    >
                        <option value="all">Todos los canales</option>
                        <option value="web">Tienda Web</option>
                        <option value="mercadolibre">Mercado Libre</option>
                        <option value="whatsapp">WhatsApp</option>
                        <option value="manual">Manual</option>
                    </select>
                </div>

                <div class="lg:col-span-2">
                    <label for="customer-segment" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                        Segmento
                    </label>
                    <select
                        id="customer-segment"
                        v-model="filterForm.segment"
                        @change="applyFilters"
                        class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                    >
                        <option value="all">Todos</option>
                        <option value="recurring">Recurrentes (2+)</option>
                    </select>
                </div>

                <div class="lg:col-span-2 flex gap-2">
                    <button
                        type="submit"
                        class="flex-1 bg-dark hover:bg-black text-white font-bold py-2 px-3 rounded-base text-xs transition-colors"
                    >
                        Filtrar
                    </button>
                    <button
                        type="button"
                        @click="resetFilters"
                        class="border border-border bg-white hover:bg-surface text-gray-700 font-bold py-2 px-3 rounded-base text-xs transition-colors"
                    >
                        Limpiar
                    </button>
                </div>
            </form>
        </div>

        <!-- Tabla de Clientes -->
        <div class="bg-white rounded-card border border-border shadow-sm overflow-hidden">
            <div v-if="!customers.data || customers.data.length === 0" class="p-10 text-center text-sm text-gray-500">
                No se encontraron clientes con los filtros seleccionados.
            </div>

            <div v-else class="overflow-x-auto">
                <table class="min-w-full divide-y divide-border text-sm">
                    <thead class="bg-surface text-[11px] font-extrabold uppercase tracking-wider text-gray-600">
                        <tr>
                            <th class="px-5 py-3 text-left">Cliente</th>
                            <th class="px-5 py-3 text-left">Contacto</th>
                            <th class="px-5 py-3 text-left">Canal</th>
                            <th class="px-5 py-3 text-center">Pedidos</th>
                            <th class="px-5 py-3 text-right">Total Comprado</th>
                            <th class="px-5 py-3 text-left">Última Compra</th>
                            <th class="px-5 py-3 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border bg-white">
                        <tr
                            v-for="item in customers.data"
                            :key="item.id"
                            class="hover:bg-surface/60 transition-colors"
                        >
                            <td class="px-5 py-3.5">
                                <Link
                                    :href="route('admin.customers.show', item.id)"
                                    class="font-bold text-dark hover:text-primary transition-colors block"
                                >
                                    {{ item.name }}
                                </Link>
                                <span v-if="item.mercadolibre_nickname" class="text-xs font-mono text-gray-500 block">
                                    ML: {{ item.mercadolibre_nickname }}
                                </span>
                                <span v-if="item.rfc" class="text-[11px] font-mono text-gray-500 block">
                                    RFC: {{ item.rfc }}
                                </span>
                            </td>

                            <td class="px-5 py-3.5 text-xs text-gray-700 space-y-0.5">
                                <div v-if="item.phone" class="font-semibold">
                                    {{ item.phone }}
                                </div>
                                <div v-if="item.email" class="text-gray-500">
                                    {{ item.email }}
                                </div>
                                <div v-if="!item.phone && !item.email" class="text-gray-400 italic">
                                    Sin contacto directo (ML)
                                </div>
                            </td>

                            <td class="px-5 py-3.5 whitespace-nowrap">
                                <span
                                    :class="getSourceBadgeClass(item.source)"
                                    class="px-2 py-0.5 rounded border text-[11px] font-bold"
                                >
                                    {{ item.source_label }}
                                </span>
                            </td>

                            <td class="px-5 py-3.5 text-center text-xs whitespace-nowrap">
                                <span class="font-extrabold text-dark">{{ item.total_orders_count }}</span>
                                <span class="block text-[10px] text-gray-500">
                                    {{ item.web_orders_count }} web · {{ item.ml_orders_count }} ML
                                </span>
                            </td>

                            <td class="px-5 py-3.5 text-right font-extrabold text-dark whitespace-nowrap">
                                {{ item.formatted_total_spent }}
                            </td>

                            <td class="px-5 py-3.5 text-xs text-gray-600 whitespace-nowrap">
                                {{ item.last_order_at_formatted || '—' }}
                            </td>

                            <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-2">
                                    <a
                                        v-if="item.whatsapp_url"
                                        :href="item.whatsapp_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="px-2.5 py-1 rounded bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition-colors"
                                    >
                                        WhatsApp ↗
                                    </a>
                                    <Link
                                        :href="route('admin.customers.show', item.id)"
                                        class="px-2.5 py-1 rounded bg-dark hover:bg-black text-white text-xs font-bold transition-colors"
                                    >
                                        Ver Ficha
                                    </Link>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Paginación -->
            <div
                v-if="customers.links && customers.links.length > 3"
                class="px-4 sm:px-6 py-4 border-t border-border bg-surface flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3"
            >
                <span class="text-xs text-gray-600">
                    Página <strong class="text-dark">{{ customers.current_page }}</strong> de <strong class="text-dark">{{ customers.last_page }}</strong>
                </span>
                <div class="flex flex-wrap items-center gap-1">
                    <template v-for="(link, idx) in customers.links" :key="idx">
                        <span
                            v-if="!link.url"
                            v-html="link.label"
                            class="px-2.5 py-1.5 rounded text-xs font-semibold text-gray-400"
                        />
                        <Link
                            v-else
                            :href="link.url"
                            v-html="link.label"
                            preserve-scroll
                            :class="
                                link.active
                                    ? 'bg-primary text-white font-extrabold border-primary'
                                    : 'bg-white text-dark hover:bg-surface border-border font-semibold'
                            "
                            class="px-2.5 py-1.5 rounded text-xs border transition-colors"
                        />
                    </template>
                </div>
            </div>
        </div>

        <!-- Modal Alta Manual de Cliente -->
        <div
            v-if="showCreateModal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        >
            <div class="bg-white rounded-card border border-border shadow-xl max-w-lg w-full p-6 space-y-4">
                <div class="flex items-center justify-between border-b border-border pb-3">
                    <h3 class="text-base font-extrabold text-dark">Registrar Nuevo Cliente</h3>
                    <button
                        type="button"
                        @click="showCreateModal = false"
                        class="text-gray-400 hover:text-dark text-lg font-bold"
                    >
                        ✕
                    </button>
                </div>

                <form @submit.prevent="submitCreate" class="space-y-3">
                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Nombre completo *</label>
                        <input
                            v-model="createForm.name"
                            type="text"
                            required
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                        />
                        <InputError class="mt-1" :message="createForm.errors.name" />
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Teléfono / WhatsApp</label>
                            <input
                                v-model="createForm.phone"
                                type="text"
                                placeholder="378 123 4567"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="createForm.errors.phone" />
                        </div>

                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Correo electrónico</label>
                            <input
                                v-model="createForm.email"
                                type="email"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="createForm.errors.email" />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">RFC</label>
                            <input
                                v-model="createForm.rfc"
                                type="text"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm uppercase text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Ciudad</label>
                            <input
                                v-model="createForm.city"
                                type="text"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                        </div>
                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">C.P.</label>
                            <input
                                v-model="createForm.postal_code"
                                type="text"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Notas internas</label>
                        <textarea
                            v-model="createForm.notes"
                            rows="2"
                            placeholder="Taller mecánico, vehículo frecuente, preferencias de envío..."
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                        ></textarea>
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button
                            type="button"
                            @click="showCreateModal = false"
                            class="px-4 py-2 rounded-base border border-border text-xs font-bold text-gray-700 hover:bg-surface"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="createForm.processing"
                            class="px-4 py-2 rounded-base bg-primary hover:bg-primary-hover text-white text-xs font-extrabold disabled:opacity-50"
                        >
                            {{ createForm.processing ? 'Guardando...' : 'Guardar Cliente' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AdminLayout>
</template>
