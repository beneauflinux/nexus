/* NEXUS Arcade – Anprobe der Spiel-Looks
   ----------------------------------------------------------------------------
   Zeichnet Stack Tower mit Block- und Himmel-Look als echtes Spielbild:
   Himmelsverlauf mit Strahlenkranz, isometrischer Turm, schwebender Block und
   Kopfzeile – mit denselben Formeln wie games/stack/game.js. Die Warnmatrix
   kommt vom Server (data-look-preview); dieses Skript zeichnet nur und
   aktualisiert Vorschau, Status und Adresse. */
(function (root) {
  'use strict';

  var VW = 360;
  var VH = 640;
  var COS30 = 0.8660254;
  var SIN30 = 0.5;
  var BASE_SCALE = 0.22;
  var SCENE_BLOCK_H = 520;
  var SCENE_LEVEL = 4; // Grundblock + 3 gelegte Blöcke, darüber schwebt der nächste
  var SCENE_SEED = 7;
  var SCENE_WIDEST = 1300;

  var STACK_DEFAULT = {
    block_hue_shift: 0,
    block_saturation: 1,
    sky_inner: '#5fd0ff',
    sky_mid: '#2aa7ee',
    sky_outer: '#0b3d91'
  };
  var HEX = /^#[0-9a-f]{6}$/i;

  function clamp(value, low, high) {
    return Math.max(low, Math.min(high, value));
  }

  function numberOr(value, fallback) {
    var n = Number(value);
    return isFinite(n) ? n : fallback;
  }

  /** Führt Block- und Himmel-Palette mit den Standardwerten zusammen. */
  function resolveStackPalette(blocks, sky) {
    var out = {
      block_hue_shift: STACK_DEFAULT.block_hue_shift,
      block_saturation: STACK_DEFAULT.block_saturation,
      sky_inner: STACK_DEFAULT.sky_inner,
      sky_mid: STACK_DEFAULT.sky_mid,
      sky_outer: STACK_DEFAULT.sky_outer
    };
    if (blocks) {
      if (blocks.block_hue_shift !== undefined) {
        out.block_hue_shift = numberOr(blocks.block_hue_shift, STACK_DEFAULT.block_hue_shift);
      }
      if (blocks.block_saturation !== undefined) {
        out.block_saturation = Math.max(0.1, numberOr(blocks.block_saturation, STACK_DEFAULT.block_saturation));
      }
    }
    if (sky) {
      ['sky_inner', 'sky_mid', 'sky_outer'].forEach(function (key) {
        if (typeof sky[key] === 'string' && HEX.test(sky[key])) out[key] = sky[key];
      });
    }
    return out;
  }

  /** Grundfarbton eines Blocks wie hueFor(level) in games/stack/game.js. */
  function stackHueFor(level, seed) {
    return 232 + ((level * 13 + ((seed || 0) % 29)) % 46);
  }

  /** Drei Flächenfarben eines Blocks (links, rechts, oben) wie drawBlock. */
  function stackBlockFaces(palette, baseHue) {
    var hue = ((baseHue + palette.block_hue_shift) % 360 + 360) % 360;
    var saturation = palette.block_saturation;
    return [
      'hsl(' + hue + ' ' + Math.round(48 * saturation) + '% 32%)',
      'hsl(' + hue + ' ' + Math.round(52 * saturation) + '% 43%)',
      'hsl(' + hue + ' ' + Math.round(62 * saturation) + '% 64%)'
    ];
  }

  /** Kamera für die feste Bühne 360×640 (Formeln aus camera() in game.js). */
  function stackCamera(level) {
    var towerW = SCENE_WIDEST * 2 * COS30;
    var fitWidth = (VW * 0.76) / towerW;
    var s = clamp(fitWidth, 0.04, BASE_SCALE);
    var headY = Math.min(280, VH * 0.45);
    var groundBaseY = VH - 56 - 500 * s;
    var followBaseY = headY + (level + 1) * SCENE_BLOCK_H * s;
    return { s: s, baseY: Math.max(groundBaseY, followBaseY), centerX: VW / 2 };
  }

  function project(cam, x, y, z) {
    return [
      cam.centerX + (x - z) * COS30 * cam.s,
      cam.baseY + (x + z) * SIN30 * cam.s - y * cam.s
    ];
  }

  function path(ctx, points) {
    ctx.beginPath();
    ctx.moveTo(points[0][0], points[0][1]);
    for (var i = 1; i < points.length; i++) ctx.lineTo(points[i][0], points[i][1]);
    ctx.closePath();
  }

  function quad(ctx, points, fill) {
    path(ctx, points);
    ctx.fillStyle = fill;
    ctx.fill();
  }

  function drawStackBlock(ctx, cam, palette, hue, level) {
    var y0 = level * SCENE_BLOCK_H;
    var y1 = y0 + SCENE_BLOCK_H;
    var x0 = -500;
    var x1 = 500;
    var z0 = -500;
    var z1 = 500;
    var faces = stackBlockFaces(palette, hue);
    // Linke Seite (z = z1)
    quad(ctx, [
      project(cam, x0, y0, z1), project(cam, x1, y0, z1),
      project(cam, x1, y1, z1), project(cam, x0, y1, z1)
    ], faces[0]);
    // Rechte Seite (x = x1)
    quad(ctx, [
      project(cam, x1, y0, z0), project(cam, x1, y0, z1),
      project(cam, x1, y1, z1), project(cam, x1, y1, z0)
    ], faces[1]);
    // Deckfläche
    quad(ctx, [
      project(cam, x0, y1, z0), project(cam, x1, y1, z0),
      project(cam, x1, y1, z1), project(cam, x0, y1, z1)
    ], faces[2]);
  }

  /**
   * Zeichnet die Anprobe in den Canvas. palette darf bereits aufgelöst sein
   * oder nur die Schlüssel eines Looks tragen; Breite/Höhe kommen aus dem
   * Canvas, gezeichnet wird in virtuellen 360×640-Koordinaten.
   */
  function renderStack(ctx, canvas, palette) {
    var w = canvas.width || VW;
    var h = canvas.height || VH;
    var k = Math.min(w / VW, h / VH) || 1;
    var ox = (w - VW * k) / 2;
    var oy = (h - VH * k) / 2;
    var p = resolveStackPalette(palette || {}, palette || {});
    var radius = VH * 0.85;

    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, w, h);
    // Außenfarbe füllt auch Ränder, falls das Canvas nicht 9:16 ist.
    ctx.fillStyle = p.sky_outer;
    ctx.fillRect(0, 0, w, h);
    ctx.setTransform(k, 0, 0, k, ox, oy);

    var gradient = ctx.createRadialGradient(VW / 2, VH * 0.40, 10, VW / 2, VH * 0.40, radius);
    gradient.addColorStop(0, p.sky_inner);
    gradient.addColorStop(0.45, p.sky_mid);
    gradient.addColorStop(1, p.sky_outer);
    ctx.fillStyle = gradient;
    ctx.fillRect(0, 0, VW, VH);

    // Strahlenkranz wie im Spiel; fester Winkel statt Zeitgeber.
    ctx.save();
    ctx.translate(VW / 2, VH * 0.40);
    ctx.rotate(0.45);
    ctx.fillStyle = 'rgba(255, 255, 255, .05)';
    for (var i = 0; i < 24; i++) {
      var a = (i / 24) * Math.PI * 2;
      ctx.beginPath();
      ctx.moveTo(0, 0);
      ctx.arc(0, 0, radius * 1.8, a, a + (Math.PI * 2 / 24) * 0.55);
      ctx.closePath();
      ctx.fill();
    }
    ctx.restore();

    var cam = stackCamera(SCENE_LEVEL);
    // Schatten unter dem Grundblock
    ctx.globalAlpha = 0.26;
    quad(ctx, [
      project(cam, -500, 0, -500), project(cam, 500, 0, -500),
      project(cam, 500, 0, 500), project(cam, -500, 0, 500)
    ], '#04122b');
    ctx.globalAlpha = 1;

    for (var level = 0; level < SCENE_LEVEL; level++) {
      drawStackBlock(ctx, cam, p, stackHueFor(level, SCENE_SEED), level);
    }
    // Schwebender Block über dem Turm
    drawStackBlock(ctx, cam, p, stackHueFor(SCENE_LEVEL, SCENE_SEED), SCENE_LEVEL);

    // Kopfzeile wie im Spiel: dunkler Verlauf, weiße Schrift mit Schatten.
    var shade = ctx.createLinearGradient(0, 0, 0, 124);
    shade.addColorStop(0, 'rgba(3, 10, 30, .62)');
    shade.addColorStop(1, 'rgba(3, 10, 30, 0)');
    ctx.fillStyle = shade;
    ctx.fillRect(0, 0, VW, 124);
    ctx.save();
    ctx.textAlign = 'center';
    ctx.shadowColor = 'rgba(3, 10, 30, .75)';
    ctx.shadowBlur = 4;
    ctx.shadowOffsetY = 1;
    ctx.fillStyle = 'rgba(255, 255, 255, .94)';
    ctx.font = '600 15px Inter, system-ui, sans-serif';
    ctx.fillText('Dein Turm', VW / 2, 44);
    ctx.fillStyle = '#ffffff';
    ctx.font = '800 42px Manrope, Inter, sans-serif';
    ctx.fillText(String(Math.max(0, SCENE_LEVEL - 1)), VW / 2, 88);
    ctx.restore();
    return p;
  }

  /** Steht die Kombination in der Warnmatrix des Servers? */
  function combinationWarned(config, blocksKey, skyKey) {
    var list = (config && config.warnings) || [];
    for (var i = 0; i < list.length; i++) {
      if (list[i][0] === blocksKey && list[i][1] === skyKey) return true;
    }
    return false;
  }

  function initStackPreview(rootEl) {
    if (rootEl.getAttribute('data-look-preview-ready') === '1') return null;
    var config = null;
    try {
      config = JSON.parse(rootEl.getAttribute('data-look-preview') || '');
    } catch (e) {
      return null;
    }
    if (!config || config.game !== 'stack') return null;
    var canvas = rootEl.querySelector('canvas');
    var blocksSelect = rootEl.querySelector('[data-try-blocks]');
    var skySelect = rootEl.querySelector('[data-try-sky]');
    var status = rootEl.querySelector('[data-try-status]');
    if (!canvas || !blocksSelect || !skySelect || !status) return null;
    var ctx = canvas.getContext && canvas.getContext('2d');
    if (!ctx) return null;
    rootEl.setAttribute('data-look-preview-ready', '1');

    var blocksSets = config.blocks || {};
    var skySets = config.sky || {};
    var texts = config.texts || {};
    var badge = status.querySelector('[data-try-badge]');
    var text = status.querySelector('[data-try-text]');

    function has(object, key) {
      return Object.prototype.hasOwnProperty.call(object, key);
    }

    function entry(sets, key) {
      return sets[key] || sets[''] || {};
    }

    function draw() {
      var blocksKey = blocksSelect.value;
      var skyKey = skySelect.value;
      var blocksItem = entry(blocksSets, blocksKey);
      var skyItem = entry(skySets, skyKey);
      renderStack(ctx, canvas, resolveStackPalette(blocksItem.palette, skyItem.palette));
      canvas.setAttribute(
        'aria-label',
        'Anprobe: ' + (blocksItem.name || 'Standard-Blöcke') + ' mit ' + (skyItem.name || 'Standard-Himmel')
      );
      var warned = combinationWarned(config, blocksKey, skyKey);
      status.classList.toggle('is-warn', warned);
      status.classList.toggle('is-ok', !warned);
      status.setAttribute('data-warn', warned ? '1' : '0');
      canvas.setAttribute('data-warn', warned ? '1' : '0');
      if (badge) badge.textContent = warned ? (texts.warn_badge || 'Kontrast gering') : (texts.ok_badge || 'Gut lesbar');
      if (text) text.textContent = warned ? (texts.warn_text || '') : (texts.ok_text || '');
    }

    function syncUrl() {
      try {
        var url = new URL(window.location.href);
        url.searchParams.set('try_blocks', blocksSelect.value);
        url.searchParams.set('try_sky', skySelect.value);
        history.replaceState(null, '', url.pathname + url.search + url.hash);
      } catch (e) { /* Adresse ist nur Komfort */ }
    }

    function apply(blocksKey, skyKey, options) {
      blocksSelect.value = blocksKey;
      skySelect.value = skyKey;
      draw();
      syncUrl();
      if (options && options.scroll) {
        if (typeof rootEl.scrollIntoView === 'function') {
          var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
          rootEl.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
        }
        // Der Fokus folgt dem Klick in die Anprobe, damit die Tastatur dort weitergeht.
        var heading = rootEl.querySelector('h2, h3');
        if (heading && typeof heading.focus === 'function') {
          try { heading.focus({ preventScroll: true }); } catch (e) { heading.focus(); }
        }
      }
    }

    blocksSelect.addEventListener('change', function () { draw(); syncUrl(); });
    skySelect.addEventListener('change', function () { draw(); syncUrl(); });

    // Sofort zeichnen; laden Schriften später fertig, zeichnet boot() nach.
    draw();

    return {
      root: rootEl,
      canvas: canvas,
      blocksSelect: blocksSelect,
      skySelect: skySelect,
      status: status,
      draw: draw,
      apply: apply,
      hasBlocks: function (key) { return has(blocksSets, key); },
      hasSky: function (key) { return has(skySets, key); }
    };
  }

  var linksBound = false;
  var activeInstances = [];

  function bindTryLinks() {
    if (linksBound || typeof document === 'undefined') return;
    linksBound = true;
    // „Anprobe“ auf Karten und Sets wechselt die Vorschau ohne Neuladen.
    // Ohne Skript oder bei fremdem Schlüssel bleibt der normale Link gültig.
    document.addEventListener('click', function (event) {
      if (event.defaultPrevented || event.button !== 0
        || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      var link = event.target && event.target.closest ? event.target.closest('a[data-try-slot]') : null;
      if (!link || !activeInstances.length) return;
      var instance = activeInstances[0];
      var slot = link.getAttribute('data-try-slot');
      var blocksKey = instance.blocksSelect.value;
      var skyKey = instance.skySelect.value;
      if (slot === 'blocks') blocksKey = link.getAttribute('data-try-item') || '';
      else if (slot === 'sky') skyKey = link.getAttribute('data-try-item') || '';
      else if (slot === 'set') {
        blocksKey = link.getAttribute('data-try-blocks') || '';
        skyKey = link.getAttribute('data-try-sky') || '';
      } else return;
      if (!instance.hasBlocks(blocksKey) || !instance.hasSky(skyKey)) return;
      event.preventDefault();
      instance.apply(blocksKey, skyKey, { scroll: true });
    });
  }

  /** Alle Anproben der Seite starten; gibt die aktiven Instanzen zurück. */
  function initAll(doc) {
    var d = doc || (typeof document !== 'undefined' ? document : null);
    if (!d) return [];
    var ready = [];
    var roots = d.querySelectorAll('[data-look-preview]');
    Array.prototype.forEach.call(roots, function (rootEl) {
      try {
        var instance = initStackPreview(rootEl);
        if (instance) ready.push(instance);
      } catch (e) { /* Ohne Skript bleibt die serverseitige Auswahl gültig. */ }
    });
    activeInstances = ready;
    if (ready.length) bindTryLinks();
    return ready;
  }

  if (typeof document !== 'undefined') {
    var boot = function () {
      var ready = initAll(document);
      // Schriften können nach dem ersten Zeichnen fertig geladen sein.
      if (ready.length && document.fonts && document.fonts.ready && document.fonts.ready.then) {
        document.fonts.ready.then(function () {
          ready.forEach(function (item) { item.draw(); });
        });
      }
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
  }

  root.LookPreview = {
    VW: VW,
    VH: VH,
    STACK_DEFAULT: STACK_DEFAULT,
    resolveStackPalette: resolveStackPalette,
    stackHueFor: stackHueFor,
    stackBlockFaces: stackBlockFaces,
    stackCamera: stackCamera,
    combinationWarned: combinationWarned,
    renderStack: renderStack,
    initAll: initAll
  };
})(typeof window !== 'undefined' ? window : globalThis);
