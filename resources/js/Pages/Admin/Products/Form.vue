<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import InputError from '@/Components/InputError.vue';
import { confirmDialog } from '@/composables/useConfirm';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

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
    mlPublishConfig: {
        type: Object,
        default: () => ({
            auto_publish_new_products: true,
            default_listing_type: 'gold_special',
        }),
    },
    mlPushCooldownRemaining: {
        type: Number,
        default: 0,
    },
});

const isEdit = props.mode === 'edit' && props.product !== null;
const mlSyncEvents = computed(() => (Array.isArray(props.product?.ml_sync_events) ? props.product.ml_sync_events : []));
const hasPersistedMlId = computed(() => isEdit && Boolean(props.product?.mercadolibre_id));

onBeforeUnmount(() => {
    revokePendingPreviews();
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
    mercadolibre_category_id: props.product?.mercadolibre_category_id ?? '',
    mercadolibre_listing_type: props.product?.mercadolibre_listing_type || props.mlPublishConfig?.default_listing_type || 'gold_special',
    mercadolibre_publish_attributes: { ...(props.product?.mercadolibre_publish_attributes ?? {}) },
    publish_to_ml_paused: false,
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

const movePhotoUrlField = (index, direction) => {
    const target = index + direction;
    if (target < 0 || target >= form.photo_urls.length) return;
    const [moved] = form.photo_urls.splice(index, 1);
    form.photo_urls.splice(target, 0, moved);
};

const resolvePhotoPreviewUrl = (raw) => {
    const val = String(raw || '').trim();
    if (!val) return '';
    if (val.startsWith('http://') || val.startsWith('https://') || val.startsWith('/')) {
        return val;
    }
    return `/${val}`;
};

const pendingFilePreviews = ref([]);

const revokePendingPreviews = () => {
    pendingFilePreviews.value.forEach((item) => {
        if (item.url) URL.revokeObjectURL(item.url);
    });
};

const handleFileUpload = (event) => {
    revokePendingPreviews();
    const files = Array.from(event.target.files || []);
    form.photos = files;
    pendingFilePreviews.value = files.map((file) => ({
        name: file.name,
        url: URL.createObjectURL(file),
    }));
};

const removePendingFile = (index) => {
    const removed = pendingFilePreviews.value.splice(index, 1)[0];
    if (removed?.url) URL.revokeObjectURL(removed.url);
    form.photos.splice(index, 1);
};

// Predictor de categorías y atributos obligatorios de Mercado Libre
const mlCategoryQuery = ref(props.product?.title ?? '');
const mlCategorySuggestions = ref([]);
const loadingMlCategories = ref(false);
const mlCategoriesError = ref('');

const mlRequiredAttributes = ref([]);
const loadingMlAttributes = ref(false);
const mlAttributesError = ref('');
const selectedMlCategoryLabel = ref('');
const mlUnitParts = ref({});
const mlClientValidationErrors = ref({});
const mlCategoryValidationError = ref('');
const mlSubmitValidationSummary = ref('');

const formatUnitLabel = (unit) => {
    const clean = String(unit ?? '').trim();
    if (clean === '"') return 'pulgadas (")';
    if (clean === 'in') return 'pulgadas (in)';
    return clean;
};

const getAttrUnits = (attr) => {
    if (Array.isArray(attr?.allowed_units) && attr.allowed_units.length > 0) {
        return attr.allowed_units;
    }
    return attr?.default_unit
        ? [{ id: attr.default_unit, name: attr.default_unit }]
        : [];
};

const isNumberUnitAttr = (attr) =>
    attr?.value_type === 'number_unit' &&
    (Boolean(attr.default_unit) ||
        (Array.isArray(attr.allowed_units) && attr.allowed_units.length > 0));

const parseNumberUnitValue = (raw, attr) => {
    const units = getAttrUnits(attr);
    const defaultUnit = attr?.default_unit || units[0]?.name || '';
    const str = String(raw ?? '')
        .replace(/[“”″]/g, '"')
        .trim();

    if (!str) {
        return { number: '', unit: defaultUnit };
    }

    const match = str.match(/^(-?\d+(?:[.,]\d+)?)\s*(.*)$/);
    if (!match) {
        return { number: '', unit: defaultUnit };
    }

    const number = match[1].replace(',', '.');
    const rawUnit = match[2].trim();
    if (!rawUnit) {
        return { number, unit: defaultUnit };
    }

    const lowerUnit = rawUnit.toLowerCase();
    if (
        ['"', 'pulgadas', 'pulgada', 'in'].includes(lowerUnit) &&
        units.some((u) => u.name === '"')
    ) {
        return { number, unit: '"' };
    }

    const matchedUnit = units.find(
        (u) =>
            String(u.name ?? '').toLowerCase() === lowerUnit ||
            String(u.id ?? '').toLowerCase() === lowerUnit,
    );

    return {
        number,
        unit: matchedUnit ? matchedUnit.name : defaultUnit,
    };
};

const clearMlAttrError = (attrId) => {
    if (mlClientValidationErrors.value[attrId]) {
        const next = { ...mlClientValidationErrors.value };
        delete next[attrId];
        mlClientValidationErrors.value = next;
    }
    if (
        !mlCategoryValidationError.value &&
        Object.keys(mlClientValidationErrors.value).length === 0
    ) {
        mlSubmitValidationSummary.value = '';
    }
};

const syncNumberUnitToForm = (attrId) => {
    const part = mlUnitParts.value[attrId];
    if (!part || String(part.number ?? '').trim() === '') {
        form.mercadolibre_publish_attributes[attrId] = '';
    } else {
        const cleanNum = String(part.number).trim().replace(',', '.');
        const cleanUnit = String(part.unit ?? '').trim();
        form.mercadolibre_publish_attributes[attrId] = cleanUnit
            ? `${cleanNum} ${cleanUnit}`
            : cleanNum;
    }
    clearMlAttrError(attrId);
};

const willPublishToMl = computed(() => {
    if (hasPersistedMlId.value) return false;
    if (String(form.mercadolibre_id || '').trim() !== '') return false;
    if (
        props.product?.mercadolibre_sync_status === 'unlinked' &&
        !form.publish_to_ml_paused
    ) {
        return false;
    }
    if (!props.mercadolibreConnected) return false;

    return (
        Boolean(form.publish_to_ml_paused) ||
        (Boolean(props.mlPublishConfig?.auto_publish_new_products) &&
            form.status === 'published')
    );
});

const fetchMlCategories = async () => {
    const query = String(mlCategoryQuery.value || form.title || '').trim();
    loadingMlCategories.value = true;
    mlCategoriesError.value = '';
    try {
        const url = `${route('admin.products.ml-categories')}?q=${encodeURIComponent(query)}`;
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        const data = await response.json();
        mlCategorySuggestions.value = Array.isArray(data.categories) ? data.categories : [];
        if (mlCategorySuggestions.value.length === 0) {
            mlCategoriesError.value = 'No se encontraron categorías sugeridas para esa búsqueda.';
        }
    } catch {
        mlCategoriesError.value = 'No se pudo consultar el predictor de categorías de Mercado Libre.';
    } finally {
        loadingMlCategories.value = false;
    }
};

const fetchMlCategoryAttributes = async (categoryId) => {
    const cleanId = String(categoryId || '').trim().toUpperCase();
    if (!cleanId) {
        mlRequiredAttributes.value = [];
        mlUnitParts.value = {};
        mlClientValidationErrors.value = {};
        return;
    }
    loadingMlAttributes.value = true;
    mlAttributesError.value = '';
    try {
        const url = route('admin.products.ml-category-attributes', cleanId);
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        const data = await response.json();
        if (!response.ok || !data.ok) {
            mlRequiredAttributes.value = [];
            mlUnitParts.value = {};
            mlAttributesError.value = data.message || 'No se pudieron obtener los atributos de esa categoría.';
            return;
        }
        const attrs = Array.isArray(data.attributes) ? data.attributes : [];
        const nextUnitParts = {};
        const unitIdsToSync = [];

        for (const attr of attrs) {
            if (isNumberUnitAttr(attr)) {
                const parsed = parseNumberUnitValue(
                    form.mercadolibre_publish_attributes[attr.id],
                    attr,
                );
                nextUnitParts[attr.id] = parsed;
                if (parsed.number !== '') {
                    unitIdsToSync.push(attr.id);
                }
            }
            if (attr.auto_default && !form.mercadolibre_publish_attributes[attr.id]) {
                form.mercadolibre_publish_attributes[attr.id] = attr.auto_default;
            }
        }

        mlUnitParts.value = nextUnitParts;
        mlRequiredAttributes.value = attrs;
        mlClientValidationErrors.value = {};

        for (const attrId of unitIdsToSync) {
            syncNumberUnitToForm(attrId);
        }
    } catch {
        mlAttributesError.value = 'Error de red al consultar los atributos de la categoría en ML.';
    } finally {
        loadingMlAttributes.value = false;
    }
};

const selectMlCategory = (cat) => {
    form.mercadolibre_category_id = cat.category_id;
    selectedMlCategoryLabel.value = cat.path || cat.category_name || '';
    mlCategoryValidationError.value = '';
    mlSubmitValidationSummary.value = '';
    fetchMlCategoryAttributes(cat.category_id);
};

onMounted(() => {
    if (form.mercadolibre_category_id && !form.mercadolibre_id) {
        fetchMlCategoryAttributes(form.mercadolibre_category_id);
    }
});

watch(
    () => props.product,
    (next) => {
        if (!next) return;
        form.mercadolibre_id = next.mercadolibre_id ?? '';
        form.mercadolibre_permalink = next.mercadolibre_permalink ?? '';
    },
);

watch(
    () => form.title,
    (nextTitle) => {
        if (!mlCategoryQuery.value) {
            mlCategoryQuery.value = nextTitle;
        }
    },
);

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

const unlinkingFromMl = ref(false);
const closingFromMl = ref(false);

const unlinkFromMercadoLibre = async () => {
    if (!isEdit || !props.product?.id || unlinkingFromMl.value) return;

    const ok = await confirmDialog({
        title: 'Desvincular de Mercado Libre',
        message: `¿Desvincular "${props.product.title}" de ${form.mercadolibre_id}? La publicación seguirá intacta en Mercado Libre y este artículo quedará solo en tu tienda web.`,
        confirmText: 'Sí, desvincular',
        variant: 'danger',
    });

    if (!ok) return;

    unlinkingFromMl.value = true;
    router.post(route('admin.products.unlink-meli', props.product.id), {}, {
        preserveScroll: true,
        onSuccess: () => {
            form.mercadolibre_id = '';
            form.mercadolibre_permalink = '';
        },
        onFinish: () => {
            unlinkingFromMl.value = false;
        },
    });
};

const closeInMercadoLibre = async () => {
    if (!isEdit || !props.product?.id || closingFromMl.value) return;

    const ok = await confirmDialog({
        title: 'Finalizar en Mercado Libre y archivar',
        message: `¿Finalizar "${props.product.title}" (${form.mercadolibre_id}) en Mercado Libre? La publicación se cerrará en ML y el producto pasará a Borrador con stock 0 en la web conservando su historial.`,
        confirmText: 'Sí, finalizar y archivar',
        variant: 'danger',
    });

    if (!ok) return;

    closingFromMl.value = true;
    router.post(route('admin.products.close-meli', props.product.id), {}, {
        preserveScroll: true,
        onSuccess: () => {
            form.status = 'draft';
            form.stock = 0;
        },
        onFinish: () => {
            closingFromMl.value = false;
        },
    });
};

const scrollToMlField = (elementId) => {
    const el = document.getElementById(elementId);
    if (!el) return;
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    if (typeof el.focus === 'function') {
        el.focus({ preventScroll: true });
    }
};

const submit = () => {
    mlClientValidationErrors.value = {};
    mlCategoryValidationError.value = '';
    mlSubmitValidationSummary.value = '';

    const rawCategoryId = String(form.mercadolibre_category_id || '').trim();
    const categoryPattern = /^ML[A-Z]\d+$/i;
    let firstInvalidId = null;

    if (!hasPersistedMlId.value && rawCategoryId !== '' && !categoryPattern.test(rawCategoryId)) {
        mlCategoryValidationError.value =
            'Ingresa un ID de categoría válido de Mercado Libre (ej. MLM22582), no un SKU.';
        firstInvalidId = 'mercadolibre_category_id';
    }

    if (willPublishToMl.value) {
        if (rawCategoryId === '') {
            mlCategoryValidationError.value =
                'Selecciona una categoría hoja de Mercado Libre antes de publicar.';
            firstInvalidId = firstInvalidId || 'mercadolibre_category_id';
        }

        const attrErrors = {};
        for (const attr of mlRequiredAttributes.value) {
            if (attr.linked_field === 'part_number') {
                if (String(form.part_number || '').trim() === '') {
                    attrErrors[attr.id] = `Completa «${attr.name}» antes de publicar en Mercado Libre.`;
                    firstInvalidId = firstInvalidId || `ml_attr_${attr.id}`;
                }
                continue;
            }

            if (isNumberUnitAttr(attr)) {
                syncNumberUnitToForm(attr.id);
                const numRaw = String(mlUnitParts.value[attr.id]?.number ?? '').trim();
                const parsedNum = Number(numRaw.replace(',', '.'));
                if (numRaw === '' || Number.isNaN(parsedNum)) {
                    attrErrors[attr.id] = `Ingresa un valor numérico válido para «${attr.name}».`;
                    firstInvalidId = firstInvalidId || `ml_attr_${attr.id}`;
                }
                continue;
            }

            if (String(form.mercadolibre_publish_attributes[attr.id] ?? '').trim() === '') {
                attrErrors[attr.id] = `Completa «${attr.name}» antes de publicar en Mercado Libre.`;
                firstInvalidId = firstInvalidId || `ml_attr_${attr.id}`;
            }
        }

        mlClientValidationErrors.value = attrErrors;
    }

    const totalAttrErrors = Object.keys(mlClientValidationErrors.value).length;
    if (mlCategoryValidationError.value || totalAttrErrors > 0) {
        mlSubmitValidationSummary.value =
            mlCategoryValidationError.value && totalAttrErrors > 0
                ? 'Revisa la categoría de Mercado Libre y los atributos obligatorios marcados en rojo antes de guardar.'
                : mlCategoryValidationError.value
                  ? mlCategoryValidationError.value
                  : 'Completa los atributos obligatorios de Mercado Libre marcados en rojo antes de guardar.';

        if (firstInvalidId) {
            scrollToMlField(firstInvalidId);
        }
        return;
    }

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
                                Puedes indicar URLs de imágenes o subir archivos desde tu equipo. La primera foto de la lista será la portada principal:
                            </p>
                            <div
                                v-for="(url, idx) in form.photo_urls"
                                :key="idx"
                                class="flex items-center gap-2 min-w-0"
                            >
                                <div class="w-11 h-11 rounded-base border border-border bg-surface overflow-hidden shrink-0 flex items-center justify-center">
                                    <img
                                        v-if="resolvePhotoPreviewUrl(url)"
                                        :src="resolvePhotoPreviewUrl(url)"
                                        alt="Miniatura"
                                        class="w-full h-full object-contain"
                                    />
                                    <span v-else class="text-[10px] font-bold text-gray-400">{{ idx + 1 }}</span>
                                </div>
                                <input
                                    v-model="form.photo_urls[idx]"
                                    type="text"
                                    placeholder="https://... o ruta local storage/..."
                                    class="min-w-0 flex-1 rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                                <div class="flex items-center gap-1 shrink-0">
                                    <button
                                        type="button"
                                        :disabled="idx === 0"
                                        @click="movePhotoUrlField(idx, -1)"
                                        class="px-2 py-2 rounded-base border border-border text-xs font-bold text-gray-600 hover:bg-surface disabled:opacity-30"
                                        title="Subir posición"
                                    >
                                        &uarr;
                                    </button>
                                    <button
                                        type="button"
                                        :disabled="idx === form.photo_urls.length - 1"
                                        @click="movePhotoUrlField(idx, 1)"
                                        class="px-2 py-2 rounded-base border border-border text-xs font-bold text-gray-600 hover:bg-surface disabled:opacity-30"
                                        title="Bajar posición"
                                    >
                                        &darr;
                                    </button>
                                    <button
                                        type="button"
                                        @click="removePhotoUrlField(idx)"
                                        class="px-2.5 py-2 rounded-base border border-border text-xs font-bold text-gray-600 hover:text-red-600 hover:bg-surface"
                                        title="Quitar fila"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </div>
                            <InputError class="mt-1" :message="form.errors.photo_urls" />
                        </div>

                        <div class="pt-3 border-t border-border space-y-2">
                            <label for="photos_upload" class="block text-xs font-bold uppercase text-gray-700">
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
                            <div v-if="pendingFilePreviews.length > 0" class="flex flex-wrap gap-2 pt-1">
                                <div
                                    v-for="(item, pIdx) in pendingFilePreviews"
                                    :key="pIdx"
                                    class="relative w-16 h-16 rounded-base border border-border bg-surface overflow-hidden"
                                >
                                    <img :src="item.url" :alt="item.name" class="w-full h-full object-contain" />
                                    <button
                                        type="button"
                                        @click="removePendingFile(pIdx)"
                                        class="absolute top-0.5 right-0.5 w-4 h-4 rounded-full bg-dark/80 text-white text-[10px] leading-none flex items-center justify-center hover:bg-red-600"
                                        title="Quitar archivo"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </div>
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
                            <div class="flex items-center gap-1.5">
                                <h2 class="text-sm font-extrabold uppercase tracking-wider text-dark">
                                    Mercado Libre
                                </h2>
                                <span
                                    v-if="!hasPersistedMlId"
                                    class="relative group inline-flex items-center"
                                >
                                    <button
                                        type="button"
                                        tabindex="0"
                                        aria-label="Información de auto-publicación en Mercado Libre"
                                        class="w-4 h-4 rounded-full bg-amber-100 text-amber-900 border border-amber-300 text-[10px] font-black inline-flex items-center justify-center cursor-help"
                                    >
                                        ?
                                    </button>
                                    <span
                                        role="tooltip"
                                        class="pointer-events-none hidden group-hover:block group-focus-within:block absolute left-0 top-full mt-1.5 w-60 p-2.5 rounded-base bg-dark text-white text-[11px] font-normal normal-case leading-snug shadow-lg z-30"
                                    >
                                        {{
                                            mlPublishConfig?.auto_publish_new_products
                                                ? 'Auto-publicación activa en Ajustes: al guardar como Publicado, se replicará automáticamente en Mercado Libre usando esta categoría y tipo.'
                                                : 'Auto-publicación desactivada en Ajustes: puedes preparar aquí la categoría ML o activarla en Ajustes.'
                                        }}
                                    </span>
                                </span>
                            </div>
                            <span
                                v-if="hasPersistedMlId"
                                class="px-2 py-0.5 rounded bg-yellow-100 text-yellow-900 border border-yellow-300 text-[10px] font-extrabold uppercase"
                            >
                                Sincronizado
                            </span>
                        </div>

                        <div v-if="hasPersistedMlId" class="p-3 bg-yellow-50 border border-yellow-200 rounded-base text-xs space-y-2">
                            <p class="font-bold text-yellow-900">
                                Vinculado con publicación de Mercado Libre:
                            </p>
                            <p class="font-mono text-gray-700">
                                {{ product.mercadolibre_id }}
                            </p>
                            <div v-if="isEdit && product?.mercadolibre_sync_status" class="pt-0.5">
                                <span
                                    :class="{
                                        'bg-emerald-100 text-emerald-800': product.mercadolibre_sync_status === 'synced',
                                        'bg-amber-100 text-amber-900': product.mercadolibre_sync_status === 'partial' || product.mercadolibre_sync_status === 'pending',
                                        'bg-rose-100 text-rose-800': product.mercadolibre_sync_status === 'error',
                                        'bg-gray-200 text-gray-800': product.mercadolibre_sync_status === 'closed',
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
                                                    : product.mercadolibre_sync_status === 'closed'
                                                        ? 'Finalizado en ML (Archivado)'
                                                        : 'Error al enviar a ML'
                                    }}
                                </span>
                                <p
                                    v-if="product.mercadolibre_sync_error"
                                    :class="product.mercadolibre_sync_status === 'closed' ? 'text-gray-700' : 'text-rose-700'"
                                    class="text-[11px] mt-1"
                                >
                                    {{ product.mercadolibre_sync_error }}
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2.5 pt-1">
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
                                    v-if="isEdit && product?.mercadolibre_sync_status !== 'closed'"
                                    type="button"
                                    :disabled="closingFromMl"
                                    @click="closeInMercadoLibre"
                                    class="px-2.5 py-1 rounded border border-amber-300 bg-white hover:bg-amber-50 disabled:opacity-50 text-amber-900 font-bold text-[11px] transition-colors"
                                >
                                    {{ closingFromMl ? 'Finalizando...' : 'Finalizar en ML y archivar' }}
                                </button>
                                <button
                                    v-if="isEdit"
                                    type="button"
                                    :disabled="unlinkingFromMl"
                                    @click="unlinkFromMercadoLibre"
                                    class="px-2.5 py-1 rounded border border-rose-200 bg-white hover:bg-rose-50 disabled:opacity-50 text-rose-700 font-bold text-[11px] transition-colors"
                                >
                                    {{ unlinkingFromMl ? 'Desvinculando...' : 'Desvincular de ML' }}
                                </button>
                            </div>
                        </div>

                        <!-- Configuración de publicación nueva Web -> ML (cuando aún no tiene ID vinculado) -->
                        <div v-if="!hasPersistedMlId" class="space-y-3">
                            <div
                                v-if="isEdit && product?.mercadolibre_sync_status"
                                :class="{
                                    'bg-amber-50 border-amber-200 text-amber-900': product.mercadolibre_sync_status === 'pending' || product.mercadolibre_sync_status === 'partial',
                                    'bg-rose-50 border-rose-200 text-rose-800': product.mercadolibre_sync_status === 'error',
                                    'bg-emerald-50 border-emerald-200 text-emerald-800': product.mercadolibre_sync_status === 'synced',
                                    'bg-gray-50 border-gray-200 text-gray-700': product.mercadolibre_sync_status === 'unlinked',
                                }"
                                class="p-2.5 rounded-base border text-[11px] space-y-1"
                            >
                                <strong class="block uppercase">
                                    {{
                                        product.mercadolibre_sync_status === 'error'
                                            ? 'No sincronizado en Mercado Libre'
                                            : product.mercadolibre_sync_status === 'pending'
                                                ? 'Publicación pendiente en cola ML...'
                                                : product.mercadolibre_sync_status === 'partial'
                                                    ? 'Publicado parcial en ML'
                                                    : product.mercadolibre_sync_status === 'unlinked'
                                                        ? 'Desvinculado de ML (solo web)'
                                                        : 'Sincronizado en ML'
                                    }}
                                </strong>
                                <p v-if="product.mercadolibre_sync_error" class="leading-snug">
                                    {{ product.mercadolibre_sync_error }}
                                </p>
                            </div>

                            <label
                                v-if="form.status === 'draft'"
                                class="flex items-center gap-2 p-2.5 rounded-base border border-yellow-300 bg-yellow-50/70 cursor-pointer text-[11px] text-yellow-950"
                            >
                                <input
                                    v-model="form.publish_to_ml_paused"
                                    type="checkbox"
                                    class="rounded border-yellow-400 text-primary focus:ring-primary"
                                />
                                <span class="font-bold flex-1">
                                    Publicar en ML en estado pausado
                                </span>
                                <span class="relative group inline-flex items-center shrink-0" @click.prevent>
                                    <button
                                        type="button"
                                        tabindex="0"
                                        aria-label="Ayuda sobre publicar en ML pausado"
                                        class="w-4 h-4 rounded-full bg-yellow-200 text-yellow-900 text-[10px] font-black inline-flex items-center justify-center cursor-help"
                                    >
                                        ?
                                    </button>
                                    <span
                                        role="tooltip"
                                        class="pointer-events-none hidden group-hover:block group-focus-within:block absolute right-0 top-full mt-1.5 w-56 p-2.5 rounded-base bg-dark text-white text-[11px] font-normal leading-snug shadow-lg z-30"
                                    >
                                        Crea la publicación en Mercado Libre y la pausa de inmediato para que no quede visible al público mientras sigue en borrador.
                                    </span>
                                </span>
                            </label>

                            <div>
                                <label for="ml_listing_type" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Tipo de Publicación en ML
                                </label>
                                <select
                                    id="ml_listing_type"
                                    v-model="form.mercadolibre_listing_type"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-2 text-xs font-bold text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                >
                                    <option value="gold_special">Clásica (gold_special) — Menor comisión, sin MSI</option>
                                    <option value="gold_pro">Premium (gold_pro) — Máxima exposición, con MSI</option>
                                </select>
                                <InputError class="mt-1" :message="form.errors.mercadolibre_listing_type" />
                            </div>

                            <div class="space-y-2">
                                <label for="ml_category_query" class="block text-xs font-bold uppercase text-gray-700">
                                    Categoría Hoja de Mercado Libre
                                </label>
                                <div class="flex gap-1.5">
                                    <input
                                        id="ml_category_query"
                                        v-model="mlCategoryQuery"
                                        type="text"
                                        placeholder="Buscar por nombre (ej. Faro, Motor...)"
                                        class="flex-1 rounded-base border border-border bg-surface px-3 py-1.5 text-xs text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                    />
                                    <button
                                        type="button"
                                        :disabled="loadingMlCategories"
                                        @click="fetchMlCategories"
                                        class="px-3 py-1.5 rounded-base bg-dark hover:bg-black text-white text-xs font-bold disabled:opacity-50 shrink-0"
                                    >
                                        {{ loadingMlCategories ? '...' : 'Sugerir' }}
                                    </button>
                                </div>

                                <div v-if="mlCategoriesError" class="text-[11px] text-rose-700">
                                    {{ mlCategoriesError }}
                                </div>

                                <div v-if="mlCategorySuggestions.length > 0" class="max-h-44 overflow-y-auto border border-border rounded-base divide-y divide-gray-100 bg-surface">
                                    <button
                                        v-for="cat in mlCategorySuggestions"
                                        :key="cat.category_id"
                                        type="button"
                                        @click="selectMlCategory(cat)"
                                        :class="form.mercadolibre_category_id === cat.category_id ? 'bg-primary/10 text-dark' : 'hover:bg-white text-gray-700'"
                                        class="w-full text-left px-2.5 py-2 text-[11px] transition block"
                                    >
                                        <span class="font-extrabold block">
                                            {{ cat.category_name }}
                                            <span class="font-mono text-[10px] text-gray-500">({{ cat.category_id }})</span>
                                        </span>
                                        <span class="text-[10px] text-gray-500 block truncate">{{ cat.path }}</span>
                                    </button>
                                </div>

                                <div class="flex items-center gap-1.5">
                                    <input
                                        id="mercadolibre_category_id"
                                        v-model="form.mercadolibre_category_id"
                                        type="text"
                                        placeholder="Ej. MLM100676"
                                        @input="mlCategoryValidationError = ''; mlSubmitValidationSummary = ''"
                                        class="flex-1 rounded-base border border-border bg-surface px-3 py-1.5 text-xs font-mono uppercase text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                    />
                                    <button
                                        v-if="form.mercadolibre_category_id"
                                        type="button"
                                        :disabled="loadingMlAttributes"
                                        @click="fetchMlCategoryAttributes(form.mercadolibre_category_id)"
                                        class="px-2.5 py-1.5 rounded-base border border-border bg-white hover:bg-surface text-[11px] font-bold text-dark disabled:opacity-50"
                                    >
                                        {{ loadingMlAttributes ? '...' : 'Atributos' }}
                                    </button>
                                </div>
                                <p v-if="mlCategoryValidationError" class="text-[11px] font-semibold text-rose-700">
                                    {{ mlCategoryValidationError }}
                                </p>
                                <p v-if="selectedMlCategoryLabel" class="text-[11px] text-emerald-700 font-semibold">
                                    Seleccionada: {{ selectedMlCategoryLabel }}
                                </p>
                                <InputError class="mt-1" :message="form.errors.mercadolibre_category_id" />
                            </div>

                            <div v-if="mlAttributesError" class="text-[11px] text-rose-700">
                                {{ mlAttributesError }}
                            </div>

                            <div v-if="mlRequiredAttributes.length > 0" class="pt-2 border-t border-border space-y-2.5">
                                <p class="text-[11px] font-extrabold uppercase text-gray-700">
                                    Atributos obligatorios de la categoría ML
                                </p>
                                <div v-for="attr in mlRequiredAttributes" :key="attr.id">
                                    <label :for="`ml_attr_${attr.id}`" class="block text-[11px] font-bold text-gray-700 mb-0.5">
                                        {{ attr.name }} *
                                    </label>
                                    <input
                                        v-if="attr.linked_field === 'part_number'"
                                        :id="`ml_attr_${attr.id}`"
                                        v-model="form.part_number"
                                        type="text"
                                        :placeholder="attr.hint || 'Sincronizado con Número de Parte (P/N)'"
                                        @input="clearMlAttrError(attr.id)"
                                        class="w-full rounded-base border border-border bg-surface px-2.5 py-1.5 text-xs text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                    />
                                    <div
                                        v-else-if="isNumberUnitAttr(attr) && mlUnitParts[attr.id]"
                                        class="flex items-center gap-1.5"
                                    >
                                        <input
                                            :id="`ml_attr_${attr.id}`"
                                            v-model="mlUnitParts[attr.id].number"
                                            type="number"
                                            step="any"
                                            min="0"
                                            :placeholder="attr.hint || 'Ej. 18'"
                                            @input="syncNumberUnitToForm(attr.id)"
                                            class="flex-1 min-w-0 rounded-base border border-border bg-surface px-2.5 py-1.5 text-xs text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                        />
                                        <select
                                            :aria-label="`Unidad de ${attr.name}`"
                                            v-model="mlUnitParts[attr.id].unit"
                                            @change="syncNumberUnitToForm(attr.id)"
                                            class="w-32 shrink-0 rounded-base border border-border bg-surface px-2 py-1.5 text-xs text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                        >
                                            <option
                                                v-for="u in getAttrUnits(attr)"
                                                :key="u.id || u.name"
                                                :value="u.name"
                                            >
                                                {{ formatUnitLabel(u.name) }}
                                            </option>
                                        </select>
                                    </div>
                                    <select
                                        v-else-if="attr.values && attr.values.length > 0"
                                        :id="`ml_attr_${attr.id}`"
                                        v-model="form.mercadolibre_publish_attributes[attr.id]"
                                        @change="clearMlAttrError(attr.id)"
                                        class="w-full rounded-base border border-border bg-surface px-2.5 py-1.5 text-xs text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                    >
                                        <option value="">Selecciona {{ attr.name }}...</option>
                                        <option v-for="val in attr.values" :key="val.id || val.name" :value="val.name">
                                            {{ val.name }}
                                        </option>
                                    </select>
                                    <input
                                        v-else
                                        :id="`ml_attr_${attr.id}`"
                                        v-model="form.mercadolibre_publish_attributes[attr.id]"
                                        type="text"
                                        :placeholder="attr.hint || `Ingresa ${attr.name}`"
                                        @input="clearMlAttrError(attr.id)"
                                        class="w-full rounded-base border border-border bg-surface px-2.5 py-1.5 text-xs text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                    />
                                    <p
                                        v-if="mlClientValidationErrors[attr.id]"
                                        class="mt-1 text-[11px] font-semibold text-rose-700"
                                    >
                                        {{ mlClientValidationErrors[attr.id] }}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <details v-if="!hasPersistedMlId" class="pt-2 border-t border-border space-y-3">
                            <summary class="cursor-pointer text-[11px] font-bold uppercase text-gray-600 hover:text-dark">
                                ¿Ya existe en ML? Vincular ID manual
                            </summary>

                            <div class="pt-2 space-y-3">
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
                            </div>
                        </details>

                        <!-- Bitácora histórica colapsable de eventos ML (últimos 10) -->
                        <details v-if="isEdit" class="pt-2 border-t border-border group">
                            <summary class="cursor-pointer list-none flex items-center justify-between text-[11px] font-bold uppercase text-gray-600 hover:text-dark select-none">
                                <span>Bitácora de sincronización ML ({{ mlSyncEvents.length }})</span>
                                <span class="text-[10px] font-semibold text-gray-400 group-open:hidden">Mostrar ▾</span>
                                <span class="text-[10px] font-semibold text-gray-400 hidden group-open:inline">Ocultar ▴</span>
                            </summary>

                            <div class="pt-2.5 space-y-2 max-h-60 overflow-y-auto pr-1">
                                <p v-if="mlSyncEvents.length === 0" class="text-[11px] text-gray-500 italic">
                                    Sin eventos de sincronización registrados aún para este artículo.
                                </p>
                                <div
                                    v-for="ev in mlSyncEvents"
                                    :key="ev.id"
                                    class="p-2 rounded-base border border-border bg-surface/60 text-[11px] space-y-1"
                                >
                                    <div class="flex flex-wrap items-center justify-between gap-1">
                                        <div class="flex flex-wrap items-center gap-1">
                                            <span
                                                :class="ev.direction === 'web_to_ml'
                                                    ? 'bg-blue-100 text-blue-800'
                                                    : 'bg-yellow-100 text-yellow-900'"
                                                class="px-1.5 py-0.5 rounded font-bold text-[10px]"
                                            >
                                                {{ ev.direction_label }}
                                            </span>
                                            <span
                                                :class="{
                                                    'bg-rose-100 text-rose-800': ev.event === 'error',
                                                    'bg-gray-200 text-gray-800': ev.event === 'closed' || ev.event === 'unlinked',
                                                    'bg-amber-100 text-amber-900': ev.event === 'paused',
                                                    'bg-emerald-100 text-emerald-800': !['error', 'closed', 'unlinked', 'paused'].includes(ev.event),
                                                }"
                                                class="px-1.5 py-0.5 rounded font-bold text-[10px]"
                                            >
                                                {{ ev.event_label }}
                                            </span>
                                            <span class="text-[10px] text-gray-500 font-medium">
                                                · {{ ev.trigger_label }}
                                            </span>
                                        </div>
                                        <span class="text-[10px] font-mono text-gray-500">
                                            {{ ev.created_at }}
                                        </span>
                                    </div>
                                    <p class="text-gray-700 leading-snug break-words">
                                        {{ ev.summary }}
                                    </p>
                                </div>
                            </div>
                        </details>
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
                                    step="0.001"
                                    min="0"
                                    placeholder="Ej. 45.0"
                                    class="w-full rounded-base border border-border bg-surface px-3 py-1.5 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                                />
                            </div>
                            <div>
                                <label for="length_cm" class="block text-xs font-bold uppercase text-gray-700 mb-1">
                                    Largo / Prof. (cm)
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
                        <div
                            v-if="mlSubmitValidationSummary"
                            class="p-3 rounded-base border border-rose-200 bg-rose-50 text-xs font-semibold text-rose-800"
                        >
                            {{ mlSubmitValidationSummary }}
                        </div>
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
