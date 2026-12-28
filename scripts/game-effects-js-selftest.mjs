/**
 * NEXUS Arcade – Spiel-Effekte (JS)
 * ============================================================================
 * Prüft assets/js/game-effects.js ohne Browser und ohne Server:
 *   - Kennungsprüfung (bekannt/unbekannt/ungültig, manipuliertes Attribut)
 *   - Abschalten bei reduzierter Bewegung, Ruhigem Modus und
 *     prefers-reduced-motion, auch beim Umschalten zur Laufzeit
 *   - Ringpuffer: Grenze, Reihenfolge, Mindestabstand, Leeren
 *   - Canvas-Staub: Budget, Überschreiben, Ablauf, Zeichnen mit halber Deckkraft
 *   - DOM-Teilchen: Höchstzahl, Aufräumen nach Ablauf, allowed/gameKey
 *
 * Aufruf:
 *   bun scripts/game-effects-js-selftest.mjs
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

// ------------------------------------------------------------- Umgebung

let reducedMotion = false;
let calmMode = false;
let reduceMotionSetting = false;
const htmlClasses = new Set();
const fakeWindow = {
  matchMedia(query) {
    return { matches: query === '(prefers-reduced-motion: reduce)' ? reducedMotion : false };
  },
  Platform: {
    gameKey: 'pong',
    calmMode() { return calmMode; },
    reduceMotion(gameKey) { return reduceMotionSetting && (gameKey === undefined || gameKey === 'pong' || gameKey === 'snake'); },
  },
};
globalThis.window = fakeWindow;
await import(pathToFileURL(join(root, 'assets/js/game-effects.js')).href);
const GE = fakeWindow.GameEffects;
const source = readFileSync(join(root, 'assets/js/game-effects.js'), 'utf8');

check(!!GE && typeof GE.effectId === 'function' && typeof GE.createTrail === 'function'
  && typeof GE.createDust === 'function' && typeof GE.burst === 'function',
  'GameEffects wird mit allen Helfern geladen');
check(!source.includes('Math.random('), 'Helfer nutzt keinen Zufall (deterministische Teilchen)');

// ------------------------------------------------------------- Kennung & Schalter

function makeRoot(attrs = {}) {
  const map = Object.assign({ 'data-look-effect': 'trail', 'data-game-key': 'pong' }, attrs);
  return {
    getAttribute(key) { return key in map ? map[key] : null; },
    setAttribute(key, value) { map[key] = String(value); },
    removeAttribute(key) { delete map[key]; },
    attrs: map,
  };
}

const PONG = ['trail', 'comet', 'aurora'];
const fxRoot = makeRoot();
check(GE.effectId(fxRoot, PONG, 'pong') === 'trail', 'Bekannte Kennung wird geliefert');
check(GE.effectId(makeRoot({ 'data-look-effect': 'unbekannt' }), PONG, 'pong') === '',
  'Unbekannte Kennung wird ignoriert');
check(GE.effectId(makeRoot({ 'data-look-effect': 'Trail!' }), PONG, 'pong') === '',
  'Ungültige Kennung wird ignoriert');
check(GE.effectId(makeRoot({ 'data-look-effect': '' }), PONG, 'pong') === '',
  'Ohne Kennung kein Effekt');
check(GE.effectId(null, PONG, 'pong') === '', 'Ohne Wurzelelement kein Effekt');
check(GE.effectId(makeRoot({ 'data-look-effect': 'trail', 'data-game-key': 'pong' }), PONG) === 'trail',
  'Spielschlüssel kommt aus data-game-key');

reduceMotionSetting = true;
check(GE.effectId(fxRoot, PONG, 'pong') === '', '„Animationen kürzen“ schaltet den Effekt ab');
reduceMotionSetting = false;
check(GE.effectId(fxRoot, PONG, 'pong') === 'trail', 'Ausschalten der Einstellung wirkt sofort wieder');

calmMode = true;
check(GE.effectId(fxRoot, PONG, 'pong') === '', 'Ruhiger Modus (Platform.calmMode) schaltet den Effekt ab');
calmMode = false;
htmlClasses.add('calm-mode');
globalThis.document = { documentElement: { classList: { contains: (name) => htmlClasses.has(name) } } };
check(GE.effectId(fxRoot, PONG, 'pong') === '', 'html.calm-mode schaltet den Effekt ab');
htmlClasses.delete('calm-mode');
check(GE.effectId(fxRoot, PONG, 'pong') === 'trail', 'Ruhiger Modus aus: Effekt wieder aktiv');

reducedMotion = true;
check(GE.effectId(fxRoot, PONG, 'pong') === '', 'prefers-reduced-motion schaltet den Effekt ab');
reducedMotion = false;
check(GE.effectId(fxRoot, PONG, 'pong') === 'trail', 'prefers-reduced-motion aus: Effekt wieder aktiv');

GE.markApplied(fxRoot, 'trail');
check(fxRoot.attrs['data-effect-applied'] === 'trail', 'markApplied setzt data-effect-applied');
GE.markApplied(fxRoot, '');
check(!('data-effect-applied' in fxRoot.attrs), 'markApplied mit leerer Kennung entfernt den Marker');

// ------------------------------------------------------------- Ringpuffer

const trail = GE.createTrail(12);
check(trail.max === 12 && trail.size() === 0, 'Ringpuffer startet leer mit 12 Plätzen');
for (let i = 0; i < 20; i++) trail.push(i, i * 2);
check(trail.size() === 12, 'Ringpuffer behält höchstens 12 Punkte');
const first = trail.get(0);
const last = trail.get(11);
check(first[0] === 8 && first[1] === 16 && last[0] === 19 && last[1] === 38,
  'Ältester Punkt fällt zuerst heraus, Reihenfolge alt nach neu', JSON.stringify([first, last]));
const seen = [];
trail.forEach((x, y, i, n) => seen.push([i, n, x, y]));
check(seen.length === 12 && seen[0][0] === 0 && seen[0][1] === 12 && seen[11][2] === 19,
  'forEach liefert Index und Gesamtzahl');
const same = trail.push(19.2, 38.4, 4);
check(same === false && trail.size() === 12, 'Mindestabstand verhindert doppelte Punkte');
const far = trail.push(30, 60, 4);
check(far === true && trail.get(11)[0] === 30 && trail.size() === 12, 'Neuer Punkt ersetzt den ältesten');
trail.clear();
check(trail.size() === 0 && trail.get(0) === null, 'clear leert den Ringpuffer');
check(GE.createTrail(999).max === 32 && GE.createTrail(0).max === 1 && GE.createTrail('x').max === 12,
  'Ringpuffer-Grenzen werden geklemmt');
const badPush = trail.push('x', 1);
check(badPush === false && trail.size() === 0, 'Ungültige Koordinaten werden nicht gepuffert');

// ------------------------------------------------------------- Canvas-Staub

const dust = GE.createDust(16);
check(dust.max === 16 && dust.size() === 0, 'Staub startet leer mit 16 Plätzen');
for (let i = 0; i < 20; i++) dust.spawn(10 + i, 20, { ttl: 400, speed: 30 });
check(dust.size() === 16, 'Staub behält höchstens 16 Teilchen');
const p0 = dust.at(0);
check(p0 && p0.life > 0 && p0.life <= 400 && p0.ttl <= 400, 'Teilchen hat eine Lebensdauer bis 450 ms');
const fakeCtx = {
  save() { this.savedAlpha = this.globalAlpha; this.savedFill = this.fillStyle; },
  restore() { this.globalAlpha = this.savedAlpha; this.fillStyle = this.savedFill; },
  beginPath() {}, fill() {},
  arcs: [], arcAlphas: [], fills: [], globalAlpha: 1, fillStyle: '',
  arc(x, y, r) { this.arcs.push([x, y, r]); this.arcAlphas.push(this.globalAlpha); this.fills.push(this.fillStyle); },
};
dust.draw(fakeCtx, { glow: '#fde68a', core: '#ffffff' });
check(fakeCtx.arcs.length === 16 && Math.max(...fakeCtx.arcAlphas) <= 0.5
  && fakeCtx.fills.includes('#fde68a') && fakeCtx.fills.includes('#ffffff')
  && fakeCtx.globalAlpha === 1,
  'Staub zeichnet höchstens 16 Teilchen mit höchstens 50 % Deckkraft',
  'arcs=' + fakeCtx.arcs.length + ' maxAlpha=' + Math.max(...fakeCtx.arcAlphas));
dust.step(250);
check(dust.size() === 16 && dust.at(0).life < dust.at(0).ttl, 'step verringert die Lebensdauer');
dust.step(200);
check(dust.size() === 0, 'Nach Ablauf der Lebensdauer sind alle Teilchen weg');
dust.spawn(5, 5, { ttl: 400 });
dust.step(500);
check(dust.size() === 0, 'Einzelnes Teilchen verschwindet nach seiner Frist');
dust.spawn(5, 5, { ttl: 80 });
dust.step(45);
const before = dust.size();
dust.clear();
check(before === 1 && dust.size() === 0, 'clear entfernt alle Teilchen');
check(GE.createDust(999).max === 32 && GE.createDust(-5).max === 1, 'Staub-Grenzen werden geklemmt');
check(dust.spawn(NaN, 1) === false, 'Ungültige Position wird nicht gespawnt');

// ------------------------------------------------------------- DOM-Teilchen

function makeLayer() {
  const layer = {
    children: [],
    appendChild(el) { el.parentNode = layer; this.children.push(el); },
    removeChild(el) {
      const i = this.children.indexOf(el);
      if (i !== -1) this.children.splice(i, 1);
      el.parentNode = null;
    },
  };
  return layer;
}
globalThis.document = {
  documentElement: { classList: { contains: (name) => htmlClasses.has(name) } },
  createElement(tag) {
    const props = {};
    const el = {
      tagName: String(tag).toUpperCase(),
      className: '',
      parentNode: null,
      style: {
        setProperty(name, value) { props[name] = String(value); },
        getPropertyValue(name) { return props[name] || ''; },
        left: '', top: '',
      },
      props,
      remove() { if (this.parentNode) this.parentNode.removeChild(this); },
    };
    return el;
  },
};

const layer = makeLayer();
const burstCount = GE.burst(layer, [{ r: 1, c: 2 }, { x: 30, y: 40 }], {
  perPoint: 6, max: 24, lifeMs: 300, kind: 'spark', gameKey: 'g2048',
});
check(burstCount === 12 && layer.children.length === 12 && layer.__fxLive.length === 12,
  'burst erzeugt 6 Teilchen je Punkt');
const cellEl = layer.children[0];
const pxEl = layer.children[6];
check(cellEl.className === 'fx-particle fx-spark'
  && cellEl.props['--r'] === '1' && cellEl.props['--c'] === '2'
  && cellEl.props['--fx-life'] === '300ms'
  && pxEl.props['--r'] === undefined && pxEl.style.left === '30.0px' && pxEl.style.top === '40.0px',
  'Teilchen setzen Zell- oder Pixelposition und Lebensdauer',
  JSON.stringify({ cls: cellEl.className, props: cellEl.props, left: pxEl.style.left }));

const big = makeLayer();
GE.burst(big, [{ r: 0, c: 0 }, { r: 0, c: 1 }, { r: 0, c: 2 }, { r: 0, c: 3 }, { r: 0, c: 4 }], {
  perPoint: 8, max: 24, lifeMs: 400, kind: 'dust', gameKey: 'stack',
});
check(big.children.length === 24 && big.__fxLive.length === 24,
  'burst begrenzt auf höchstens 24 gleichzeitige Teilchen', String(big.children.length));

const denied = makeLayer();
check(GE.burst(denied, [{ r: 0, c: 0 }], { allowed: false }) === 0 && denied.children.length === 0,
  'burst zeichnet nichts bei allowed=false');
reduceMotionSetting = true;
check(GE.burst(denied, [{ r: 0, c: 0 }], { gameKey: 'pong' }) === 0 && denied.children.length === 0,
  'burst zeichnet nichts bei reduzierter Bewegung');
reduceMotionSetting = false;
check(GE.burst(null, [{ r: 0, c: 0 }]) === 0 && GE.burst(layer, [], {}) === 0,
  'burst bleibt ohne Ebene oder Punkte still');

await new Promise((resolve) => setTimeout(resolve, 500));
check(big.children.length === 0 && big.__fxLive.length === 0,
  'DOM-Teilchen werden nach Ablauf wieder entfernt', 'Kinder=' + big.children.length);

const clearLayer = makeLayer();
GE.burst(clearLayer, [{ x: 1, y: 2 }], { perPoint: 3, lifeMs: 900, gameKey: 'blockblast' });
GE.clearLayer(clearLayer);
check(clearLayer.children.length === 0 && clearLayer.__fxLive.length === 0,
  'clearLayer entfernt alle lebenden Teilchen sofort');

// ------------------------------------------------------------- Ergebnis

console.log('');
if (failures > 0) {
  console.log(`${failures} von ${checks} Prüfungen fehlgeschlagen.`);
  process.exit(1);
}
console.log(`Alle ${checks} Prüfungen bestanden.`);
