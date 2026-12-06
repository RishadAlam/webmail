/* Public assets only. Never store requests by URL pattern or navigation response; push data is shown, never cached. */
const CACHE = 'webmail-public-v4';
const PUBLIC = [
    '/offline.html',
    '/favicon.svg?v=3',
    '/icon-192.png?v=3',
    '/icon-512.png?v=3',
];
self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(PUBLIC)));
});
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter(
                            (key) =>
                                (key.startsWith('webmail-public-') ||
                                    key.startsWith('webmail-public-')) &&
                                key !== CACHE,
                        )
                        .map((key) => caches.delete(key)),
                ),
            ),
    );
});
self.addEventListener('fetch', (event) => {
    const request = event.request,
        url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin) return;
    if (PUBLIC.includes(url.pathname + url.search)) {
        event.respondWith(
            caches
                .open(CACHE)
                .then(
                    async (cache) =>
                        (await cache.match(request)) || fetch(request),
                ),
        );
        return;
    }
    if (request.mode === 'navigate')
        event.respondWith(
            fetch(request).catch(() => caches.match('/offline.html')),
        );
});
self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch {
        data = {};
    }
    const url =
        typeof data.url === 'string' &&
        /^\/(mail|notifications\/messages\/\d+)(\/|$)/.test(data.url)
            ? data.url
            : '/mail';
    event.waitUntil(
        self.registration.showNotification(
            typeof data.title === 'string' && data.title
                ? data.title
                : 'WebMail',
            {
                body: typeof data.body === 'string' ? data.body : 'New mail',
                tag:
                    typeof data.tag === 'string'
                        ? data.tag
                        : 'webmail-new-mail',
                icon: '/icon-192.png?v=3',
                data: { url },
            },
        ),
    );
});
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(
        event.notification.data?.url ?? '/mail',
        self.location.origin,
    );
    if (url.origin !== self.location.origin) return;
    event.waitUntil(
        self.clients
            .matchAll({ type: 'window', includeUncontrolled: true })
            .then((windows) => {
                const open = windows.find(
                    (client) =>
                        new URL(client.url).origin === self.location.origin,
                );
                // Opening in a new window or by message keeps any unsent draft in the existing one.
                if (!open) return self.clients.openWindow(url.pathname);
                open.postMessage({ type: 'webmail-open', url: url.pathname });
                return open.focus();
            }),
    );
});
// No skipWaiting, background sync, private cache, or forced reload.
