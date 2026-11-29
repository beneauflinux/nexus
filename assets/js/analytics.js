/**
 * NEXUS Arcade – anonyme Nutzungsstatistik (nur nach Einwilligung)
 * ================================================================
 * Sendet genau einen Seitenaufruf pro geladenem Dokument an
 * /api/analytics.php. Ohne analytics-consent="1" passiert nichts.
 */
(function () {
  'use strict';

  const consentMeta = document.querySelector('meta[name="analytics-consent"]');
  if (!consentMeta || consentMeta.content !== '1') return;

  const apiMeta = document.querySelector('meta[name="api-base"]');
  const csrfMeta = document.querySelector('meta[name="csrf-token"]');
  if (!apiMeta) return;

  let timezone = '';
  try {
    timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
  } catch (e) { /* ältere Browser */ }

  /**
   * Brave tarnt sich im User-Agent als Chrome. Die Brave-eigene Signatur
   * liefert den genaueren Namen – ohne zusätzliche Daten zu sammeln.
   */
  async function detectBrowser() {
    try {
      if (navigator.brave && typeof navigator.brave.isBrave === 'function') {
        if (await navigator.brave.isBrave()) return 'Brave';
      }
    } catch (e) { /* ältere Browser */ }
    return '';
  }

  async function send() {
    const browser = await detectBrowser();
    const payload = {
      path: window.location.pathname,
      referrer: document.referrer || '',
      timezone: timezone,
      language: navigator.language || '',
      screen_w: window.screen ? window.screen.width : 0,
      screen_h: window.screen ? window.screen.height : 0,
      browser: browser,
    };

    try {
      fetch(apiMeta.content + '/analytics.php', {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfMeta ? csrfMeta.content : '',
          'X-Requested-With': 'fetch',
        },
        body: JSON.stringify(payload),
      }).catch(function () { /* Statistik ist optional */ });
    } catch (e) { /* Statistik ist optional */ }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', send, { once: true });
  } else {
    send();
  }
})();
