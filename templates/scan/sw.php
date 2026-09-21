<?php
/**
 * De service worker van de deurscanner.
 *
 * Bewust zonder een enkele PHP-waarde erin: wat hij moet weten (de versie en
 * waar de bestanden staan) leest hij uit zijn eigen adres. Zo is dit bestand
 * voor elke site hetzelfde en hoeft er niets in geschreven te worden.
 *
 * Hij wordt door AppRoute uitgeserveerd en niet rechtstreeks uit de map van
 * de plugin, omdat een service worker alleen mag gaan over paden onder zijn
 * eigen adres, en de scanner staat op /smoothentree/scan/.
 */

if (! defined('ABSPATH')) {
    exit;
}
?>
const params = new URL(self.location.href).searchParams;
const VERSION = params.get('ver') || 'dev';
const CACHE = 'smoothentree-scan-' + VERSION;
const APP = self.registration.scope;

// Alleen bestanden van deze site zelf: een adres van elders in de
// querystring wordt genegeerd.
const base = params.get('assets') || '';
const ASSETS = base.startsWith(self.location.origin + '/')
  ? [base + 'scan.css?ver=' + VERSION, base + 'scan.js?ver=' + VERSION, base + 'vendor/jsqr.js']
  : [];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE)
      .then((cache) => cache.addAll([APP, ...ASSETS]).catch(() => cache.add(APP)))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);

  // API-verzoeken nooit uit de cache: een kaartje kan net zijn ingetrokken.
  if (url.pathname.includes('/smoothentree/scan/v1')) {
    return;
  }

  if (event.request.mode === 'navigate') {
    /*
     * Eerst het net op, en wat er terugkomt meteen in de cache leggen.
     *
     * Zonder dat laatste blijft de offline-kopie staan zoals hij was toen de
     * service worker geinstalleerd werd. Bij een update van de plugin gaat dat
     * vanzelf goed (de cache heet naar de versie), maar alles wat daartussen
     * verandert, zoals een vertaling of de naam van de zaak, zou pas na de
     * volgende release meekomen. Nu is de offline-kopie altijd wat het toestel
     * als laatste gezien heeft.
     */
    event.respondWith(
      fetch(event.request)
        .then((response) => {
          const copy = response.clone();
          caches.open(CACHE).then((cache) => cache.put(APP, copy)).catch(() => {});

          return response;
        })
        .catch(() => caches.match(APP))
    );
    return;
  }

  event.respondWith(
    caches.match(event.request).then((hit) => hit || fetch(event.request))
  );
});

