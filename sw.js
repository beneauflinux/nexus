/**
 * NEXUS Arcade – Service Worker
 * =========================================================
 * Aufgaben:
 *  - Statische Assets (CSS/JS/Bilder) cachen → schneller Start als App
 *  - Seiten (Navigationen): immer frisch vom Netz; offline nur ausdrücklich
 *    markierte Gastseiten aus dem Cache
 *  - API-Aufrufe: NIEMALS cachen (Sessions, Punkte, 1v1-Züge!)
 *
 * Die Version kommt aus der Registrierungs-URL (?v=<jüngste Asset-Änderung>,
 * gesetzt in includes/header.php über asset_version()). Ändert sich ein Asset,
 * registriert sich der Worker unter einer neuen URL, legt einen neuen Cache an
 * und wirft den alten beim Aktivieren weg – ohne dass jemand eine Zahl
 * von Hand hochzählen muss.
 */
'use strict';

const VERSION = (function () {
  try {
    return new URL(self.location.href).searchParams.get('v') || 'dev';
  } catch (e) {
    return 'dev';
  }
})();
const STATIC_CACHE = 'nexus-static-' + VERSION;

// Assets selbst werden beim ersten Abruf gecacht (mit ihrer ?v=-URL).
const PRECACHE = [
  './games/meowdoku/bank.js',
  './games/connect-tracks/bank.js',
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

  // Seitenaufrufe: network-first. Nur ausdrücklich als offline-cachebar
  // markierte Gastseiten werden abgelegt; angemeldete Seiten nie.
  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req)
        .then((res) => {
          if (res.ok && res.type === 'basic' && res.headers.get('x-offline-cache') === '1') {
            const copy = res.clone();
            caches.open(STATIC_CACHE).then((cache) => cache.put(req, copy));
          }
          return res;
        })
        .catch(async () => {
          const cached = await caches.match(req);
          if (cached && cached.headers.get('x-offline-cache') === '1') return cached;
          return new Response('Offline – bitte Verbindung herstellen.', {
            status: 503,
            headers: { 'Content-Type': 'text/plain; charset=utf-8' },
          });
        })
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
