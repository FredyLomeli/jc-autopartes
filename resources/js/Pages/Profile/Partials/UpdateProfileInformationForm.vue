<script setup>
import InputError from '@/Components/InputError.vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const user = usePage().props.auth.user;

const form = useForm({
    name: user.name,
    email: user.email,
});
</script>

<template>
    <section>
        <header class="border-b border-border pb-3 mb-5">
            <h2 class="text-base font-extrabold text-dark">
                Información de la Cuenta
            </h2>

            <p class="mt-1 text-xs text-gray-500">
                Actualiza tu nombre visible y el correo electrónico con el que inicias sesión.
            </p>
        </header>

        <form
            @submit.prevent="form.patch(route('profile.update'))"
            class="space-y-4"
        >
            <div>
                <label for="name" class="block text-xs font-bold uppercase tracking-wider text-gray-700 mb-1">
                    Nombre completo
                </label>

                <input
                    id="name"
                    type="text"
                    v-model="form.name"
                    required
                    autofocus
                    autocomplete="name"
                    class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                />

                <InputError class="mt-1.5" :message="form.errors.name" />
            </div>

            <div>
                <label for="email" class="block text-xs font-bold uppercase tracking-wider text-gray-700 mb-1">
                    Correo electrónico
                </label>

                <input
                    id="email"
                    type="email"
                    v-model="form.email"
                    required
                    autocomplete="username"
                    class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                />

                <InputError class="mt-1.5" :message="form.errors.email" />
            </div>

            <div class="rounded-base border border-border bg-surface/70 p-3 space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="px-2.5 py-0.5 rounded-full bg-primary/10 text-primary text-[11px] font-extrabold">
                        {{ user.role_label || 'Sin rol' }}
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full bg-white border border-border text-dark text-[11px] font-bold">
                        {{ user.area_label || 'Sin área' }}
                    </span>
                </div>
                <p class="text-[11px] text-gray-500">
                    Tu rol y área asignada solo pueden ser modificados por un Administrador desde <strong>Equipo y Roles</strong>.
                </p>
            </div>

            <div v-if="mustVerifyEmail && user.email_verified_at === null" class="rounded-base bg-amber-50 border border-amber-200 p-3">
                <p class="text-xs text-amber-900">
                    Tu correo electrónico aún no está verificado.
                    <Link
                        :href="route('verification.send')"
                        method="post"
                        as="button"
                        class="font-bold underline hover:text-amber-950"
                    >
                        Haz clic aquí para reenviar el enlace de verificación.
                    </Link>
                </p>

                <div
                    v-show="status === 'verification-link-sent'"
                    class="mt-2 text-xs font-bold text-emerald-700"
                >
                    Se ha enviado un nuevo enlace de verificación a tu correo electrónico.
                </div>
            </div>

            <div class="flex items-center gap-3 pt-2">
                <button
                    type="submit"
                    :disabled="form.processing"
                    class="px-5 py-2.5 rounded-base bg-primary hover:bg-primary-hover text-white font-extrabold text-xs uppercase tracking-wider transition-colors disabled:opacity-60"
                >
                    Guardar Cambios
                </button>

                <Transition
                    enter-active-class="transition ease-in-out"
                    enter-from-class="opacity-0"
                    leave-active-class="transition ease-in-out"
                    leave-to-class="opacity-0"
                >
                    <p
                        v-if="form.recentlySuccessful"
                        class="text-xs font-bold text-emerald-700"
                    >
                        Guardado.
                    </p>
                </Transition>
            </div>
        </form>
    </section>
</template>
