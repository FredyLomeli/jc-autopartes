/* Service Worker exclusivo para notificaciones Push Web del CRM JC Autopartes.
 * Sin handler de fetch para no interferir con sesiones, CSRF ni stock en vivo. */

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', (event) => {
    let data = {};

    if (event.data) {
        try {
            data = event.data.json();
        } catch {
            data = { body: event.data.text() };
        }
    }

    const title = data.title || 'JC Autopartes · CRM WhatsApp';
    const options = {
        body: data.body || 'Tienes un nuevo mensaje en la bandeja CRM.',
        icon: '/pwa-icon-192.png',
        badge: '/pwa-icon-192.png',
        tag: data.tag || 'jc-crm-notification',
        renotify: true,
        data: {
            url: data.url || '/admin/crm',
            conversation_id: data.conversation_id || null,
        },
    };

    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const targetUrl = event.notification?.data?.url || '/admin/crm';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
            for (const client of clientList) {
                try {
                    const clientUrl = new URL(client.url);
                    if (clientUrl.origin === self.location.origin && clientUrl.pathname.startsWith('/admin')) {
                        if ('navigate' in client) {
                            client.navigate(targetUrl);
                        }
                        return client.focus();
                    }
                } catch {
                    // Continuar buscando ventana coincidente
                }
            }

            if (self.clients.openWindow) {
                return self.clients.openWindow(targetUrl);
            }

            return undefined;
        })
    );
});
