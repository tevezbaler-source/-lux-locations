/* Otel paneli: telefona yüklenen uygulama için hizmet çalışanı.
   Veri (api.php) ve belgeler her zaman internetten gelir; yalnız uygulamanın kendi dosyaları önbelleğe alınır,
   böylece panel hızlı açılır ve internet yokken "Bağlantı yok" sayfası görünür. */
const CACHE = 'lx-panel-v1';
const SHELL = ['assets/icon-192.png', 'assets/logo.jpg', 'manifest.json'];
self.addEventListener('install', (e) => { e.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting())); });
self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((ks) => Promise.all(ks.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});
const OFFLINE = `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Bağlantı yok</title>
<body style="font-family:system-ui,sans-serif;background:#eef2f6;color:#1d2730;display:flex;align-items:center;justify-content:center;min-height:90vh;text-align:center;padding:20px">
<div><img src="assets/icon-192.png" width="72" height="72" style="border-radius:16px"><h2>İnternet bağlantısı yok</h2><p>Panel kayıtları internetten okur. Bağlantı gelince tekrar deneyin.</p>
<button onclick="location.reload()" style="font:inherit;padding:12px 22px;border-radius:999px;border:0;background:#3a5f78;color:#fff">Tekrar dene</button></div>`;
self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== location.origin) return;
  // Sayfa açılışı: önce internet; yoksa bağlantı yok sayfası
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } })));
    return;
  }
  // Uygulama dosyaları (css, js, görseller): önce internet, olmazsa önbellek
  if (/\/assets\//.test(url.pathname)) {
    e.respondWith(fetch(req).then((r) => { if (r.ok) { const c = r.clone(); caches.open(CACHE).then((ca) => ca.put(req, c)); } return r; }).catch(() => caches.match(req)));
  }
});
