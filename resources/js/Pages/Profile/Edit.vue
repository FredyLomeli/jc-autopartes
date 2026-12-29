<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import UpdatePasswordForm from './Partials/UpdatePasswordForm.vue';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm.vue';
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const page = usePage();
const user = computed(() => page.props.auth?.user ?? {});
</script>

<template>
    <Head title="Mi Perfil — JC Autopartes" />

    <AdminLayout
        title="Mi Perfil y Seguridad"
        subtitle="Actualiza tus datos de cuenta y administra tu contraseña de acceso al panel."
    >
        <!-- Resumen de rol y permisos (solo lectura) -->
        <section class="mb-6 bg-white rounded-card border border-border shadow-sm p-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Cuenta activa</p>
                <p class="text-base font-extrabold text-dark truncate">{{ user.name }}</p>
                <p class="text-xs text-gray-600 truncate">{{ user.email }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span
                    v-if="user.role_label"
                    class="px-3 py-1 rounded-full bg-primary/10 text-primary text-xs font-extrabold"
                >
                    Rol: {{ user.role_label }}
                </span>
                <span
                    v-if="user.area_label"
                    class="px-3 py-1 rounded-full bg-surface border border-border text-dark text-xs font-bold"
                >
                    Área: {{ user.area_label }}
                </span>
                <span
                    v-if="user.available_for_crm"
                    class="px-3 py-1 rounded-full bg-emerald-100 text-emerald-800 text-xs font-bold"
                >
                    CRM WhatsApp habilitado
                </span>
            </div>
        </section>

        <!-- Formularios en grid responsivo -->
        <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 items-start">
            <section class="bg-white rounded-card border border-border shadow-sm p-6">
                <UpdateProfileInformationForm
                    :must-verify-email="mustVerifyEmail"
                    :status="status"
                />
            </section>

            <section class="bg-white rounded-card border border-border shadow-sm p-6">
                <UpdatePasswordForm />
            </section>
        </div>
    </AdminLayout>
</template>
