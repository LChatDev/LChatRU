const CACHE = 'lchat-static-20261202-captcha3';
const STATIC = [
  '/assets/captcha.css?v=20261202-1',
  '/assets/captcha.js?v=20261202-3',
  '/assets/productivity.css?v=20261127-1',
  '/assets/productivity.js?v=20261127-1',
  '/assets/discussions.css?v=20261126-1',
  '/assets/discussions.js?v=20261126-1',
  '/assets/community.css?v=20261101-mobile1',
  '/assets/community.js?v=20261127-productivity1',
  '/assets/style.css?v=20261026-login2',
  '/assets/theme.css?v=20261013-glass1',
  '/assets/details.css?v=20261014-path1',
  '/assets/settings.css?v=20261026-settings1',
  '/assets/bots.css?v=20261026-bots1',
  '/assets/weba.css?v=20261029-weba2',
  '/assets/weba-pattern.svg',
  '/assets/aurora.css?v=20261026-replykb1',
  '/assets/message-extra.css?v=20261026-reactions1',
  '/assets/app.js?v=20261202-captcha1',
  '/assets/settings.js?v=20261026-modules1',
  '/assets/bots.js?v=20261026-botcreator1',
  '/assets/weba-ui.js?v=20261029-weba2',
  '/assets/weba-icons.woff2',
  '/assets/favicon.svg',
  '/assets/icon-192.png',
  '/assets/icon-512.png'
];
self.addEventListener('install', event => {
  event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(STATIC)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(key => key.startsWith('lchat-static-') && key !== CACHE).map(key => caches.delete(key)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin || !url.pathname.startsWith('/assets/')) return;
  event.respondWith(caches.match(request).then(cached => cached || fetch(request).then(response => {
    if (response.ok && response.type === 'basic') {
      const copy = response.clone();
      caches.open(CACHE).then(cache => cache.put(request, copy)).catch(() => {});
    }
    return response;
  })));
});
