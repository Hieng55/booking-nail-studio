const CACHE_NAME = 'royal-nails-shell-v34';
const APP_SHELL = [
  './', './index.html', './assets/css/style.css?v=34', './assets/js/app.js?v=34', './assets/js/morph-nav.js?v=34', './assets/vendor/sweetalert2/sweetalert2.min.css?v=34', './assets/vendor/sweetalert2/sweetalert2.all.min.js?v=34',
  './manifest.webmanifest', './assets/icons/app-icon.svg', './assets/icons/app-icon-192.png', './assets/icons/app-icon-512.png', './assets/images/nail-studio-logo.png', './assets/images/ivory-gold-floral-background.png',
  './assets/icons/app-icon-maskable.svg', './assets/icons/app-icon-192.svg'
];

self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE_NAME).then(cache => cache.addAll(APP_SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(key => key !== CACHE_NAME).map(key => caches.delete(key)))).then(() => self.clients.claim()));
});

self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.pathname.endsWith('/api.php') || url.pathname.endsWith('api.php')) return;
  if (request.mode === 'navigate') {
    event.respondWith(fetch(request).catch(() => caches.match('./index.html')));
    return;
  }
  if (url.origin === self.location.origin) {
    event.respondWith(caches.match(request).then(cached => cached || fetch(request).then(response => {
      if (response.ok) caches.open(CACHE_NAME).then(cache => cache.put(request, response.clone()));
      return response;
    })));
  }
});
