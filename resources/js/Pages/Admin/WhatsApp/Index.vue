<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useCrmNotifications } from '@/composables/useCrmNotifications';

const props = defineProps({
    conversations: {
        type: Array,
        default: () => [],
    },
    activeConversation: {
        type: Object,
        default: null,
    },
    stats: {
        type: Object,
        default: () => ({}),
    },
    agents: {
        type: Array,
        default: () => [],
    },
    areas: {
        type: Object,
        default: () => ({}),
    },
    statuses: {
        type: Object,
        default: () => ({}),
    },
    templates: {
        type: Array,
        default: () => [],
    },
    whatsappStatus: {
        type: Object,
        default: () => ({
            mode: 'simulated',
            is_simulated: true,
            has_credentials: false,
            within_business_hours: true,
            after_hours_enabled: true,
        }),
    },
    crmPermissions: {
        type: Object,
        default: () => ({
            can_reassign: false,
            can_simulate_inbound: false,
            can_view_all: false,
        }),
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
});

const requiresTemplateInRealMode = computed(() => {
    return !props.whatsappStatus?.is_simulated
        && props.activeConversation
        && !props.activeConversation.within_24h_window;
});

const filterScope = ref(props.filters.scope ?? 'all');
const filterStatus = ref(props.filters.status ?? 'all');
const filterArea = ref(props.filters.area ?? 'all');
const filterSearch = ref(props.filters.search ?? '');

const showSimulateModal = ref(false);

const simulateForm = useForm({
    phone: '',
    sender_name: '',
    preferred_area: 'ventas',
    body: '',
});

const messageForm = useForm({
    body: '',
    message_type: 'text',
    template_name: '',
});

const assignmentForm = useForm({
    assigned_user_id: props.activeConversation?.assigned_user_id ?? null,
    assigned_area: props.activeConversation?.assigned_area ?? 'ventas',
    status: props.activeConversation?.status ?? 'open',
});

const crm = useCrmNotifications();
const messagesContainerRef = ref(null);
let detachInboundListener = null;

const scrollMessagesToBottom = () => {
    nextTick(() => {
        if (messagesContainerRef.value) {
            messagesContainerRef.value.scrollTop = messagesContainerRef.value.scrollHeight;
        }
    });
};

onMounted(() => {
    crm.setUnreadCount(props.stats?.unread_total ?? 0);
    crm.setFastPolling(true);
    scrollMessagesToBottom();
    detachInboundListener = crm.onNewInbound(() => {
        router.reload({
            only: ['conversations', 'stats', 'activeConversation'],
            preserveState: true,
            preserveScroll: true,
        });
    });
});

onUnmounted(() => {
    crm.setFastPolling(false);
    if (detachInboundListener) {
        detachInboundListener();
        detachInboundListener = null;
    }
});

watch(
    [() => props.activeConversation?.id ?? null, () => props.activeConversation?.messages?.length ?? 0],
    () => {
        scrollMessagesToBottom();
    }
);

watch(
    () => props.stats?.unread_total,
    (count) => {
        if (typeof count === 'number') {
            crm.setUnreadCount(count);
        }
    }
);

watch(
    () => props.activeConversation,
    (conv, prevConv) => {
        assignmentForm.assigned_user_id = conv?.assigned_user_id ?? null;
        assignmentForm.assigned_area = conv?.assigned_area ?? 'ventas';
        assignmentForm.status = conv?.status ?? 'open';

        if ((conv?.id ?? null) !== (prevConv?.id ?? null)) {
            messageForm.reset();
            messageForm.clearErrors();
            messageForm.message_type = requiresTemplateInRealMode.value ? 'template' : 'text';
        }
    }
);

const applyFilters = (conversationId = props.activeConversation?.id ?? null) => {
    router.get(
        route('admin.crm.index'),
        {
            scope: filterScope.value,
            status: filterStatus.value,
            area: filterArea.value,
            search: filterSearch.value || undefined,
            conversation: conversationId || undefined,
        },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        }
    );
};

const selectConversation = (id) => {
    applyFilters(id);
};

const submitSimulateInbound = () => {
    simulateForm.post(route('admin.crm.simulate-inbound'), {
        preserveScroll: true,
        onSuccess: () => {
            simulateForm.reset();
            simulateForm.preferred_area = 'ventas';
            showSimulateModal.value = false;
        },
    });
};

const applyTemplatePreset = (templateName) => {
    const preset = props.templates.find((item) => item.name === templateName);
    if (!preset) {
        return;
    }

    messageForm.message_type = 'template';
    messageForm.template_name = preset.name;
    messageForm.body = preset.body;
};

const submitMessage = () => {
    if (!props.activeConversation) {
        return;
    }

    messageForm.post(route('admin.crm.send-message', props.activeConversation.id), {
        preserveScroll: true,
        onSuccess: () => {
            messageForm.reset();
            messageForm.message_type = 'text';
        },
    });
};

const submitAssignment = (autoAssign = false) => {
    if (!props.activeConversation) {
        return;
    }

    router.patch(
        route('admin.crm.update-assignment', props.activeConversation.id),
        {
            assigned_user_id: assignmentForm.assigned_user_id || null,
            assigned_area: assignmentForm.assigned_area || null,
            status: assignmentForm.status || null,
            auto_assign: autoAssign,
        },
        { preserveScroll: true }
    );
};

const statusBadgeClass = (status) => {
    if (status === 'resolved') return 'bg-emerald-100 text-emerald-800';
    if (status === 'pending') return 'bg-amber-100 text-amber-800';
    return 'bg-sky-100 text-sky-800';
};
</script>

<template>
    <Head title="CRM WhatsApp — JC Autopartes" />

    <AdminLayout
        :title="whatsappStatus.is_simulated ? 'Bandeja CRM WhatsApp (Simulado)' : 'Bandeja CRM WhatsApp (Meta Cloud API)'"
        :subtitle="whatsappStatus.is_simulated
            ? 'Atiende conversaciones vinculadas a tus clientes, reparte por área/asesor y valida el flujo antes de conectar Meta Cloud API.'
            : 'Conectado a Meta Cloud API oficial. Ventana de 24 h y auto-respuesta de horario laboral habilitadas.'"
    >
        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <span
                    :class="whatsappStatus.within_business_hours ? 'bg-sky-100 text-sky-800' : 'bg-amber-100 text-amber-800'"
                    class="px-3 py-1.5 rounded-base text-xs font-bold"
                >
                    {{ whatsappStatus.within_business_hours ? 'En horario laboral' : 'Fuera de horario (auto-respuesta)' }}
                </span>
                <button
                    v-if="crmPermissions.can_simulate_inbound"
                    type="button"
                    @click="showSimulateModal = true"
                    class="px-4 py-2 rounded-base bg-emerald-600 hover:bg-emerald-700 text-white text-xs sm:text-sm font-extrabold transition-colors"
                >
                    + Simular mensaje entrante
                </button>
            </div>
        </template>

        <!-- Barra compacta de Alertas Push Web y Sonido CRM -->
        <div class="mb-4 rounded-card border border-border bg-white px-4 py-3 shadow-sm flex flex-col gap-2">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2 text-xs text-gray-700 min-w-0">
                    <span
                        :class="crm.isPushSubscribed.value ? 'bg-emerald-500' : (crm.webpushEnabled.value ? 'bg-amber-400' : 'bg-gray-400')"
                        class="w-2 h-2 rounded-full flex-shrink-0"
                    ></span>
                    <span class="font-bold text-dark">Alertas en este dispositivo:</span>
                    <span v-if="!crm.webpushEnabled.value" class="text-amber-700 font-semibold">
                        Llaves VAPID pendientes en <code>.env</code> (el contador y sonido en vivo ya funcionan).
                    </span>
                    <span v-else-if="crm.isPushSubscribed.value" class="text-emerald-700 font-semibold">
                        Push Web activo ({{ crm.subscribedDevicesCount.value }} disp. vinculado{{ crm.subscribedDevicesCount.value === 1 ? '' : 's' }}).
                    </span>
                    <span v-else-if="crm.permissionState.value === 'denied'" class="text-rose-700 font-semibold">
                        Permiso bloqueado en el navegador (habilítalo desde el candado de la URL).
                    </span>
                    <span v-else class="text-gray-600">
                        Push Web desactivado en este navegador.
                    </span>
                </div>

                <div class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">
                    <button
                        type="button"
                        @click="crm.toggleSound()"
                        :class="crm.soundEnabled.value ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-border bg-surface text-gray-600'"
                        class="px-3 py-1.5 rounded-base border text-xs font-bold transition-colors cursor-pointer"
                    >
                        {{ crm.soundEnabled.value ? 'Sonido: Activado' : 'Sonido: Silenciado' }}
                    </button>

                    <button
                        v-if="crm.webpushEnabled.value && !crm.isPushSubscribed.value"
                        type="button"
                        :disabled="crm.pushBusy.value"
                        @click="crm.enablePush()"
                        class="px-3 py-1.5 rounded-base bg-dark hover:bg-black text-white text-xs font-extrabold transition-colors disabled:opacity-50 cursor-pointer"
                    >
                        {{ crm.pushBusy.value ? 'Activando...' : 'Activar Push en este dispositivo' }}
                    </button>

                    <template v-if="crm.webpushEnabled.value && crm.isPushSubscribed.value">
                        <button
                            type="button"
                            :disabled="crm.pushBusy.value"
                            @click="crm.sendTestPush()"
                            class="px-3 py-1.5 rounded-base border border-emerald-300 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition-colors disabled:opacity-50 cursor-pointer"
                        >
                            {{ crm.pushBusy.value ? 'Enviando...' : 'Probar alerta Push' }}
                        </button>
                        <button
                            type="button"
                            :disabled="crm.pushBusy.value"
                            @click="crm.disablePush()"
                            class="px-3 py-1.5 rounded-base border border-border bg-white hover:bg-surface text-gray-700 text-xs font-bold transition-colors disabled:opacity-50 cursor-pointer"
                        >
                            Desactivar Push
                        </button>
                    </template>
                </div>
            </div>

            <p v-if="crm.isIosNeedsInstall.value" class="text-[11px] text-amber-800 bg-amber-50 border border-amber-200 rounded-base px-3 py-1.5">
                En iPhone/iPad (Safari), toca <strong>Compartir &rarr; Agregar a Pantalla de Inicio</strong> y abre <strong>JC CRM</strong> desde ahí para activar notificaciones Push.
            </p>
            <p v-if="crm.pushFeedback.value" class="text-[11px] text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-base px-3 py-1.5 font-semibold">
                {{ crm.pushFeedback.value }}
            </p>
            <p v-if="crm.pushError.value" class="text-[11px] text-rose-800 bg-rose-50 border border-rose-200 rounded-base px-3 py-1.5 font-semibold">
                {{ crm.pushError.value }}
            </p>
        </div>

        <!-- Barra de métricas rápidas -->
        <div class="grid grid-cols-2 md:grid-cols-5 gap-3 mb-5">
            <div class="bg-white rounded-card border border-border px-4 py-3 shadow-sm">
                <p class="text-[11px] font-bold uppercase text-gray-500">Conversaciones</p>
                <p class="text-xl font-extrabold text-dark">{{ stats.total ?? 0 }}</p>
            </div>
            <div class="bg-white rounded-card border border-border px-4 py-3 shadow-sm">
                <p class="text-[11px] font-bold uppercase text-gray-500">Abiertas</p>
                <p class="text-xl font-extrabold text-sky-700">{{ stats.open ?? 0 }}</p>
            </div>
            <div class="bg-white rounded-card border border-border px-4 py-3 shadow-sm">
                <p class="text-[11px] font-bold uppercase text-gray-500">Asignadas a mí</p>
                <p class="text-xl font-extrabold text-primary">{{ stats.mine ?? 0 }}</p>
            </div>
            <div class="bg-white rounded-card border border-border px-4 py-3 shadow-sm">
                <p class="text-[11px] font-bold uppercase text-gray-500">Sin asignar</p>
                <p class="text-xl font-extrabold text-amber-700">{{ stats.unassigned ?? 0 }}</p>
            </div>
            <div class="bg-white rounded-card border border-border px-4 py-3 shadow-sm col-span-2 md:col-span-1">
                <p class="text-[11px] font-bold uppercase text-gray-500">Mensajes sin leer</p>
                <p class="text-xl font-extrabold text-emerald-700">{{ stats.unread_total ?? 0 }}</p>
            </div>
        </div>

        <!-- Estructura Inbox 3 columnas -->
        <div class="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">
            <!-- Columna 1: Lista de conversaciones -->
            <aside class="xl:col-span-4 bg-white rounded-card border border-border shadow-sm overflow-hidden">
                <div class="p-3 border-b border-border space-y-2.5 bg-surface/70">
                    <div class="grid grid-cols-3 gap-1 bg-white p-1 rounded-base border border-border text-xs font-bold">
                        <button
                            v-for="tab in [
                                { key: 'all', label: crmPermissions.can_view_all ? 'Todas' : 'Mi bandeja' },
                                { key: 'mine', label: 'Mías' },
                                { key: 'unassigned', label: 'Sin asignar' },
                            ]"
                            :key="tab.key"
                            type="button"
                            @click="filterScope = tab.key; applyFilters()"
                            :class="filterScope === tab.key ? 'bg-dark text-white' : 'text-gray-600 hover:text-dark'"
                            class="py-1.5 rounded text-center transition-colors"
                        >
                            {{ tab.label }}
                        </button>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <select
                            v-model="filterStatus"
                            @change="applyFilters()"
                            class="rounded-base border border-border bg-white px-2.5 py-1.5 text-xs text-dark"
                        >
                            <option value="all">Todos los estados</option>
                            <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                        </select>
                        <select
                            v-model="filterArea"
                            @change="applyFilters()"
                            class="rounded-base border border-border bg-white px-2.5 py-1.5 text-xs text-dark"
                        >
                            <option value="all">Todas las áreas</option>
                            <option v-for="(label, key) in areas" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </div>

                    <form @submit.prevent="applyFilters()" class="flex gap-1.5">
                        <input
                            v-model="filterSearch"
                            type="text"
                            placeholder="Buscar cliente o teléfono..."
                            class="flex-1 rounded-base border border-border bg-white px-3 py-1.5 text-xs text-dark focus:border-primary focus:ring-1 focus:ring-primary"
                        />
                        <button
                            type="submit"
                            class="px-3 py-1.5 rounded-base bg-dark text-white text-xs font-bold hover:bg-black"
                        >
                            Ir
                        </button>
                    </form>
                </div>

                <div v-if="conversations.length === 0" class="p-8 text-center text-xs text-gray-500">
                    No hay conversaciones con estos filtros.
                    <template v-if="crmPermissions.can_simulate_inbound">
                        Usa <strong>+ Simular mensaje entrante</strong> para iniciar una prueba.
                    </template>
                </div>

                <ul v-else class="divide-y divide-border max-h-[600px] overflow-y-auto">
                    <li
                        v-for="conv in conversations"
                        :key="conv.id"
                        @click="selectConversation(conv.id)"
                        :class="activeConversation?.id === conv.id ? 'bg-primary/5 border-l-4 border-l-primary' : 'hover:bg-surface/70'"
                        class="p-3.5 cursor-pointer transition-colors"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-sm font-extrabold text-dark truncate">{{ conv.customer_name }}</p>
                                <p class="text-[11px] font-mono text-gray-500">{{ conv.display_phone }}</p>
                            </div>
                            <div class="flex flex-col items-end gap-1 flex-shrink-0">
                                <span class="text-[10px] text-gray-400">{{ conv.last_message_at_formatted }}</span>
                                <span
                                    v-if="conv.unread_count > 0"
                                    class="px-1.5 py-0.5 rounded-full bg-emerald-600 text-white text-[10px] font-extrabold"
                                >
                                    {{ conv.unread_count }}
                                </span>
                            </div>
                        </div>

                        <p class="text-xs text-gray-600 truncate mt-1.5">{{ conv.last_message_preview }}</p>

                        <div class="flex flex-wrap items-center gap-1.5 mt-2">
                            <span :class="statusBadgeClass(conv.status)" class="px-2 py-0.5 rounded text-[10px] font-bold">
                                {{ conv.status_label }}
                            </span>
                            <span class="px-2 py-0.5 rounded bg-surface border border-border text-[10px] font-semibold text-gray-700">
                                {{ conv.assigned_area_label }}
                            </span>
                            <span class="text-[10px] text-gray-500 truncate">
                                {{ conv.assigned_user_name ? `· ${conv.assigned_user_name}` : '· Sin asignar' }}
                            </span>
                        </div>
                    </li>
                </ul>
            </aside>

            <!-- Columna 2: Hilo de mensajes -->
            <section class="xl:col-span-5 bg-white rounded-card border border-border shadow-sm overflow-hidden flex flex-col min-h-[540px]">
                <div v-if="!activeConversation" class="flex-1 flex flex-col items-center justify-center p-10 text-center text-gray-500">
                    <p class="text-sm font-bold text-dark">Selecciona o simula una conversación</p>
                    <p class="text-xs mt-1 max-w-sm">
                        Cada conversación se vincula automáticamente con el directorio de clientes para conservar historial de pedidos y notas.
                    </p>
                </div>

                <template v-else>
                    <!-- Cabecera del chat -->
                    <div class="p-4 border-b border-border bg-surface/60 flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <div class="flex items-center gap-2">
                                <h2 class="text-base font-extrabold text-dark">{{ activeConversation.customer_name }}</h2>
                                <span v-if="activeConversation.is_simulated" class="px-2 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-bold uppercase">
                                    Modo Simulado
                                </span>
                            </div>
                            <p class="text-xs font-mono text-gray-500">{{ activeConversation.display_phone }}</p>
                        </div>

                        <span
                            :class="activeConversation.within_24h_window ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-200 text-gray-700'"
                            class="px-2.5 py-1 rounded-full text-[11px] font-bold"
                        >
                            {{ activeConversation.within_24h_window ? 'Ventana 24h activa (texto libre)' : 'Fuera de ventana 24h (usar plantilla)' }}
                        </span>
                    </div>

                    <!-- Mensajes -->
                    <div ref="messagesContainerRef" class="flex-1 p-4 space-y-3 max-h-[420px] overflow-y-auto bg-surface/30">
                        <div v-if="activeConversation.messages.length === 0" class="text-center py-8 text-xs text-gray-500">
                            Aún no hay mensajes en esta conversación. Envía el primer mensaje o simula una respuesta del cliente.
                        </div>

                        <div
                            v-for="msg in activeConversation.messages"
                            :key="msg.id"
                            :class="[
                                msg.direction === 'inbound'
                                    ? 'mr-auto bg-white border border-border text-dark'
                                    : msg.direction === 'internal'
                                        ? 'mx-auto bg-amber-50 border border-dashed border-amber-300 text-amber-950 w-full'
                                        : 'ml-auto bg-emerald-50 border border-emerald-200 text-dark',
                            ]"
                            class="max-w-[88%] rounded-card px-3.5 py-2.5 shadow-sm text-xs"
                        >
                            <div class="flex items-center justify-between gap-3 mb-1 text-[10px] font-bold uppercase tracking-wider text-gray-500">
                                <span>
                                    <template v-if="msg.direction === 'inbound'">Cliente (WhatsApp)</template>
                                    <template v-else-if="msg.direction === 'internal'">Nota Interna · {{ msg.sender_name || 'Equipo' }}</template>
                                    <template v-else-if="msg.is_auto_reply">Auto-respuesta Horario · Sistema</template>
                                    <template v-else>{{ msg.sender_name || 'Asesor' }} · {{ msg.message_type === 'template' ? `Plantilla: ${msg.template_name}` : 'Texto' }}</template>
                                </span>
                                <span>{{ msg.sent_at_formatted }}</span>
                            </div>
                            <p class="whitespace-pre-line leading-relaxed text-xs sm:text-sm">{{ msg.body }}</p>
                            <p v-if="msg.direction === 'outbound'" :class="msg.status === 'failed' ? 'text-red-700' : 'text-emerald-700'" class="text-[10px] font-semibold mt-1 text-right">
                                Estado: {{ msg.status_label || msg.status }}
                                <span v-if="msg.error_detail" class="block font-normal">{{ msg.error_detail }}</span>
                            </p>
                        </div>
                    </div>

                    <!-- Formulario de respuesta -->
                    <form @submit.prevent="submitMessage" class="p-4 border-t border-border bg-white space-y-3">
                        <div
                            v-if="requiresTemplateInRealMode"
                            class="p-2.5 rounded-base bg-amber-50 border border-amber-200 text-[11px] text-amber-900 font-semibold"
                        >
                            Ventana de 24 horas cerrada en Meta Cloud API: selecciona una <strong>Plantilla</strong> aprobada (o guarda una Nota interna).
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="inline-flex rounded-base border border-border p-0.5 bg-surface text-xs font-bold">
                                <button
                                    v-for="mode in [
                                        { key: 'text', label: 'Mensaje', disabled: requiresTemplateInRealMode },
                                        { key: 'template', label: 'Plantilla', disabled: false },
                                        { key: 'note', label: 'Nota interna', disabled: false },
                                    ]"
                                    :key="mode.key"
                                    type="button"
                                    :disabled="mode.disabled"
                                    @click="messageForm.message_type = mode.key"
                                    :class="[
                                        messageForm.message_type === mode.key ? 'bg-dark text-white' : 'text-gray-600 hover:text-dark',
                                        mode.disabled ? 'opacity-40 cursor-not-allowed' : '',
                                    ]"
                                    class="px-3 py-1 rounded transition-colors"
                                >
                                    {{ mode.label }}
                                </button>
                            </div>

                            <select
                                v-if="messageForm.message_type === 'template'"
                                @change="applyTemplatePreset($event.target.value)"
                                v-model="messageForm.template_name"
                                class="rounded-base border border-border bg-surface px-2.5 py-1 text-xs text-dark"
                            >
                                <option value="">Elegir plantilla rápida...</option>
                                <option v-for="tpl in templates" :key="tpl.name" :value="tpl.name">
                                    {{ tpl.label }}
                                </option>
                            </select>
                        </div>

                        <textarea
                            v-model="messageForm.body"
                            rows="3"
                            required
                            :placeholder="messageForm.message_type === 'note' ? 'Escribe una nota interna visible solo para el equipo...' : 'Escribe tu respuesta para enviar por WhatsApp...'"
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white focus:ring-1 focus:ring-primary"
                        ></textarea>
                        <InputError :message="messageForm.errors.body" />

                        <div class="flex justify-end">
                            <button
                                type="submit"
                                :disabled="messageForm.processing"
                                class="px-4 py-2 rounded-base bg-primary hover:bg-primary-hover text-white text-xs font-extrabold disabled:opacity-60"
                            >
                                {{ messageForm.message_type === 'note'
                                    ? 'Guardar Nota Interna'
                                    : (whatsappStatus.is_simulated ? 'Enviar Respuesta Simulada' : 'Enviar por WhatsApp (Meta)') }}
                            </button>
                        </div>
                    </form>
                </template>
            </section>

            <!-- Columna 3: Asignación y Ficha del Cliente -->
            <aside class="xl:col-span-3 space-y-4">
                <template v-if="activeConversation">
                    <!-- Asignación y Estado -->
                    <section class="bg-white rounded-card border border-border p-4 shadow-sm space-y-3">
                        <div class="flex items-center justify-between border-b border-border pb-2">
                            <h3 class="text-xs font-extrabold uppercase tracking-wider text-dark">
                                Asignación y Estado
                            </h3>
                            <button
                                v-if="crmPermissions.can_reassign"
                                type="button"
                                @click="submitAssignment(true)"
                                class="text-[11px] font-bold text-primary hover:underline"
                            >
                                Reparto automático
                            </button>
                        </div>

                        <template v-if="crmPermissions.can_reassign">
                            <div>
                                <label class="block text-[11px] font-bold uppercase text-gray-600 mb-1">Área</label>
                                <select
                                    v-model="assignmentForm.assigned_area"
                                    class="w-full rounded-base border border-border bg-surface px-2.5 py-1.5 text-xs text-dark"
                                >
                                    <option v-for="(label, key) in areas" :key="key" :value="key">{{ label }}</option>
                                </select>
                            </div>

                            <div>
                                <label class="block text-[11px] font-bold uppercase text-gray-600 mb-1">Asesor responsable</label>
                                <select
                                    v-model="assignmentForm.assigned_user_id"
                                    class="w-full rounded-base border border-border bg-surface px-2.5 py-1.5 text-xs text-dark"
                                >
                                    <option :value="null">Sin asignar</option>
                                    <option v-for="agent in agents" :key="agent.id" :value="agent.id">
                                        {{ agent.name }} ({{ agent.area_label }})
                                    </option>
                                </select>
                            </div>

                            <div>
                                <label class="block text-[11px] font-bold uppercase text-gray-600 mb-1">Estado</label>
                                <select
                                    v-model="assignmentForm.status"
                                    class="w-full rounded-base border border-border bg-surface px-2.5 py-1.5 text-xs text-dark"
                                >
                                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                                </select>
                            </div>

                            <button
                                type="button"
                                @click="submitAssignment(false)"
                                class="w-full py-2 rounded-base bg-dark hover:bg-black text-white text-xs font-extrabold transition-colors"
                            >
                                Guardar Asignación
                            </button>
                        </template>

                        <dl v-else class="space-y-2 text-xs">
                            <div class="flex items-center justify-between">
                                <dt class="text-gray-500 font-semibold">Área</dt>
                                <dd class="font-bold text-dark">{{ activeConversation.assigned_area_label }}</dd>
                            </div>
                            <div class="flex items-center justify-between">
                                <dt class="text-gray-500 font-semibold">Asesor responsable</dt>
                                <dd class="font-bold text-dark">{{ activeConversation.assigned_user_name || 'Sin asignar' }}</dd>
                            </div>
                            <div class="flex items-center justify-between">
                                <dt class="text-gray-500 font-semibold">Estado</dt>
                                <dd>
                                    <span :class="statusBadgeClass(activeConversation.status)" class="px-2 py-0.5 rounded text-[10px] font-bold">
                                        {{ activeConversation.status_label }}
                                    </span>
                                </dd>
                            </div>
                            <p class="text-[11px] text-gray-500 pt-1 border-t border-border">
                                Solo el Administrador puede reasignar conversaciones.
                            </p>
                        </dl>
                    </section>

                    <!-- Ficha rápida del cliente -->
                    <section v-if="activeConversation.customer" class="bg-white rounded-card border border-border p-4 shadow-sm space-y-2.5">
                        <div class="flex items-center justify-between border-b border-border pb-2">
                            <h3 class="text-xs font-extrabold uppercase tracking-wider text-dark">Cliente Vinculado</h3>
                            <Link
                                :href="route('admin.customers.show', activeConversation.customer.id)"
                                class="text-[11px] font-bold text-primary hover:underline"
                            >
                                Ver ficha &rarr;
                            </Link>
                        </div>
                        <p class="text-sm font-extrabold text-dark">{{ activeConversation.customer.name }}</p>
                        <p class="text-xs text-gray-600 font-mono">{{ activeConversation.customer.phone }}</p>
                        <p v-if="activeConversation.customer.email" class="text-xs text-gray-600 truncate">
                            {{ activeConversation.customer.email }}
                        </p>
                        <p v-if="activeConversation.customer.city || activeConversation.customer.state" class="text-xs text-gray-500">
                            {{ [activeConversation.customer.city, activeConversation.customer.state].filter(Boolean).join(', ') }}
                        </p>

                        <div class="pt-2 border-t border-border">
                            <p class="text-[11px] font-bold uppercase text-gray-500 mb-1.5">Pedidos recientes</p>
                            <p v-if="activeConversation.recent_orders.length === 0" class="text-xs text-gray-400">
                                Sin pedidos vinculados aún.
                            </p>
                            <ul v-else class="space-y-1.5">
                                <li
                                    v-for="(ord, idx) in activeConversation.recent_orders"
                                    :key="idx"
                                    class="flex items-center justify-between text-xs bg-surface rounded px-2.5 py-1.5"
                                >
                                    <div>
                                        <span class="font-bold text-dark">{{ ord.channel }} {{ ord.reference }}</span>
                                        <span class="block text-[10px] text-gray-500">
                                            {{ ord.status_label || ord.status }} · {{ ord.date_formatted }}
                                        </span>
                                    </div>
                                    <span class="font-extrabold text-dark">{{ ord.formatted_total }}</span>
                                </li>
                            </ul>
                        </div>
                    </section>
                </template>
            </aside>
        </div>

        <!-- Modal Simular Mensaje Entrante -->
        <div
            v-if="showSimulateModal && crmPermissions.can_simulate_inbound"
            class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
        >
            <div class="bg-white rounded-card border border-border shadow-xl w-full max-w-md p-6">
                <div class="flex items-center justify-between border-b border-border pb-3 mb-4">
                    <h3 class="text-base font-extrabold text-dark">Simular Mensaje Entrante de WhatsApp</h3>
                    <button type="button" @click="showSimulateModal = false" class="text-gray-400 hover:text-dark font-bold">✕</button>
                </div>

                <form @submit.prevent="submitSimulateInbound" class="space-y-3">
                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Teléfono del cliente (10 dígitos o 52...) *</label>
                        <input
                            v-model="simulateForm.phone"
                            type="text"
                            required
                            placeholder="Ej. 3312345678"
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white"
                        />
                        <InputError class="mt-1" :message="simulateForm.errors.phone" />
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Nombre del contacto (opcional)</label>
                        <input
                            v-model="simulateForm.sender_name"
                            type="text"
                            placeholder="Ej. Taller Automotriz Los Altos"
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white"
                        />
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Área sugerida para reparto automático</label>
                        <select
                            v-model="simulateForm.preferred_area"
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark"
                        >
                            <option v-for="(label, key) in areas" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-bold uppercase text-gray-700 mb-1">Mensaje del cliente *</label>
                        <textarea
                            v-model="simulateForm.body"
                            rows="3"
                            required
                            placeholder="Hola, ¿tienen disponible el faro izquierdo para Silverado 2018?"
                            class="w-full rounded-base border border-border bg-surface px-3 py-2 text-sm text-dark focus:border-primary focus:bg-white"
                        ></textarea>
                        <InputError class="mt-1" :message="simulateForm.errors.body" />
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-border">
                        <button
                            type="button"
                            @click="showSimulateModal = false"
                            class="px-4 py-2 rounded-base border border-border bg-white text-xs font-bold text-dark hover:bg-surface"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="simulateForm.processing"
                            class="px-4 py-2 rounded-base bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold disabled:opacity-60"
                        >
                            Simular Entrada
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AdminLayout>
</template>
