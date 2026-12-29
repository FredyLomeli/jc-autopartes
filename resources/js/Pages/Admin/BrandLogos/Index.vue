<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { confirmDialog } from '@/composables/useConfirm';

const props = defineProps({
    brandLogos: {
        type: Array,
        default: () => [],
    },
    catalogBrands: {
        type: Array,
        default: () => [],
    },
});

const isModalOpen = ref(false);
const editingLogo = ref(null);
const previewUrl = ref(null);
const selectedCatalogBrand = ref('');

const form = useForm({
    name: '',
    filter_brand: '',
    logo: null,
    is_active: true,
});

const openCreateModal = () => {
    editingLogo.value = null;
    form.reset();
    form.clearErrors();
    form.is_active = true;
    selectedCatalogBrand.value = '';
    previewUrl.value = null;
    isModalOpen.value = true;
};

const openEditModal = (brandLogo) => {
    editingLogo.value = brandLogo;
    form.clearErrors();
    form.name = brandLogo.name || '';
    const targetBrand = brandLogo.filter_brand || brandLogo.name || '';
    form.filter_brand = targetBrand;
    selectedCatalogBrand.value = props.catalogBrands.includes(targetBrand) ? targetBrand : '__custom__';
    form.logo = null;
    form.is_active = Boolean(brandLogo.is_active);
    previewUrl.value = brandLogo.logo_url;
    isModalOpen.value = true;
};

const closeModal = () => {
    isModalOpen.value = false;
    editingLogo.value = null;
    form.reset();
    selectedCatalogBrand.value = '';
    previewUrl.value = null;
};

const handleLogoChange = (event) => {
    const file = event.target.files?.[0];
    if (file) {
        form.logo = file;
        previewUrl.value = URL.createObjectURL(file);
    }
};

const handleCatalogBrandSelect = () => {
    if (selectedCatalogBrand.value === '__custom__') {
        if (props.catalogBrands.includes(form.filter_brand)) {
            form.filter_brand = '';
        }
        return;
    }

    if (selectedCatalogBrand.value) {
        form.filter_brand = selectedCatalogBrand.value;
        if (!form.name.trim()) {
            form.name = selectedCatalogBrand.value;
        }
    }
};

const syncFilterBrandOnNameInput = () => {
    if (selectedCatalogBrand.value === '__custom__' && !form.filter_brand) {
        form.filter_brand = form.name;
    }
};

const submit = () => {
    if (editingLogo.value) {
        form.transform((data) => ({
            ...data,
            _method: 'PUT',
        })).post(route('admin.brand-logos.update', editingLogo.value.id), {
            onSuccess: () => closeModal(),
            forceFormData: true,
        });
        return;
    }

    form.transform((data) => {
        const copy = { ...data };
        delete copy._method;
        return copy;
    }).post(route('admin.brand-logos.store'), {
        onSuccess: () => closeModal(),
        forceFormData: true,
    });
};

const reorder = (id, direction) => {
    router.post(route('admin.brand-logos.reorder', id), { direction }, {
        preserveScroll: true,
    });
};

const deleteBrandLogo = async (brandLogo) => {
    const ok = await confirmDialog({
        title: 'Eliminar logotipo de marca',
        message: `¿Estás seguro de eliminar el logotipo de "${brandLogo.name}"?`,
        confirmText: 'Sí, eliminar',
        variant: 'danger',
    });

    if (ok) {
        router.delete(route('admin.brand-logos.destroy', brandLogo.id), {
            preserveScroll: true,
        });
    }
};
</script>

<template>
    <Head title="Logotipos de Marcas — Administración JC Autopartes" />

    <AdminLayout
        title="Logotipos de Marcas"
        subtitle="Administra los logotipos originales que se muestran en la portada y enlazan al catálogo por marca"
    >
        <div class="space-y-6">
            <!-- Barra de Acción y Nota de Respaldo -->
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 bg-white rounded-card border border-border p-5 shadow-sm">
                <div class="text-xs text-gray-600 space-y-1">
                    <p class="font-bold text-dark text-sm">
                        {{ brandLogos.length > 0
                            ? `${brandLogos.filter(l => l.is_active).length} marca(s) activa(s) mostrándose en la página de inicio`
                            : 'Aún no has cargado logotipos propios — se muestran los emblemas de respaldo en la portada' }}
                    </p>
                    <p>
                        Recomendado: PNG transparente, SVG o WEBP horizontal (máximo 2 MB). En cuanto agregues al menos una marca activa, la portada reemplazará los iconos de respaldo por tus logotipos originales.
                    </p>
                </div>

                <button
                    type="button"
                    @click="openCreateModal"
                    class="bg-primary hover:bg-primary-dark text-white font-extrabold px-4 py-2.5 rounded-base text-xs transition-colors shadow-sm shrink-0 cursor-pointer"
                >
                    + Agregar Logotipo de Marca
                </button>
            </div>

            <!-- Estado Vacío -->
            <div v-if="brandLogos.length === 0" class="bg-white rounded-card border border-dashed border-gray-300 p-12 text-center space-y-3">
                <p class="text-sm font-bold text-dark">No hay logotipos cargados todavía</p>
                <p class="text-xs text-gray-500 max-w-md mx-auto">
                    Sube los logotipos originales de las marcas que manejas (ej. Nissan, Toyota, Volkswagen, Chevrolet) para mostrarlos en el inicio.
                </p>
                <button
                    type="button"
                    @click="openCreateModal"
                    class="inline-flex items-center px-4 py-2 bg-dark hover:bg-gray-800 text-white font-bold text-xs rounded-base transition-colors cursor-pointer"
                >
                    Subir primer logotipo
                </button>
            </div>

            <!-- Malla de Logotipos Administrados -->
            <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div
                    v-for="(brandLogo, index) in brandLogos"
                    :key="brandLogo.id"
                    class="bg-white rounded-card border border-border p-4 shadow-sm flex flex-col justify-between gap-4"
                >
                    <div class="space-y-3">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[11px] font-mono font-bold text-gray-400">#{{ index + 1 }}</span>
                            <span
                                class="px-2 py-0.5 rounded-full text-[10px] font-extrabold border"
                                :class="brandLogo.is_active
                                    ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                                    : 'bg-gray-100 text-gray-600 border-gray-200'"
                            >
                                {{ brandLogo.is_active ? 'Visible en Inicio' : 'Oculto' }}
                            </span>
                        </div>

                        <div class="h-24 w-full bg-surface rounded-base border border-border p-3 flex items-center justify-center">
                            <img
                                :src="brandLogo.logo_url"
                                :alt="brandLogo.name"
                                class="max-h-16 max-w-full w-auto object-contain"
                            />
                        </div>

                        <div>
                            <h3 class="font-extrabold text-dark text-sm truncate">{{ brandLogo.name }}</h3>
                            <p class="text-[11px] text-gray-500 truncate">
                                Filtra catálogo: <span class="font-semibold text-gray-700">{{ brandLogo.filter_brand || brandLogo.name }}</span>
                            </p>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-border flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1">
                            <button
                                type="button"
                                @click="reorder(brandLogo.id, 'up')"
                                :disabled="index === 0"
                                class="px-2 py-1 text-xs font-bold border border-border rounded hover:bg-surface disabled:opacity-30 cursor-pointer"
                                title="Mover arriba"
                            >
                                &uarr;
                            </button>
                            <button
                                type="button"
                                @click="reorder(brandLogo.id, 'down')"
                                :disabled="index === brandLogos.length - 1"
                                class="px-2 py-1 text-xs font-bold border border-border rounded hover:bg-surface disabled:opacity-30 cursor-pointer"
                                title="Mover abajo"
                            >
                                &darr;
                            </button>
                        </div>

                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                @click="openEditModal(brandLogo)"
                                class="px-2.5 py-1 text-xs font-bold bg-surface hover:bg-gray-200 text-dark border border-border rounded transition-colors cursor-pointer"
                            >
                                Editar
                            </button>
                            <button
                                type="button"
                                @click="deleteBrandLogo(brandLogo)"
                                class="px-2.5 py-1 text-xs font-bold bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 rounded transition-colors cursor-pointer"
                            >
                                Eliminar
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal Crear / Editar Logotipo -->
        <div v-if="isModalOpen" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
            <div class="bg-white rounded-card border border-border max-w-lg w-full shadow-2xl overflow-hidden">
                <div class="px-6 py-4 bg-surface border-b border-border flex items-center justify-between">
                    <h2 class="text-base font-extrabold text-dark">
                        {{ editingLogo ? `Editar Marca: ${editingLogo.name}` : 'Agregar Logotipo de Marca' }}
                    </h2>
                    <button type="button" @click="closeModal" class="text-gray-400 hover:text-gray-600 font-bold text-sm cursor-pointer">
                        ✕
                    </button>
                </div>

                <form @submit.prevent="submit" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                            Marca de destino en el catálogo <span class="text-primary">*</span>
                        </label>
                        <select
                            v-model="selectedCatalogBrand"
                            @change="handleCatalogBrandSelect"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs text-dark focus:border-primary focus:bg-white"
                            required
                        >
                            <option value="" disabled>-- Selecciona una marca del catálogo --</option>
                            <option v-for="brand in catalogBrands" :key="brand" :value="brand">
                                {{ brand }}
                            </option>
                            <option value="__custom__">+ Otra marca (escritura libre)...</option>
                        </select>
                        <p class="text-[11px] text-gray-500 mt-1">
                            Al dar clic en el logotipo en la portada, abrirá `/refacciones?brand=...` con esta marca.
                        </p>
                    </div>

                    <div v-if="selectedCatalogBrand === '__custom__'">
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                            Escribe el nombre exacto de la marca para filtrar <span class="text-primary">*</span>
                        </label>
                        <input
                            v-model="form.filter_brand"
                            type="text"
                            placeholder="Ej. Suzuki, BYD, Mercedes-Benz"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs text-dark focus:border-primary focus:bg-white"
                            required
                        />
                        <p v-if="form.errors.filter_brand" class="text-xs text-red-600 mt-1 font-medium">{{ form.errors.filter_brand }}</p>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                            Nombre Visible debajo del logotipo <span class="text-primary">*</span>
                        </label>
                        <input
                            v-model="form.name"
                            @blur="syncFilterBrandOnNameInput"
                            type="text"
                            placeholder="Ej. Nissan, Toyota, Chevrolet"
                            class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-xs text-dark focus:border-primary focus:bg-white"
                            required
                        />
                        <p v-if="form.errors.name" class="text-xs text-red-600 mt-1 font-medium">{{ form.errors.name }}</p>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">
                            Imagen del Logotipo {{ editingLogo ? '(Opcional al editar)' : '*' }}
                        </label>
                        <div class="flex items-center gap-4">
                            <div class="w-24 h-16 rounded-base border border-border bg-surface p-2 flex items-center justify-center shrink-0">
                                <img
                                    v-if="previewUrl"
                                    :src="previewUrl"
                                    alt="Vista previa"
                                    class="max-h-12 max-w-full object-contain"
                                />
                                <span v-else class="text-[10px] text-gray-400 text-center">Sin imagen</span>
                            </div>
                            <div class="flex-1">
                                <input
                                    type="file"
                                    accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp"
                                    @change="handleLogoChange"
                                    class="block w-full text-xs text-gray-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-base file:border file:border-border file:text-xs file:font-bold file:bg-surface file:text-dark hover:file:bg-gray-200 cursor-pointer"
                                />
                                <p class="text-[11px] text-gray-500 mt-1">Formatos: PNG, WEBP o JPG (máx. 2 MB).</p>
                            </div>
                        </div>
                        <p v-if="form.errors.logo" class="text-xs text-red-600 mt-1 font-medium">{{ form.errors.logo }}</p>
                    </div>

                    <label class="flex items-center gap-2 text-xs font-bold text-dark cursor-pointer">
                        <input
                            v-model="form.is_active"
                            type="checkbox"
                            class="rounded border-gray-300 text-primary focus:ring-primary"
                        />
                        <span>Mostrar en la página de inicio</span>
                    </label>

                    <div class="pt-3 border-t border-border flex justify-end gap-2">
                        <button
                            type="button"
                            @click="closeModal"
                            class="px-4 py-2 text-xs font-bold bg-surface hover:bg-gray-200 text-gray-700 border border-border rounded-base cursor-pointer"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="px-5 py-2 text-xs font-extrabold bg-primary hover:bg-primary-dark text-white rounded-base disabled:opacity-50 cursor-pointer"
                        >
                            {{ form.processing ? 'Guardando...' : (editingLogo ? 'Guardar Cambios' : 'Agregar Marca') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AdminLayout>
</template>
