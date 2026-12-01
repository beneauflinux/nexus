/**
 * NEXUS Arcade – Service Worker
 * =========================================================
 * Aufgaben:
 *  - Statische Assets (CSS/JS/Bilder) cachen → schneller Start als App
 *  - Seiten (Navigationen): immer frisch vom Netz, Offline-Fallback auf Startseite
 *  - API-Aufrufe: NIEMALS cachen (Sessions, Punkte, 1v1-Züge!)
 *
 * WICHTIG bei neuen Releases: VERSION erhöhen (z. B. 'v2'), damit
 * alte Cache-Einträge beim nächsten Besuch verworfen werden.
 */
'use strict';

const VERSION = 'v60';
const STATIC_CACHE = 'nexus-static-' + VERSION;

const PRECACHE = [
  './',
  './assets/css/style.css',
  './assets/js/platform.js',
  './assets/img/icon-192.png',
  './assets/img/icon-512.png',
  './assets/img/apple-touch-icon.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(STATIC_CACHE)
      .then((cache) => cache.addAll(PRECACHE))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== STATIC_CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;

  // Nur GET im gleichen Origin – API/POST/Extern unangetastet lassen
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (url.pathname.includes('/api/')) return; // Sessions & Punkte niemals cachen

  // Seitenaufrufe: network-first mit Offline-Fallback auf die Startseite
  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req)
        .then((res) => {
          const copy = res.clone();
          caches.open(STATIC_CACHE).then((cache) => cache.put(req, copy));
          return res;
        })
        .catch(() =>
          caches.match(req).then((cached) => cached || caches.match('./'))
        )
    );
    return;
  }

  // Statische Assets: cache-first + Background-Aktualisierung
  const isStatic =
    ['style', 'script', 'image', 'font'].includes(req.destination) ||
    /\.(css|js|png|jpe?g|svg|webp|ico|woff2?)$/i.test(url.pathname);
  if (!isStatic) return;

  event.respondWith(
    caches.match(req).then((cached) => {
      const netFetch = fetch(req)
        .then((res) => {
          if (res && res.status === 200 && res.type === 'basic') {
            const copy = res.clone();
            caches.open(STATIC_CACHE).then((cache) => cache.put(req, copy));
          }
          return res;
        })
        .catch(() => cached);
      return cached || netFetch;
    })
  );
});
