/**
 * NEXUS Arcade – rein sichtbare Spiel-Effekte
 * ============================================================================
 * Gemeinsamer Helfer für den Look-Slot „Effekt“ (Leuchtspur, Schweif, Funken,
 * Staub). Effekte sind reine Anzeige: Sie lesen den ausgerüsteten Zustand
 * (data-look-effect am Wurzelelement) und zeichnen Dekoration. Sie ändern nie
 * Geometrie, Physik, Zeit, Eingabe, Wertung oder gespeicherte Zustände.
 *
 * Abschalten: Ist „Animationen kürzen“ (Platform.reduceMotion), der Ruhige
 * Modus (html.calm-mode / Platform.calmMode) oder die Systemeinstellung
 * prefers-reduced-motion aktiv, liefert effectId() eine leere Kennung und es
 * entstehen keine Puffer oder Teilchen. Die Prüfung läuft bei jedem Aufruf,
 * damit Umschalten mitten in der Runde sofort wirkt.
 *
 * Budgets: Ringpuffer höchstens 32 (Spiele nutzen 12), Canvas-Staub höchstens
 * 32 (Stack nutzt 16), DOM-Teilchen höchstens 24 gleichzeitig.
 *
 * Wird vor games/<spiel>/game.js geladen. Test ohne Browser:
 *   bun scripts/game-effects-js-selftest.mjs
 */
(function (global) {
  'use strict';

  const ID_RE = /^[a-z][a-z0-9_]*$/;
  const MAX_TRAIL = 32;
  const MAX_DUST = 32;
  const MAX_DOM = 24;

  function clampInt(value, min, max, fallback) {
    const n = parseInt(value, 10);
    if (!Number.isFinite(n)) return fallback;
    return Math.max(min, Math.min(max, n));
  }

  function doc() {
    return typeof document !== 'undefined' ? document : null;
  }

  function prefersReducedMotion() {
    try {
      if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return false;
      const mq = window.matchMedia('(prefers-reduced-motion: reduce)');
      return !!(mq && mq.matches);
    } catch (e) {
      return false;
    }
  }

  /** true, wenn Effekte gerade gezeichnet werden dürfen. Prüft live. */
  function effectsAllowed(gameKey) {
    if (prefersReducedMotion()) return false;
    const d = doc();
    if (d && d.documentElement && d.documentElement.classList
        && d.documentElement.classList.contains('calm-mode')) {
      return false;
    }
    const P = typeof window !== 'undefined' ? window.Platform : null;
    if (P) {
      try {
        if (typeof P.calmMode === 'function' && P.calmMode()) return false;
      } catch (e) { /* egal */ }
      try {
        const key = gameKey || P.gameKey || '';
        if (key && typeof P.reduceMotion === 'function' && P.reduceMotion(key)) return false;
      } catch (e) { /* egal */ }
    }
    return true;
  }

  /**
   * Gültige Effekt-Kennung des Wurzelelements oder ''.
   * known ist die feste Liste der Varianten des Spiels; unbekannte Werte
   * werden ignoriert (auch bei manipuliertem data-look-effect).
   */
  function effectId(root, known, gameKey) {
    if (!root || typeof root.getAttribute !== 'function') return '';
    const raw = String(root.getAttribute('data-look-effect') || '').trim();
    if (!raw || !ID_RE.test(raw)) return '';
    if (Array.isArray(known) && known.indexOf(raw) === -1) return '';
    const key = gameKey || root.getAttribute('data-game-key') || '';
    if (!effectsAllowed(key)) return '';
    return raw;
  }

  /** Testmarker: gesetzt, sobald der Effekt tatsächlich gezeichnet wurde. */
  function markApplied(root, id) {
    if (!root || typeof root.setAttribute !== 'function') return;
    if (id) {
      root.setAttribute('data-effect-applied', String(id));
      return;
    }
    if (typeof root.removeAttribute === 'function') root.removeAttribute('data-effect-applied');
    else root.setAttribute('data-effect-applied', '');
  }

  /**
   * Ringpuffer für Spuren (Pong-Ball, Schlangenkopf). Keine neuen Objekte pro
   * Frame; forEach liefert die Punkte von alt nach neu.
   */
  function createTrail(max) {
    const cap = clampInt(max, 1, MAX_TRAIL, 12);
    const xs = new Float64Array(cap);
    const ys = new Float64Array(cap);
    let head = 0;
    let count = 0;
    let hasLast = false;
    let lastX = 0;
    let lastY = 0;

    function push(x, y, minDist) {
      const px = Number(x);
      const py = Number(y);
      if (!Number.isFinite(px) || !Number.isFinite(py)) return false;
      const min = Number(minDist) > 0 ? Number(minDist) : 0;
      if (min > 0 && hasLast) {
        const dx = px - lastX;
        const dy = py - lastY;
        if (dx * dx + dy * dy < min * min) return false;
      }
      xs[head] = px;
      ys[head] = py;
      head = (head + 1) % cap;
      if (count < cap) count++;
      lastX = px;
      lastY = py;
      hasLast = true;
      return true;
    }

    function forEach(cb) {
      if (typeof cb !== 'function') return;
      const start = (head - count + cap) % cap;
      for (let i = 0; i < count; i++) {
        const idx = (start + i) % cap;
        cb(xs[idx], ys[idx], i, count);
      }
    }

    function clear() {
      head = 0;
      count = 0;
      hasLast = false;
      lastX = 0;
      lastY = 0;
    }

    function get(i) {
      if (i < 0 || i >= count) return null;
      const idx = ((head - count + cap) % cap + i) % cap;
      return [xs[idx], ys[idx]];
    }

    return { max: cap, push: push, forEach: forEach, clear: clear, size: function () { return count; }, get: get };
  }

  /**
   * Canvas-Teilchen (Stack Tower, optional für andere Canvas-Spiele).
   * Feste Objektliste, keine Allokation beim Zeichnen. spawn() überschreibt
   * bei vollem Budget das älteste Teilchen.
   */
  function createDust(max) {
    const cap = clampInt(max, 1, MAX_DUST, 16);
    const parts = [];
    for (let i = 0; i < cap; i++) {
      parts.push({ x: 0, y: 0, vx: 0, vy: 0, life: 0, ttl: 1, size: 2, shade: 0, gravity: 0 });
    }
    let active = 0;
    let cursor = 0;
    let seq = 0;

    function spawn(x, y, opts) {
      opts = opts || {};
      const px = Number(x);
      const py = Number(y);
      if (!Number.isFinite(px) || !Number.isFinite(py)) return false;
      let p;
      if (active < cap) {
        p = parts[active];
        active++;
      } else {
        p = parts[cursor];
        cursor = (cursor + 1) % cap;
      }
      const spread = Number.isFinite(Number(opts.spread)) ? Number(opts.spread) : 14;
      const speed = Number.isFinite(Number(opts.speed)) ? Number(opts.speed) : 38;
      const ttl = Math.max(40, Math.min(1200, Number(opts.ttl) || 420));
      const angle = seq * 2.399963 + (Number(opts.angle) || 0);
      const mag = speed * (0.55 + 0.45 * (((seq * 7) % 5) / 4));
      p.x = px + Math.cos(angle) * spread * 0.35;
      p.y = py + Math.sin(angle) * spread * 0.2;
      p.vx = Math.cos(angle) * mag;
      p.vy = Math.sin(angle) * mag - (Number(opts.lift) || 0);
      p.ttl = ttl;
      p.life = ttl;
      p.size = Math.max(1, Math.min(6, Number(opts.size) || 2.2));
      p.shade = seq % 2;
      p.gravity = Number(opts.gravity) || 0;
      seq++;
      return true;
    }

    function step(dtMs) {
      const dt = Math.max(0, Math.min(1000, Number(dtMs) || 0)) / 1000;
      if (dt <= 0) return;
      let i = 0;
      while (i < active) {
        const p = parts[i];
        p.life -= dt * 1000;
        if (p.life <= 0) {
          active--;
          if (i !== active) {
            const tmp = parts[i];
            parts[i] = parts[active];
            parts[active] = tmp;
          }
          continue;
        }
        p.x += p.vx * dt;
        p.y += p.vy * dt;
        p.vy += p.gravity * dt;
        const drag = Math.max(0, 1 - 0.9 * dt);
        p.vx *= drag;
        p.vy *= drag;
        i++;
      }
      if (active === 0) cursor = 0;
    }

    function draw(ctx, opts) {
      if (!ctx || active <= 0) return;
      opts = opts || {};
      const glow = opts.glow || '#fde68a';
      const core = opts.core || '#ffffff';
      const alphaOpt = opts.alpha === undefined ? 0.5 : Number(opts.alpha);
      const maxAlpha = Math.max(0, Math.min(0.55, Number.isFinite(alphaOpt) ? alphaOpt : 0.5));
      const saved = typeof ctx.save === 'function';
      if (saved) ctx.save();
      for (let i = 0; i < active; i++) {
        const p = parts[i];
        const k = Math.max(0, Math.min(1, p.life / p.ttl));
        ctx.globalAlpha = maxAlpha * k;
        ctx.fillStyle = p.shade ? core : glow;
        ctx.beginPath();
        ctx.arc(p.x, p.y, p.size * (0.45 + 0.55 * k), 0, Math.PI * 2);
        ctx.fill();
      }
      if (saved && typeof ctx.restore === 'function') ctx.restore();
      else ctx.globalAlpha = 1;
    }

    function clear() {
      active = 0;
      cursor = 0;
      seq = 0;
    }

    return {
      max: cap,
      spawn: spawn,
      step: step,
      draw: draw,
      clear: clear,
      size: function () { return active; },
      at: function (i) { return i >= 0 && i < active ? parts[i] : null; },
    };
  }

  function layerLive(layer) {
    if (!Array.isArray(layer.__fxLive)) layer.__fxLive = [];
    return layer.__fxLive;
  }

  function removeEl(el) {
    if (!el) return;
    if (typeof el.remove === 'function') el.remove();
    else if (el.parentNode && typeof el.parentNode.removeChild === 'function') el.parentNode.removeChild(el);
  }

  /** Entfernt alle noch lebenden DOM-Teilchen einer Ebene (z. B. neues Spiel). */
  function clearLayer(layer) {
    if (!layer) return;
    const live = layerLive(layer);
    for (let i = live.length - 1; i >= 0; i--) removeEl(live[i]);
    live.length = 0;
  }

  /**
   * DOM-Teilchen mit fester Obergrenze. points enthält entweder {r, c} für
   * das 2048-Brett (CSS setzt die Position über --r/--c) oder {x, y} in
   * Pixeln relativ zur Ebene. Jedes Teilchen wird nach lifeMs wieder entfernt.
   * opts: {perPoint 1..8, max 1..24, lifeMs 80..1200, kind, gameKey, allowed}
   */
  function burst(layer, points, opts) {
    const d = doc();
    if (!d || !layer || typeof layer.appendChild !== 'function' || !Array.isArray(points) || !points.length) return 0;
    opts = opts || {};
    if (opts.allowed === false) return 0;
    if (opts.gameKey && !effectsAllowed(opts.gameKey)) return 0;
    const perPoint = clampInt(opts.perPoint, 1, 8, 6);
    const max = clampInt(opts.max, 1, MAX_DOM, 24);
    const lifeMs = clampInt(opts.lifeMs, 80, 1200, 400);
    const kind = typeof opts.kind === 'string' && /^[a-z][a-z0-9-]*$/.test(opts.kind) ? opts.kind : 'spark';
    const extraClass = typeof opts.className === 'string' && /^[a-z0-9 _-]+$/i.test(opts.className) ? ' ' + opts.className : '';
    const live = layerLive(layer);
    const timer = typeof setTimeout === 'function' ? setTimeout : null;
    let created = 0;
    for (let p = 0; p < points.length; p++) {
      const point = points[p] || {};
      const hasCell = Number.isFinite(Number(point.r)) && Number.isFinite(Number(point.c));
      for (let k = 0; k < perPoint; k++) {
        const el = d.createElement('span');
        el.className = 'fx-particle fx-' + kind + extraClass;
        const angle = created * 2.399963 + k * 0.7;
        const dist = 5 + ((created * 5) % 9);
        if (hasCell) {
          el.style.setProperty('--r', String(Number(point.r)));
          el.style.setProperty('--c', String(Number(point.c)));
        } else {
          el.style.left = (Number(point.x) || 0).toFixed(1) + 'px';
          el.style.top = (Number(point.y) || 0).toFixed(1) + 'px';
        }
        el.style.setProperty('--dx', (Math.cos(angle) * dist).toFixed(1) + 'px');
        el.style.setProperty('--dy', (Math.sin(angle) * dist).toFixed(1) + 'px');
        el.style.setProperty('--fx-life', lifeMs + 'ms');
        while (live.length >= max) removeEl(live.shift());
        layer.appendChild(el);
        live.push(el);
        created++;
        if (timer) {
          timer(function () {
            const idx = live.indexOf(el);
            if (idx !== -1) live.splice(idx, 1);
            removeEl(el);
          }, lifeMs + 30);
        }
      }
    }
    return created;
  }

  const API = {
    ID_RE: ID_RE,
    effectsAllowed: effectsAllowed,
    effectId: effectId,
    markApplied: markApplied,
    createTrail: createTrail,
    createDust: createDust,
    burst: burst,
    clearLayer: clearLayer,
  };

  global.GameEffects = API;
  if (typeof module !== 'undefined' && module.exports) module.exports = API;
})(typeof window !== 'undefined' ? window : globalThis);
