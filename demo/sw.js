// Caches the demo's own files after the first visit so it works offline. Nothing else is ever fetched.
const CACHE = 'chama-ledger-demo-v2';
const FILES = [
  './', 'index.html', 'styles.css', 'favicon.svg',
  'src/app.js', 'src/store.js', 'src/seed.js',
  'src/domain/errors.js', 'src/domain/dates.js', 'src/domain/money.js', 'src/domain/phone.js', 'src/domain/text.js', 'src/domain/mt.js',
  'src/domain/state.js', 'src/domain/ledger.js', 'src/domain/contributions.js', 'src/domain/loans.js', 'src/domain/rotation.js', 'src/domain/mpesa.js', 'src/domain/prompts.js',
  'src/gateway/config.js', 'src/gateway/client.js', 'src/gateway/watch.js',
  'src/ui/dom.js', 'src/ui/common.js', 'src/ui/overview.js', 'src/ui/pay.js', 'src/ui/loans.js', 'src/ui/rotation.js', 'src/ui/mpesa.js', 'src/ui/prompt.js',
  'src/ui/members.js', 'src/ui/books.js', 'src/ui/about.js',
];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((c) => c.addAll(FILES)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (event) => {
  event.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.method !== 'GET' || url.origin !== location.origin) return;
  event.respondWith(fetch(event.request).then((res) => {
    const copy = res.clone();
    caches.open(CACHE).then((c) => c.put(event.request, copy));
    return res;
  }).catch(() => caches.match(event.request, { ignoreSearch: true }).then((hit) => hit ?? caches.match('index.html'))));
});
