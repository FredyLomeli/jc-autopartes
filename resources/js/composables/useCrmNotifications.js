import { ref } from 'vue';

const SOUND_STORAGE_KEY = 'jc_crm_sound_enabled';
const POLL_INTERVAL_MS = 15000;
const POLL_INTERVAL_CRM_MS = 5000;

const unreadTotal = ref(0);
const unreadConversations = ref(0);
const latestInboundAt = ref(null);
const latestActivityAt = ref(null);
const latestMessageId = ref(0);
const latestConversationId = ref(null);

const webpushEnabled = ref(false);
const vapidPublicKey = ref('');
const subscribedDevicesCount = ref(0);

const isPushSupported = ref(false);
const isIosNeedsInstall = ref(false);
const permissionState = ref('default');
const isPushSubscribed = ref(false);
const pushBusy = ref(false);
const pushFeedback = ref('');
const pushError = ref('');

const soundEnabled = ref(true);

let initialized = false;
let baselineReady = false;
let pollTimer = null;
let pollActive = false;
let pollInFlight = false;
let fastPollingEnabled = false;
let audioContext = null;
let audioUnlockBound = false;
let visibilityBound = false;
let activeConsumers = 0;

const inboundListeners = new Set();

function loadSoundPreference() {
    if (typeof window === 'undefined') {
        return true;
    }

    try {
        const stored = window.localStorage.getItem(SOUND_STORAGE_KEY);
        if (stored === null) {
            return true;
        }
        return stored !== '0' && stored !== 'false';
    } catch {
        return true;
    }
}

function saveSoundPreference(enabled) {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem(SOUND_STORAGE_KEY, enabled ? '1' : '0');
    } catch {
        // Ignorar si localStorage no está disponible
    }
}

function ensureAudioContext() {
    if (typeof window === 'undefined') {
        return null;
    }

    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) {
        return null;
    }

    if (!audioContext) {
        try {
            audioContext = new AudioCtx();
        } catch {
            return null;
        }
    }

    return audioContext;
}

function bindAudioUnlock() {
    if (audioUnlockBound || typeof window === 'undefined') {
        return;
    }

    audioUnlockBound = true;
    const unlock = () => {
        try {
            const ctx = ensureAudioContext();
            if (ctx && ctx.state === 'suspended') {
                ctx.resume().catch(() => {});
            }
        } catch {
            // Silencioso si el navegador bloquea autoplay
        }
    };

    window.addEventListener('pointerdown', unlock, { once: true, passive: true });
    window.addEventListener('keydown', unlock, { once: true, passive: true });
}

function playNotificationTone() {
    if (!soundEnabled.value || typeof window === 'undefined') {
        return;
    }

    try {
        const ctx = ensureAudioContext();
        if (!ctx) {
            return;
        }

        if (ctx.state === 'suspended') {
            ctx.resume().catch(() => {});
        }

        const now = ctx.currentTime;
        const notes = [
            { freq: 523.25, start: 0, duration: 0.14 },
            { freq: 659.25, start: 0.13, duration: 0.22 },
        ];

        notes.forEach(({ freq, start, duration }) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(freq, now + start);

            gain.gain.setValueAtTime(0.001, now + start);
            gain.gain.exponentialRampToValueAtTime(0.08, now + start + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, now + start + duration);

            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now + start);
            osc.stop(now + start + duration + 0.02);
        });
    } catch {
        // Nunca interrumpir la UI por audio bloqueado
    }
}

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);
    for (let i = 0; i < rawData.length; ++i) {
        outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
}

function arrayBufferToBase64Url(buffer) {
    if (!buffer) {
        return '';
    }
    const bytes = new Uint8Array(buffer);
    let binary = '';
    for (let i = 0; i < bytes.byteLength; i += 1) {
        binary += String.fromCharCode(bytes[i]);
    }
    return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function formatPushError(error, step) {
    if (error?.response?.data?.message) {
        return error.response.data.message;
    }

    const name = error?.name || 'Error';
    const message = String(error?.message || '').trim();
    const lower = message.toLowerCase();

    if (name === 'AbortError' || lower.includes('push service error')) {
        return 'El navegador está actualizando el servicio de notificaciones. Por favor intenta nuevamente en 1 minuto.';
    }

    if (name === 'NotAllowedError') {
        return 'Las notificaciones están bloqueadas en tu navegador o dispositivo. Habilítalas en los permisos del sitio e intenta nuevamente.';
    }

    if (name === 'SecurityError') {
        return 'No se pudieron activar las notificaciones en esta conexión. Verifica que accedas por HTTPS e intenta nuevamente.';
    }

    return 'No se pudieron activar las notificaciones en este momento. Por favor intenta nuevamente en 1 minuto.';
}

function detectDeviceLabel() {
    if (typeof navigator === 'undefined') {
        return 'Navegador Web';
    }

    const ua = navigator.userAgent || '';
    let os = 'Equipo';
    if (/Android/i.test(ua)) os = 'Android';
    else if (/iPhone|iPad|iPod/i.test(ua)) os = 'iOS';
    else if (/Windows/i.test(ua)) os = 'Windows';
    else if (/Macintosh/i.test(ua)) os = 'Mac';
    else if (/Linux/i.test(ua)) os = 'Linux';

    let browser = 'Navegador';
    if (/Edg\//i.test(ua)) browser = 'Edge';
    else if (/Chrome\//i.test(ua)) browser = 'Chrome';
    else if (/Firefox\//i.test(ua)) browser = 'Firefox';
    else if (/Safari\//i.test(ua)) browser = 'Safari';

    return `${browser} en ${os}`;
}

function detectCapabilities() {
    if (typeof window === 'undefined' || typeof navigator === 'undefined') {
        return;
    }

    const hasSw = 'serviceWorker' in navigator;
    const hasPush = 'PushManager' in window;
    const hasNotif = 'Notification' in window;

    isPushSupported.value = hasSw && hasPush && hasNotif;
    permissionState.value = hasNotif ? Notification.permission : 'unsupported';

    const ua = navigator.userAgent || '';
    const isIos = /iPhone|iPad|iPod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const isStandalone = window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;
    isIosNeedsInstall.value = isIos && !isStandalone && !isPushSupported.value;
}

async function syncLocalPushSubscriptionState() {
    detectCapabilities();
    if (!isPushSupported.value) {
        isPushSubscribed.value = false;
        return;
    }

    try {
        const registration = await navigator.serviceWorker.getRegistration('/');
        if (!registration) {
            isPushSubscribed.value = false;
            return;
        }
        const sub = await registration.pushManager.getSubscription();
        isPushSubscribed.value = Boolean(sub);
    } catch {
        isPushSubscribed.value = false;
    }
}

function applyServerState(data, { triggerAlert = false } = {}) {
    if (!data || typeof data !== 'object') {
        return;
    }

    const nextUnread = Number(data.unread_total ?? 0);
    const nextConversations = Number(data.unread_conversations ?? 0);
    const nextLatestAt = data.latest_inbound_at || null;
    const nextLatestActivityAt = data.latest_activity_at || null;
    const nextLatestMessageId = typeof data.latest_message_id === 'number' ? data.latest_message_id : null;
    const nextLatestId = data.latest_conversation_id ?? null;

    const isNewerInbound = Boolean(
        (nextLatestAt && (!latestInboundAt.value || Date.parse(nextLatestAt) > Date.parse(latestInboundAt.value)))
        || nextUnread > unreadTotal.value
    );
    const isNewerActivity = Boolean(
        (nextLatestMessageId !== null && nextLatestMessageId > latestMessageId.value)
        || (nextLatestActivityAt && (!latestActivityAt.value || Date.parse(nextLatestActivityAt) > Date.parse(latestActivityAt.value)))
    );

    unreadTotal.value = nextUnread;
    unreadConversations.value = nextConversations;
    if (nextLatestAt) {
        latestInboundAt.value = nextLatestAt;
    }
    if (nextLatestActivityAt) {
        latestActivityAt.value = nextLatestActivityAt;
    }
    if (nextLatestMessageId !== null) {
        latestMessageId.value = Math.max(latestMessageId.value, nextLatestMessageId);
    }
    latestConversationId.value = nextLatestId;

    if (typeof data.webpush_enabled === 'boolean') {
        webpushEnabled.value = data.webpush_enabled;
    }
    if (typeof data.vapid_public_key === 'string') {
        vapidPublicKey.value = data.vapid_public_key;
    }
    if (typeof data.subscribed_devices_count === 'number') {
        subscribedDevicesCount.value = data.subscribed_devices_count;
    }

    if (triggerAlert && baselineReady) {
        if (isNewerInbound) {
            playNotificationTone();
        }
        if (isNewerInbound || isNewerActivity) {
            inboundListeners.forEach((cb) => {
                try {
                    cb(data);
                } catch {
                    // Ignorar errores de listener individual
                }
            });
        }
    }

    baselineReady = true;
}

function hydrateFromSharedProps(shared) {
    if (!shared) {
        return;
    }

    if (!initialized) {
        initialized = true;
        soundEnabled.value = loadSoundPreference();
        bindAudioUnlock();
        detectCapabilities();
    }

    applyServerState(shared, { triggerAlert: false });
}

function setUnreadCount(count) {
    unreadTotal.value = Math.max(0, Number(count ?? 0));
}

async function pollNotificationState() {
    if (!pollActive || pollInFlight || typeof document === 'undefined' || document.visibilityState !== 'visible') {
        return;
    }

    pollInFlight = true;
    try {
        const { data } = await window.axios.get(route('admin.crm.notification-state'));
        applyServerState(data, { triggerAlert: true });
    } catch {
        // Silencioso para evitar ruido si expira sesión o hay corte temporal
    } finally {
        pollInFlight = false;
    }
}

function handleVisibilityChange() {
    if (document.visibilityState === 'visible' && pollActive) {
        pollNotificationState();
    }
}

function restartPollTimer() {
    if (typeof window === 'undefined' || !pollActive) {
        return;
    }

    if (pollTimer) {
        window.clearInterval(pollTimer);
    }

    const interval = fastPollingEnabled ? POLL_INTERVAL_CRM_MS : POLL_INTERVAL_MS;
    pollTimer = window.setInterval(() => {
        pollNotificationState();
    }, interval);
}

function setFastPolling(enabled) {
    const next = Boolean(enabled);
    if (fastPollingEnabled === next) {
        return;
    }
    fastPollingEnabled = next;
    restartPollTimer();
}

function startPolling() {
    if (typeof window === 'undefined') {
        return;
    }

    activeConsumers += 1;
    pollActive = true;

    if (!visibilityBound) {
        visibilityBound = true;
        document.addEventListener('visibilitychange', handleVisibilityChange);
    }

    if (!pollTimer) {
        restartPollTimer();
    }

    syncLocalPushSubscriptionState();
}

function stopPolling() {
    activeConsumers = Math.max(0, activeConsumers - 1);
    if (activeConsumers > 0) {
        return;
    }

    pollActive = false;
    if (pollTimer) {
        window.clearInterval(pollTimer);
        pollTimer = null;
    }
    if (visibilityBound && typeof document !== 'undefined') {
        document.removeEventListener('visibilitychange', handleVisibilityChange);
        visibilityBound = false;
    }
}

function toggleSound() {
    soundEnabled.value = !soundEnabled.value;
    saveSoundPreference(soundEnabled.value);
    if (soundEnabled.value) {
        playNotificationTone();
    }
}

function onNewInbound(callback) {
    inboundListeners.add(callback);
    return () => {
        inboundListeners.delete(callback);
    };
}

function clearFeedback() {
    pushFeedback.value = '';
    pushError.value = '';
}

async function enablePush() {
    clearFeedback();
    detectCapabilities();

    if (!webpushEnabled.value || !vapidPublicKey.value) {
        pushError.value = 'Faltan configurar las llaves VAPID en el servidor (.env).';
        return false;
    }

    if (!isPushSupported.value) {
        pushError.value = isIosNeedsInstall.value
            ? 'En iPhone/iPad agrega este sitio a tu pantalla de inicio desde Safari para activar alertas Push.'
            : 'Este navegador no soporta notificaciones Push Web.';
        return false;
    }

    pushBusy.value = true;
    let step = 'permiso';
    try {
        const permission = await Notification.requestPermission();
        permissionState.value = permission;

        if (permission !== 'granted') {
            pushError.value = 'Debes permitir notificaciones en tu navegador para recibir alertas.';
            return false;
        }

        step = 'service-worker';
        await navigator.serviceWorker.register('/sw.js', { scope: '/' });
        const registration = await navigator.serviceWorker.ready;

        if (!registration || !registration.pushManager) {
            throw new Error('El Service Worker activo no expone PushManager.');
        }

        step = 'suscripcion-navegador';
        const appServerKey = urlBase64ToUint8Array(vapidPublicKey.value);
        let subscription = await registration.pushManager.getSubscription();
        if (!subscription) {
            try {
                subscription = await registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: appServerKey,
                });
            } catch (subscribeErr) {
                if (subscribeErr?.name === 'InvalidStateError') {
                    const stale = await registration.pushManager.getSubscription();
                    if (stale) {
                        await stale.unsubscribe().catch(() => {});
                    }
                    subscription = await registration.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: appServerKey,
                    });
                } else {
                    throw subscribeErr;
                }
            }
        }

        step = 'claves-navegador';
        const json = subscription.toJSON();
        const endpoint = json?.endpoint || subscription.endpoint || '';
        const p256dh = json?.keys?.p256dh || arrayBufferToBase64Url(subscription.getKey?.('p256dh'));
        const auth = json?.keys?.auth || arrayBufferToBase64Url(subscription.getKey?.('auth'));

        if (!endpoint || !p256dh || !auth) {
            throw new Error('La suscripción del navegador no incluyó endpoint o claves de cifrado completas.');
        }

        const encodings = window.PushManager?.supportedContentEncodings;
        const encoding = Array.isArray(encodings) && encodings.length > 0 ? encodings[0] : 'aes128gcm';

        step = 'servidor';
        const { data } = await window.axios.post(route('admin.crm.push.subscribe'), {
            endpoint,
            keys: { p256dh, auth },
            content_encoding: encoding,
            device_label: detectDeviceLabel(),
        });

        isPushSubscribed.value = true;
        if (typeof data?.subscribed_devices_count === 'number') {
            subscribedDevicesCount.value = data.subscribed_devices_count;
        }
        pushFeedback.value = data?.message || 'Alertas Push activadas en este dispositivo.';
        return true;
    } catch (error) {
        console.error('[JC CRM Push]', step, error);
        pushError.value = formatPushError(error, step);
        return false;
    } finally {
        pushBusy.value = false;
    }
}

async function disablePush() {
    clearFeedback();
    pushBusy.value = true;

    try {
        const registration = await navigator.serviceWorker.getRegistration('/');
        const subscription = registration ? await registration.pushManager.getSubscription() : null;

        if (subscription) {
            const endpoint = subscription.endpoint;
            await window.axios.delete(route('admin.crm.push.unsubscribe'), {
                data: { endpoint },
            }).catch(() => {});

            await subscription.unsubscribe().catch(() => {});
        }

        isPushSubscribed.value = false;
        subscribedDevicesCount.value = Math.max(0, subscribedDevicesCount.value - 1);
        pushFeedback.value = 'Alertas Push desactivadas en este dispositivo.';
        return true;
    } catch (error) {
        pushError.value = error?.response?.data?.message || 'No se pudieron desactivar las notificaciones Push.';
        return false;
    } finally {
        pushBusy.value = false;
    }
}

async function sendTestPush() {
    clearFeedback();
    pushBusy.value = true;

    try {
        const { data } = await window.axios.post(route('admin.crm.push.test'));
        if (data?.ok) {
            pushFeedback.value = data.message || 'Notificación de prueba enviada.';
            return true;
        }
        pushError.value = data?.message || 'No se pudo enviar la notificación de prueba.';
        return false;
    } catch (error) {
        pushError.value = error?.response?.data?.message || 'No se pudo enviar la notificación de prueba.';
        if (typeof error?.response?.data?.expired_removed === 'number' && error.response.data.expired_removed > 0) {
            await syncLocalPushSubscriptionState();
        }
        return false;
    } finally {
        pushBusy.value = false;
    }
}

export function useCrmNotifications() {
    return {
        unreadTotal,
        unreadConversations,
        latestInboundAt,
        latestActivityAt,
        latestMessageId,
        latestConversationId,
        webpushEnabled,
        vapidPublicKey,
        subscribedDevicesCount,
        isPushSupported,
        isIosNeedsInstall,
        permissionState,
        isPushSubscribed,
        pushBusy,
        pushFeedback,
        pushError,
        soundEnabled,
        hydrateFromSharedProps,
        setUnreadCount,
        setFastPolling,
        startPolling,
        stopPolling,
        pollNotificationState,
        toggleSound,
        playNotificationTone,
        onNewInbound,
        enablePush,
        disablePush,
        sendTestPush,
        clearFeedback,
    };
}
