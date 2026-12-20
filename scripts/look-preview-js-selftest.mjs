/**
 * NEXUS Arcade – Anprobe der Spiel-Looks (Stack Tower)
 * ============================================================================
 * Prüft assets/js/look-preview.js ohne Browser und ohne Server:
 *   - Palette zusammenführen, ungültige Werte fallen auf Standard zurück
 *   - Farbtonfolge und Blockflächen wie drawBlock() in games/stack/game.js
 *   - Kamera für die feste Bühne 360×640
 *   - Himmelsverlauf, Strahlen, Schatten, 5 Blöcke und Kopfzeile im Canvas
 *   - Skalierung des Canvas auf Gerätegröße und ungleiche Seitenverhältnisse
 *   - Warnmatrix-Abfrage und leerer Start ohne Dokument
 *
 * Aufruf:
 *   bun scripts/look-preview-js-selftest.mjs
 */

import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';

const root = dirname(dirname(fileURLToPath(import.meta.url)));
let checks = 0;
let failures = 0;

function check(ok, label, detail = '') {
  checks++;
  if (ok) {
    console.log('  ✓ ' + label);
    return;
  }
  failures++;
  console.log('  ✗ ' + label + (detail !== '' ? ' – ' + detail : ''));
}

globalThis.window = {};
await import(pathToFileURL(join(root, 'assets/js/look-preview.js')).href);
const LP = globalThis.window.LookPreview;

check(!!LP && typeof LP.renderStack === 'function' && typeof LP.initAll === 'function',
  'LookPreview wird mit Renderer und Startfunktion geladen');

function makeContext() {
  const log = {
    transforms: [],
    gradientStops: [],
    fills: [],
    texts: [],
    radialArgs: [],
    linearArgs: [],
    rects: [],
    cleared: 0,
  };
  const gradient = (kind) => ({
    kind,
    stops: [],
    addColorStop(at, color) {
      this.stops.push([at, color]);
      log.gradientStops.push({ kind, at, color });
    },
  });
  const ctx = {
    log,
    fillStyle: '',
    font: '',
    textAlign: '',
    shadowColor: '',
    shadowBlur: 0,
    shadowOffsetY: 0,
    globalAlpha: 1,
    setTransform(...args) { log.transforms.push(args); },
    clearRect() { log.cleared++; },
    fillRect(x, y, w, h) {
      log.rects.push([x, y, w, h, typeof ctx.fillStyle === 'string' ? ctx.fillStyle : ctx.fillStyle.kind]);
    },
    beginPath() {},
    moveTo() {},
    lineTo() {},
    closePath() {},
    fill() { log.fills.push(typeof ctx.fillStyle === 'string' ? ctx.fillStyle : ctx.fillStyle.kind); },
    save() {},
    restore() {},
    translate() {},
    rotate() {},
    arc() {},
    rect() {},
    createRadialGradient(...args) { log.radialArgs.push(args); return gradient('radial'); },
    createLinearGradient(...args) { log.linearArgs.push(args); return gradient('linear'); },
    fillText(text, x, y) {
      log.texts.push({ text, x, y, font: ctx.font, fill: ctx.fillStyle });
    },
  };
  return ctx;
}

// ------------------------------------------------------------- Paletten
const defaults = LP.resolveStackPalette(null, null);
check(
  JSON.stringify(defaults) === JSON.stringify({
    block_hue_shift: 0,
    block_saturation: 1,
    sky_inner: '#5fd0ff',
    sky_mid: '#2aa7ee',
    sky_outer: '#0b3d91',
  }),
  'Standard-Palette enthält Block- und Himmelswerte',
  JSON.stringify(defaults)
);

const iceBlocks = { block_hue_shift: 300, block_saturation: 1.12 };
const iceSky = { sky_inner: '#38bdf8', sky_mid: '#0369a1', sky_outer: '#082f49' };
const ice = LP.resolveStackPalette(iceBlocks, iceSky);
check(
  ice.block_hue_shift === 300 && Math.abs(ice.block_saturation - 1.12) < 1e-9
    && ice.sky_inner === '#38bdf8' && ice.sky_mid === '#0369a1' && ice.sky_outer === '#082f49',
  'Block- und Himmel-Palette werden zusammengeführt',
  JSON.stringify(ice)
);

const bad = LP.resolveStackPalette(
  { block_hue_shift: 'x', block_saturation: -2 },
  { sky_inner: 'rot', sky_mid: '#123456', sky_outer: '' }
);
check(
  bad.block_hue_shift === 0 && bad.block_saturation === 0.1
    && bad.sky_inner === '#5fd0ff' && bad.sky_mid === '#123456' && bad.sky_outer === '#0b3d91',
  'Ungültige Werte fallen auf Standard zurück',
  JSON.stringify(bad)
);

// ------------------------------------------------------------- Formeln
check(
  LP.stackHueFor(0, 7) === 239 && LP.stackHueFor(4, 7) === 245 && LP.stackHueFor(7, 0) === 277,
  'Farbtonfolge entspricht hueFor() mit Seed',
  [LP.stackHueFor(0, 7), LP.stackHueFor(4, 7), LP.stackHueFor(7, 0)].join(',')
);
const gameJs = readFileSync(join(root, 'games/stack/game.js'), 'utf8');
check(
  gameJs.includes('return 232 + ((level * 13 + (S.seed % 29)) % 46);')
    && readFileSync(join(root, 'assets/js/look-preview.js'), 'utf8')
      .includes('return 232 + ((level * 13 + ((seed || 0) % 29)) % 46);'),
  'Spiel und Anprobe nutzen dieselbe Farbtonfolge'
);

const faces = LP.stackBlockFaces(defaults, 232);
check(
  faces[0] === 'hsl(232 48% 32%)' && faces[1] === 'hsl(232 52% 43%)' && faces[2] === 'hsl(232 62% 64%)',
  'Blockflächen folgen drawBlock (Standard)',
  faces.join(' | ')
);
const iceFaces = LP.stackBlockFaces(ice, 232);
check(
  iceFaces[0] === 'hsl(172 54% 32%)' && iceFaces[1] === 'hsl(172 58% 43%)' && iceFaces[2] === 'hsl(172 69% 64%)',
  'Blockflächen verschieben Farbton und runden Sättigung',
  iceFaces.join(' | ')
);

const expectedS = Math.min(0.22, (360 * 0.76) / (1300 * 2 * 0.8660254));
const cam = LP.stackCamera(4);
check(
  Math.abs(cam.s - expectedS) < 1e-9 && cam.centerX === 180
    && Math.abs(cam.baseY - (280 + 5 * 520 * expectedS)) < 1e-6,
  'Kamera folgt den Formeln aus game.js',
  JSON.stringify(cam)
);
check(
  Math.abs(LP.stackCamera(1).baseY - (640 - 56 - 500 * expectedS)) < 1e-6,
  'Kurzer Turm steht auf dem Boden der Bühne'
);

// ------------------------------------------------------------- Zeichnen
const canvas = { width: 360, height: 640 };
const ctx = makeContext();
const returned = LP.renderStack(ctx, canvas, defaults);
const radialStops = ctx.log.gradientStops.filter((stop) => stop.kind === 'radial');
check(
  returned.sky_inner === '#5fd0ff'
    && ctx.log.radialArgs.length === 1
    && ctx.log.radialArgs[0][0] === 180 && Math.abs(ctx.log.radialArgs[0][1] - 256) < 1e-9
    && ctx.log.radialArgs[0][2] === 10 && Math.abs(ctx.log.radialArgs[0][5] - 544) < 1e-9,
  'Himmelsverlauf liegt um (180, 256) mit Radius 544',
  JSON.stringify(ctx.log.radialArgs)
);
check(
  radialStops.map((stop) => stop.at).join(',') === '0,0.45,1'
    && radialStops.map((stop) => stop.color).join(',') === '#5fd0ff,#2aa7ee,#0b3d91',
  'Himmelsverlauf nutzt Innen-, Mittel- und Außenfarbe',
  JSON.stringify(radialStops)
);
check(
  ctx.log.rects.length >= 2 && ctx.log.rects[0].join(',') === '0,0,360,640,#0b3d91'
    && ctx.log.rects[1].join(',') === '0,0,360,640,radial',
  'Hintergrund und Verlauf füllen die ganze Bühne',
  JSON.stringify(ctx.log.rects)
);
const faceFills = ctx.log.fills.filter((fill) => fill.startsWith('hsl('));
check(
  faceFills.length === 15 && ctx.log.fills.includes('#04122b')
    && ctx.log.fills.filter((fill) => fill === 'rgba(255, 255, 255, .05)').length === 24,
  'Fünf Blöcke (15 Flächen), Schatten und 24 Strahlen werden gezeichnet',
  'Flächen=' + faceFills.length
);
check(
  faceFills[0] === 'hsl(239 48% 32%)' && faceFills[1] === 'hsl(239 52% 43%)' && faceFills[2] === 'hsl(239 62% 64%)'
    && faceFills[12] === 'hsl(245 48% 32%)' && faceFills[13] === 'hsl(245 52% 43%)' && faceFills[14] === 'hsl(245 62% 64%)',
  'Grundblock und schwebender Block nutzen die Szenen-Farbtöne',
  [faceFills[0], faceFills[12]].join(' | ')
);
const shade = ctx.log.gradientStops.filter((stop) => stop.kind === 'linear');
check(
  ctx.log.linearArgs.length === 1 && ctx.log.linearArgs[0].join(',') === '0,0,0,124'
    && shade.map((stop) => stop.color).join(',') === 'rgba(3, 10, 30, .62),rgba(3, 10, 30, 0)'
    && ctx.log.rects.some((rect) => rect.join(',') === '0,0,360,124,linear'),
  'Kopf-Verlauf liegt über den ersten 124 Pixeln'
);
check(
  ctx.log.texts.length === 2
    && ctx.log.texts[0].text === 'Dein Turm' && ctx.log.texts[0].x === 180 && ctx.log.texts[0].y === 44
    && ctx.log.texts[0].font.includes('600 15px')
    && ctx.log.texts[1].text === '3' && ctx.log.texts[1].x === 180 && ctx.log.texts[1].y === 88
    && ctx.log.texts[1].font.includes('800 42px'),
  'Kopfzeile zeigt „Dein Turm“ und die Blockzahl 3',
  JSON.stringify(ctx.log.texts)
);

const ctxIce = makeContext();
LP.renderStack(ctxIce, canvas, LP.resolveStackPalette(ice, ice));
const iceFills = ctxIce.log.fills.filter((fill) => fill.startsWith('hsl('));
check(
  iceFills.length === 15 && iceFills[0] === 'hsl(179 54% 32%)'
    && iceFills[1] === 'hsl(179 58% 43%)' && iceFills[2] === 'hsl(179 69% 64%)',
  'Eis-Blöcke werden mit ihrer Palette gezeichnet',
  iceFills.slice(0, 3).join(' | ')
);
check(
  ctxIce.log.gradientStops.filter((stop) => stop.kind === 'radial').map((stop) => stop.color).join(',')
    === '#38bdf8,#0369a1,#082f49',
  'Polarhimmel nutzt seine drei Farbstufen'
);

const ctxBig = makeContext();
LP.renderStack(ctxBig, { width: 720, height: 1280 }, defaults);
const firstTransform = ctxBig.log.transforms[0];
const scaledTransform = ctxBig.log.transforms[1];
check(
  ctxBig.log.transforms.length === 2 && firstTransform.join(',') === '1,0,0,1,0,0'
    && Math.abs(scaledTransform[0] - 2) < 1e-9 && Math.abs(scaledTransform[3] - 2) < 1e-9
    && scaledTransform[4] === 0 && scaledTransform[5] === 0,
  'Canvas skaliert auf 720×1280 mit Faktor 2',
  JSON.stringify(ctxBig.log.transforms)
);
const ctxOdd = makeContext();
LP.renderStack(ctxOdd, { width: 360, height: 700 }, defaults);
const oddTransform = ctxOdd.log.transforms[1];
check(
  oddTransform[0] === 1 && oddTransform[1] === 0 && oddTransform[4] === 0 && oddTransform[5] === 30,
  'Ungleiches Seitenverhältnis wird mittig gesetzt',
  JSON.stringify(oddTransform)
);

// ------------------------------------------------------------- Warnmatrix
const config = {
  warnings: [
    ['stack_blocks_boss', 'stack_sky_ice'],
    ['stack_blocks_ice', 'stack_sky_ice'],
    ['stack_blocks_phoenix', 'stack_sky_sunset'],
  ],
};
check(LP.combinationWarned(config, 'stack_blocks_boss', 'stack_sky_ice') === true, 'Warnmatrix erkennt Boss/Polar');
check(LP.combinationWarned(config, 'stack_blocks_phoenix', 'stack_sky_sunset') === true, 'Warnmatrix erkennt Phönix/Abend');
check(
  LP.combinationWarned(config, 'stack_blocks_forest', 'stack_sky_forest') === false
    && LP.combinationWarned(config, 'stack_blocks_ice', 'stack_sky_sunset') === false
    && LP.combinationWarned(config, '', '') === false,
  'Lesbare Paare und Standard warnen nicht'
);
check(
  LP.combinationWarned(null, '', '') === false && LP.combinationWarned({}, 'a', 'b') === false,
  'Fehlende Warnmatrix ist leer'
);
// ------------------------------------------------------------- Start im Dokument
function makeFakePage(configValue) {
  const attrs = { 'data-look-preview': JSON.stringify(configValue) };
  const statusClasses = new Set();
  const badge = { textContent: '' };
  const text = { textContent: '' };
  const status = {
    attrs: {},
    classList: {
      toggle(name, on) { if (on) statusClasses.add(name); else statusClasses.delete(name); },
      contains(name) { return statusClasses.has(name); },
    },
    setAttribute(key, value) { this.attrs[key] = String(value); },
    querySelector(selector) {
      if (selector === '[data-try-badge]') return badge;
      if (selector === '[data-try-text]') return text;
      return null;
    },
  };
  const makeSelect = (value) => ({
    value,
    listeners: {},
    addEventListener(type, fn) { this.listeners[type] = fn; },
  });
  const canvas = {
    width: 360,
    height: 640,
    attrs: {},
    getContext(kind) { return kind === '2d' ? this.ctx : null; },
    setAttribute(key, value) { this.attrs[key] = String(value); },
  };
  canvas.ctx = makeContext();
  const blocksSelect = makeSelect('stack_blocks_forest');
  const skySelect = makeSelect('stack_sky_forest');
  const rootEl = {
    attrs,
    getAttribute(key) { return key in attrs ? attrs[key] : null; },
    setAttribute(key, value) { attrs[key] = String(value); },
    querySelector(selector) {
      if (selector === 'canvas') return canvas;
      if (selector === '[data-try-blocks]') return blocksSelect;
      if (selector === '[data-try-sky]') return skySelect;
      if (selector === '[data-try-status]') return status;
      return null;
    },
  };
  const doc = {
    querySelectorAll(selector) { return selector === '[data-look-preview]' ? [rootEl] : []; },
  };
  return { doc, rootEl, canvas, blocksSelect, skySelect, status, badge, text };
}

const fake = makeFakePage({
  game: 'stack',
  blocks: {
    '': { name: 'Standard-Blöcke', palette: {} },
    stack_blocks_forest: { name: 'Wald-Blöcke', palette: { block_hue_shift: 0 } },
    stack_blocks_boss: { name: 'Boss-Blöcke', palette: { block_hue_shift: 300 } },
  },
  sky: {
    '': { name: 'Standard-Himmel', palette: {} },
    stack_sky_forest: { name: 'Waldhimmel', palette: { sky_inner: '#38bdf8', sky_mid: '#0369a1', sky_outer: '#082f49' } },
    stack_sky_ice: { name: 'Polarhimmel', palette: { sky_inner: '#38bdf8', sky_mid: '#0369a1', sky_outer: '#082f49' } },
  },
  warnings: [['stack_blocks_boss', 'stack_sky_ice']],
  texts: {
    ok_badge: 'Gut lesbar', ok_text: 'Alle Blockfarben heben sich klar ab.',
    warn_badge: 'Kontrast gering', warn_text: 'Manche Blockfarben liegen zu nah am Himmel. Im Turm kommen alle 46 vor; die Anprobe zeigt nur einen Ausschnitt. Wähle einen anderen Look.',
  },
});
const started = LP.initAll(fake.doc);
check(
  started.length === 1 && fake.rootEl.getAttribute('data-look-preview-ready') === '1'
    && fake.canvas.ctx.log.cleared === 1
    && fake.canvas.ctx.log.fills.filter((fill) => fill.startsWith('hsl(')).length === 15
    && fake.canvas.ctx.log.texts.length === 2,
  'initAll zeichnet die Anprobe sofort beim Start',
  JSON.stringify({
    started: started.length, clears: fake.canvas.ctx.log.cleared,
    faces: fake.canvas.ctx.log.fills.filter((fill) => fill.startsWith('hsl(')).length,
    texts: fake.canvas.ctx.log.texts.length,
  })
);
check(
  fake.status.classList.contains('is-ok') && !fake.status.classList.contains('is-warn')
    && fake.status.attrs['data-warn'] === '0' && fake.canvas.attrs['data-warn'] === '0'
    && fake.badge.textContent === 'Gut lesbar'
    && fake.text.textContent === 'Alle Blockfarben heben sich klar ab.'
    && fake.canvas.attrs['aria-label'] === 'Anprobe: Wald-Blöcke mit Waldhimmel',
  'Startzustand setzt Status und Bildbeschreibung',
  JSON.stringify({ status: fake.status.attrs, label: fake.canvas.attrs['aria-label'] })
);
fake.blocksSelect.value = 'stack_blocks_boss';
fake.skySelect.value = 'stack_sky_ice';
fake.skySelect.listeners.change();
check(
  fake.status.classList.contains('is-warn') && !fake.status.classList.contains('is-ok')
    && fake.status.attrs['data-warn'] === '1' && fake.canvas.attrs['data-warn'] === '1'
    && fake.badge.textContent === 'Kontrast gering'
    && fake.text.textContent === 'Manche Blockfarben liegen zu nah am Himmel. Im Turm kommen alle 46 vor; die Anprobe zeigt nur einen Ausschnitt. Wähle einen anderen Look.'
    && fake.canvas.attrs['aria-label'] === 'Anprobe: Boss-Blöcke mit Polarhimmel'
    && fake.canvas.ctx.log.cleared === 2,
  'Wechsel im Select zeichnet neu und zeigt die Warnung',
  JSON.stringify({ status: fake.status.attrs, clears: fake.canvas.ctx.log.cleared })
);
check(
  Array.isArray(LP.initAll(null)) && LP.initAll(null).length === 0,
  'initAll bleibt ohne Dokument still'
);

// ------------------------------------------------------------- Ergebnis
console.log('');
if (failures > 0) {
  console.log(`${failures} von ${checks} Prüfungen fehlgeschlagen.`);
  process.exit(1);
}
console.log(`Alle ${checks} Prüfungen bestanden.`);
