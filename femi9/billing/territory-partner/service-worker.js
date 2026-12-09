// Minimal PWA service worker — installability only.
// Deliberately does NOT cache pages or API responses: this app shows live
// billing/invoice/stock data, and a cached response could be shown as if
// current. It only exists so the browser treats the app as installable.
self.addEventListener('install', (e) => {
  self.skipWaiting();
});

self.addEventListener('activate', (e) => {
  self.clients.claim();
});

// Pass every request straight to the network — no offline cache.
// 2026-12-08 fix: Chrome sometimes dispatches a fetch event whose request
// has cache:'only-if-cached' paired with a mode other than 'same-origin'
// (seen on back/forward navigations and some reloads) — handing that
// exact combination to a plain fetch() throws "TypeError: Failed to
// fetch" every time, which surfaced as the whole page failing to load
// (console: "FetchEvent ... resulted in a network error response").
// Letting the browser handle those requests itself (not calling
// respondWith at all) avoids the throw; every normal request is
// unaffected and still passes straight through as before.
self.addEventListener('fetch', (e) => {
  if (e.request.cache === 'only-if-cached' && e.request.mode !== 'same-origin') {
    return;
  }
  e.respondWith(fetch(e.request));
});
