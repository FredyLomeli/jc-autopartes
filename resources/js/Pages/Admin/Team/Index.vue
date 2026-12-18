<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import InputError from '@/Components/InputError.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    members: {
        type: Array,
        default: () => [],
    },
    roleOptions: {
        type: Object,
        default: () => ({}),
    },
    areaOptions: {
        type: Object,
        default: () => ({}),
    },
    roleModules: {
        type: Object,
        default: () => ({}),
    },
});

const moduleLabels = {
    dashboard: 'Panel',
    products: 'Artículos',
    orders: 'Pedidos',
    reports: 'Reportes',
    customers: 'Clientes',
    crm: 'CRM WhatsApp',
    settings: 'Ajustes de Empresa',
    team: 'Equipo y Roles',
    integrations: 'Integraciones OAuth',
};

const showModal = ref(false);
const editingMember = ref(null);
const modalFormKey = ref(0);

const form = useForm({
    name: '',
    email: '',
    role: 'sales',
    area: 'ventas',
    is_active: true,
    available_for_crm: true,
    password: '',
});

const resetTeamForm = () => {
    editingMember.value = null;
    form.clearErrors();
    form.defaults({
        name: '',
        email: '',
        role: 'sales',
        area: 'ventas',
        is_active: true,
        available_for_crm: true,
        password: '',
    });
    form.reset();
    form.name = '';
    form.email = '';
    form.role = 'sales';
    form.area = 'ventas';
    form.is_active = true;
    form.available_for_crm = true;
    form.password = '';
};

const activeCount = computed(() => props.members.filter((m) => m.is_active).length);
const crmReadyCount = computed(() => props.members.filter((m) => m.is_active && m.available_for_crm).length);

const openCreate = () => {
    resetTeamForm();
    modalFormKey.value += 1;
    showModal.value = true;
};

const openEdit = (member) => {
    editingMember.value = member;
    form.clearErrors();
    form.name = member.name;
    form.email = member.email;
    form.role = member.role;
    form.area = member.area;
    form.is_active = Boolean(member.is_active);
    form.available_for_crm = Boolean(member.available_for_crm);
    form.password = '';
    modalFormKey.value += 1;
    showModal.value = true;
};

const closeModal = () => {
    showModal.value = false;
    resetTeamForm();
};

const syncDefaultAreaOnRoleChange = () => {
    if (editingMember.value) {
        return;
    }

    const map = {
        admin: 'administracion',
        sales: 'ventas',
        warehouse: 'almacen',
        support: 'soporte',
    };
    form.area = map[form.role] ?? 'administracion';
};

const submit = () => {
    if (editingMember.value) {
        form.put(route('admin.team.update', editingMember.value.id), {
            preserveScroll: true,
            onSuccess: () => {
                closeModal();
            },
        });
        return;
    }

    form.post(route('admin.team.store'), {
        preserveScroll: true,
        onSuccess: () => {
            closeModal();
        },
    });
};
</script>

<template>
    <Head title="Equipo y Roles — JC Autopartes" />

    <AdminLayout
        title="Equipo y Roles Internos"
        subtitle="Administra los accesos por área y la disponibilidad para el reparto de conversaciones en el CRM WhatsApp."
    >
        <template #actions>
            <button
                type="button"
                @click="openCreate"
                class="px-4 py-2 rounded-base bg-primary hover:bg-primary-hover text-white text-xs sm:text-sm font-extrabold transition-colors"
            >
                + Nuevo Integrante
            </button>
        </template>

        <!-- Tarjetas resumen -->
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
            <div class="bg-white rounded-card border border-border p-4 shadow-sm">
                <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Total de usuarios</p>
                <p class="text-2xl font-extrabold text-dark mt-1">{{ members.length }}</p>
            </div>
            <div class="bg-white rounded-card border border-border p-4 shadow-sm">
                <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Activos</p>
                <p class="text-2xl font-extrabold text-emerald-700 mt-1">{{ activeCount }}</p>
            </div>
            <div class="bg-white rounded-card border border-border p-4 shadow-sm">
                <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Habilitados en CRM / Ventas</p>
                <p class="text-2xl font-extrabold text-primary mt-1">{{ crmReadyCount }}</p>
            </div>
        </div>

        <!-- Tabla de equipo -->
        <div class="bg-white rounded-card border border-border shadow-sm overflow-hidden mb-6">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-border text-sm">
                    <thead class="bg-surface text-[11px] font-extrabold uppercase tracking-wider text-gray-600">
                        <tr>
                            <th class="px-4 py-3 text-left">Integrante</th>
                            <th class="px-4 py-3 text-left">Rol / Área</th>
                            <th class="px-4 py-3 text-center">Estado</th>
                            <th class="px-4 py-3 text-center">CRM / Ventas</th>
                            <th class="px-4 py-3 text-center">Chats asignados</th>
                            <th class="px-4 py-3 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border bg-white">
                        <tr v-for="member in members" :key="member.id" class="hover:bg-surface/60">
                            <td class="px-4 py-3">
                                <p class="font-bold text-dark">{{ member.name }}</p>
                                <p class="text-xs text-gray-500">{{ member.email }}</p>
                            </td>
                            <td class="px-4 py-3">
                                <span class="inline-flex items-center px-2 py-0.5 rounded bg-dark text-white text-[11px] font-bold mr-1.5">
                                    {{ member.role_label }}
                                </span>
                                <span class="text-xs text-gray-600 font-medium">{{ member.area_label }}</span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span
                                    :class="member.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-200 text-gray-600'"
                                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold"
                                >
                                    {{ member.is_active ? 'Activo' : 'Inactivo' }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span
                                    :class="member.available_for_crm && member.is_active ? 'bg-sky-100 text-sky-800' : 'bg-gray-100 text-gray-500'"
                                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold"
                                >
                                    {{ member.available_for_crm && member.is_active ? 'Habilitado' : 'Solo su área' }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-center font-mono font-bold text-dark">
                                {{ member.assigned_conversations_count }}
                            </td>
                            <td class="px-4 py-3 text-right">
                                <button
                                    type="button"
                                    @click="openEdit(member)"
                                    class="px-3 py-1.5 rounded-base border border-border bg-white hover:bg-surface text-xs font-bold text-dark transition-colors"
                                >
                                    Editar
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Referencia de permisos por rol -->
        <section class="bg-white rounded-card border border-border p-5 shadow-sm">
            <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark mb-3">
                Permisos por Rol
            </h2>
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-3">
                <div
                    v-for="(modules, roleKey) in roleModules"
                    :key="roleKey"
                    class="rounded-base border border-border bg-surface p-3"
                >
                    <p class="text-xs font-extrabold text-dark mb-2">{{ roleOptions[roleKey] ?? roleKey }}</p>
                    <div class="flex flex-wrap gap-1">
                        <span
                            v-for="mod in modules"
                            :key="mod"
                            class="px-2 py-0.5 rounded bg-white border border-border text-[11px] font-medium text-gray-700"
                        >
                            {{ moduleLabels[mod] ?? mod }}
                        </span>
                    </div>
                </div>
            </div>
            <p class="text-xs text-gray-500 mt-3">
                <strong>CRM WhatsApp (Ventas):</strong> cualquier integrante con la casilla <em>Habilitar CRM WhatsApp</em> activa puede entrar a la bandeja, responder mensajes de venta y recibir chats asignados, sin importar su puesto (incluido Almacén o Envíos).
            </p>
        </section>

        <!-- Modal Crear / Editar -->
        <div
            v-if="showModal"
            class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
        >
            <div class="bg-white rounded-card border border-border shadow-xl w-full max-w-lg p-6">
                <div class="flex items-center justify-between border-b border-border pb-3 mb-4">
                    <h3 class="text-base font-extrabold text-dark">
                        {{ editingMember ? `Editar a ${editingMember.name}` : 'Nuevo Integrante del Equipo' }}
                    </h3>
                    <button type="button" @click="closeModal" class="text-gray-400 hover:text-dark font-bold">✕</button>
                </div>

                <form :key="modalFormKey" @submit.prevent="submit" autocomplete="off" class="space-y-4">
                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Nombre *</label>
                        <input
                            v-model="form.name"
                            type="text"
                            required
                            autocomplete="off"
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                        />
                        <InputError class="mt-1" :message="form.errors.name" />
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Correo electrónico *</label>
                        <input
                            v-model="form.email"
                            type="email"
                            required
                            autocomplete="off"
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                        />
                        <InputError class="mt-1" :message="form.errors.email" />
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Rol *</label>
                            <select
                                v-model="form.role"
                                @change="syncDefaultAreaOnRoleChange"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            >
                                <option v-for="(label, key) in roleOptions" :key="key" :value="key">
                                    {{ label }}
                                </option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.role" />
                        </div>

                        <div>
                            <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Área operativa *</label>
                            <select
                                v-model="form.area"
                                class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            >
                                <option v-for="(label, key) in areaOptions" :key="key" :value="key">
                                    {{ label }}
                                </option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.area" />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                            {{ editingMember ? 'Nueva contraseña (dejar vacío para conservar actual)' : 'Contraseña inicial *' }}
                        </label>
                        <input
                            v-model="form.password"
                            type="password"
                            :required="!editingMember"
                            autocomplete="new-password"
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                        />
                        <InputError class="mt-1" :message="form.errors.password" />
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                        <label class="flex items-center gap-2 rounded-base border border-border bg-surface px-3 py-2 text-xs font-bold text-dark cursor-pointer">
                            <input v-model="form.is_active" type="checkbox" class="rounded border-gray-300 text-primary focus:ring-primary" />
                            <span>Usuario activo</span>
                        </label>
                        <label class="flex items-center gap-2 rounded-base border border-border bg-surface px-3 py-2 text-xs font-bold text-dark cursor-pointer">
                            <input v-model="form.available_for_crm" type="checkbox" class="rounded border-gray-300 text-primary focus:ring-primary" />
                            <span>Habilitar CRM WhatsApp (ventas y chats)</span>
                        </label>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-border">
                        <button
                            type="button"
                            @click="closeModal"
                            class="px-4 py-2 rounded-base border border-border bg-white text-xs font-bold text-dark hover:bg-surface"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="px-4 py-2 rounded-base bg-primary hover:bg-primary-hover text-white text-xs font-extrabold disabled:opacity-60"
                        >
                            {{ editingMember ? 'Guardar Cambios' : 'Crear Integrante' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AdminLayout>
</template>
