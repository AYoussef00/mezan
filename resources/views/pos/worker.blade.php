// Mezan point-of-sale service worker ({{ $version }}).
// The terminal opens without a network: its page, scripts, styles and fonts
// are served from this cache. API calls are never cached; the app queues them.
const CACHE = 'mezan-pos-{{ $version }}';
const SHELL = @json($shell);
const SCOPE = @json($scope);
const PRECACHE = @json(array_values($assets));

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE);
        await Promise.all([SHELL, ...PRECACHE].map(async (url) => {
            try {
                const response = await fetch(url, { credentials: 'same-origin', cache: 'no-cache' });
                if (response.ok && !response.redirected) {
                    await cache.put(url, response);
                }
            } catch (error) {
                // A missing asset must not block installation; it is cached on first use.
            }
        }));
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const names = await caches.keys();
        await Promise.all(names.filter((name) => name.startsWith('mezan-pos-') && name !== CACHE).map((name) => caches.delete(name)));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith(SCOPE + 'api/')) {
        return;
    }

    if (request.mode === 'navigate' && url.pathname.startsWith(SCOPE)) {
        event.respondWith((async () => {
            try {
                const response = await fetch(request);
                if (response.ok && !response.redirected) {
                    const cache = await caches.open(CACHE);
                    await cache.put(SHELL, response.clone());
                }
                return response;
            } catch (error) {
                return (await caches.match(SHELL)) || Response.error();
            }
        })());
        return;
    }

    if (url.pathname.startsWith('/build/') || url.pathname.startsWith('/fonts/') || /\.(png|svg|ico|woff2?|jpg|jpeg|webp)$/.test(url.pathname)) {
        event.respondWith((async () => {
            const cached = await caches.match(request);
            if (cached) {
                return cached;
            }
            const response = await fetch(request);
            if (response.ok) {
                const cache = await caches.open(CACHE);
                await cache.put(request, response.clone());
            }
            return response;
        })());
    }
});
