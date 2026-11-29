/**
 * NEXUS Arcade – Countdown für die Tägliche Challenge
 * ====================================================
 * Elemente mit [data-countdown][data-ends-in="<sekunden>"] werden jede
 * Sekunde heruntergezählt. Der Server liefert die Restzeit, damit die
 * Anzeige nicht von der Uhr des Besuchers abhängt.
 */
(function () {
  'use strict';

  function format(sec) {
    sec = Math.max(0, Math.floor(sec));
    const h = Math.floor(sec / 3600);
    const m = Math.floor((sec % 3600) / 60);
    const s = sec % 60;
    const mm = String(m).padStart(2, '0');
    const ss = String(s).padStart(2, '0');
    return h > 0 ? h + ':' + mm + ':' + ss : mm + ':' + ss;
  }

  function tick() {
    document.querySelectorAll('[data-countdown]').forEach(function (el) {
      const left = parseInt(el.getAttribute('data-ends-in'), 10);
      if (!Number.isFinite(left) || left <= 0) return;
      const next = left - 1;
      el.setAttribute('data-ends-in', String(next));
      el.textContent = format(next);
    });
  }

  function start() {
    tick();
    setInterval(tick, 1000);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start, { once: true });
  } else {
    start();
  }
})();
