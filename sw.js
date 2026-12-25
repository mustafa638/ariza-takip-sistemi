const CACHE_NAME = 'servismasasi-pwa-v1';
const STATIC_ASSETS = [
  'assets/css/panel.css',
  'assets/js/app.js',
  'assets/img/pwa-icon.svg',
  'manifest.json'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS)).catch(() => {})
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k)))
    )
  );
  self.clients.claim();
});

// Ağ öncelikli (Network-First): Dinamik PHP oturumlarını asla eski önbellekten döndürmez
self.addEventListener('fetch', (event) => {
  if (event.request.method !== 'GET') return;
  const url = new URL(event.request.url);
  if (url.origin !== self.location.origin) return;

  const statikMi = /\.(css|js|svg|png|jpg|jpeg|webp|json)$/i.test(url.pathname);
  if (!statikMi) return;

  event.respondWith(
    fetch(event.request)
      .then((res) => {
        if (res && res.status === 200) {
          const klon = res.clone();
          caches.open(CACHE_NAME).then((c) => c.put(event.request, klon)).catch(() => {});
        }
        return res;
      })
      .catch(() => caches.match(event.request))
  );
});
