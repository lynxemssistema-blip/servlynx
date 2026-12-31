const CACHE_NAME = 'servlynx-drive-v1.0.25';
const APP_SHELL = ['./', './index.html', './styles.css?v=1.0.25', './landing.css?v=1.0.25', './app.js?v=1.0.25', './manifest.json', './icon.svg', './lynx-logo-forest.svg', './lynx-mark.png'];

self.addEventListener('message', (event) => {
  if (event.data === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('install', (event) => {
  self.skipWaiting();
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => cache.addAll(APP_SHELL)).catch(() => {})
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.method !== 'GET') return;
  if (url.pathname.endsWith('api.php') || url.pathname.includes('/dav.php') || url.pathname === '/dav' || url.pathname.startsWith('/dav/')) {
    return; // Nunca interceptar streaming, range ou API dinamica
  }
  event.respondWith(
    fetch(event.request)
      .then((res) => {
        if (res && res.status === 200 && res.type === 'basic') {
          const copy = res.clone();
          caches.open(CACHE_NAME).then((cache) => cache.put(event.request, copy)).catch(() => {});
        }
        return res;
      })
      .catch(() => caches.match(event.request))
  );
});
