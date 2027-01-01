<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import MercadoLibreBatchSyncModal from '@/Components/Admin/MercadoLibreBatchSyncModal.vue';
import { confirmDialog } from '@/composables/useConfirm';

const props = defineProps({
    settings: {
        type: Object,
        required: true,
    },
    structured: {
        type: Object,
        default: () => ({}),
    },
    brandLogo: {
        type: Object,
        default: () => ({ is_custom: false, filename: 'logo.jpg', url: '/imagenes/brand/logo.jpg' }),
    },
    warrantyPdf: {
        type: Object,
        default: () => ({ exists: false, filename: null, url: null }),
    },
    privacyPdf: {
        type: Object,
        default: () => ({ exists: false, filename: null, url: null }),
    },
    pricingStats: {
        type: Object,
        default: () => ({ ml_synced_count: 0, discount_percentage: 10 }),
    },
    mercadolibreStatus: {
        type: Object,
        default: () => ({
            has_credentials: false,
            connected: false,
            user_id: null,
        }),
    },
    mercadolibreSyncState: {
        type: Object,
        default: () => ({
            auto_sync_enabled: true,
            worker_active: false,
            last_heartbeat_at: null,
            running_job: false,
            last_report_at: null,
            last_processed_count: 0,
        }),
    },
    mercadopagoStatus: {
        type: Object,
        default: () => ({
            has_credentials: false,
            has_env_token: false,
            connected: false,
            user_id: null,
            expires_at_formatted: null,
            is_expired: false,
            sandbox: true,
            redirect_uri: '',
            webhook_url: '',
        }),
    },
    whatsappStatus: {
        type: Object,
        default: () => ({
            mode: 'simulated',
            is_simulated: true,
            has_credentials: false,
            has_app_secret: false,
            has_verify_token: false,
            graph_version: 'v21.0',
            webhook_url: '',
            within_business_hours: true,
        }),
    },
    paquetexpressStatus: {
        type: Object,
        default: () => ({
            mode: 'simulated',
            env: 'qa',
            is_simulated: true,
            base_url: 'https://qaglp.paquetexpress.com.mx',
            origin_zip: '47656',
            origin_colony: 'LOS ADOBES',
            default_sat_key: '01010101',
            default_packaging: 'PACKETS',
            packaging_options: { PACKETS: 'Caja (PACKETS)' },
            insurance_enabled: false,
            auto_mark_delivered: false,
            has_quoter_credentials: false,
            has_rad_credentials: false,
            has_dedicated_tracking_token: false,
            has_tracking_credentials: false,
        }),
    },
});

const activeTab = ref('general');

const form = useForm({
    settings: { ...props.settings },
});

const submit = () => {
    form.put(route('admin.settings.update'), {
        preserveScroll: true,
    });
};

const legalDocs = [
    {
        key: 'warranty',
        title: 'Política de Garantía en PDF',
        description: 'Documento oficial mostrado como métrica general en /garantia.',
        inputName: 'warranty_pdf',
        uploadRoute: 'admin.settings.warranty-pdf.upload',
        destroyRoute: 'admin.settings.warranty-pdf.destroy',
        confirmDelete: '¿Eliminar el PDF de la Política de Garantía?',
        form: useForm({ warranty_pdf: null }),
    },
    {
        key: 'privacy',
        title: 'Aviso de Privacidad en PDF',
        description: 'Documento oficial mostrado embebido en /aviso-de-privacidad.',
        inputName: 'privacy_pdf',
        uploadRoute: 'admin.settings.privacy-pdf.upload',
        destroyRoute: 'admin.settings.privacy-pdf.destroy',
        confirmDelete: '¿Eliminar el PDF del Aviso de Privacidad? El sitio público volverá a mostrar solo el texto legal.',
        form: useForm({ privacy_pdf: null }),
    },
];

const pdfInputRefs = ref({});
const logoInputRef = ref(null);
const logoForm = useForm({ logo: null });

const onLogoSelected = (event) => {
    logoForm.logo = event.target.files[0] || null;
};

const uploadLogo = () => {
    logoForm.post(route('admin.settings.logo.upload'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            logoForm.reset();
            if (logoInputRef.value) {
                logoInputRef.value.value = '';
            }
        },
    });
};

const deleteLogo = async () => {
    const ok = await confirmDialog({
        title: 'Restablecer logotipo',
        message: '¿Restablecer el logotipo predeterminado del sitio público?',
        confirmText: 'Sí, restablecer',
        variant: 'warning',
    });

    if (ok) {
        router.delete(route('admin.settings.logo.destroy'), {
            preserveScroll: true,
        });
    }
};

const getPdfMeta = (key) => (key === 'warranty' ? props.warrantyPdf : props.privacyPdf);

const onLegalPdfSelected = (doc, event) => {
    doc.form[doc.inputName] = event.target.files[0] || null;
};

const uploadLegalPdf = (doc) => {
    doc.form.post(route(doc.uploadRoute), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            doc.form.reset();
            const el = pdfInputRefs.value[doc.key];
            if (el) {
                el.value = '';
            }
        },
    });
};

const deleteLegalPdf = async (doc) => {
    const ok = await confirmDialog({
        title: 'Eliminar documento PDF',
        message: doc.confirmDelete,
        confirmText: 'Sí, eliminar PDF',
        variant: 'danger',
    });

    if (ok) {
        router.delete(route(doc.destroyRoute), {
            preserveScroll: true,
        });
    }
};

const disconnectMercadoLibre = async () => {
    const ok = await confirmDialog({
        title: 'Desvincular Mercado Libre',
        message: '¿Desvincular la cuenta de Mercado Libre? Dejará de sincronizar hasta volver a autorizar.',
        confirmText: 'Sí, desvincular',
        variant: 'danger',
    });

    if (ok) {
        router.delete(route('admin.mercadolibre.disconnect'), {
            preserveScroll: true,
        });
    }
};

const disconnectMercadoPago = async () => {
    const ok = await confirmDialog({
        title: 'Desvincular Mercado Pago',
        message: '¿Desvincular la cuenta de Mercado Pago? Los cobros en línea volverán al modo respaldo o simulación.',
        confirmText: 'Sí, desvincular',
        variant: 'danger',
    });

    if (ok) {
        router.delete(route('admin.mercadopago.disconnect'), {
            preserveScroll: true,
        });
    }
};

const recalculateForm = useForm({
    discount_percentage: props.settings?.ml_web_discount_percentage ?? props.pricingStats?.discount_percentage ?? 10,
});

const recalculateWebPrices = async () => {
    const pct = Number(form.settings.ml_web_discount_percentage ?? recalculateForm.discount_percentage ?? 10);
    const ok = await confirmDialog({
        title: 'Recalcular precios web sin IVA',
        message: `¿Recalcular los precios web sin IVA de todos los artículos sincronizados usando ${pct}% de descuento vs. Mercado Libre?`,
        confirmText: 'Sí, recalcular',
        variant: 'primary',
    });

    if (!ok) {
        return;
    }

    recalculateForm.discount_percentage = pct;
    recalculateForm.post(route('admin.settings.recalculate-web-prices'), {
        preserveScroll: true,
    });
};

const previewWebPrice = () => {
    const pct = Math.max(0, Math.min(90, Number(form.settings.ml_web_discount_percentage ?? 10) || 0));
    const web = (1000 / 1.16) * (1 - pct / 100);
    return web.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};

const showBackupSyncModal = ref(false);
const autoSyncActiveForAccount = computed(() => {
    return Boolean(props.mercadolibreStatus?.connected && props.mercadolibreSyncState?.auto_sync_enabled);
});

const previewMlPrice = () => {
    const comm = Math.max(0, Math.min(90, Number(form.settings.ml_commission_percentage ?? 10) || 0));
    const divisor = Math.max(0.1, 1 - comm / 100);
    const ml = (900 * 1.16) / divisor;
    return ml.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
};

const whatsappDayOptions = [
    { id: 1, label: 'Lun' },
    { id: 2, label: 'Mar' },
    { id: 3, label: 'Mié' },
    { id: 4, label: 'Jue' },
    { id: 5, label: 'Vie' },
    { id: 6, label: 'Sáb' },
    { id: 7, label: 'Dom' },
];

const selectedWhatsappDays = computed(() => {
    const raw = String(form.settings.whatsapp_business_days || '1,2,3,4,5,6');
    return raw
        .split(',')
        .map((v) => Number(v.trim()))
        .filter((n) => n >= 1 && n <= 7);
});

const toggleWhatsappDay = (dayId) => {
    const set = new Set(selectedWhatsappDays.value);
    if (set.has(dayId)) {
        set.delete(dayId);
    } else {
        set.add(dayId);
    }
    form.settings.whatsapp_business_days = Array.from(set).sort((a, b) => a - b).join(',');
};

const whatsappWebhookCopied = ref(false);
const copyWhatsappWebhook = async () => {
    if (!props.whatsappStatus?.webhook_url) return;
    try {
        await navigator.clipboard.writeText(props.whatsappStatus.webhook_url);
        whatsappWebhookCopied.value = true;
        setTimeout(() => {
            whatsappWebhookCopied.value = false;
        }, 2000);
    } catch {
        whatsappWebhookCopied.value = false;
    }
};

const waTestLoading = ref(false);
const waTestResult = ref(null);
const waTestError = ref('');

const runWhatsAppConnectionTest = async () => {
    waTestLoading.value = true;
    waTestResult.value = null;
    waTestError.value = '';

    try {
        const phoneId = String(form.settings.whatsapp_phone_number_id || '').trim();
        const { data } = await window.axios.post(
            route('admin.settings.whatsapp.test-connection'),
            phoneId !== '' ? { phone_number_id: phoneId } : {}
        );
        if (data?.ok) {
            waTestResult.value = data;
        } else {
            waTestError.value = data?.message || 'No se pudo validar la conexión con Meta Cloud API.';
        }
    } catch (error) {
        const resData = error?.response?.data;
        if (resData?.errors) {
            const firstErr = Object.values(resData.errors)[0];
            waTestError.value = Array.isArray(firstErr) ? firstErr[0] : String(firstErr);
        } else {
            waTestError.value = resData?.message || 'Error al probar la conexión con Meta Cloud API.';
        }
    } finally {
        waTestLoading.value = false;
    }
};

const pqxTestForm = ref({
    postal_code: '44100',
    colony_name: 'CENTRO',
    delivery_variant: 'domicilio',
    weight_kg: 10,
    length_cm: 40,
    width_cm: 30,
    height_cm: 25,
    declared_value: 2500,
    insurance_enabled: false,
    env: props.paquetexpressStatus?.env || 'qa',
});
const pqxTestLoading = ref(false);
const pqxTestResult = ref(null);
const pqxTestError = ref('');

const runPaquetexpressTestQuote = async () => {
    pqxTestLoading.value = true;
    pqxTestResult.value = null;
    pqxTestError.value = '';

    try {
        const { data } = await window.axios.post(
            route('admin.settings.paquetexpress.test-quote'),
            {
                ...pqxTestForm.value,
                insurance_enabled: Boolean(pqxTestForm.value.insurance_enabled),
            }
        );

        if (data?.ok) {
            pqxTestResult.value = data.quote;
        } else {
            pqxTestError.value = data?.message || 'No fue posible obtener cotización de Paquetexpress.';
        }
    } catch (error) {
        const resData = error?.response?.data;
        if (resData?.errors) {
            const firstErr = Object.values(resData.errors)[0];
            pqxTestError.value = Array.isArray(firstErr) ? firstErr[0] : String(firstErr);
        } else {
            pqxTestError.value = resData?.message || 'Error al consultar el endpoint de cotización de Paquetexpress.';
        }
    } finally {
        pqxTestLoading.value = false;
    }
};

const formatMxn = (value) => {
    const num = Number(value || 0);
    return '$' + num.toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' MXN';
};

const pqxRadLoading = ref(false);
const pqxRadResult = ref(null);
const pqxRadError = ref('');

const runPaquetexpressRadTest = async () => {
    pqxRadLoading.value = true;
    pqxRadResult.value = null;
    pqxRadError.value = '';

    try {
        const { data } = await window.axios.post(
            route('admin.settings.paquetexpress.test-rad-login'),
            { env: form.settings.paquetexpress_env || 'qa' }
        );
        if (data?.ok) {
            pqxRadResult.value = data;
        } else {
            pqxRadError.value = data?.message || 'No se pudo autenticar en RAD.';
        }
    } catch (error) {
        pqxRadError.value = error?.response?.data?.message || 'Error al probar la autenticación RAD de Paquetexpress.';
    } finally {
        pqxRadLoading.value = false;
    }
};
</script>

<template>
    <AdminLayout>
        <Head title="Ajustes de Empresa — JC Autopartes" />

        <div class="space-y-6 min-w-0 max-w-full">
            <!-- Encabezado -->
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-black text-dark tracking-tight">
                        Ajustes e Información de Empresa
                    </h1>
                    <p class="text-sm text-gray-600 mt-1">
                        Controla los datos oficiales, teléfonos, WhatsApps, horarios y textos corporativos visibles en el sitio público.
                    </p>
                </div>

                <div class="flex items-center gap-3">
                    <button
                        type="button"
                        @click="submit"
                        :disabled="form.processing"
                        class="px-5 py-2.5 bg-primary hover:bg-primary-dark text-dark font-bold text-sm rounded-base shadow-sm transition disabled:opacity-50 flex items-center gap-2"
                    >
                        <svg v-if="form.processing" class="animate-spin h-4 w-4 text-dark" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                        </svg>
                        <span>{{ form.processing ? 'Guardando...' : 'Guardar Cambios' }}</span>
                    </button>
                </div>
            </div>

            <!-- Notificación de éxito -->
            <div
                v-if="form.recentlySuccessful"
                class="p-4 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-base text-sm font-medium flex items-center gap-2"
            >
                <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                </svg>
                <span>¡Los cambios se guardaron con éxito en la base de datos!</span>
            </div>

            <!-- Pestañas de navegación -->
            <div class="border-b border-gray-200 flex flex-wrap gap-1.5 sm:gap-2 pb-3 sm:pb-0">
                <button
                    type="button"
                    @click="activeTab = 'general'"
                    :class="activeTab === 'general'
                        ? 'bg-primary/15 sm:bg-transparent border-primary text-dark font-extrabold'
                        : 'bg-white sm:bg-transparent border-border sm:border-transparent text-gray-600 hover:text-dark hover:border-gray-300 font-medium'"
                    class="py-2 px-3 sm:py-3 sm:px-4 text-xs sm:text-sm rounded-base sm:rounded-none border sm:border-0 sm:border-b-2 transition whitespace-nowrap cursor-pointer"
                >
                    Identidad y Garantía
                </button>
                <button
                    type="button"
                    @click="activeTab = 'contact'"
                    :class="activeTab === 'contact'
                        ? 'bg-primary/15 sm:bg-transparent border-primary text-dark font-extrabold'
                        : 'bg-white sm:bg-transparent border-border sm:border-transparent text-gray-600 hover:text-dark hover:border-gray-300 font-medium'"
                    class="py-2 px-3 sm:py-3 sm:px-4 text-xs sm:text-sm rounded-base sm:rounded-none border sm:border-0 sm:border-b-2 transition whitespace-nowrap cursor-pointer"
                >
                    Contacto y Horarios
                </button>
                <button
                    type="button"
                    @click="activeTab = 'social'"
                    :class="activeTab === 'social'
                        ? 'bg-primary/15 sm:bg-transparent border-primary text-dark font-extrabold'
                        : 'bg-white sm:bg-transparent border-border sm:border-transparent text-gray-600 hover:text-dark hover:border-gray-300 font-medium'"
                    class="py-2 px-3 sm:py-3 sm:px-4 text-xs sm:text-sm rounded-base sm:rounded-none border sm:border-0 sm:border-b-2 transition whitespace-nowrap cursor-pointer"
                >
                    Redes y Mercado Libre
                </button>
                <button
                    type="button"
                    @click="activeTab = 'payments'"
                    :class="activeTab === 'payments'
                        ? 'bg-primary/15 sm:bg-transparent border-primary text-dark font-extrabold'
                        : 'bg-white sm:bg-transparent border-border sm:border-transparent text-gray-600 hover:text-dark hover:border-gray-300 font-medium'"
                    class="py-2 px-3 sm:py-3 sm:px-4 text-xs sm:text-sm rounded-base sm:rounded-none border sm:border-0 sm:border-b-2 transition whitespace-nowrap cursor-pointer"
                >
                    Mercado Pago y MSI
                </button>
                <button
                    type="button"
                    @click="activeTab = 'shipping'"
                    :class="activeTab === 'shipping'
                        ? 'bg-primary/15 sm:bg-transparent border-primary text-dark font-extrabold'
                        : 'bg-white sm:bg-transparent border-border sm:border-transparent text-gray-600 hover:text-dark hover:border-gray-300 font-medium'"
                    class="py-2 px-3 sm:py-3 sm:px-4 text-xs sm:text-sm rounded-base sm:rounded-none border sm:border-0 sm:border-b-2 transition whitespace-nowrap cursor-pointer"
                >
                    Envíos y Paquetexpress
                </button>
                <button
                    type="button"
                    @click="activeTab = 'whatsapp'"
                    :class="activeTab === 'whatsapp'
                        ? 'bg-primary/15 sm:bg-transparent border-primary text-dark font-extrabold'
                        : 'bg-white sm:bg-transparent border-border sm:border-transparent text-gray-600 hover:text-dark hover:border-gray-300 font-medium'"
                    class="py-2 px-3 sm:py-3 sm:px-4 text-xs sm:text-sm rounded-base sm:rounded-none border sm:border-0 sm:border-b-2 transition whitespace-nowrap cursor-pointer"
                >
                    WhatsApp y CRM
                </button>
                <button
                    type="button"
                    @click="activeTab = 'philosophy'"
                    :class="activeTab === 'philosophy'
                        ? 'bg-primary/15 sm:bg-transparent border-primary text-dark font-extrabold'
                        : 'bg-white sm:bg-transparent border-border sm:border-transparent text-gray-600 hover:text-dark hover:border-gray-300 font-medium'"
                    class="py-2 px-3 sm:py-3 sm:px-4 text-xs sm:text-sm rounded-base sm:rounded-none border sm:border-0 sm:border-b-2 transition whitespace-nowrap cursor-pointer"
                >
                    Filosofía 2026
                </button>
            </div>

            <form @submit.prevent="submit" class="space-y-6">
                <!-- TAB 1: IDENTIDAD -->
                <div v-show="activeTab === 'general'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-5">
                    <h2 class="text-base font-bold text-dark border-b pb-2">Información de Marca</h2>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Nombre Comercial</label>
                            <input
                                v-model="form.settings.company_name"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Subtítulo / Distintivo</label>
                            <input
                                v-model="form.settings.company_badge"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div class="md:col-span-2">
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Slogan Institucional</label>
                            <input
                                v-model="form.settings.company_slogan"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div class="md:col-span-2">
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Cintillo Global de Garantía (Pie de página)</label>
                            <textarea
                                v-model="form.settings.guarantee_banner_text"
                                rows="2"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            ></textarea>
                            <p class="text-xs text-gray-500 mt-1">Este texto aparece destacado al final de cada página antes del footer.</p>
                        </div>
                    </div>
                </div>

                <!-- TAB 2: CONTACTO Y HORARIOS -->
                <div v-show="activeTab === 'contact'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-5">
                    <h2 class="text-base font-bold text-dark border-b pb-2">Matriz, Teléfonos y Ubicación</h2>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Sucursal / Nombre del local</label>
                            <input
                                v-model="form.settings.contact_branch"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Teléfono Fijo de Oficina</label>
                            <input
                                v-model="form.settings.contact_phone_office"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Calle y Número</label>
                            <input
                                v-model="form.settings.contact_address"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Colonia y C.P.</label>
                            <div class="grid grid-cols-2 gap-2">
                                <input
                                    v-model="form.settings.contact_colony"
                                    type="text"
                                    placeholder="Colonia"
                                    class="rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                                />
                                <input
                                    v-model="form.settings.contact_zip"
                                    type="text"
                                    placeholder="C.P."
                                    class="rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                                />
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Ciudad y Estado</label>
                            <input
                                v-model="form.settings.contact_city"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Correo Electrónico Oficial</label>
                            <input
                                v-model="form.settings.contact_email"
                                type="email"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">WhatsApp Ventas Línea 1</label>
                            <input
                                v-model="form.settings.contact_whatsapp_1"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Enlace Directo WhatsApp Línea 1</label>
                            <input
                                v-model="form.settings.contact_whatsapp_1_url"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">WhatsApp Ventas Línea 2</label>
                            <input
                                v-model="form.settings.contact_whatsapp_2"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Enlace Directo WhatsApp Línea 2</label>
                            <input
                                v-model="form.settings.contact_whatsapp_2_url"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Horario Lun-Vie</label>
                            <input
                                v-model="form.settings.schedule_weekday"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Horario Sábados</label>
                            <input
                                v-model="form.settings.schedule_saturday"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div class="md:col-span-2">
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Enlace Compartir Google Maps</label>
                            <input
                                v-model="form.settings.contact_maps_url"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div class="md:col-span-2">
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">URL Embebida (iframe) de Google Maps</label>
                            <input
                                v-model="form.settings.contact_maps_embed"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>
                    </div>
                </div>

                <!-- TAB 3: REDES Y MERCADO LIBRE -->
                <div v-show="activeTab === 'social'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-5">
                    <h2 class="text-base font-bold text-dark border-b pb-2">Canales Externos y Tiendas</h2>

                    <div class="space-y-4">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Tienda Oficial Mercado Libre</label>
                            <input
                                v-model="form.settings.social_mercadolibre"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Enlace a Facebook</label>
                            <input
                                v-model="form.settings.social_facebook"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Enlace a Instagram</label>
                            <input
                                v-model="form.settings.social_instagram"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                        </div>
                    </div>
                </div>

                <!-- TAB 4: MERCADO PAGO Y MSI -->
                <div v-show="activeTab === 'payments'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-5">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-3">
                        <div>
                            <h2 class="text-base font-bold text-dark">Meses Sin Intereses (MSI) en Tienda Web</h2>
                            <p class="text-xs text-gray-500">
                                Controla si los compradores pueden pagar a Meses Sin Intereses con tarjetas participantes en Mercado Pago Checkout Pro (el costo financiero lo absorbe la tienda según tu plan MP).
                            </p>
                        </div>
                        <span
                            :class="form.settings.mp_msi_enabled === '1' || form.settings.mp_msi_enabled === true ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-700'"
                            class="px-2.5 py-1 rounded-full text-xs font-bold self-start sm:self-auto"
                        >
                            {{ form.settings.mp_msi_enabled === '1' || form.settings.mp_msi_enabled === true ? `Activo (${form.settings.mp_msi_max_installments || 6} MSI máx.)` : 'Desactivado (1 pago)' }}
                        </span>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5 items-center">
                        <label class="flex items-start gap-3 p-4 rounded-base border border-border bg-surface cursor-pointer">
                            <input
                                type="checkbox"
                                :checked="form.settings.mp_msi_enabled === '1' || form.settings.mp_msi_enabled === true"
                                @change="form.settings.mp_msi_enabled = $event.target.checked ? '1' : '0'"
                                class="mt-0.5 rounded border-gray-300 text-primary focus:ring-primary"
                            />
                            <div class="text-xs space-y-0.5">
                                <span class="block font-extrabold text-dark">Habilitar Meses Sin Intereses (MSI)</span>
                                <span class="block text-gray-600">
                                    Al desactivar, Checkout Pro limitará las tarjetas a pago de contado (1 exhibición).
                                </span>
                            </div>
                        </label>

                        <div>
                            <label for="mp-msi-max" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                Plazo Máximo Permitido
                            </label>
                            <select
                                id="mp-msi-max"
                                v-model="form.settings.mp_msi_max_installments"
                                :disabled="!(form.settings.mp_msi_enabled === '1' || form.settings.mp_msi_enabled === true)"
                                class="w-full rounded-base border-gray-300 text-sm font-bold focus:border-primary focus:ring-primary disabled:opacity-50"
                            >
                                <option value="3">Hasta 3 Meses Sin Intereses</option>
                                <option value="6">Hasta 6 Meses Sin Intereses</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- TAB 5: FILOSOFÍA 2026 -->
                <div v-show="activeTab === 'philosophy'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-5">
                    <h2 class="text-base font-bold text-dark border-b pb-2">Filosofía Corporativa</h2>

                    <div class="space-y-4">
                        <div>
                            <label for="company-youtube-url" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                Video Institucional de YouTube (Portada)
                            </label>
                            <input
                                id="company-youtube-url"
                                v-model="form.settings.company_youtube_url"
                                type="url"
                                placeholder="https://www.youtube.com/watch?v=... o https://youtu.be/..."
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            />
                            <p v-if="form.errors['settings.company_youtube_url']" class="text-xs text-rose-600 mt-1 font-semibold">
                                {{ form.errors['settings.company_youtube_url'] }}
                            </p>
                            <p class="text-[11px] text-gray-500 mt-1">
                                Opcional. Se muestra entre «Identidad y Respaldo» y «Nuestra Filosofía Empresarial». Déjalo vacío para ocultarlo.
                            </p>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Nuestra Misión</label>
                            <textarea
                                v-model="form.settings.company_mission"
                                rows="3"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            ></textarea>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Nuestra Visión</label>
                            <textarea
                                v-model="form.settings.company_vision"
                                rows="3"
                                class="w-full rounded-base border-gray-300 text-sm focus:border-primary focus:ring-primary"
                            ></textarea>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Valores Institucionales (JSON)</label>
                            <textarea
                                v-model="form.settings.company_values"
                                rows="6"
                                class="font-mono text-xs w-full rounded-base border-gray-300 focus:border-primary focus:ring-primary"
                            ></textarea>
                        </div>
                    </div>
                </div>

                <!-- Botón inferior para guardar -->
                <div class="flex justify-end pt-4">
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="px-6 py-3 bg-primary hover:bg-primary-dark text-dark font-black text-sm rounded-base shadow-sm transition disabled:opacity-50"
                    >
                        {{ form.processing ? 'Guardando...' : 'Guardar Todos los Cambios' }}
                    </button>
                </div>
            </form>

            <!-- LOGOTIPO OFICIAL DE LA BARRA SUPERIOR -->
            <div v-show="activeTab === 'general'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-3">
                    <div>
                        <h2 class="text-base font-bold text-dark">Logotipo Oficial (Barra Superior)</h2>
                        <p class="text-xs text-gray-500">
                            Se muestra en el encabezado oscuro del sitio público. Se recomienda imagen con fondo oscuro o transparente (JPG, PNG, WEBP o SVG).
                        </p>
                    </div>
                    <span
                        :class="brandLogo.is_custom ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-700'"
                        class="px-2.5 py-1 rounded-full text-xs font-bold self-start sm:self-auto"
                    >
                        {{ brandLogo.is_custom ? 'Logotipo Personalizado' : 'Predeterminado' }}
                    </span>
                </div>

                <div
                    v-if="logoForm.recentlySuccessful"
                    class="p-3 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-base text-xs font-semibold"
                >
                    El logotipo oficial se actualizó correctamente.
                </div>

                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-4 bg-dark rounded-base border border-gray-800">
                    <div class="flex items-center gap-4">
                        <img
                            :src="brandLogo.url"
                            alt="Vista previa logotipo JC Autopartes"
                            class="h-20 w-auto object-contain rounded-base bg-dark"
                        />
                        <div class="text-xs text-gray-300 space-y-0.5">
                            <span class="block font-bold text-white">Vista previa sobre barra superior oscura</span>
                            <span class="font-mono text-gray-400">{{ brandLogo.filename }}</span>
                        </div>
                    </div>

                    <button
                        v-if="brandLogo.is_custom"
                        type="button"
                        @click="deleteLogo"
                        class="px-3.5 py-2 rounded-base border border-rose-300/30 bg-rose-500/20 hover:bg-rose-500/30 text-xs font-bold text-rose-100 transition self-start sm:self-center"
                    >
                        Restablecer Predeterminado
                    </button>
                </div>

                <form @submit.prevent="uploadLogo" class="flex flex-col sm:flex-row sm:items-end gap-3 pt-1">
                    <div class="flex-1">
                        <label for="company-logo-input" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Subir nuevo logotipo (máx. 4 MB)
                        </label>
                        <input
                            id="company-logo-input"
                            ref="logoInputRef"
                            type="file"
                            accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
                            @change="onLogoSelected"
                            class="block w-full text-xs text-gray-700 file:mr-3 file:py-2 file:px-4 file:rounded-base file:border-0 file:text-xs file:font-bold file:bg-gray-100 file:text-dark hover:file:bg-gray-200 border border-gray-300 rounded-base bg-white"
                            required
                        />
                        <p v-if="logoForm.errors.logo" class="text-xs text-red-600 font-semibold mt-1">
                            {{ logoForm.errors.logo }}
                        </p>
                    </div>

                    <button
                        type="submit"
                        :disabled="logoForm.processing || !logoForm.logo"
                        class="px-5 py-2.5 bg-dark hover:bg-gray-800 text-white font-bold text-xs uppercase tracking-wider rounded-base transition disabled:opacity-50 shrink-0"
                    >
                        {{ logoForm.processing ? 'Subiendo...' : 'Subir Logotipo' }}
                    </button>
                </form>
            </div>

            <!-- DOCUMENTOS LEGALES EN PDF (GARANTÍA Y PRIVACIDAD) -->
            <div v-show="activeTab === 'general'" class="space-y-4">
                <div
                    v-for="doc in legalDocs"
                    :key="doc.key"
                    class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-4"
                >
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-3">
                        <div>
                            <h2 class="text-base font-bold text-dark">{{ doc.title }}</h2>
                            <p class="text-xs text-gray-500">
                                {{ doc.description }} Formato <code class="font-mono">.pdf</code> (máximo 10 MB).
                            </p>
                        </div>
                        <span
                            :class="getPdfMeta(doc.key).exists ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-600'"
                            class="px-2.5 py-1 rounded-full text-xs font-bold self-start sm:self-auto"
                        >
                            {{ getPdfMeta(doc.key).exists ? 'PDF Publicado' : 'Sin PDF cargado' }}
                        </span>
                    </div>

                    <div
                        v-if="doc.form.recentlySuccessful"
                        class="p-3 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-base text-xs font-semibold"
                    >
                        El archivo PDF se actualizó y publicó correctamente.
                    </div>

                    <div
                        v-if="getPdfMeta(doc.key).exists"
                        class="p-4 bg-gray-50 border border-gray-200 rounded-base flex flex-col sm:flex-row sm:items-center justify-between gap-3"
                    >
                        <div class="text-xs space-y-0.5">
                            <span class="block font-bold text-dark">Archivo activo en el sitio público:</span>
                            <span class="font-mono text-gray-600">{{ getPdfMeta(doc.key).filename }}</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <a
                                :href="getPdfMeta(doc.key).url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="px-3.5 py-2 rounded-base border border-gray-300 bg-white hover:bg-gray-100 text-xs font-bold text-dark transition"
                            >
                                Ver PDF &rarr;
                            </a>
                            <button
                                type="button"
                                @click="deleteLegalPdf(doc)"
                                class="px-3.5 py-2 rounded-base border border-rose-200 bg-rose-50 hover:bg-rose-100 text-xs font-bold text-rose-700 transition"
                            >
                                Eliminar PDF
                            </button>
                        </div>
                    </div>

                    <form @submit.prevent="uploadLegalPdf(doc)" class="flex flex-col sm:flex-row sm:items-end gap-3 pt-1">
                        <div class="flex-1">
                            <label :for="`legal-pdf-${doc.key}`" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                {{ getPdfMeta(doc.key).exists ? 'Reemplazar archivo PDF' : 'Seleccionar archivo PDF' }}
                            </label>
                            <input
                                :id="`legal-pdf-${doc.key}`"
                                :ref="(el) => { if (el) pdfInputRefs[doc.key] = el }"
                                type="file"
                                accept="application/pdf,.pdf"
                                @change="onLegalPdfSelected(doc, $event)"
                                class="block w-full text-xs text-gray-700 file:mr-3 file:py-2 file:px-4 file:rounded-base file:border-0 file:text-xs file:font-bold file:bg-gray-100 file:text-dark hover:file:bg-gray-200 border border-gray-300 rounded-base bg-white"
                                required
                            />
                            <p v-if="doc.form.errors[doc.inputName]" class="text-xs text-red-600 font-semibold mt-1">
                                {{ doc.form.errors[doc.inputName] }}
                            </p>
                        </div>

                        <button
                            type="submit"
                            :disabled="doc.form.processing || !doc.form[doc.inputName]"
                            class="px-5 py-2.5 bg-dark hover:bg-gray-800 text-white font-bold text-xs uppercase tracking-wider rounded-base transition disabled:opacity-50 shrink-0"
                        >
                            {{ doc.form.processing ? 'Subiendo...' : 'Subir PDF' }}
                        </button>
                    </form>
                </div>
            </div>

            <!-- REGLA DE PRECIOS WEB VS MERCADO LIBRE (SIN IVA) -->
            <div v-show="activeTab === 'social'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-3">
                    <div>
                        <h2 class="text-base font-bold text-dark">Regla de Precios Web vs. Mercado Libre (Sin IVA)</h2>
                        <p class="text-xs text-gray-500">
                            Fórmula aplicada a artículos importados de ML: <code class="font-mono bg-surface px-1 py-0.5 rounded">(Precio ML ÷ 1.16) × (1 - % descuento)</code>. Los precios manuales sin ID de ML no se alteran.
                        </p>
                    </div>
                    <span class="px-2.5 py-1 rounded-full bg-surface border border-border text-xs font-bold text-dark self-start sm:self-auto">
                        {{ pricingStats.ml_synced_count }} artículos con precio ML
                    </span>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-12 gap-4 items-end">
                    <div class="md:col-span-4">
                        <label for="ml-discount-pct" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Descuento Web vs. ML (%)
                        </label>
                        <input
                            id="ml-discount-pct"
                            v-model="form.settings.ml_web_discount_percentage"
                            type="number"
                            step="0.5"
                            min="0"
                            max="90"
                            class="w-full rounded-base border-gray-300 text-sm font-bold focus:border-primary focus:ring-primary"
                        />
                    </div>

                    <div class="md:col-span-5 bg-surface border border-border rounded-base px-3.5 py-2.5 text-xs text-gray-700">
                        <span class="block text-[10px] font-bold uppercase text-gray-500">Ejemplo en vivo ($1,000.00 MXN en ML)</span>
                        <span class="font-extrabold text-dark text-sm">$1,000.00 ML &rarr; ${{ previewWebPrice() }} MXN (+ IVA)</span>
                    </div>

                    <div class="md:col-span-3 flex justify-end">
                        <button
                            type="button"
                            @click="recalculateWebPrices"
                            :disabled="recalculateForm.processing"
                            class="w-full px-4 py-2.5 bg-dark hover:bg-black text-white font-bold text-xs uppercase tracking-wider rounded-base shadow-xs transition disabled:opacity-50"
                        >
                            {{ recalculateForm.processing ? 'Recalculando...' : 'Recalcular Precios Web' }}
                        </button>
                    </div>
                </div>

                <!-- Comisión editable Web -> Mercado Libre (Web como maestro) -->
                <div class="pt-4 border-t border-gray-200 grid grid-cols-1 md:grid-cols-12 gap-4 items-end">
                    <div class="md:col-span-4">
                        <label for="ml-commission-pct" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Comisión Mercado Libre (%)
                        </label>
                        <input
                            id="ml-commission-pct"
                            v-model="form.settings.ml_commission_percentage"
                            type="number"
                            step="0.5"
                            min="0"
                            max="90"
                            class="w-full rounded-base border-gray-300 text-sm font-bold focus:border-primary focus:ring-primary"
                        />
                        <p class="text-[11px] text-gray-500 mt-1">
                            Editable en cualquier momento si Mercado Libre cambia su comisión.
                        </p>
                    </div>

                    <div class="md:col-span-8 bg-amber-50/60 border border-amber-200 rounded-base px-3.5 py-2.5 text-xs text-gray-700">
                        <span class="block text-[10px] font-bold uppercase text-amber-800">
                            Cálculo inverso Web &rarr; ML: (Precio Web &times; 1.16) &divide; (1 - % comisión)
                        </span>
                        <span class="font-extrabold text-dark text-sm">
                            $900.00 Web sin IVA &rarr; ${{ previewMlPrice() }} MXN en Mercado Libre
                        </span>
                    </div>
                </div>

                <!-- Reglas de publicación automática Web -> Mercado Libre -->
                <div class="pt-4 border-t border-gray-200 grid grid-cols-1 md:grid-cols-12 gap-4 items-center">
                    <div class="md:col-span-7">
                        <label class="flex items-start gap-3 cursor-pointer p-3 rounded-base border border-gray-200 bg-gray-50/70 hover:bg-gray-50 transition">
                            <input
                                v-model="form.settings.ml_auto_publish_new_products"
                                type="checkbox"
                                true-value="1"
                                false-value="0"
                                class="mt-0.5 rounded border-gray-300 text-primary focus:ring-primary"
                            />
                            <span class="text-xs text-gray-700">
                                <strong class="block text-dark uppercase tracking-wide">
                                    Publicar automáticamente artículos nuevos en Mercado Libre
                                </strong>
                                Si está activo, al crear o publicar un artículo nuevo en la web se intentará replicar en ML. Si ocurre algún error (falta cuenta, fotos o categoría), el artículo se guarda localmente mostrando el motivo del fallo.
                            </span>
                        </label>
                    </div>

                    <div class="md:col-span-5">
                        <label for="ml-default-listing-type" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Tipo de publicación predeterminada
                        </label>
                        <select
                            id="ml-default-listing-type"
                            v-model="form.settings.ml_default_listing_type"
                            class="w-full rounded-base border-gray-300 text-sm font-bold focus:border-primary focus:ring-primary"
                        >
                            <option value="gold_special">Clásica (gold_special) — Menor comisión, sin MSI</option>
                            <option value="gold_pro">Premium (gold_pro) — Máxima exposición, con MSI</option>
                        </select>
                        <p class="text-[11px] text-gray-500 mt-1">
                            Se preselecciona al dar de alta piezas nuevas (ajustable por artículo).
                        </p>
                    </div>
                </div>
            </div>

            <!-- INTEGRACIÓN API MERCADO LIBRE (OAUTH 2.0) -->
            <div v-show="activeTab === 'social'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-3">
                    <div>
                        <h2 class="text-base font-bold text-dark">Conexión con Mercado Libre</h2>
                        <p class="text-xs text-gray-500">
                            Vincula tu cuenta vendedora de Mercado Libre para importar y mantener sincronizado tu catálogo en la tienda web.
                        </p>
                    </div>
                    <span
                        :class="mercadolibreStatus.connected ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'"
                        class="px-2.5 py-1 rounded-full text-xs font-bold self-start sm:self-auto"
                    >
                        {{ mercadolibreStatus.connected ? 'Cuenta Conectada' : 'Sin Vincular' }}
                    </span>
                </div>

                <div
                    v-if="!mercadolibreStatus.has_credentials"
                    class="rounded-base bg-amber-50 border border-amber-200 p-4 text-xs text-amber-900"
                >
                    La conexión con Mercado Libre aún no ha sido habilitada en el servidor. Contacta al administrador técnico para activarla.
                </div>

                <div
                    v-else-if="mercadolibreStatus.connected"
                    class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs bg-emerald-50/50 border border-emerald-200 rounded-base p-4"
                >
                    <div>
                        <span class="block text-emerald-700 font-bold uppercase text-[10px]">Cuenta Vendedora Vinculada</span>
                        <span class="font-mono font-bold text-dark">
                            ID {{ mercadolibreStatus.user_id }}
                        </span>
                    </div>
                    <div>
                        <span class="block text-emerald-700 font-bold uppercase text-[10px]">Estado de Autorización</span>
                        <span class="font-bold text-emerald-800">
                            Activa (renovación automática)
                        </span>
                    </div>
                </div>

                <div
                    v-else
                    class="rounded-base bg-gray-50 border border-gray-200 p-4 text-xs text-gray-600"
                >
                    Haz clic en <strong>Conectar con Mercado Libre</strong> e inicia sesión con la cuenta vendedora donde publicas tus refacciones.
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                    <div class="flex flex-wrap items-center gap-3">
                        <a
                            :href="route('admin.mercadolibre.connect')"
                            class="px-5 py-2.5 bg-yellow-400 hover:bg-yellow-500 text-gray-900 font-black text-xs uppercase tracking-wider rounded-base shadow-sm transition inline-flex items-center gap-2"
                        >
                            <span>{{ mercadolibreStatus.connected ? 'Reconectar / Cambiar Cuenta ML' : 'Conectar con Mercado Libre' }}</span>
                            <span>&rarr;</span>
                        </a>

                        <button
                            v-if="mercadolibreStatus.connected"
                            type="button"
                            @click="disconnectMercadoLibre"
                            class="px-4 py-2.5 border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold text-xs rounded-base transition"
                        >
                            Desvincular Cuenta
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-if="mercadolibreStatus.connected"
                            type="button"
                            :disabled="autoSyncActiveForAccount"
                            @click="showBackupSyncModal = true"
                            :title="autoSyncActiveForAccount
                                ? 'Inhabilitado: el job automático y webhooks mantienen sincronizado el catálogo sin intervención manual.'
                                : 'Ejecutar sincronización manual de respaldo'"
                            class="px-4 py-2.5 rounded-base border border-gray-300 bg-gray-100 text-gray-700 font-bold text-xs inline-flex items-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed"
                        >
                            <span
                                :class="autoSyncActiveForAccount ? 'bg-emerald-500' : 'bg-gray-400'"
                                class="w-2 h-2 rounded-full"
                            ></span>
                            <span>
                                {{ autoSyncActiveForAccount ? 'Sincronizado automáticamente' : 'Sincronización manual de respaldo' }}
                            </span>
                        </button>

                        <a
                            v-if="mercadolibreStatus.connected"
                            :href="route('admin.mercadolibre.sync-report') + '?download=1'"
                            class="text-xs font-bold text-primary hover:underline px-2"
                        >
                            Descargar Reporte JSON &rarr;
                        </a>
                    </div>
                </div>

                <div
                    v-if="mercadolibreStatus.connected && mercadolibreSyncState.auto_sync_enabled"
                    class="rounded-base bg-emerald-50/70 border border-emerald-200 px-3.5 py-2.5 text-xs text-emerald-900 flex flex-col sm:flex-row sm:items-center justify-between gap-2"
                >
                    <span>
                        <strong>Modo automático activo:</strong> webhooks en tiempo real, empuje Web &rarr; ML (consolidado 15s) y barrido incremental cada 2h habilitados. La sincronización manual permanece bloqueada para evitar doble trabajo.
                    </span>
                    <span v-if="mercadolibreSyncState.last_processed_count" class="font-mono text-[11px] font-bold shrink-0">
                        Último corte: {{ mercadolibreSyncState.last_processed_count }} pzas
                    </span>
                </div>
            </div>

            <!-- INTEGRACIÓN MERCADO PAGO OAUTH (MODELO MARKETPLACE) -->
            <div v-show="activeTab === 'payments'" class="bg-white rounded-base border border-gray-200 p-4 sm:p-6 shadow-sm space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-3">
                    <div class="min-w-0">
                        <h2 class="text-base font-bold text-dark">Conexión con Mercado Pago (OAuth Marketplace)</h2>
                        <p class="text-xs text-gray-500">
                            Autoriza la cuenta cobradora de JC Autopartes con 1 clic para procesar Checkout Pro y webhooks de forma segura con renovación automática de tokens.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 self-start sm:self-auto shrink-0">
                        <span
                            :class="mercadopagoStatus.sandbox ? 'bg-amber-100 text-amber-800' : 'bg-blue-100 text-blue-800'"
                            class="px-2.5 py-1 rounded-full text-xs font-bold"
                        >
                            {{ mercadopagoStatus.sandbox ? 'Modo Sandbox (Pruebas)' : 'Modo Producción' }}
                        </span>
                        <span
                            :class="mercadopagoStatus.connected ? 'bg-emerald-100 text-emerald-800' : (mercadopagoStatus.has_env_token ? 'bg-blue-100 text-blue-800' : 'bg-gray-100 text-gray-700')"
                            class="px-2.5 py-1 rounded-full text-xs font-bold"
                        >
                            {{ mercadopagoStatus.connected ? 'Cuenta Conectada (OAuth)' : (mercadopagoStatus.has_env_token ? 'Token Servidor Activo' : 'Modo Simulación') }}
                        </span>
                    </div>
                </div>

                <div
                    v-if="!mercadopagoStatus.has_credentials"
                    class="rounded-base bg-amber-50 border border-amber-200 p-4 text-xs text-amber-900 space-y-1 break-words"
                >
                    <p>
                        Las credenciales de aplicación Marketplace de Mercado Pago (<code class="font-mono break-all">MERCADOPAGO_CLIENT_ID</code> y <code class="font-mono break-all">MERCADOPAGO_CLIENT_SECRET</code>) aún no están configuradas en el servidor.
                    </p>
                </div>

                <div
                    v-else-if="mercadopagoStatus.connected"
                    class="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs bg-emerald-50/50 border border-emerald-200 rounded-base p-4"
                >
                    <div>
                        <span class="block text-emerald-700 font-bold uppercase text-[10px]">Cuenta Vendedora MP</span>
                        <span class="font-mono font-bold text-dark">ID {{ mercadopagoStatus.user_id || 'Vinculado' }}</span>
                    </div>
                    <div>
                        <span class="block text-emerald-700 font-bold uppercase text-[10px]">Vigencia Token</span>
                        <span class="font-bold text-dark">{{ mercadopagoStatus.expires_at_formatted || 'Renovable' }}</span>
                    </div>
                    <div>
                        <span class="block text-emerald-700 font-bold uppercase text-[10px]">Estado OAuth</span>
                        <span class="font-bold text-emerald-800">
                            {{ mercadopagoStatus.is_expired ? 'Se renovará automáticamente al cobrar' : 'Activo (renovación automática)' }}
                        </span>
                    </div>
                </div>

                <div
                    v-else
                    class="rounded-base bg-gray-50 border border-gray-200 p-4 text-xs text-gray-600"
                >
                    Haz clic en <strong>Conectar con Mercado Pago</strong> e inicia sesión con la cuenta donde recibirás los pagos de la tienda en línea.
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-[11px] bg-surface border border-border rounded-base p-3.5">
                    <div>
                        <span class="block font-bold text-gray-500 uppercase">Redirect URI (OAuth)</span>
                        <code class="font-mono text-dark break-all">{{ mercadopagoStatus.redirect_uri }}</code>
                    </div>
                    <div>
                        <span class="block font-bold text-gray-500 uppercase">Webhook URL Centralizado</span>
                        <code class="font-mono text-dark break-all">{{ mercadopagoStatus.webhook_url }}</code>
                    </div>
                </div>

                <div v-if="mercadopagoStatus.has_credentials" class="flex flex-wrap items-center gap-3 pt-1">
                    <a
                        :href="route('admin.mercadopago.connect')"
                        class="px-5 py-2.5 bg-[#009EE3] hover:bg-[#0081BA] text-white font-black text-xs uppercase tracking-wider rounded-base shadow-sm transition inline-flex items-center gap-2"
                    >
                        <span>{{ mercadopagoStatus.connected ? 'Reconectar / Cambiar Cuenta MP' : 'Conectar con Mercado Pago' }}</span>
                        <span>&rarr;</span>
                    </a>

                    <button
                        v-if="mercadopagoStatus.connected"
                        type="button"
                        @click="disconnectMercadoPago"
                        class="px-4 py-2.5 border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold text-xs rounded-base transition cursor-pointer"
                    >
                        Desvincular Cuenta MP
                    </button>
                </div>
            </div>

            <!-- INTEGRACIÓN ENVÍOS Y PAQUETEXPRESS API -->
            <div v-show="activeTab === 'shipping'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-6">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-3">
                    <div>
                        <h2 class="text-base font-bold text-dark">Envíos y API de Paquetexpress</h2>
                        <p class="text-xs text-gray-500">
                            Controla el cotizador del checkout (Simulado vs API REST v2 oficial), el ambiente, el domicilio origen y el seguro de mercancía.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 self-start sm:self-auto">
                        <span
                            :class="!paquetexpressStatus.is_simulated ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'"
                            class="px-2.5 py-1 rounded-full text-xs font-bold"
                        >
                            {{ !paquetexpressStatus.is_simulated
                                ? `Paquetexpress En Vivo (${paquetexpressStatus.env === 'production' ? 'Producción' : 'QA'})`
                                : 'Modo Simulado Activo' }}
                        </span>
                        <span
                            :class="form.settings.paquetexpress_insurance_enabled === '1' ? 'bg-sky-100 text-sky-800' : 'bg-gray-100 text-gray-700'"
                            class="px-2.5 py-1 rounded-full text-xs font-bold"
                        >
                            {{ form.settings.paquetexpress_insurance_enabled === '1' ? 'Seguro: Activo (A)' : 'Seguro: Desactivado (N)' }}
                        </span>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div>
                        <label for="pqx-mode" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Modo de Operación
                        </label>
                        <select
                            id="pqx-mode"
                            v-model="form.settings.shipping_mode"
                            class="w-full rounded-base border-gray-300 text-sm font-bold focus:border-primary focus:ring-primary"
                        >
                            <option value="simulated">Simulado (Estimación local)</option>
                            <option value="paquetexpress">Paquetexpress API (Real)</option>
                        </select>
                        <p class="text-[11px] text-gray-500 mt-1">
                            Si faltan credenciales en <code>.env</code>, el checkout permanece seguro en modo simulado.
                        </p>
                    </div>

                    <div>
                        <label for="pqx-env" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Ambiente Paquetexpress
                        </label>
                        <select
                            id="pqx-env"
                            v-model="form.settings.paquetexpress_env"
                            class="w-full rounded-base border-gray-300 text-sm font-bold focus:border-primary focus:ring-primary"
                        >
                            <option value="qa">QA / Pruebas (qaglp)</option>
                            <option value="production">Producción (cc)</option>
                        </select>
                    </div>

                    <div>
                        <label for="pqx-origin-zip" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            C.P. Origen (Matriz)
                        </label>
                        <input
                            id="pqx-origin-zip"
                            v-model="form.settings.paquetexpress_origin_zip"
                            type="text"
                            maxlength="5"
                            placeholder="47656"
                            class="w-full rounded-base border-gray-300 text-sm font-mono focus:border-primary focus:ring-primary"
                        />
                    </div>

                    <div>
                        <label for="pqx-origin-colony" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Colonia Origen
                        </label>
                        <input
                            id="pqx-origin-colony"
                            v-model="form.settings.paquetexpress_origin_colony"
                            type="text"
                            placeholder="LOS ADOBES"
                            class="w-full rounded-base border-gray-300 text-sm uppercase focus:border-primary focus:ring-primary"
                        />
                    </div>
                </div>

                <!-- Toggle Seguro de Mercancía -->
                <label class="flex items-start gap-3 p-4 rounded-base border border-gray-200 bg-surface/70 hover:border-primary/60 transition cursor-pointer">
                    <input
                        v-model="form.settings.paquetexpress_insurance_enabled"
                        type="checkbox"
                        true-value="1"
                        false-value="0"
                        class="mt-0.5 rounded border-gray-300 text-primary focus:ring-primary"
                    />
                    <div class="text-xs space-y-0.5">
                        <span class="font-extrabold text-dark block">
                            Incluir Seguro de Cobertura Amplia en cotizaciones (<code>invType = A</code>)
                        </span>
                        <span class="text-gray-600 block">
                            Desactivado por defecto (<code>N</code>). Cuando lo actives, se declarará el subtotal del carrito para cotizar el seguro dentro del costo final del envío. Confirma antes con tu ejecutivo si el convenio cubre autopartes usadas.
                        </span>
                    </div>
                </label>

                <!-- Toggle Auto-Entregado (Tracking v3) -->
                <label class="flex items-start gap-3 p-4 rounded-base border border-gray-200 bg-surface/70 hover:border-primary/60 transition cursor-pointer">
                    <input
                        v-model="form.settings.paquetexpress_auto_mark_delivered"
                        type="checkbox"
                        true-value="1"
                        false-value="0"
                        class="mt-0.5 rounded border-gray-300 text-primary focus:ring-primary"
                    />
                    <div class="text-xs space-y-0.5">
                        <span class="font-extrabold text-dark block">
                            Marcar pedido como Entregado automáticamente al confirmar entrega en Paquetexpress (<code>HDC</code>/<code>BDL</code>)
                        </span>
                        <span class="text-gray-600 block">
                            Desactivado por defecto. La tarea programada consulta cada 2 horas los pedidos en tránsito; si esta opción está apagada, solo mostrará un aviso en el panel para que confirmes la entrega manualmente.
                        </span>
                    </div>
                </label>

                <!-- Datos de Origen y Carta Porte (RAD) -->
                <div class="pt-4 border-t border-gray-200 space-y-4">
                    <div>
                        <h3 class="text-sm font-extrabold text-dark">Datos de Origen y Carta Porte (Emisión de Guías RAD)</h3>
                        <p class="text-xs text-gray-500">
                            Se utilizan como remitente y valores predeterminados al emitir Carta Porte desde <code>/admin/pedidos/{id}</code>.
                        </p>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div class="lg:col-span-2">
                            <label for="pqx-origin-street" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                Calle Origen
                            </label>
                            <input
                                id="pqx-origin-street"
                                v-model="form.settings.paquetexpress_origin_street"
                                type="text"
                                placeholder="BERTHA PADILLA GUTIERREZ"
                                class="w-full rounded-base border-gray-300 text-sm uppercase focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label for="pqx-origin-ext" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                No. Exterior
                            </label>
                            <input
                                id="pqx-origin-ext"
                                v-model="form.settings.paquetexpress_origin_ext_number"
                                type="text"
                                placeholder="2020"
                                class="w-full rounded-base border-gray-300 text-sm font-mono uppercase focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label for="pqx-default-packaging" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                Embalaje por Defecto
                            </label>
                            <select
                                id="pqx-default-packaging"
                                v-model="form.settings.paquetexpress_default_packaging"
                                class="w-full rounded-base border-gray-300 text-sm font-bold focus:border-primary focus:ring-primary"
                            >
                                <option
                                    v-for="(label, code) in paquetexpressStatus.packaging_options"
                                    :key="code"
                                    :value="code"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </div>

                        <div>
                            <label for="pqx-origin-city" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                Ciudad / Municipio Origen
                            </label>
                            <input
                                id="pqx-origin-city"
                                v-model="form.settings.paquetexpress_origin_city"
                                type="text"
                                placeholder="TEPATITLAN DE MORELOS"
                                class="w-full rounded-base border-gray-300 text-sm uppercase focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div>
                            <label for="pqx-origin-state" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                Estado Origen
                            </label>
                            <input
                                id="pqx-origin-state"
                                v-model="form.settings.paquetexpress_origin_state"
                                type="text"
                                placeholder="JALISCO"
                                class="w-full rounded-base border-gray-300 text-sm uppercase focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div class="lg:col-span-2">
                            <label for="pqx-default-sat" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                                Clave SAT por Defecto (<code>productIdSAT</code>, 8 dígitos)
                            </label>
                            <input
                                id="pqx-default-sat"
                                v-model="form.settings.paquetexpress_default_sat_key"
                                type="text"
                                maxlength="8"
                                placeholder="01010101"
                                class="w-full rounded-base border-gray-300 text-sm font-mono focus:border-primary focus:ring-primary"
                            />
                            <p class="text-[11px] text-gray-500 mt-1">
                                Requisito de Carta Porte del SAT para describir la mercancía. En QA funciona <code>01010101</code>; en producción puedes indicar una clave general de autopartes (ej. <code>25170000</code>).
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Estado de credenciales en .env (sin mostrar secretos) -->
                <div class="rounded-base bg-surface border border-border p-4 text-xs space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-[11px] font-bold uppercase text-gray-500">Estado de Credenciales en Servidor (<code>.env</code>)</span>
                        <code class="text-[11px] text-gray-700 font-mono break-all">{{ paquetexpressStatus.base_url }}</code>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-3 pt-1 border-t border-border/70">
                        <div class="flex flex-wrap gap-4">
                            <span>
                                Cotizador (<code>getQuotation</code>):
                                <strong :class="paquetexpressStatus.has_quoter_credentials ? 'text-emerald-700' : 'text-amber-700'">
                                    {{ paquetexpressStatus.has_quoter_credentials ? 'Configurado' : 'Pendiente' }}
                                </strong>
                            </span>
                            <span>
                                RAD / Guías / Recolección (Slice D3):
                                <strong :class="paquetexpressStatus.has_rad_credentials ? 'text-emerald-700' : 'text-amber-700'">
                                    {{ paquetexpressStatus.has_rad_credentials ? 'Configurado' : 'Pendiente' }}
                                </strong>
                            </span>
                            <span>
                                Trazabilidad v3 (Tracking):
                                <strong :class="paquetexpressStatus.has_tracking_credentials ? 'text-emerald-700' : 'text-amber-700'">
                                    {{ paquetexpressStatus.has_dedicated_tracking_token ? 'Configurado (Token)' : (paquetexpressStatus.has_tracking_credentials ? 'Activo (JWT RAD)' : 'Pendiente') }}
                                </strong>
                            </span>
                        </div>
                        <button
                            type="button"
                            @click="runPaquetexpressRadTest"
                            :disabled="pqxRadLoading || !paquetexpressStatus.has_rad_credentials"
                            class="px-3 py-1.5 rounded-base border border-border bg-white hover:bg-gray-100 text-dark font-bold text-[11px] transition disabled:opacity-50 cursor-pointer"
                        >
                            {{ pqxRadLoading ? 'Validando RAD...' : 'Probar Login RAD' }}
                        </button>
                    </div>
                    <div v-if="pqxRadResult" class="rounded bg-emerald-50 border border-emerald-200 px-3 py-2 text-emerald-800 font-semibold">
                        {{ pqxRadResult.message }} <span v-if="pqxRadResult.latency" class="font-normal text-emerald-700">({{ pqxRadResult.latency }})</span>
                    </div>
                    <div v-if="pqxRadError" class="rounded bg-rose-50 border border-rose-200 px-3 py-2 text-rose-800 font-semibold">
                        {{ pqxRadError }}
                    </div>
                    <p class="text-[11px] text-gray-500 pt-1">
                        Variables esperadas en <code>.env</code>: <code>PAQUETEXPRESS_QUOTER_USER</code>, <code>PAQUETEXPRESS_QUOTER_PASSWORD</code>, <code>PAQUETEXPRESS_QUOTER_TYPE</code>, <code>PAQUETEXPRESS_QUOTER_TOKEN</code>, <code>PAQUETEXPRESS_RAD_USER</code>, <code>PAQUETEXPRESS_RAD_PASSWORD_BASE64</code>, <code>PAQUETEXPRESS_CLIENT_ID</code>, <code>PAQUETEXPRESS_TRACKING_TOKEN</code> (opcional).
                    </p>
                </div>

                <div class="flex justify-end">
                    <button
                        type="button"
                        @click="submit"
                        :disabled="form.processing"
                        class="px-5 py-2.5 bg-primary hover:bg-primary-dark text-dark font-bold text-xs sm:text-sm rounded-base shadow-sm transition disabled:opacity-50"
                    >
                        {{ form.processing ? 'Guardando...' : 'Guardar Configuración Paquetexpress' }}
                    </button>
                </div>

                <!-- Probador en vivo de Cotización Paquetexpress -->
                <div class="pt-5 border-t border-gray-200 space-y-4">
                    <div>
                        <h3 class="text-sm font-extrabold text-dark">Probar Cotización Real (QA / Producción)</h3>
                        <p class="text-xs text-gray-500">
                            Consulta directamente la API de Paquetexpress sin cambiar el modo activo del sitio público y sin caché.
                        </p>
                    </div>

                    <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3 text-xs">
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">C.P. Destino</label>
                            <input
                                v-model="pqxTestForm.postal_code"
                                type="text"
                                maxlength="5"
                                class="w-full rounded-base border-gray-300 text-xs font-mono"
                            />
                        </div>
                        <div class="col-span-2 sm:col-span-1 lg:col-span-2">
                            <label class="block font-bold text-gray-700 mb-1">Colonia Destino</label>
                            <input
                                v-model="pqxTestForm.colony_name"
                                type="text"
                                class="w-full rounded-base border-gray-300 text-xs uppercase"
                            />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Modalidad</label>
                            <select v-model="pqxTestForm.delivery_variant" class="w-full rounded-base border-gray-300 text-xs">
                                <option value="domicilio">Domicilio</option>
                                <option value="ocurre">Ocurre</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Peso (kg)</label>
                            <input v-model.number="pqxTestForm.weight_kg" type="number" step="0.1" min="0.1" class="w-full rounded-base border-gray-300 text-xs" />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Largo (cm)</label>
                            <input v-model.number="pqxTestForm.length_cm" type="number" step="1" min="1" class="w-full rounded-base border-gray-300 text-xs" />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Ancho (cm)</label>
                            <input v-model.number="pqxTestForm.width_cm" type="number" step="1" min="1" class="w-full rounded-base border-gray-300 text-xs" />
                        </div>
                        <div>
                            <label class="block font-bold text-gray-700 mb-1">Alto (cm)</label>
                            <input v-model.number="pqxTestForm.height_cm" type="number" step="1" min="1" class="w-full rounded-base border-gray-300 text-xs" />
                        </div>
                    </div>

                    <div class="flex flex-wrap items-end justify-between gap-3">
                        <div class="flex flex-wrap items-center gap-4 text-xs">
                            <div class="w-36">
                                <label class="block font-bold text-gray-700 mb-1">Valor declarado ($)</label>
                                <input v-model.number="pqxTestForm.declared_value" type="number" step="1" min="0" class="w-full rounded-base border-gray-300 text-xs" />
                            </div>
                            <div class="w-36">
                                <label class="block font-bold text-gray-700 mb-1">Ambiente prueba</label>
                                <select v-model="pqxTestForm.env" class="w-full rounded-base border-gray-300 text-xs">
                                    <option value="qa">QA</option>
                                    <option value="production">Producción</option>
                                </select>
                            </div>
                            <label class="inline-flex items-center gap-2 pt-4 font-bold text-dark cursor-pointer">
                                <input v-model="pqxTestForm.insurance_enabled" type="checkbox" class="rounded border-gray-300 text-primary focus:ring-primary" />
                                <span>Probar con seguro (A)</span>
                            </label>
                        </div>

                        <button
                            type="button"
                            @click="runPaquetexpressTestQuote"
                            :disabled="pqxTestLoading"
                            class="px-4 py-2 bg-dark hover:bg-gray-800 text-white font-bold text-xs rounded-base transition disabled:opacity-60 cursor-pointer"
                        >
                            {{ pqxTestLoading ? 'Consultando Paquetexpress...' : 'Probar Cotización Real' }}
                        </button>
                    </div>

                    <div v-if="pqxTestError" class="rounded-base border border-rose-200 bg-rose-50 p-3.5 text-xs text-rose-800 font-semibold">
                        {{ pqxTestError }}
                    </div>

                    <div v-if="pqxTestResult" class="rounded-base border border-emerald-200 bg-emerald-50/50 p-4 space-y-3 text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-black uppercase text-[11px]">
                                    {{ pqxTestResult.service_id }} · {{ pqxTestResult.environment?.toUpperCase() }}
                                </span>
                                <span v-if="pqxTestResult.extended_zone" class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 font-bold uppercase text-[11px]">
                                    Zona Extendida
                                </span>
                                <span class="font-bold text-dark">{{ pqxTestResult.zone_label }}</span>
                            </div>
                            <span class="text-lg font-black text-primary">{{ pqxTestResult.formatted_cost }}</span>
                        </div>

                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 bg-white rounded-base border border-emerald-100 p-3">
                            <div><span class="block text-gray-500">Flete</span><strong>{{ formatMxn(pqxTestResult.breakdown?.freight) }}</strong></div>
                            <div><span class="block text-gray-500">Servicios (RAD/EAD)</span><strong>{{ formatMxn(pqxTestResult.breakdown?.services) }}</strong></div>
                            <div><span class="block text-gray-500">Seguro</span><strong>{{ formatMxn(pqxTestResult.breakdown?.insurance) }}</strong></div>
                            <div><span class="block text-gray-500">Subtotal sin IVA</span><strong>{{ formatMxn(pqxTestResult.breakdown?.subtotal) }}</strong></div>
                            <div><span class="block text-gray-500">IVA 16%</span><strong>{{ formatMxn(pqxTestResult.breakdown?.tax) }}</strong></div>
                            <div><span class="block text-gray-500">Retención 4%</span><strong>-{{ formatMxn(pqxTestResult.breakdown?.tax_retention) }}</strong></div>
                            <div><span class="block text-gray-500">Tarifa / Slab</span><strong class="font-mono">{{ pqxTestResult.breakdown?.slab_no || '—' }} ({{ pqxTestResult.breakdown?.agreement ? 'Convenio' : 'Lista' }})</strong></div>
                            <div><span class="block text-gray-500">Promesa / Latencia</span><strong>{{ pqxTestResult.estimated_days }} <span v-if="pqxTestResult.breakdown?.latency" class="text-gray-400 font-normal">({{ pqxTestResult.breakdown.latency }})</span></strong></div>
                        </div>

                        <p class="text-[11px] text-gray-600">{{ pqxTestResult.notice }}</p>
                    </div>
                </div>
            </div>

            <!-- INTEGRACIÓN WHATSAPP CLOUD API (META) + HORARIO CRM -->
            <div v-show="activeTab === 'whatsapp'" class="bg-white rounded-base border border-gray-200 p-6 shadow-sm space-y-5">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-3">
                    <div>
                        <h2 class="text-base font-bold text-dark">WhatsApp Cloud API (Meta) y Horario CRM</h2>
                        <p class="text-xs text-gray-500">
                            Alterna entre modo simulado para pruebas internas y Meta Cloud API oficial para recibir/enviar mensajes reales en <code>/admin/crm</code>.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 self-start sm:self-auto">
                        <span
                            :class="!whatsappStatus.is_simulated ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'"
                            class="px-2.5 py-1 rounded-full text-xs font-bold"
                        >
                            {{ !whatsappStatus.is_simulated ? 'Meta Cloud API En Vivo' : 'Modo Simulado Activo' }}
                        </span>
                        <span
                            :class="whatsappStatus.within_business_hours ? 'bg-sky-100 text-sky-800' : 'bg-gray-100 text-gray-700'"
                            class="px-2.5 py-1 rounded-full text-xs font-bold"
                        >
                            {{ whatsappStatus.within_business_hours ? 'Dentro de horario' : 'Fuera de horario' }}
                        </span>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label for="wa-mode" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Modo de Operación
                        </label>
                        <select
                            id="wa-mode"
                            v-model="form.settings.whatsapp_mode"
                            class="w-full rounded-base border-gray-300 text-sm font-bold focus:border-primary focus:ring-primary"
                        >
                            <option value="simulated">Simulado (Pruebas sin Meta)</option>
                            <option value="meta_cloud">Meta Cloud API (Producción / Sandbox)</option>
                        </select>
                        <p class="text-[11px] text-gray-500 mt-1">
                            Si falta el token en <code>.env</code>, el sistema permanece seguro en modo simulado.
                        </p>
                    </div>

                    <div>
                        <label for="wa-phone-id" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Phone Number ID (Meta)
                        </label>
                        <input
                            id="wa-phone-id"
                            v-model="form.settings.whatsapp_phone_number_id"
                            type="text"
                            placeholder="Ej. 123456789012345"
                            class="w-full rounded-base border-gray-300 text-sm font-mono focus:border-primary focus:ring-primary"
                        />
                    </div>

                    <div>
                        <label for="wa-waba-id" class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            WABA ID (Cuenta WhatsApp Business)
                        </label>
                        <input
                            id="wa-waba-id"
                            v-model="form.settings.whatsapp_waba_id"
                            type="text"
                            placeholder="Ej. 987654321098765"
                            class="w-full rounded-base border-gray-300 text-sm font-mono focus:border-primary focus:ring-primary"
                        />
                    </div>
                </div>

                <div class="rounded-base bg-surface border border-border p-3.5 text-xs space-y-2">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div>
                            <span class="block text-[10px] font-bold uppercase text-gray-500">Webhook URL oficial para Meta for Developers</span>
                            <code class="font-mono text-dark break-all">{{ whatsappStatus.webhook_url }}</code>
                        </div>
                        <button
                            type="button"
                            @click="copyWhatsappWebhook"
                            class="px-3 py-1.5 rounded-base border border-border bg-white hover:bg-gray-100 text-[11px] font-bold text-dark shrink-0"
                        >
                            {{ whatsappWebhookCopied ? '¡Copiada!' : 'Copiar URL' }}
                        </button>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-3 pt-1 border-t border-border/70">
                        <div class="flex flex-wrap gap-3 text-[11px] text-gray-600">
                            <span>Access Token (<code>.env</code>): <strong :class="whatsappStatus.has_credentials ? 'text-emerald-700' : 'text-amber-700'">{{ whatsappStatus.has_credentials ? 'Configurado' : 'Pendiente' }}</strong></span>
                            <span>Verify Token (<code>.env</code>): <strong :class="whatsappStatus.has_verify_token ? 'text-emerald-700' : 'text-amber-700'">{{ whatsappStatus.has_verify_token ? 'Configurado' : 'Pendiente' }}</strong></span>
                            <span>App Secret HMAC (<code>.env</code>): <strong :class="whatsappStatus.has_app_secret ? 'text-emerald-700' : 'text-amber-700'">{{ whatsappStatus.has_app_secret ? 'Activo' : 'Pendiente (requerido — SEG-05)' }}</strong></span>
                        </div>
                        <button
                            type="button"
                            @click="runWhatsAppConnectionTest"
                            :disabled="waTestLoading || (!whatsappStatus.has_credentials && !String(form.settings.whatsapp_phone_number_id || '').trim())"
                            class="px-3 py-1.5 rounded-base border border-border bg-white hover:bg-gray-100 text-dark font-bold text-[11px] transition disabled:opacity-50 cursor-pointer shrink-0"
                        >
                            {{ waTestLoading ? 'Validando Meta...' : 'Probar Conexión Meta' }}
                        </button>
                    </div>
                    <div v-if="waTestResult" class="rounded bg-emerald-50 border border-emerald-200 px-3 py-2 text-emerald-800 font-semibold space-y-0.5">
                        <p>
                            {{ waTestResult.message }}
                            <span v-if="waTestResult.latency" class="font-normal text-emerald-700">({{ waTestResult.latency }})</span>
                        </p>
                        <p class="text-[11px] font-normal text-emerald-900">
                            <span v-if="waTestResult.verified_name">Nombre verificado: <strong>{{ waTestResult.verified_name }}</strong> · </span>
                            <span v-if="waTestResult.display_phone_number">Número: <strong class="font-mono">{{ waTestResult.display_phone_number }}</strong> · </span>
                            <span v-if="waTestResult.quality_rating">Calidad: <strong>{{ waTestResult.quality_rating }}</strong></span>
                        </p>
                    </div>
                    <div v-if="waTestError" class="rounded bg-rose-50 border border-rose-200 px-3 py-2 text-rose-800 font-semibold">
                        {{ waTestError }}
                    </div>
                </div>

                <!-- Horario laboral y auto-respuesta fuera de horario -->
                <div class="pt-4 border-t border-gray-200 space-y-4">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-extrabold text-dark">Horario Laboral y Auto-Respuesta de Ausencia</h3>
                            <p class="text-xs text-gray-500">
                                Si llega un mensaje fuera de horario (o sin asesores disponibles en CRM), se envía una respuesta automática 1 vez cada 12 h por cliente.
                            </p>
                        </div>
                        <label class="inline-flex items-center gap-2 px-3 py-1.5 rounded-base border border-border bg-surface text-xs font-bold text-dark cursor-pointer">
                            <input
                                v-model="form.settings.whatsapp_after_hours_enabled"
                                type="checkbox"
                                true-value="1"
                                false-value="0"
                                class="rounded border-gray-300 text-primary focus:ring-primary"
                            />
                            <span>Activar auto-respuesta</span>
                        </label>
                    </div>

                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-end">
                        <div class="lg:col-span-6">
                            <span class="block text-xs font-bold text-gray-700 uppercase mb-1.5">Días de atención (hora Centro MX)</span>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="day in whatsappDayOptions"
                                    :key="day.id"
                                    type="button"
                                    @click="toggleWhatsappDay(day.id)"
                                    :class="selectedWhatsappDays.includes(day.id)
                                        ? 'bg-dark text-white border-dark'
                                        : 'bg-surface text-gray-600 border-border hover:text-dark'"
                                    class="px-3 py-1.5 rounded-base border text-xs font-bold transition-colors"
                                >
                                    {{ day.label }}
                                </button>
                            </div>
                        </div>

                        <div class="lg:col-span-2">
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Apertura</label>
                            <input
                                v-model="form.settings.whatsapp_hours_start"
                                type="time"
                                class="w-full rounded-base border-gray-300 text-sm font-mono focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div class="lg:col-span-2">
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Cierre Lun–Vie</label>
                            <input
                                v-model="form.settings.whatsapp_hours_end"
                                type="time"
                                class="w-full rounded-base border-gray-300 text-sm font-mono focus:border-primary focus:ring-primary"
                            />
                        </div>

                        <div class="lg:col-span-2">
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Cierre Sábado</label>
                            <input
                                v-model="form.settings.whatsapp_sat_end"
                                type="time"
                                class="w-full rounded-base border-gray-300 text-sm font-mono focus:border-primary focus:ring-primary"
                            />
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">
                            Mensaje automático fuera de horario (puedes usar <code>{catalog_url}</code> para insertar el enlace al catálogo)
                        </label>
                        <textarea
                            v-model="form.settings.whatsapp_after_hours_message"
                            rows="3"
                            class="w-full rounded-base border-gray-300 text-xs sm:text-sm focus:border-primary focus:ring-primary"
                        ></textarea>
                    </div>

                    <div class="flex justify-end pt-2 border-t border-gray-100">
                        <button
                            type="button"
                            @click="submit"
                            :disabled="form.processing"
                            class="px-5 py-2.5 bg-primary hover:bg-primary-dark text-dark font-bold text-xs sm:text-sm rounded-base shadow-sm transition disabled:opacity-50"
                        >
                            {{ form.processing ? 'Guardando...' : 'Guardar Configuración WhatsApp' }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <MercadoLibreBatchSyncModal
            v-model="showBackupSyncModal"
            :connected="mercadolibreStatus.connected"
        />
    </AdminLayout>
</template>
