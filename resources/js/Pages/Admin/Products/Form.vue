<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
    mode: {
        type: String,
        default: 'create',
    },
    product: {
        type: Object,
        default: null,
    },
    options: {
        type: Object,
        required: true,
    },
    pricingConfig: {
        type: Object,
        default: () => ({
            ml_commission_percentage: 10,
            ml_web_discount_percentage: 10,
        }),
    },
    mercadolibreConnected: {
        type: Boolean,
        default: false,
    },
    mlPushCooldownRemaining: {
        type: Number,
        default: 0,
    },
});

const isEdit = props.mode === 'edit' && props.product !== null;
const pushingToMl = ref(false);
const cooldownSeconds = ref(Math.max(0, Number(props.mlPushCooldownRemaining || 0)));
let cooldownTimer = null;

const startCooldownTicker = (seconds) => {
    cooldownSeconds.value = Math.max(0, Number(seconds || 0));
    if (cooldownTimer) {
        clearInterval(cooldownTimer);
        cooldownTimer = null;
    }
    if (cooldownSeconds.value <= 0) return;

    cooldownTimer = setInterval(() => {
        if (cooldownSeconds.value > 1) {
            cooldownSeconds.value -= 1;
        } else {
            cooldownSeconds.value = 0;
            clearInterval(cooldownTimer);
            cooldownTimer = null;
        }
    }, 1000);
};

if (cooldownSeconds.value > 0) {
    startCooldownTicker(cooldownSeconds.value);
}

watch(
    () => props.mlPushCooldownRemaining,
    (next) => {
        if (Number(next || 0) > 0) {
            startCooldownTicker(next);
        }
    },
);

onBeforeUnmount(() => {
    if (cooldownTimer) {
        clearInterval(cooldownTimer);
        cooldownTimer = null;
    }
});

const mlPushBlocked = computed(() => {
    return (
        pushingToMl.value
        || cooldownSeconds.value > 0
        || props.product?.mercadolibre_sync_status === 'pending'
    );
});

const mlCommissionPct = computed(() => Number(props.pricingConfig?.ml_commission_percentage ?? 10));
const mlWebDiscountPct = computed(() => Number(props.pricingConfig?.ml_web_discount_percentage ?? 10));

const initialPhotoUrls =
    props.product?.photo_urls?.length > 0
        ? [...props.product.photo_urls]
        : [''];

const form = useForm({
    _method: isEdit ? 'put' : 'post',
    sku: props.product?.sku ?? '',
    part_number: props.product?.part_number ?? '',
    oem_number: props.product?.oem_number ?? '',
    mercadolibre_id: props.product?.mercadolibre_id ?? '',
    mercadolibre_permalink: props.product?.mercadolibre_permalink ?? '',
    title: props.product?.title ?? '',
    slug: props.product?.slug ?? '',
    category: props.product?.category ?? (props.options.categories?.[0] || 'Motores'),
    vehicle_brand: props.product?.vehicle_brand ?? 'Nissan',
    vehicle_model: props.product?.vehicle_model ?? '',
    year_start: props.product?.year_start ?? 2016,
    year_end: props.product?.year_end ?? 2021,
    side: props.product?.side ?? '',
    position: props.product?.position ?? '',
    condition: props.product?.condition ?? 'A',
    price: props.product?.price ?? 0,
    mercadolibre_price: props.product?.mercadolibre_price ?? '',
    stock: props.product?.stock ?? 1,
    description: props.product?.description ?? '',
    weight_kg: props.product?.weight_kg ?? '',
    height_cm: props.product?.height_cm ?? '',
    width_cm: props.product?.width_cm ?? '',
    length_cm: props.product?.length_cm ?? '',
    dimensions_locked: Boolean(props.product?.dimensions_locked ?? false),
    status: props.product?.status ?? 'published',
    is_featured: Boolean(props.product?.is_featured ?? false),
    photo_urls: initialPhotoUrls,
    photos: [],
});

const addPhotoUrlField = () => {
    if (form.photo_urls.length < 8) {
        form.photo_urls.push('');
    }
};

const removePhotoUrlField = (index) => {
    form.photo_urls.splice(index, 1);
    if (form.photo_urls.length === 0) {
        form.photo_urls.push('');
    }
};

const handleFileUpload = (event) => {
    form.photos = Array.from(event.target.files || []);
};

const calculateMlPriceFromWeb = () => {
    const web = Number(form.price || 0);
    if (web <= 0) return;
    const comm = Math.max(0, Math.min(90, mlCommissionPct.value));
    const divisor = Math.max(0.1, 1 - comm / 100);
    form.mercadolibre_price = Number(((web * 1.16) / divisor).toFixed(2));
};

const calculateWebPriceFromMl = () => {
    const ml = Number(form.mercadolibre_price || 0);
    if (ml <= 0) return;
    const disc = Math.max(0, Math.min(90, mlWebDiscountPct.value));
    form.price = Number(((ml / 1.16) * (1 - disc / 100)).toFixed(2));
};

const pushNowToMercadoLibre = () => {
    if (!isEdit || !props.product?.id || pushingToMl.value) return;
    pushingToMl.value = true;
    router.post(route('admin.products.push-meli', props.product.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            pushingToMl.value = false;
        },
    });
};

const submit = () => {
    if (isEdit) {
        form.post(route('admin.products.update', props.product.id), {
            forceFormData: true,
        });
    } else {
        form.post(route('admin.products.store'), {
            forceFormData: true,
        });
    }
};
</script>

<template>
    <Head
        :title="
            isEdit
                ? `Editar ${product.title} — Administración JC Autopartes`
                : 'Nuevo Artículo — Administración JC Autopartes'
        "
    />

    <AdminLayout
        :title="isEdit ? `Editar Artículo: ${product.sku}` : 'Registrar Nuevo Artículo'"
        :subtitle="
            isEdit
                ? 'Actualiza datos generales, compatibilidad, fotografías, precio y existencia'
                : 'Alta de refacción en el catálogo central'
        "
    >
        <template #actions>
            <Link
                :href="route('admin.products.index')"
                class="px-4 py-2 rounded-base border border-border bg-white hover:bg-surface text-xs sm:text-sm font-bold text-dark transition-colors"
            >
                &larr; Volver al listado
            </Link>
        </template>

        <form @submit.prevent="submit" class="space-y-6">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <!-- Columna Principal (2/3) -->
                <div class="lg:col-span-2 space-y-6">
                    <!-- 1. Datos Generales -->
                    <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark border-b border-border pb-2">
                            1. Datos Generales de la Refacción
                        </h2>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <div class="sm:col-span-2">
                                <label for="title" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Título de la Pieza *
                                </label>
                                <input
                                    id="title"
                                    v-model="form.title"
                                    type="text"
                                    required
                                    placeholder="Ej. Motor 1.6L HR16DE Completo Nissan Versa 2016-2019"
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <InputError class="mt-1" :message="form.errors.title" />
                            </div>

                            <div>
                                <label for="sku" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    SKU / Código *
                                </label>
                                <input
                                    id="sku"
                                    v-model="form.sku"
                                    type="text"
                                    required
                                    placeholder="JC-MOT-099"
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm font-mono text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <InputError class="mt-1" :message="form.errors.sku" />
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="part_number" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Número de Parte (Fabricante)
                                </label>
                                <input
                                    id="part_number"
                                    v-model="form.part_number"
                                    type="text"
                                    placeholder="Ej. 10102-1KA0A, 26060-3BA0A"
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm font-mono text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <InputError class="mt-1" :message="form.errors.part_number" />
                            </div>

                            <div>
                                <label for="oem_number" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Número de Parte OEM (Original)
                                </label>
                                <input
                                    id="oem_number"
                                    v-model="form.oem_number"
                                    type="text"
                                    placeholder="Ej. OEM-987654321"
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm font-mono text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <InputError class="mt-1" :message="form.errors.oem_number" />
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="side" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Lado de Instalación
                                </label>
                                <select
                                    id="side"
                                    v-model="form.side"
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                >
                                    <option value="">No aplica / Indistinto</option>
                                    <option value="izquierdo">Izquierdo (Lado Piloto)</option>
                                    <option value="derecho">Derecho (Lado Copiloto)</option>
                                    <option value="ambos">Ambos Lados (Par)</option>
                                </select>
                                <InputError class="mt-1" :message="form.errors.side" />
                            </div>

                            <div>
                                <label for="position" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Posición en el Vehículo
                                </label>
                                <select
                                    id="position"
                                    v-model="form.position"
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                >
                                    <option value="">No aplica / Indistinta</option>
                                    <option value="delantero">Delantero (Frontal)</option>
                                    <option value="trasero">Trasero (Posterior)</option>
                                    <option value="superior">Superior</option>
                                    <option value="inferior">Inferior</option>
                                    <option value="central">Central</option>
                                </select>
                                <InputError class="mt-1" :message="form.errors.position" />
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="category" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Categoría *
                                </label>
                                <select
                                    id="category"
                                    v-model="form.category"
                                    required
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                >
                                    <option v-for="cat in options.categories" :key="cat" :value="cat">
                                        {{ cat }}
                                    </option>
                                </select>
                                <InputError class="mt-1" :message="form.errors.category" />
                            </div>

                            <div>
                                <label for="condition" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Condición Física *
                                </label>
                                <select
                                    id="condition"
                                    v-model="form.condition"
                                    required
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                >
                                    <option
                                        v-for="cond in options.conditions"
                                        :key="cond.value"
                                        :value="cond.value"
                                    >
                                        {{ cond.label }}
                                    </option>
                                </select>
                                <InputError class="mt-1" :message="form.errors.condition" />
                            </div>
                        </div>

                        <div>
                            <label for="description" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                Descripción Técnica y Observaciones
                            </label>
                            <textarea
                                id="description"
                                v-model="form.description"
                                rows="4"
                                placeholder="Detalla el estado de la pieza, kilometraje aproximado, números de parte OEM y compatibilidades adicionales..."
                                class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            ></textarea>
                            <InputError class="mt-1" :message="form.errors.description" />
                        </div>
                    </section>

                    <!-- 2. Vehículo Compatible -->
                    <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark border-b border-border pb-2">
                            2. Vehículo Compatible
                        </h2>

                        <div class="grid grid-cols-1 sm:grid-cols-4 gap-4">
                            <div>
                                <label for="vehicle_brand" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Marca *
                                </label>
                                <input
                                    id="vehicle_brand"
                                    v-model="form.vehicle_brand"
                                    type="text"
                                    list="brand-suggestions"
                                    required
                                    placeholder="Ej. Nissan"
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <datalist id="brand-suggestions">
                                    <option v-for="b in options.brands" :key="b" :value="b" />
                                </datalist>
                                <InputError class="mt-1" :message="form.errors.vehicle_brand" />
                            </div>

                            <div>
                                <label for="vehicle_model" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Modelo *
                                </label>
                                <input
                                    id="vehicle_model"
                                    v-model="form.vehicle_model"
                                    type="text"
                                    required
                                    placeholder="Ej. Versa"
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <InputError class="mt-1" :message="form.errors.vehicle_model" />
                            </div>

                            <div>
                                <label for="year_start" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Año Inicial *
                                </label>
                                <input
                                    id="year_start"
                                    v-model.number="form.year_start"
                                    type="number"
                                    min="1980"
                                    max="2035"
                                    required
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <InputError class="mt-1" :message="form.errors.year_start" />
                            </div>

                            <div>
                                <label for="year_end" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Año Final *
                                </label>
                                <input
                                    id="year_end"
                                    v-model.number="form.year_end"
                                    type="number"
                                    min="1980"
                                    max="2035"
                                    required
                                    class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <InputError class="mt-1" :message="form.errors.year_end" />
                            </div>
                        </div>
                    </section>

                    <!-- 3. Fotografías del Artículo -->
                    <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                        <div class="flex items-center justify-between border-b border-border pb-2">
                            <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                                3. Fotografías del Artículo
                            </h2>
                            <button
                                type="button"
                                @click="addPhotoUrlField"
                                class="text-xs font-bold text-primary hover:underline"
                            >
                                ＋ Agregar otra URL de imagen
                            </button>
                        </div>

                        <div class="space-y-2.5">
                            <p class="text-xs text-gray-500">
                                Puedes indicar URLs de imágenes (la primera será la foto principal de portada) o subir archivos desde tu equipo:
                            </p>
                            <div
                                v-for="(url, idx) in form.photo_urls"
                                :key="idx"
                                class="flex items-center gap-2"
                            >
                                <input
                                    v-model="form.photo_urls[idx]"
                                    type="text"
                                    placeholder="https://images.unsplash.com/... o ruta local imagenes/..."
                                    class="flex-1 rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <button
                                    type="button"
                                    @click="removePhotoUrlField(idx)"
                                    class="px-2.5 py-2 rounded-base border border-border text-xs font-bold text-gray-600 hover:text-red-600 hover:bg-surface"
                                    title="Quitar fila"
                                >
                                    ✕
                                </button>
                            </div>
                            <InputError class="mt-1" :message="form.errors.photo_urls" />
                        </div>

                        <div class="pt-3 border-t border-border">
                            <label for="photos_upload" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                Subir Archivos de Imagen (Opcional, JPG/PNG/WebP máx. 4MB)
                            </label>
                            <input
                                id="photos_upload"
                                type="file"
                                multiple
                                accept="image/*"
                                @change="handleFileUpload"
                                class="block w-full text-xs text-gray-600 file:mr-3 file:py-2 file:px-3.5 file:rounded-base file:border-0 file:text-xs file:font-bold file:bg-dark file:text-white hover:file:bg-black"
                            />
                            <InputError class="mt-1" :message="form.errors.photos" />
                        </div>
                    </section>
                </div>

                <!-- Columna Derecha (1/3): Precio, Stock, Estado y Dimensiones -->
                <div class="space-y-6">
                    <!-- Precio y Existencias (PriceService & StockService) -->
                    <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark border-b border-border pb-2">
                            Precio y Existencia
                        </h2>

                        <div>
                            <div class="flex items-center justify-between gap-2 mb-1">
                                <label for="price" class="block text-xs font-bold uppercase text-gray-700">
                                    Precio Web Unitario sin IVA (MXN) *
                                </label>
                                <button
                                    v-if="Number(form.mercadolibre_price || 0) > 0"
                                    type="button"
                                    @click="calculateWebPriceFromMl"
                                    class="text-[11px] font-bold text-primary hover:underline"
                                >
                                    Calcular desde ML (-{{ mlWebDiscountPct }}% sin IVA)
                                </button>
                            </div>
                            <input
                                id="price"
                                v-model.number="form.price"
                                type="number"
                                step="0.01"
                                min="0"
                                required
                                class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-base font-extrabold text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="form.errors.price" />
                        </div>

                        <div>
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                                <label for="mercadolibre_price" class="block text-xs font-bold uppercase text-gray-700">
                                    Precio Mercado Libre (IVA + Comisión)
                                </label>
                                <button
                                    v-if="Number(form.price || 0) > 0"
                                    type="button"
                                    @click="calculateMlPriceFromWeb"
                                    class="text-[11px] font-bold text-amber-800 hover:underline"
                                >
                                    Calcular con +IVA y {{ mlCommissionPct }}% com.
                                </button>
                            </div>
                            <input
                                id="mercadolibre_price"
                                v-model="form.mercadolibre_price"
                                type="number"
                                step="0.01"
                                min="0"
                                placeholder="Opcional o calculado automáticamente"
                                class="w-full rounded-base border border-border bg-surface px-3.5 py-1.5 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="form.errors.mercadolibre_price" />
                        </div>

                        <div>
                            <label for="stock" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                Existencia Disponible (Unidades) *
                            </label>
                            <input
                                id="stock"
                                v-model.number="form.stock"
                                type="number"
                                step="1"
                                min="0"
                                required
                                class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-base font-extrabold text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="form.errors.stock" />
                        </div>
                    </section>

                    <!-- Estado de Publicación -->
                    <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark border-b border-border pb-2">
                            Publicación en Tienda
                        </h2>

                        <div>
                            <label for="status" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                Estado *
                            </label>
                            <select
                                id="status"
                                v-model="form.status"
                                required
                                class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm font-semibold text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            >
                                <option
                                    v-for="st in options.statuses"
                                    :key="st.value"
                                    :value="st.value"
                                >
                                    {{ st.label }}
                                </option>
                            </select>
                            <InputError class="mt-1" :message="form.errors.status" />
                        </div>

                        <label class="flex items-center gap-2.5 cursor-pointer pt-1">
                            <input
                                v-model="form.is_featured"
                                type="checkbox"
                                class="rounded border-border text-primary focus:ring-primary"
                            />
                            <span class="text-xs font-bold text-dark">
                                Mostrar en «Piezas Destacadas» de la portada
                            </span>
                        </label>
                    </section>

                    <!-- Sincronización Mercado Libre -->
                    <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                        <div class="flex items-center justify-between border-b border-border pb-2">
                            <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                                Mercado Libre
                            </h2>
                            <span
                                v-if="form.mercadolibre_id"
                                class="px-2 py-0.5 rounded bg-yellow-100 text-yellow-900 border border-yellow-300 text-[10px] font-extrabold uppercase"
                            >
                                Sincronizado
                            </span>
                        </div>

                        <div v-if="form.mercadolibre_id" class="p-3 bg-yellow-50 border border-yellow-200 rounded-base text-xs space-y-2">
                            <p class="font-bold text-yellow-900">
                                Vinculado con publicación de Mercado Libre:
                            </p>
                            <p class="font-mono text-gray-700">
                                {{ form.mercadolibre_id }}
                            </p>
                            <div v-if="isEdit && product?.mercadolibre_sync_status" class="pt-0.5">
                                <span
                                    :class="{
                                        'bg-emerald-100 text-emerald-800': product.mercadolibre_sync_status === 'synced',
                                        'bg-amber-100 text-amber-900': product.mercadolibre_sync_status === 'partial' || product.mercadolibre_sync_status === 'pending',
                                        'bg-rose-100 text-rose-800': product.mercadolibre_sync_status === 'error',
                                    }"
                                    class="inline-block px-2 py-0.5 rounded text-[10px] font-extrabold uppercase"
                                >
                                    {{
                                        product.mercadolibre_sync_status === 'synced'
                                            ? 'Sincronizado en ML'
                                            : product.mercadolibre_sync_status === 'partial'
                                                ? 'Actualizado parcial en ML'
                                                : product.mercadolibre_sync_status === 'pending'
                                                    ? 'Pendiente en cola ML'
                                                    : 'Error al enviar a ML'
                                    }}
                                </span>
                                <p v-if="product.mercadolibre_sync_error" class="text-[11px] text-rose-700 mt-1">
                                    {{ product.mercadolibre_sync_error }}
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-3 pt-1">
                                <a
                                    v-if="form.mercadolibre_permalink"
                                    :href="form.mercadolibre_permalink"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1 text-primary font-bold hover:underline"
                                >
                                    <span>Ver publicación en ML</span>
                                    <span>↗</span>
                                </a>
                                <button
                                    v-if="isEdit && mercadolibreConnected"
                                    type="button"
                                    :disabled="mlPushBlocked"
                                    @click="pushNowToMercadoLibre"
                                    class="px-2.5 py-1 rounded bg-yellow-400 hover:bg-yellow-500 disabled:opacity-50 disabled:cursor-not-allowed text-gray-900 font-extrabold text-[11px] transition-colors"
                                >
                                    {{
                                        pushingToMl
                                            ? 'Enviando...'
                                            : product?.mercadolibre_sync_status === 'pending'
                                                ? 'En cola ML (espera)...'
                                                : cooldownSeconds > 0
                                                    ? `Disponible en ${cooldownSeconds}s`
                                                    : 'Enviar cambios ahora a ML'
                                    }}
                                </button>
                            </div>
                        </div>

                        <div>
                            <label for="mercadolibre_id" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                ID de Publicación ML
                            </label>
                            <input
                                id="mercadolibre_id"
                                v-model="form.mercadolibre_id"
                                type="text"
                                placeholder="Ej. MLM1234567890"
                                class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm font-mono text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="form.errors.mercadolibre_id" />
                        </div>

                        <div>
                            <label for="mercadolibre_permalink" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                URL Permanente de Mercado Libre
                            </label>
                            <input
                                id="mercadolibre_permalink"
                                v-model="form.mercadolibre_permalink"
                                type="url"
                                placeholder="https://articulo.mercadolibre.com.mx/MLM-..."
                                class="w-full rounded-base border border-border bg-surface px-3.5 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                            />
                            <InputError class="mt-1" :message="form.errors.mercadolibre_permalink" />
                        </div>
                    </section>

                    <!-- Peso y Dimensiones para Paquetería -->
                    <section class="bg-white rounded-card border border-border p-6 shadow-sm space-y-4">
                        <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark border-b border-border pb-2">
                            Peso y Dimensiones (Opcional)
                        </h2>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label for="weight_kg" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Peso (kg)
                                </label>
                                <input
                                    id="weight_kg"
                                    v-model="form.weight_kg"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    placeholder="Ej. 45.0"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-1.5 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                            <div>
                                <label for="length_cm" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Largo (cm)
                                </label>
                                <input
                                    id="length_cm"
                                    v-model="form.length_cm"
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    placeholder="Ej. 70"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-1.5 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                            <div>
                                <label for="width_cm" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Ancho (cm)
                                </label>
                                <input
                                    id="width_cm"
                                    v-model="form.width_cm"
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    placeholder="Ej. 50"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-1.5 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                            <div>
                                <label for="height_cm" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Alto (cm)
                                </label>
                                <input
                                    id="height_cm"
                                    v-model="form.height_cm"
                                    type="number"
                                    step="0.1"
                                    min="0"
                                    placeholder="Ej. 60"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-1.5 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                        </div>

                        <label
                            v-if="isEdit"
                            class="flex items-start gap-2.5 pt-2 border-t border-border text-xs text-gray-700 cursor-pointer"
                        >
                            <input
                                v-model="form.dimensions_locked"
                                type="checkbox"
                                class="mt-0.5 rounded border-gray-300 text-primary focus:ring-primary"
                            />
                            <span>
                                <strong class="block text-dark">Proteger peso y medidas frente a Mercado Libre</strong>
                                Evita que futuras sincronizaciones sobrescriban estas medidas verificadas.
                            </span>
                        </label>
                    </section>

                    <!-- Botón de Guardado -->
                    <div class="flex flex-col gap-2">
                        <button
                            type="submit"
                            :disabled="form.processing"
                            class="w-full bg-primary hover:bg-primary-hover text-white font-extrabold py-3 px-4 rounded-base text-sm transition-colors shadow-sm disabled:opacity-50"
                        >
                            {{
                                form.processing
                                    ? 'Guardando artículo...'
                                    : isEdit
                                      ? 'Guardar Cambios del Artículo'
                                      : 'Crear y Guardar Artículo'
                            }}
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </AdminLayout>
</template>
