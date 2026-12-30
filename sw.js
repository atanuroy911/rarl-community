/*
 * RARL Community — service worker.
 * - Pages: network first (always fresh, works signed in), falling back to the
 *   last copy of that page, then to offline.html.
 * - Static files (icons, images, CSS/JS, fonts, Font Awesome):
 *   served from cache and refreshed in the background.
 * - Pages asked for early by assets/fast-nav.js are kept in memory for a few
 *   seconds and used for the click that follows (Safari and Firefox).
 * - Never touches /admin/, form posts, sign-in/out, downloads of personal
 *   documents, or Google Translate.
 * Bump VERSION to roll out changes; old caches are deleted on activate.
 */
const VERSION = 'rarl-v7';
const STATIC = VERSION + '-static';
const PAGES = VERSION + '-pages';
const PRECACHE = ['offline.html', 'assets/icons/icon-192.png', 'assets/icons/icon-512.png', 'assets/rarl-mark.svg', 'manifest.webmanifest'];
const NEVER = /\/admin\/|\/(login|logout|impersonate|deploy-extract|download-cert|roster-pdf|slide|embed|talk|unsubscribe)\.php|translate\.google|translate\.googleapis|[?&]ics=/;
const STATIC_HOSTS = ['cdnjs.cloudflare.com', 'fonts.googleapis.com', 'fonts.gstatic.com', 'cdn.jsdelivr.net', 'unpkg.com'];

// Page address → { at, page: Promise<Response|null> }. Each copy is used once.
const warm = new Map();
const WARM_MS = 15000;
function warmPage(address) {
  const url = new URL(address);
  if (url.origin !== location.origin || NEVER.test(url.href)) return Promise.resolve();
  for (const [k, v] of warm) if (Date.now() - v.at > WARM_MS) warm.delete(k);
  if (warm.has(url.href)) return Promise.resolve();
  const page = fetch(url.href, { credentials: 'same-origin', headers: { 'X-Rarl-Early': '1' } })
    .then((res) => (res.ok && !res.redirected && res.type === 'basic' ? res : null)).catch(() => null);
  warm.set(url.href, { at: Date.now(), page });
  return page;
}
function takeWarm(address) {
  const hit = warm.get(address);
  warm.delete(address);
  return hit && Date.now() - hit.at < WARM_MS ? hit.page : Promise.resolve(null);
}

self.addEventListener('install', (e) => {
  // Precache is best-effort: an unavailable cache (private mode) must not block install.
  e.waitUntil(caches.open(STATIC).then((c) => c.addAll(PRECACHE)).catch(() => {}).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys()
    .then((keys) => Promise.all(keys.filter((k) => !k.startsWith(VERSION)).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  // Anything saved or signed out makes the early copies out of date.
  if (req.method !== 'GET' || /\/logout\.php/.test(req.url)) warm.clear();
  if (req.method !== 'GET' || NEVER.test(req.url)) return;
  const url = new URL(req.url);

  if (req.mode === 'navigate') {
    e.respondWith(takeWarm(req.url).then((early) => early || fetch(req)).then((res) => {
      // Keep a copy of member pages for offline reading (only real pages, not redirects).
      if (res.ok && res.type === 'basic' && !res.redirected) { const copy = res.clone(); caches.open(PAGES).then((c) => c.put(req, copy)).catch(() => {}); }
      return res;
    }).catch(() => caches.match(req).then((hit) => hit || caches.match('offline.html')).catch(() => Response.error())));
    return;
  }

  const sameOriginStatic = url.origin === location.origin && /\.(png|jpe?g|webp|gif|svg|ico|css|js|woff2?|webmanifest)$/i.test(url.pathname);
  if (sameOriginStatic || STATIC_HOSTS.includes(url.hostname)) {
    // Cache is an optimisation only: any cache failure falls straight back to the network.
    e.respondWith(caches.open(STATIC).then((c) => c.match(req).then((hit) => {
      const fresh = fetch(req).then((res) => { if (res.ok || res.type === 'opaque') c.put(req, res.clone()).catch(() => {}); return res; }).catch(() => hit);
      return hit || fresh;
    })).catch(() => fetch(req)));
  }
});

// Signing out: the page posts this so a shared device doesn't keep member pages.
self.addEventListener('message', (e) => {
  if (e.data === 'clear-pages') { warm.clear(); caches.delete(PAGES).catch(() => {}); }
  if (e.data && e.data.warm) e.waitUntil(warmPage(e.data.warm));
});
