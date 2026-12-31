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

// No fetch handler: this worker only exists so the browser treats the app
// as installable. A fetch listener here previously caused "TypeError:
// Failed to fetch" / "FetchEvent ... resulted in a network error response"
// on ordinary same-origin AJAX calls (e.g. get-shop-list-by-district.php
// from shop-invoice-add.php silently leaving the Shop Name dropdown empty,
// 2026-12-22) as well as back/forward-navigation requests (the narrower
// 2026-12-08 fix above, now superseded) — re-calling fetch(request) inside
// respondWith() is inherently fragile once more than one of this app's
// per-section service workers are alive in the same browser profile.
// company/service-worker.js dropped its fetch handler for the same reason
// first; omitting it here too means every request goes straight to the
// network, untouched, exactly like a page with no service worker at all.
