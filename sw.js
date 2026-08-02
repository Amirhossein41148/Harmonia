/* Harmonia v3.0 — Service Worker (PWA)
   کش صفحه و فایل‌های اصلی برای راه‌اندازی سریع و استفاده آفلاین.
   نکته: درخواست‌های API/استریم (دارای ?action=) هرگز کش نمی‌شوند. */
const CACHE = 'harmonia-v3';
const CORE = [
  './',
  './index.php',
  './manifest.json',
  './assets/icon-192.png',
  './assets/icon-512.png',
  './router.php'
];

self.addEventListener('install', (e) => {
  e.waitUntil(
    caches.open(CACHE)
      .then((c) => c.addAll(CORE))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  let url;
  try { url = new URL(req.url); } catch (_) { return; }
  if (url.origin !== self.location.origin) return;
  // API ها و استریم صوتی: همیشه شبکه (پشتیبانی Range لازم است)
  if (url.search.includes('action=')) return;

  // صفحه اصلی: network-first (تا نسخه جدید همیشه برسد)، بقیه: cache-first
  if (url.pathname.endsWith('/') || url.pathname.endsWith('index.php')) {
    e.respondWith(
      fetch(req)
        .then((res) => {
          const clone = res.clone();
          caches.open(CACHE).then((c) => c.put(req, clone));
          return res;
        })
        .catch(() => caches.match(req).then((r) => r || caches.match('./')))
    );
  } else {
    e.respondWith(
      caches.match(req).then((r) => r || fetch(req).then((res) => {
        const clone = res.clone();
        caches.open(CACHE).then((c) => c.put(req, clone));
        return res;
      }))
    );
  }
});
