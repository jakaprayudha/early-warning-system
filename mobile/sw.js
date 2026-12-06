// Service worker EWS Monitor. Versi build dan daftar aset diisi server (app/mobile.php).
const BUILD = '__BUILD__';
const CACHE = 'ews-mobile-' + BUILD;
const SHELL = '/?page=mobile';
const ASSETS = __ASSETS__;

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((cache) => cache.addAll([SHELL, ...ASSETS]))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key.startsWith('ews-mobile-') && key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim())
    );
});

const pageOf = (url) => url.searchParams.get('page') || 'home';

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;
    const page = pageOf(url);

    // Kerangka aplikasi: jaringan dulu (agar pembaruan cepat masuk), cadangan dari cache saat luring.
    if (request.mode === 'navigate' && page === 'mobile') {
        event.respondWith(
            fetch(request)
                .then((response) => {
                    if (response.ok) {
                        const copy = response.clone();
                        caches.open(CACHE).then((cache) => cache.put(SHELL, copy));
                    }
                    return response;
                })
                .catch(() => caches.match(SHELL))
        );
        return;
    }

    // Aset berversi: cache dulu.
    if (page === 'mobile-asset') {
        event.respondWith(
            caches.match(request).then((hit) => hit || fetch(request).then((response) => {
                if (response.ok && url.searchParams.has('v')) {
                    const copy = response.clone();
                    caches.open(CACHE).then((cache) => cache.put(request, copy));
                }
                return response;
            }))
        );
    }
    // Data (feed/API) tidak disimpan service worker: aplikasi menyimpan data terakhir sendiri.
});

// Push dari server (app/push.php): peringatan kenaikan level & peringatan dini prediksi, juga saat aplikasi tertutup.
const ICON = '/?page=mobile-asset&f=icons/icon-192.png';
self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (error) {
        data = { body: event.data ? event.data.text() : '' };
    }
    const level = data.level || 'normal';
    event.waitUntil(self.registration.showNotification(data.title || 'EWS Monitor', {
        body: data.body || '',
        tag: data.tag || 'ews',
        renotify: true,
        icon: ICON,
        badge: ICON,
        timestamp: data.at ? data.at * 1000 : Date.now(),
        requireInteraction: level === 'alert' || level === 'warning',
        vibrate: level === 'warning' ? [300, 120, 300, 120, 300] : [200],
        data: { url: data.url || SHELL },
    }));
});

// Langganan diganti browser: daftarkan ulang ke server dengan kunci yang sama.
self.addEventListener('pushsubscriptionchange', (event) => {
    event.waitUntil(
        fetch('/?page=mobile-api&action=push-key', { credentials: 'same-origin' })
            .then((response) => response.json())
            .then((info) => self.registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: Uint8Array.from(atob(info.public_key.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((info.public_key.length + 3) % 4)), (c) => c.charCodeAt(0)),
            }))
            .then((subscription) => fetch('/?page=mobile-api&action=push-subscribe', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-EWS-App': '1' },
                body: JSON.stringify(subscription.toJSON()),
            }))
            .catch(() => {})
    );
});

// Klik notifikasi peringatan: buka/fokuskan aplikasi pada stasiun terkait.
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = (event.notification.data && event.notification.data.url) || SHELL;
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
            for (const client of list) {
                if (new URL(client.url).searchParams.get('page') === 'mobile') {
                    client.navigate(target).catch(() => {});
                    return client.focus();
                }
            }
            return self.clients.openWindow(target);
        })
    );
});
