/* NightLifeBD service worker: offline static shell ONLY (never caches private emergency PII or API responses) */
const VERSION = 'nl-v9';
const PRECACHE = ['/offline', '/js/sos.js', '/js/nl-map.js?v=8', '/manifest.webmanifest', '/icons/icon-192.png'];

function isCacheableStaticAsset(url) {
    return /^\/(build|js|icons)\//.test(url.pathname) || PRECACHE.includes(url.pathname);
}

function canStoreResponse(res) {
    if (!res || !res.ok || res.type !== 'basic') {
        return false;
    }
    const cc = (res.headers.get('cache-control') || '').toLowerCase();
    return !cc.includes('no-store') && !cc.includes('private');
}

self.addEventListener('install', event => {
    event.waitUntil(caches.open(VERSION).then(c => c.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', event => {
    event.waitUntil(
        caches.keys().then(keys => Promise.all(keys.filter(k => k !== VERSION).map(k => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('message', event => {
    if (event.data && event.data.type === 'CLEAR_USER_CACHE') {
        event.waitUntil(
            caches.keys().then(keys => Promise.all(keys.map(k => caches.open(k).then(cache =>
                Promise.all(['/api/emergency-data', '/sos', '/api/nearest', '/api/nearest-vendors'].map(p => cache.delete(p)))
            ))))
        );
    }
});

async function staleWhileRevalidate(req) {
    const cache = await caches.open(VERSION);
    const cached = await cache.match(req);
    const fetching = fetch(req).then(res => {
        if (canStoreResponse(res)) {
            cache.put(req, res.clone());
        }
        return res;
    }).catch(() => cached);
    return cached || fetching;
}

self.addEventListener('fetch', event => {
    const req = event.request;
    if (req.method !== 'GET') return;
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;

    // Never intercept or cache private emergency endpoints, /sos HTML, or API data in shared SW caches.
    if (url.pathname === '/api/emergency-data' || url.pathname === '/sos' || url.pathname.startsWith('/api/')) {
        return;
    }

    if (isCacheableStaticAsset(url)) {
        event.respondWith(staleWhileRevalidate(req));
    } else if (req.mode === 'navigate') {
        event.respondWith(fetch(req).catch(() => caches.match('/offline')));
    }
});
