/**
 * NEXUS Arcade – Countdown für die Tägliche Challenge
 * ====================================================
 * Elemente mit [data-countdown][data-ends-in="<sekunden>"] werden jede
 * Sekunde heruntergezählt. Der Server liefert die Restzeit, damit die
 * Anzeige nicht von der Uhr des Besuchers abhängt.
 *
 * Format wie im PHP (format_remaining): "4 Tagen 6 Std.", "5 Std. 12 Min.",
 * "7 Min." – keine reine Stundenzahl wie "166:12:00".
 */
(function () {
  'use strict';

  function format(sec) {
    sec = Math.max(0, Math.floor(sec));
    const days = Math.floor(sec / 86400);
    const hours = Math.floor((sec % 86400) / 3600);
    const mins = Math.floor((sec % 3600) / 60);

    if (days > 0) {
      let text = days === 1 ? '1 Tag' : days + ' Tagen';
      if (hours > 0) text += ' ' + hours + ' Std.';
      return text;
    }
    if (hours > 0) return hours + ' Std.' + (mins > 0 ? ' ' + mins + ' Min.' : '');
    if (mins > 0) return mins + ' Min.';
    return 'unter einer Minute';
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
