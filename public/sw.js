// Only the offline page and the fingerprinted /assets/* files are cached. Pages and API answers are
// never stored: they are per-user, and a shared device must not keep another person's articles.
const CACHE = 'zunaflux-static-v1';
const OFFLINE_URL = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.add(new Request(new URL(OFFLINE_URL, self.location.origin).href, { cache: 'reload' }))).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(caches.keys()
        .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
        .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // Pages: network first, the offline page only when the network is unreachable.
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL).then((cached) => cached || Response.error())));
        return;
    }
    // Fingerprinted assets: cache first.
    if (url.pathname.startsWith('/assets/')) {
        event.respondWith(caches.match(request).then((cached) => cached || fetch(request).then((response) => {
            if (response.ok && response.type === 'basic') {
                const copy = response.clone();
                event.waitUntil(caches.open(CACHE).then((cache) => cache.put(request, copy)));
            }

            return response;
        })));
    }
});

self.addEventListener('push', (event) => {
    let data = {};
    try { data = event.data ? event.data.json() : {}; } catch (_) { /* use generic text */ }
    // The server normally sends a localized body; this fallback follows the browser language.
    const fallbacks = { fr: 'Votre veille a été actualisée.', en: 'Your feeds have been updated.', de: 'Ihre Feeds wurden aktualisiert.' };
    const language = String(self.navigator?.language ?? 'fr').slice(0, 2).toLowerCase();
    const body = typeof data.body === 'string' ? data.body : (fallbacks[language] ?? fallbacks.en);
    event.waitUntil(self.registration.showNotification('Zunaflux', {
        body,
        icon: '/images/icone-pwa-192.png',
        tag: typeof data.tag === 'string' ? data.tag : 'zunaflux',
        data: { url: '/articles' },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    // Only same-origin targets: the payload must never send the user elsewhere.
    let target = new URL('/articles', self.location.origin);
    try {
        const requested = new URL(event.notification.data?.url || '/articles', self.location.origin);
        if (requested.origin === self.location.origin) target = requested;
    } catch (_) { /* keep the default target */ }
    event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then((windows) => {
        const existing = windows.find((client) => new URL(client.url).origin === self.location.origin && 'focus' in client);
        if (!existing) return clients.openWindow(target.href);

        return existing.focus().then((client) => (new URL(client.url).pathname === target.pathname || !('navigate' in client) ? client : client.navigate(target.href)));
    }));
});
